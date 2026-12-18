<?php

use App\ApiRoutes;
use App\Contracts\Realtime\EndsLiveConnections;
use App\Contracts\Users\BlocksMembers;
use App\Contracts\Users\DeletesAccounts;
use App\Contracts\Users\ExportsUsers;
use App\Enums\KnowiiCommunityMemberRole;
use App\Events\Conversations\ConversationChanged;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

/*
 * ADR 0028: a group conversation is not started between two members when one blocked the other, a member can leave a
 * group conversation, and the page of a member shows the same message button to every member.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->ended = new ArrayObject;
    app()->instance(EndsLiveConnections::class, new class($this->ended) implements EndsLiveConnections
    {
        public function __construct(private readonly ArrayObject $ended) {}

        public function endFor(string $userCuid): void
        {
            $this->ended[] = $userCuid;
        }
    });
});

function gclPath(string $route, ?string $conversationCuid = null): string
{
    return ApiRoutes::path($route, [
        ApiRoutes::PARAM_COMMUNITY => test()->community->cuid,
        ApiRoutes::PARAM_CONVERSATION => $conversationCuid ?? '',
    ]);
}

/**
 * @param  list<User>  $others
 */
function gclStart(User $from, array $others): Conversation
{
    $cuid = test()->actingAs($from)
        ->postJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATIONS), ['participant_cuids' => array_map(fn (User $user) => $user->cuid, $others), 'body' => 'Hello'])
        ->assertCreated()
        ->json('data.cuid');
    app('auth')->forgetGuards();

    return Conversation::query()->where('cuid', $cuid)->firstOrFail();
}

test('a group is not started when two of its members have a block between them, with the words of a refused one-to-one conversation', function () {
    app(BlocksMembers::class)->block($this->c['member'], $this->c['moderator']);
    $refused = fn (User $from, array $others) => $this->actingAs($from)
        ->postJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATIONS), ['participant_cuids' => array_map(fn (User $user) => $user->cuid, $others), 'body' => 'Hello'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'You cannot write to one of these members');

    // A third member starts it, in both orders; the blocker starts it; the blocked member starts it
    $refused($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    $refused($this->c['admin'], [$this->c['moderator'], $this->c['member']]);
    $refused($this->c['member'], [$this->c['admin'], $this->c['moderator']]);
    $refused($this->c['moderator'], [$this->c['member']]);
    expect(Conversation::query()->count())->toBe(0);

    // Without the block, the same group starts
    $this->actingAs($this->c['member'])->deleteJson(ApiRoutes::path(ApiRoutes::USER_BLOCK, [ApiRoutes::PARAM_USER_CUID => $this->c['moderator']->cuid]))->assertNoContent();
    app('auth')->forgetGuards();
    expect(gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']])->participants()->count())->toBe(3);
});

test('a participant leaves a group: the row goes, the others read a line that says it, live, and the person who left gets nothing of it', function () {
    $group = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    Event::fake([ConversationChanged::class]);

    $this->actingAs($this->c['member'])->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $group->cuid))->assertNoContent();

    expect($group->participants()->pluck('users.id')->sort()->values()->all())->toBe(collect([$this->c['admin']->id, $this->c['moderator']->id])->sort()->values()->all());
    $notice = ChatMessage::query()->where('conversation_id', $group->id)->latest('id')->firstOrFail();
    expect($notice->notice)->toBe('left')->and($notice->author_id)->toBe($this->c['member']->id)->and($notice->body)->toBe('');

    // The live update goes to the conversation and to the people who stay, never to the person who left
    Event::assertDispatched(ConversationChanged::class, function (ConversationChanged $event) use ($group, $notice): bool {
        $channels = array_map(fn (PrivateChannel $channel) => $channel->name, $event->broadcastOn());

        return $event->name === ConversationChanged::MESSAGE_CREATED
            && $event->messageCuid === $notice->cuid
            && in_array('private-user.'.$this->c['admin']->cuid, $channels, true)
            && ! in_array('private-user.'.$this->c['member']->cuid, $channels, true)
            && $event->conversationCuid === $group->cuid;
    });
    // The open pages of the person who left connect again, without the channel of the conversation
    expect($this->ended->getArrayCopy())->toBe([$this->c['member']->cuid]);

    // The others read the line, with its author and without a text
    app('auth')->forgetGuards();
    $this->actingAs($this->c['admin'])->getJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_MESSAGES, $group->cuid))->assertOk()
        ->assertJsonPath('data.1.notice', 'left')
        ->assertJsonPath('data.1.author.cuid', $this->c['member']->cuid)
        ->assertJsonPath('data.0.notice', null);
    $this->actingAs($this->c['admin'])->getJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION, $group->cuid))->assertOk()
        ->assertJsonCount(2, 'data.participants')
        ->assertJsonPath('data.last_message.notice', 'left');

    // The person who left reads nothing of it, and it is not in their list
    app('auth')->forgetGuards();
    $this->actingAs($this->c['member'])->getJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION, $group->cuid))->assertForbidden();
    $this->actingAs($this->c['member'])->getJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATIONS))->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($this->c['member'])->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $group->cuid))->assertForbidden();
});

test('the last two people keep a group of two: it stays a group, and a new message to the other one starts their one-to-one conversation', function () {
    $group = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);

    $this->actingAs($this->c['member'])->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $group->cuid))->assertNoContent();

    expect($group->refresh()->isDirect())->toBeFalse()->and($group->participants()->count())->toBe(2);
    app('auth')->forgetGuards();
    $this->actingAs($this->c['admin'])->postJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_MESSAGES, $group->cuid), ['body' => 'Still here'])->assertCreated();
    app('auth')->forgetGuards();
    expect(gclStart($this->c['admin'], [$this->c['moderator']])->cuid)->not->toBe($group->cuid);
});

test('a one-to-one conversation cannot be left', function () {
    $direct = gclStart($this->c['admin'], [$this->c['member']]);

    $this->actingAs($this->c['member'])->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $direct->cuid))
        ->assertStatus(422)
        ->assertJsonPath('message', 'A conversation between two members cannot be left. Block the member to stop their messages.');
    expect($direct->participants()->count())->toBe(2);
});

test('a person who is not a participant cannot leave, and the route needs the ability to write messages', function () {
    $group = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    $other = User::factory()->withUserProfile()->create();
    $this->community->users()->attach($other, ['role' => KnowiiCommunityMemberRole::Member]);

    $this->actingAs($other)->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $group->cuid))->assertForbidden();

    Sanctum::actingAs($this->c['member'], ['messages:read']);
    $this->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $group->cuid))->assertForbidden();
    Sanctum::actingAs($this->c['member'], ['messages:write']);
    $this->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $group->cuid))->assertNoContent();
    expect($group->participants()->count())->toBe(2);
});

test('a member leaves a group also when the community turned direct messages off', function () {
    $group = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    $this->community->forceFill(['direct_messages_enabled' => false])->save();

    $this->actingAs($this->c['member'])->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $group->cuid))->assertNoContent();
    expect($group->participants()->count())->toBe(2);
});

test('nobody edits, deletes or reacts to the line that says that a member left', function () {
    $group = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    $this->actingAs($this->c['member'])->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $group->cuid))->assertNoContent();
    $notice = ChatMessage::query()->where('conversation_id', $group->id)->whereNotNull('notice')->firstOrFail();

    foreach ([$this->c['admin'], $this->c['member']] as $user) {
        expect($user->can('update', $notice))->toBeFalse()
            ->and($user->can('delete', $notice))->toBeFalse()
            ->and($user->can('react', $notice))->toBeFalse();
    }
});

test('the export of a member names the line of a group that they left', function () {
    $group = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    $this->actingAs($this->c['member'])->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $group->cuid))->assertNoContent();

    $zip = new ZipArchive;
    expect($zip->open(app(ExportsUsers::class)->export(User::query()->findOrFail($this->c['member']->id))))->toBeTrue();
    $messages = collect(json_decode((string) $zip->getFromName('direct-messages.json'), true)['direct_messages']);
    $zip->close();

    expect($messages->pluck('notice')->all())->toBe(['left'])
        ->and($messages->first()['conversation'])->toBe($group->cuid);
});

test('the page of a member shows the same message button whoever blocked whom', function () {
    $url = "/community/{$this->community->slug}/member/{$this->c['moderator']->username}";
    $this->actingAs($this->c['member'])->get($url)->assertInertia(fn ($page) => $page->where('messaging.canMessage', true)->where('messaging.blockedByMe', false));

    // The moderator blocks the member: the member reads the same page
    app(BlocksMembers::class)->block($this->c['moderator'], $this->c['member']);
    $this->actingAs($this->c['member'])->get($url)->assertInertia(fn ($page) => $page->where('messaging.canMessage', true)->where('messaging.blockedByMe', false));

    // The send fails with the general words
    $this->actingAs($this->c['member'])
        ->postJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATIONS), ['participant_cuids' => [$this->c['moderator']->cuid], 'body' => 'Hello'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'You cannot write to one of these members');
});

test('the last person who leaves a group deletes it with its messages: nobody can read it any more', function () {
    $group = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    foreach (['member', 'moderator'] as $role) {
        $this->actingAs($this->c[$role])->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $group->cuid))->assertNoContent();
        app('auth')->forgetGuards();
    }
    expect(Conversation::query()->whereKey($group->id)->exists())->toBeTrue();
    Event::fake([ConversationChanged::class]);

    $this->actingAs($this->c['admin'])->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $group->cuid))->assertNoContent();

    expect(Conversation::query()->whereKey($group->id)->exists())->toBeFalse()
        ->and(ChatMessage::query()->where('conversation_id', $group->id)->count())->toBe(0);
    Event::assertNotDispatched(ConversationChanged::class);
});

test('the deletion of the account of the last participant deletes the conversation; one with other people stays', function () {
    $alone = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    foreach (['admin', 'moderator'] as $role) {
        $this->actingAs($this->c[$role])->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $alone->cuid))->assertNoContent();
        app('auth')->forgetGuards();
    }
    $shared = gclStart($this->c['member'], [$this->c['admin'], $this->c['moderator']]);

    app(DeletesAccounts::class)->delete(User::query()->findOrFail($this->c['member']->id));

    expect(Conversation::query()->whereKey($alone->id)->exists())->toBeFalse()
        ->and(ChatMessage::query()->where('conversation_id', $alone->id)->count())->toBe(0)
        ->and(Conversation::query()->whereKey($shared->id)->exists())->toBeTrue()
        ->and($shared->participants()->count())->toBe(2);
});

test('the community export marks the line of a member who left a group', function () {
    $group = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    $this->actingAs($this->c['member'])->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $group->cuid))->assertNoContent();

    expect(Artisan::call('communities:export', ['slug' => $this->community->slug, '--with-direct-messages' => true]))->toBe(0);
    $zip = new ZipArchive;
    expect($zip->open(trim(Artisan::output())))->toBeTrue();
    $conversations = json_decode((string) $zip->getFromName('conversations.json'), true)['conversations'];
    $zip->close();

    $messages = collect($conversations[0]['messages']);
    expect($messages->pluck('notice')->all())->toBe([null, 'left'])
        ->and($messages->last()['author'])->toBe($this->c['member']->cuid)
        ->and($messages->last()['body'])->toBe('');
});
