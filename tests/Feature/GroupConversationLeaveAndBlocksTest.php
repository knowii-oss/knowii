<?php

use App\ApiRoutes;
use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Contracts\Conversations\LeavesConversations;
use App\Contracts\Realtime\EndsLiveConnections;
use App\Contracts\Users\BlocksMembers;
use App\Contracts\Users\DeletesAccounts;
use App\Contracts\Users\ExportsUsers;
use App\Enums\KnowiiCommunityMemberRole;
use App\Events\Conversations\ConversationChanged;
use App\Models\ChatMessage;
use App\Models\Community;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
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

/**
 * The statements of a call that take part in the rule of the leave, in their order: "account" (the row of the account,
 * `for key share`), "lock at level N" (the rows of the conversations, with the level of the transaction), "take out"
 * (the participant rows) and "notice" (a line of a leave)
 *
 * @return list<string>
 */
function gclSteps(Closure $call): array
{
    $steps = [];
    DB::listen(function (QueryExecuted $query) use (&$steps) {
        $sql = strtolower($query->sql);
        if (preg_match('/from "users" where .* for key share$/', $sql) === 1) {
            $steps[] = 'account';
        } elseif (preg_match('/from "community_members" where .* for share$/', $sql) === 1) {
            $steps[] = 'memberships';
        } elseif (preg_match('/from "conversations" where .* for update$/', $sql) === 1) {
            $steps[] = 'lock at level '.DB::transactionLevel();
        } elseif (str_starts_with($sql, 'delete from "conversation_participants"')) {
            $steps[] = 'take out';
        } elseif (str_starts_with($sql, 'insert into "chat_messages"')) {
            $steps[] = 'notice';
        }
    });
    $call();

    return $steps;
}

/**
 * The lines "<name> left the conversation" of a conversation
 */
function gclNotices(Conversation $conversation): int
{
    return ChatMessage::query()->where('conversation_id', $conversation->id)->where('notice', ChatMessage::NOTICE_LEFT)->count();
}

function gclRemove(User $member): void
{
    test()->actingAs(test()->c['owner'])
        ->deleteJson(ApiRoutes::path(ApiRoutes::COMMUNITY_MEMBER, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_MEMBER => $member->cuid]))
        ->assertSuccessful();
    app('auth')->forgetGuards();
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

test('the leave locks the row of the account, then the row of the conversation, in its transaction, before it takes the participant out and writes the line', function () {
    $group = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    $outside = DB::transactionLevel();

    $steps = gclSteps(fn () => app(LeavesConversations::class)->leave($this->c['member'], $group));

    expect($steps)->toBe(['account', 'lock at level '.($outside + 1), 'take out', 'notice']);
});

test('a removal from the community locks the row of the account before the rows of the group conversations', function () {
    gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    gclStart($this->c['moderator'], [$this->c['member'], $this->c['owner']]);

    $steps = gclSteps(fn () => gclRemove($this->c['member']));

    expect(array_values(array_filter($steps, static fn (string $step): bool => ! str_starts_with($step, 'lock at level'))))->toBe(['account', 'take out', 'notice', 'take out', 'notice'])
        ->and(array_search('account', $steps, true))->toBeLessThan(array_key_first(array_filter($steps, static fn (string $step): bool => str_starts_with($step, 'lock'))));
});

test('the log of a leave says whether the leave deleted the conversation', function () {
    $group = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    // The participant row of the member is already gone when the leave takes them out: it deletes nothing
    $done = false;
    DB::listen(function (QueryExecuted $query) use (&$done) {
        if (! $done && preg_match('/from "conversations" where .* for update$/', strtolower($query->sql)) === 1) {
            $done = true;
            DB::table('conversation_participants')->where('user_id', $this->c['member']->id)->delete();
        }
    });
    Log::spy();

    app(LeavesConversations::class)->leave($this->c['member'], $group);

    Log::shouldHaveReceived('info')->with('Conversation left', ['conversation' => $group->cuid, 'user' => $this->c['member']->cuid, 'deleted' => false])->once();
    expect(Conversation::query()->whereKey($group->id)->exists())->toBeTrue()->and(gclNotices($group))->toBe(0);
});

test('the log of the last leave says that it deleted the conversation', function () {
    $group = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    foreach (['admin', 'moderator'] as $role) {
        $this->actingAs($this->c[$role])->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $group->cuid))->assertNoContent();
        app('auth')->forgetGuards();
    }
    Log::spy();

    app(LeavesConversations::class)->leave($this->c['member'], $group);

    Log::shouldHaveReceived('info')->with('Conversation left', ['conversation' => $group->cuid, 'user' => $this->c['member']->cuid, 'deleted' => true])->once();
});

test('the leave of a community is one transaction: when its group step fails, the person stays a member and in the groups', function () {
    $group = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    app()->instance(LeavesConversations::class, new class implements LeavesConversations
    {
        public function leave(User $user, Conversation $conversation): void {}

        public function forFormerMember(User $user, Community $community): void
        {
            throw new RuntimeException('The group step fails');
        }

        public function forDeletedAccount(User $user): void {}
    });

    expect(fn () => app(LeavesCommunities::class)->leave(User::query()->findOrFail($this->c['member']->id), $this->community))
        ->toThrow(RuntimeException::class, 'The group step fails');

    expect($this->community->users()->whereKey($this->c['member']->id)->exists())->toBeTrue()
        ->and($group->hasParticipant($this->c['member']))->toBeTrue();
});

test('a group conversation starts only between people who are members of the community when it is created', function () {
    // The moderator is no longer a member when the conversation is written
    $done = false;
    DB::listen(function (QueryExecuted $query) use (&$done) {
        if (! $done && str_contains($query->sql, '"user_blocks"')) {
            $done = true;
            $this->community->removeUser($this->c['moderator']);
        }
    });

    $this->actingAs($this->c['admin'])
        ->postJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATIONS), ['participant_cuids' => [$this->c['member']->cuid, $this->c['moderator']->cuid], 'body' => 'Hello'])
        ->assertStatus(400)
        ->assertJsonStructure(['errors' => ['participant_cuids']]);

    expect($done)->toBeTrue()
        ->and(Conversation::query()->count())->toBe(0)
        ->and(ChatMessage::query()->whereNotNull('conversation_id')->count())->toBe(0);
});

test('the start of a conversation locks the account rows of its people first, then reads their membership rows with a shared lock', function () {
    $steps = gclSteps(fn () => gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]));

    expect(array_values(array_filter($steps, static fn (string $step): bool => in_array($step, ['account', 'memberships'], true))))->toBe(['account', 'memberships']);
});

test('the owner, who has no membership row, starts a group and is in it', function () {
    $group = gclStart($this->c['owner'], [$this->c['member'], $this->c['moderator']]);

    expect($group->participants()->count())->toBe(3)->and($group->hasParticipant($this->c['owner']))->toBeTrue();

    $other = gclStart($this->c['admin'], [$this->c['owner'], $this->c['member']]);
    expect($other->hasParticipant($this->c['owner']))->toBeTrue();
});

test('the deletion of an account applies the rule of the leave: the rows of its conversations are locked before the account is taken out, and no line is written', function () {
    $alone = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    foreach (['admin', 'moderator'] as $role) {
        $this->actingAs($this->c[$role])->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $alone->cuid))->assertNoContent();
        app('auth')->forgetGuards();
    }
    $shared = gclStart($this->c['member'], [$this->c['admin'], $this->c['moderator']]);
    $direct = gclStart($this->c['member'], [$this->c['admin']]);
    $notices = gclNotices($shared);
    $outside = DB::transactionLevel();

    $steps = gclSteps(fn () => app(DeletesAccounts::class)->delete(User::query()->findOrFail($this->c['member']->id)));

    $lock = array_key_first(array_filter($steps, static fn (string $step): bool => str_starts_with($step, 'lock')));
    expect($lock)->not->toBeNull()
        ->and(array_search('account', $steps, true))->toBeLessThan($lock)
        ->and((int) substr($steps[$lock] ?? '', strlen('lock at level ')))->toBeGreaterThan($outside)
        ->and(array_search('take out', $steps, true))->toBeGreaterThan($lock)
        ->and($steps)->not->toContain('notice')
        // The last participant: the conversation goes with its messages; with other people it stays, without a line
        ->and(Conversation::query()->whereKey($alone->id)->exists())->toBeFalse()
        ->and(ChatMessage::query()->where('conversation_id', $alone->id)->count())->toBe(0)
        ->and($shared->participants()->count())->toBe(2)
        ->and(gclNotices($shared))->toBe($notices)
        // A one-to-one conversation with the other member stays for them
        ->and($direct->participants()->pluck('users.id')->all())->toBe([$this->c['admin']->id]);
});

test('a removal from the community takes the person out of each group of that community, by the rule and with the line of a leave', function () {
    $first = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    $second = gclStart($this->c['moderator'], [$this->c['member'], $this->c['owner']]);
    $direct = gclStart($this->c['admin'], [$this->c['member']]);
    // A group of another community where the person stays a member
    $elsewhere = communityWithMembers();
    $elsewhere['community']->users()->attach($this->c['member'], ['role' => KnowiiCommunityMemberRole::Member]);
    $otherGroup = Conversation::create(['community_id' => $elsewhere['community']->id, 'created_by' => $elsewhere['admin']->id]);
    $otherGroup->participants()->attach([$elsewhere['admin']->id, $elsewhere['moderator']->id, $this->c['member']->id]);
    Event::fake([ConversationChanged::class]);

    gclRemove($this->c['member']);

    foreach ([$first, $second] as $group) {
        expect($group->hasParticipant($this->c['member']))->toBeFalse()
            ->and($group->participants()->count())->toBe(2);
        // The line of a leave, with the same words: it does not say that a manager removed the person
        $notice = ChatMessage::query()->where('conversation_id', $group->id)->latest('id')->firstOrFail();
        expect($notice->notice)->toBe(ChatMessage::NOTICE_LEFT)->and($notice->author_id)->toBe($this->c['member']->id)->and($notice->body)->toBe('');
        Event::assertDispatched(ConversationChanged::class, fn (ConversationChanged $event): bool => $event->name === ConversationChanged::MESSAGE_CREATED
            && $event->messageCuid === $notice->cuid
            && ! in_array($this->c['member']->cuid, $event->participantCuids, true));
    }
    // A one-to-one conversation does not change, and a group of another community neither
    expect($direct->hasParticipant($this->c['member']))->toBeTrue()
        ->and(gclNotices($direct))->toBe(0)
        ->and($otherGroup->hasParticipant($this->c['member']))->toBeTrue()
        ->and(gclNotices($otherGroup))->toBe(0);
});

test('a removal of the last participant of a group deletes the conversation with its messages', function () {
    $group = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    foreach (['admin', 'moderator'] as $role) {
        $this->actingAs($this->c[$role])->deleteJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION_PARTICIPATION, $group->cuid))->assertNoContent();
        app('auth')->forgetGuards();
    }

    gclRemove($this->c['member']);

    expect(Conversation::query()->whereKey($group->id)->exists())->toBeFalse()
        ->and(ChatMessage::query()->where('conversation_id', $group->id)->count())->toBe(0);
});

test('a removal of a person who is in no group of the community changes no conversation', function () {
    $group = gclStart($this->c['admin'], [$this->c['moderator'], $this->c['owner']]);
    $messages = ChatMessage::query()->count();

    $steps = gclSteps(fn () => gclRemove($this->c['member']));

    expect($group->participants()->count())->toBe(3)
        ->and(ChatMessage::query()->count())->toBe($messages)
        ->and($steps)->not->toContain('take out')->not->toContain('notice');
});

test('a person who comes back to the community gets no old group back; their one-to-one conversations are there again', function () {
    $group = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    $direct = gclStart($this->c['admin'], [$this->c['member']]);
    gclRemove($this->c['member']);

    $this->community->users()->attach($this->c['member'], ['role' => KnowiiCommunityMemberRole::Member]);

    $member = User::query()->findOrFail($this->c['member']->id);
    $this->actingAs($member)->getJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATION, $group->cuid))->assertForbidden();
    $this->actingAs($member)->getJson(gclPath(ApiRoutes::COMMUNITY_CONVERSATIONS))->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.cuid', $direct->cuid);
});

test('a member who leaves the community by their own choice leaves its groups by the same rule', function () {
    $group = gclStart($this->c['admin'], [$this->c['member'], $this->c['moderator']]);
    $direct = gclStart($this->c['admin'], [$this->c['member']]);

    app(LeavesCommunities::class)->leave(User::query()->findOrFail($this->c['member']->id), $this->community);

    expect($group->hasParticipant($this->c['member']))->toBeFalse()
        ->and(gclNotices($group))->toBe(1)
        ->and($direct->hasParticipant($this->c['member']))->toBeTrue();
});

test('the migration of the notice goes down and up again, and its check is validated', function () {
    $migration = require database_path('migrations/2026_12_18_100100_add_notice_to_chat_messages.php');
    $check = fn (): ?object => DB::selectOne("select convalidated, pg_get_constraintdef(oid) as definition from pg_constraint where conname = 'chat_messages_notice_check'");

    $migration->down();
    expect(Schema::hasColumn('chat_messages', 'notice'))->toBeFalse()->and($check())->toBeNull();

    $migration->up();
    expect(Schema::hasColumn('chat_messages', 'notice'))->toBeTrue()
        ->and($check()?->convalidated)->toBeTrue()
        ->and($check()?->definition)->toContain("'left'");

    // The migration runs again from where an earlier run stopped: the column alone, or the column with a check that is
    // not validated yet
    $migration->down();
    Schema::table('chat_messages', static fn (Blueprint $table) => $table->string('notice', 20)->nullable());
    $migration->up();
    expect($check()?->convalidated)->toBeTrue();

    DB::statement('ALTER TABLE chat_messages DROP CONSTRAINT chat_messages_notice_check');
    DB::statement("ALTER TABLE chat_messages ADD CONSTRAINT chat_messages_notice_check CHECK (notice IS NULL OR (notice = 'left' AND conversation_id IS NOT NULL AND body = '')) NOT VALID");
    expect($check()?->convalidated)->toBeFalse();
    $migration->up();
    expect($check()?->convalidated)->toBeTrue();
});
