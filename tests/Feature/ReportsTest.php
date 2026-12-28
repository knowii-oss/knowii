<?php

use App\Actions\Reports\ReportContent;
use App\Actions\Reports\WithdrawReport;
use App\ApiRoutes;
use App\Constants;
use App\Contracts\Reports\ReportsContent;
use App\Contracts\Reports\WithdrawsReports;
use App\Contracts\Users\DeletesAccounts;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiModerationCaseStatus;
use App\Enums\KnowiiReportItemKind;
use App\Enums\KnowiiReportReason;
use App\Enums\KnowiiSpacePostingPolicy;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\ModerationCases\ModerationCasesChanged;
use App\Exceptions\BusinessException;
use App\Jobs\SendIllegalReportMail;
use App\Mail\IllegalContentReported;
use App\Models\AccessGroup;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Conversation;
use App\Models\Event as EventModel;
use App\Models\ModerationCase;
use App\Models\Page;
use App\Models\Post;
use App\Models\Replay;
use App\Models\Report;
use App\Models\Resource;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\IllegalReportMailCaps;
use App\Support\ItemReaders;
use App\Support\MailSettings;
use App\Support\ModerationCases;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/*
 * A member reports an item (#1394, ADR 0081, slice R1 of the reports design): each kind, the order of the refusals, the
 * case and its copy, one person counts once, a kept item, the daily limit, the mail to the operator, and the withdraw.
 */

const RPT_AUTHOR_NAME = 'Aurelia Authorname';

const RPT_REPORTER_NAME = 'Rufus Reportername';

beforeEach(function () {
    Mail::fake();
    config(['legal.operator' => 'Example Ltd (Ireland)', 'legal.contact_email' => 'operator@example.com', 'legal.operator_account' => '',
        // Never the numbers of the machine
        'mail.illegal_reports.per_account_per_day' => 10, 'mail.illegal_reports.per_instance_per_day' => 100]);
    $this->c = communityWithMembers();
    $community = $this->c['community'];
    // The author and the reporter are plain members: no right comes from a role
    $this->author = User::factory()->withUserProfile()->create(['name' => RPT_AUTHOR_NAME]);
    $this->reporter = User::factory()->withUserProfile()->create(['name' => RPT_REPORTER_NAME]);
    foreach ([$this->author, $this->reporter] as $user) {
        $community->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);
    }
    $this->author->profile->forceFill(['headline' => 'Gardener', 'bio' => "Two lines\nof a bio", 'phone' => '+32 2 000 00 00'])->save();

    $group = SpaceGroup::factory()->create(['community_id' => $community->id]);
    $space = fn (KnowiiSpaceType $type, KnowiiSpaceVisibility $visibility = KnowiiSpaceVisibility::Members) => Space::factory()->inGroup($group)
        ->create(['type' => $type, 'visibility' => $visibility, 'posting_policy' => KnowiiSpacePostingPolicy::Members]);
    $this->discussion = $space(KnowiiSpaceType::Discussion);
    $this->public = $space(KnowiiSpaceType::Discussion, KnowiiSpaceVisibility::Public);
    $this->hidden = $space(KnowiiSpaceType::Discussion, KnowiiSpaceVisibility::Groups);
    $this->chat = $space(KnowiiSpaceType::Chat);
    $this->resources = $space(KnowiiSpaceType::Resources);
    $this->events = $space(KnowiiSpaceType::Events);
    $this->course = $space(KnowiiSpaceType::Course);
    $this->hiddenChat = $space(KnowiiSpaceType::Chat, KnowiiSpaceVisibility::Groups);
    $this->hiddenResources = $space(KnowiiSpaceType::Resources, KnowiiSpaceVisibility::Groups);
    $this->hiddenEvents = $space(KnowiiSpaceType::Events, KnowiiSpaceVisibility::Groups);
});

// An event of November 2030, in the time of Paris, with every field that a member reads on its page
const RPT_EVENT = [
    'title' => 'A free seminar', 'body' => 'Bring your **bank card**',
    'starts_at' => '2030-11-18 16:00:00', 'ends_at' => '2030-11-18 17:30:00', 'time_zone' => 'Europe/Paris',
    'meeting_url' => 'https://meet.example.com/secret-room', 'place' => '12 Secret Street',
];

/**
 * An item of the given kind, written by the given person (the author by default), in the space of its kind
 *
 * @return array{0: KnowiiReportItemKind, 1: Post|Comment|ChatMessage|CommunityResource|EventModel|User}
 */
function rptItem(string $kind, ?User $author = null, ?Space $space = null): array
{
    $author ??= test()->author;

    return match ($kind) {
        'post' => [KnowiiReportItemKind::Post, Post::factory()->inSpace($space ?? test()->discussion)->create(['author_id' => $author->id, 'title' => 'A loud post', 'body' => "Buy **now**\nat a link"])],
        'comment' => [KnowiiReportItemKind::Comment, Comment::factory()->onPost(Post::factory()->inSpace($space ?? test()->discussion)->create())->create(['author_id' => $author->id, 'body' => 'A rude comment'])],
        'comment of an event' => [KnowiiReportItemKind::Comment, Comment::factory()->onEvent(EventModel::factory()->inSpace(test()->events)->create())->create(['author_id' => $author->id, 'body' => 'A rude comment on an event'])],
        'comment of a lesson' => [KnowiiReportItemKind::Comment, Comment::factory()->onPage(Page::factory()->inSpace(test()->course)->create())->create(['author_id' => $author->id, 'body' => 'A rude comment on a lesson'])],
        'chat message' => [KnowiiReportItemKind::ChatMessage, ChatMessage::factory()->inSpace($space ?? test()->chat)->create(['author_id' => $author->id, 'body' => 'A rude message'])],
        'resource' => [KnowiiReportItemKind::Resource, CommunityResource::factory()->create([
            'space_id' => ($space ?? test()->resources)->id, 'community_id' => test()->c['community']->id, 'curator_id' => $author->profile->id,
            'name' => 'A scam site', 'description' => 'It sells nothing', 'resource_id' => Resource::factory()->create(['url' => 'https://scam.example/offer'])->id,
        ])],
        // Its author is its host
        'event' => [KnowiiReportItemKind::Event, EventModel::factory()->inSpace($space ?? test()->events)->hostedBy($author)->create(RPT_EVENT)],
        'profile' => [KnowiiReportItemKind::Profile, $author],
    };
}

/**
 * @param  array<string, mixed>  $fields
 */
function rptReport(User $user, KnowiiReportItemKind $kind, Post|Comment|ChatMessage|CommunityResource|EventModel|User $item, array $fields = [], ?Community $community = null): Report
{
    return app(ReportsContent::class)->report($user, $community ?? test()->c['community'], [
        'item_kind' => $kind->value, 'item_cuid' => $item->cuid, 'reason' => 'spam', ...$fields,
    ]);
}

const RPT_KINDS = ['post', 'comment', 'comment of an event', 'comment of a lesson', 'chat message', 'resource', 'event', 'profile'];

/**
 * A direct message of the first person (or the given author) in a conversation of these people; two people make a
 * one-to-one conversation
 *
 * @param  list<User>  $people
 */
function rptDirect(array $people, string $body = 'A private threat', ?User $author = null, ?Community $community = null): ChatMessage
{
    $community ??= test()->c['community'];
    $conversation = Conversation::query()->create([
        'community_id' => $community->id, 'created_by' => $people[0]->id,
        'direct_key' => count($people) === 2 ? Conversation::directKey($people[0], $people[1]) : null,
    ]);
    $conversation->participants()->attach(array_map(static fn (User $user): int => $user->id, $people));

    return ChatMessage::factory()->create([
        'space_id' => null, 'conversation_id' => $conversation->id, 'community_id' => $community->id,
        'author_id' => ($author ?? $people[0])->id, 'body' => $body,
    ]);
}

test('a member reports an item of each kind: the first report opens its case, with a copy of the item and its author', function (string $name) {
    [$kind, $item] = rptItem($name);

    $report = rptReport($this->reporter, $kind, $item, ['reason' => 'harassment', 'text' => "It attacks\na member"]);

    expect($report->wasRecentlyCreated)->toBeTrue()
        ->and($report->reason)->toBe(KnowiiReportReason::Harassment)
        ->and($report->text)->toBe("It attacks\na member")
        ->and($report->good_faith)->toBeFalse()
        ->and($report->reporter_id)->toBe($this->reporter->id);
    $case = $report->moderationCase;
    expect($case->status)->toBe(KnowiiModerationCaseStatus::Open)
        ->and($case->item_kind)->toBe($kind)
        ->and($case->item_cuid)->toBe($item->cuid)
        ->and($case->{$kind->column()})->toBe($item->id)
        ->and($case->author_id)->toBe($this->author->id)
        ->and($case->community_id)->toBe($this->c['community']->id)
        ->and($case->content_copied_at)->not->toBeNull()
        ->and($case->content_copy)->not->toBe('')
        ->and(ModerationCases::hasOpenCase($this->c['community'], $kind, $item->cuid))->toBeTrue();
    // The space of the item scopes the team that reads the case; a profile has none
    expect($case->space_id)->toBe($kind === KnowiiReportItemKind::Profile ? null : match ($name) {
        'comment of an event', 'event' => $this->events->id,
        'comment of a lesson' => $this->course->id,
        'chat message' => $this->chat->id,
        'resource' => $this->resources->id,
        default => $this->discussion->id,
    });
})->with(RPT_KINDS);

test('a participant reports a direct message: its case has the conversation, no space and a copy of the message', function () {
    $message = rptDirect([$this->author, $this->reporter, $this->c['member']]);

    $report = rptReport($this->reporter, KnowiiReportItemKind::DirectMessage, $message, ['reason' => 'harassment']);

    $case = $report->moderationCase;
    expect($report->wasRecentlyCreated)->toBeTrue()
        ->and($case->item_kind)->toBe(KnowiiReportItemKind::DirectMessage)
        ->and($case->item_cuid)->toBe($message->cuid)
        ->and($case->chat_message_id)->toBe($message->id)
        ->and($case->conversation_id)->toBe($message->conversation_id)
        ->and($case->space_id)->toBeNull()
        ->and($case->author_id)->toBe($this->author->id)
        ->and($case->content_title)->toBeNull()
        ->and($case->content_copy)->toBe('A private threat')
        ->and(ModerationCases::hasOpenCase($this->c['community'], KnowiiReportItemKind::DirectMessage, $message->cuid))->toBeTrue();
});

test('a direct message: a block and direct messages turned off change nothing for a participant who reports', function () {
    $message = rptDirect([$this->author, $this->reporter]);
    $this->reporter->blockedUsers()->attach($this->author->id);
    $this->c['community']->update(['direct_messages_enabled' => false]);

    expect(rptReport($this->reporter, KnowiiReportItemKind::DirectMessage, $message)->wasRecentlyCreated)->toBeTrue();
});

test('the own direct message, a deleted one, the line "left the conversation" and a direct message of the owner are refused (422)', function (Closure $make, string $words) {
    [$user, $message] = $make();

    expect(fn () => rptReport($user, KnowiiReportItemKind::DirectMessage, $message))->toThrow(BusinessException::class, $words);
    expect(ModerationCase::query()->count())->toBe(0);
})->with([
    'the own direct message' => [fn () => [test()->author, rptDirect([test()->author, test()->reporter])], 'You cannot report your own direct message.'],
    'a deleted direct message' => [function () {
        $message = rptDirect([test()->author, test()->reporter]);
        $message->update(['deleted_at' => now(), 'body' => '']);

        return [test()->reporter, $message];
    }, 'This direct message is no longer there.'],
    'the line "left the conversation"' => [function () {
        $message = rptDirect([test()->author, test()->reporter, test()->c['member']], '', test()->c['member']);
        $message->update(['notice' => 'left']);

        return [test()->reporter, $message];
    }, 'This direct message is no longer there.'],
    'a direct message of the owner' => [fn () => [test()->reporter, rptDirect([test()->c['owner'], test()->reporter])], 'write to Example Ltd (Ireland)'],
]);

test('a report "Against the law" on a direct message mails the operator without an address: only the participants open a conversation', function () {
    $message = rptDirect([$this->author, $this->reporter]);

    $report = rptReport($this->reporter, KnowiiReportItemKind::DirectMessage, $message, ['reason' => 'illegal', 'text' => 'It threatens me.', 'good_faith' => true]);

    Mail::assertQueued(IllegalContentReported::class, function (IllegalContentReported $mail) use ($report, $message): bool {
        $rendered = $mail->render();
        $conversationCuid = (string) $message->conversation?->cuid;
        expect($rendered)->not->toContain($conversationCuid)
            ->and($rendered)->not->toContain('/messages/')
            ->and($rendered)->not->toContain('Open the page')
            ->and($rendered)->not->toContain($this->reporter->username)
            ->and($rendered)->toContain('Only the participants of the conversation can open a direct message. Its copy is in the case.');

        return $mail->itemUrl === null && $mail->caseCuid === $report->moderationCase->cuid && $mail->itemKind === 'direct message';
    });
});

test('a report keeps how many members other than the author could read the item at that time', function (Closure $make, int $readers) {
    [$kind, $item] = $make();

    expect(rptReport($this->reporter, $kind, $item)->readers_at_report)->toBe($readers);
})->with([
    // The owner, the admin, the moderator, the member and the reporter
    'a post of a space for the members' => [fn () => rptItem('post'), 5],
    'a profile' => [fn () => rptItem('profile'), 5],
    'an event of a space for the members' => [fn () => rptItem('event'), 5],
    // A space for some groups: the owner, the admin and the reporter, who is in its access group
    'a chat message of a space for some groups' => [function () {
        $group = AccessGroup::query()->create(['community_id' => test()->c['community']->id, 'name' => 'Buyers']);
        $group->members()->attach(test()->reporter->id);
        test()->hiddenChat->accessGroups()->attach($group);

        return rptItem('chat message', null, test()->hiddenChat);
    }, 3],
    'a direct message of two people' => [fn () => [KnowiiReportItemKind::DirectMessage, rptDirect([test()->author, test()->reporter])], 1],
    // A participant who left the community no longer reads the conversation
    'a direct message of a group whose third person left the community' => [function () {
        $message = rptDirect([test()->author, test()->reporter, test()->c['member']]);
        test()->c['community']->users()->detach(test()->c['member']->id);

        return [KnowiiReportItemKind::DirectMessage, $message];
    }, 1],
]);

test('the copy holds what the reporters saw: the title and the source, the address of a resource, the visible fields of a profile', function () {
    [, $post] = rptItem('post');
    [, $resource] = rptItem('resource');

    $postCase = rptReport($this->reporter, KnowiiReportItemKind::Post, $post)->moderationCase;
    $resourceCase = rptReport($this->reporter, KnowiiReportItemKind::Resource, $resource)->moderationCase;
    $profileCase = rptReport($this->reporter, KnowiiReportItemKind::Profile, $this->author)->moderationCase;

    expect($postCase->content_title)->toBe('A loud post')
        ->and($postCase->content_copy)->toBe("Buy **now**\nat a link")
        ->and($resourceCase->content_title)->toBe('A scam site')
        ->and($resourceCase->content_copy)->toBe("It sells nothing\n\nAddress: https://scam.example/offer")
        ->and($profileCase->content_title)->toBe(RPT_AUTHOR_NAME)
        ->and($profileCase->content_copy)->toContain('Username: '.$this->author->username)
        ->and($profileCase->content_copy)->toContain('Headline: Gardener')
        ->and($profileCase->content_copy)->toContain("Bio: Two lines\nof a bio")
        // The phone is hidden by default, and the email address is never shown
        ->and($profileCase->content_copy)->not->toContain('+32')
        ->and($profileCase->content_copy)->not->toContain($this->author->email);
});

test('the copy of an event holds its title, its description, its date in its own zone, its notes and its replay link', function () {
    [, $event] = rptItem('event');
    $event->update(['notes' => "The **slides**\nof the seminar"]);
    Replay::factory()->of($event)->create(['url' => 'https://video.example/replay']);

    $case = rptReport($this->reporter, KnowiiReportItemKind::Event, $event)->moderationCase;

    expect($case->content_title)->toBe('A free seminar')
        ->and($case->content_copy)->toBe(implode("\n\n", [
            'Bring your **bank card**',
            'When: 18 November 2030 17:00 to 18 November 2030 18:30 (Europe/Paris)',
            "Notes: The **slides**\nof the seminar",
            'Replay: https://video.example/replay',
        ]));
});

test('the copy of an event never holds the meeting link or the place: their readers are fewer than those of the event', function (KnowiiEventLocationVisibility $visibility) {
    [, $event] = rptItem('event');
    $event->update(['location_visibility' => $visibility]);

    $case = rptReport($this->reporter, KnowiiReportItemKind::Event, $event)->moderationCase;

    expect($case->content_copy)->toBe("Bring your **bank card**\n\nWhen: 18 November 2030 17:00 to 18 November 2030 18:30 (Europe/Paris)");
})->with(KnowiiEventLocationVisibility::cases());

test('the author of an event is its host at the moment of the report, never the account that created it', function () {
    [, $event] = rptItem('event');
    $event->update(['created_by' => $this->reporter->id]);

    // The person who created the event for another host reports it like every reader
    expect(rptReport($this->reporter, KnowiiReportItemKind::Event, $event)->moderationCase->author_id)->toBe($this->author->id);
});

test('an event without a host has no author; a host who left the community stays its author', function () {
    [, $withoutHost] = rptItem('event');
    $withoutHost->update(['host_id' => null]);
    [, $ofFormerMember] = rptItem('event');
    $this->c['community']->users()->detach($this->author->id);

    expect(rptReport($this->reporter, KnowiiReportItemKind::Event, $withoutHost)->moderationCase->author_id)->toBeNull()
        ->and(rptReport($this->reporter, KnowiiReportItemKind::Event, $ofFormerMember)->moderationCase->author_id)->toBe($this->author->id);
});

test('the case of an event counts the people who read it: the owner and the admins for a draft, the readers of the space after its publication', function () {
    [, $event] = rptItem('event');
    $event->update(['state' => KnowiiEventState::Draft]);

    $report = rptReport($this->c['admin'], KnowiiReportItemKind::Event, $event);

    expect($report->readers_at_report)->toBe(2)
        ->and(ItemReaders::ofCase($report->moderationCase))->toBe(2);
    $event->update(['state' => KnowiiEventState::Published]);
    expect(ItemReaders::ofCase($report->moderationCase))->toBe(5);
});

test('the case keeps its copy and its author when the item changes or becomes a marker', function () {
    [, $post] = rptItem('post');
    $case = rptReport($this->reporter, KnowiiReportItemKind::Post, $post)->moderationCase;

    $post->update(['body' => 'Nothing to see', 'edited_at' => now()]);
    $post->update(['author_id' => null, 'deleted_at' => now(), 'body' => '']);

    $case->refresh();
    expect($case->content_copy)->toBe("Buy **now**\nat a link")
        ->and($case->author_id)->toBe($this->author->id);
});

test('the resource of a resource without a curator has no author', function () {
    [, $resource] = rptItem('resource');
    $resource->update(['curator_id' => null]);

    expect(rptReport($this->reporter, KnowiiReportItemKind::Resource, $resource)->moderationCase->author_id)->toBeNull();
});

test('a second person joins the open case; the same person counts once and changes nothing', function () {
    [, $post] = rptItem('post');
    $first = rptReport($this->reporter, KnowiiReportItemKind::Post, $post);

    $again = rptReport($this->reporter, KnowiiReportItemKind::Post, $post, ['reason' => 'illegal', 'text' => 'Other words', 'good_faith' => true]);
    $other = rptReport($this->c['member'], KnowiiReportItemKind::Post, $post);

    expect($again->wasRecentlyCreated)->toBeFalse()
        ->and($again->id)->toBe($first->id)
        ->and($again->fresh()?->reason)->toBe(KnowiiReportReason::Spam)
        ->and($other->moderation_case_id)->toBe($first->moderation_case_id)
        ->and(ModerationCase::query()->count())->toBe(1)
        ->and(Report::query()->count())->toBe(2)
        ->and(RateLimiter::attempts(ReportContent::dailyKey($this->reporter, $this->c['community'])))->toBe(1);
    // The second report "Against the law" of the same person changes nothing, so no mail goes
    Mail::assertNotQueued(IllegalContentReported::class);
});

test('every role reports, the team too, and a block changes nothing', function () {
    [, $adminPost] = rptItem('post', $this->c['admin']);
    [, $moderatorPost] = rptItem('post', $this->c['moderator']);
    $this->author->blockedUsers()->attach($this->reporter->id);

    expect(rptReport($this->c['moderator'], KnowiiReportItemKind::Post, $adminPost)->wasRecentlyCreated)->toBeTrue()
        ->and(rptReport($this->c['member'], KnowiiReportItemKind::Post, $moderatorPost)->wasRecentlyCreated)->toBeTrue()
        ->and(rptReport($this->c['owner'], KnowiiReportItemKind::Profile, $this->c['admin'])->wasRecentlyCreated)->toBeTrue()
        ->and(rptReport($this->reporter, KnowiiReportItemKind::Profile, $this->author)->wasRecentlyCreated)->toBeTrue();
});

test('a person who cannot read the item gets the answer of an item that does not exist', function (Closure $make) {
    [$user, $kind, $cuid, $community] = $make();

    expect(fn () => app(ReportsContent::class)->report($user, $community ?? $this->c['community'], ['item_kind' => $kind, 'item_cuid' => $cuid, 'reason' => 'spam']))
        ->toThrow(ModelNotFoundException::class);
    expect(ModerationCase::query()->count())->toBe(0);
})->with([
    'an item that does not exist' => [fn () => [test()->reporter, 'post', 'nothing-has-this-cuid', null]],
    'a post of a space for some groups' => [fn () => [test()->reporter, 'post', rptItem('post', null, test()->hidden)[1]->cuid, null]],
    'a comment of a post of a space for some groups' => [fn () => [test()->reporter, 'comment', rptItem('comment', null, test()->hidden)[1]->cuid, null]],
    'a post of a space for members, for a person who is not a member' => [fn () => [test()->c['outsider'], 'post', rptItem('post')[1]->cuid, null]],
    'the profile of a member, for a person who is not a member' => [fn () => [test()->c['outsider'], 'profile', test()->author->cuid, null]],
    'the profile of a person who is not a member' => [fn () => [test()->reporter, 'profile', test()->c['outsider']->cuid, null]],
    'a post of another community' => [fn () => [test()->reporter, 'post', Post::factory()->create(['author_id' => test()->author->id])->cuid, null]],
    'a post, through another community' => [fn () => [test()->reporter, 'post', rptItem('post')[1]->cuid, communityWithMembers()['community']]],
    'a post sent as a comment' => [fn () => [test()->reporter, 'comment', rptItem('post')[1]->cuid, null]],
    'a direct message sent as a chat message' => [function () {
        $conversation = Conversation::query()->create(['community_id' => test()->c['community']->id, 'created_by' => test()->author->id]);
        $message = ChatMessage::factory()->create(['space_id' => null, 'conversation_id' => $conversation->id, 'community_id' => test()->c['community']->id, 'author_id' => test()->author->id]);

        return [test()->reporter, 'chat_message', $message->cuid, null];
    }],
    'a direct message, for a member who is not in its conversation' => [fn () => [test()->c['member'], 'direct_message', rptDirect([test()->author, test()->reporter])->cuid, null]],
    'a direct message, for a person who left the group conversation' => [function () {
        $message = rptDirect([test()->author, test()->reporter, test()->c['member']]);
        $message->conversation?->participants()->detach(test()->reporter->id);

        return [test()->reporter, 'direct_message', $message->cuid, null];
    }],
    'a direct message, for a participant who left the community' => [function () {
        $message = rptDirect([test()->author, test()->reporter]);
        test()->c['community']->users()->detach(test()->reporter->id);

        return [test()->reporter, 'direct_message', $message->cuid, null];
    }],
    'a chat message of a space sent as a direct message' => [fn () => [test()->reporter, 'direct_message', rptItem('chat message')[1]->cuid, null]],
    'a direct message of another community' => [function () {
        $other = communityWithMembers();
        foreach ([test()->author, test()->reporter] as $user) {
            $other['community']->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member]);
        }

        return [test()->reporter, 'direct_message', rptDirect([test()->author, test()->reporter], community: $other['community'])->cuid, null];
    }],
    'the own item in a space that the person cannot read' => [fn () => [test()->author, 'post', rptItem('post', null, test()->hidden)[1]->cuid, null]],
    'a marker in a space that the person cannot read' => [function () {
        $post = rptItem('post', null, test()->hidden)[1];
        $post->update(['deleted_at' => now(), 'author_id' => null, 'body' => '']);

        return [test()->reporter, 'post', $post->cuid, null];
    }],
    'a chat message of a chat space for some groups' => [fn () => [test()->reporter, 'chat_message', rptItem('chat message', null, test()->hiddenChat)[1]->cuid, null]],
    'a resource of a resources space for some groups' => [fn () => [test()->reporter, 'resource', rptItem('resource', null, test()->hiddenResources)[1]->cuid, null]],
    'an event of an events space for some groups' => [fn () => [test()->reporter, 'event', rptItem('event', null, test()->hiddenEvents)[1]->cuid, null]],
    'a draft event, for a member who is not its host' => [function () {
        $event = rptItem('event')[1];
        $event->update(['state' => KnowiiEventState::Draft]);

        return [test()->reporter, 'event', $event->cuid, null];
    }],
    'an event of another community' => [fn () => [test()->reporter, 'event', EventModel::factory()->create()->cuid, null]],
    'an event, through another community' => [fn () => [test()->reporter, 'event', rptItem('event')[1]->cuid, communityWithMembers()['community']]],
    'a comment of a draft event, for a member who is not its host' => [fn () => [test()->reporter, 'comment', Comment::factory()->onEvent(EventModel::factory()->inSpace(test()->events)->draft()->create())->create(['author_id' => test()->author->id])->cuid, null]],
    'a comment of a lesson, before the member answered its quiz' => [function () {
        $lesson = Page::factory()->inSpace(test()->course)->create();
        lessonQuiz($lesson);

        return [test()->reporter, 'comment', Comment::factory()->onPage($lesson)->create(['author_id' => test()->author->id])->cuid, null];
    }],
]);

test('a person who reads the item and is not a member is refused (403)', function () {
    [, $post] = rptItem('post', null, $this->public);

    expect(fn () => rptReport($this->c['outsider'], KnowiiReportItemKind::Post, $post))->toThrow(AuthorizationException::class);
});

test('the own item, a marker and the content of the owner are refused (422), and nothing is stored', function (Closure $make, string $words) {
    [$user, $kind, $item] = $make();

    expect(fn () => rptReport($user, $kind, $item))->toThrow(BusinessException::class, $words);
    expect(ModerationCase::query()->count())->toBe(0);
})->with([
    'the own post' => [fn () => [test()->author, ...rptItem('post')], 'You cannot report your own post.'],
    'the own profile' => [fn () => [test()->author, ...rptItem('profile')], 'You cannot report your own profile.'],
    'the own resource' => [fn () => [test()->author, ...rptItem('resource')], 'You cannot report your own resource.'],
    'the event that the person hosts' => [fn () => [test()->author, ...rptItem('event')], 'You cannot report your own event.'],
    'the own comment' => [fn () => [test()->author, ...rptItem('comment')], 'You cannot report your own comment.'],
    'the own chat message' => [fn () => [test()->author, ...rptItem('chat message')], 'You cannot report your own chat message.'],
    'a marker of a post' => [function () {
        [$kind, $post] = rptItem('post');
        $post->update(['deleted_at' => now(), 'author_id' => null, 'body' => '']);

        return [test()->reporter, $kind, $post];
    }, 'This post is no longer there.'],
    'a marker of a chat message' => [function () {
        [$kind, $message] = rptItem('chat message');
        $message->update(['deleted_at' => now(), 'author_id' => null, 'body' => '']);

        return [test()->reporter, $kind, $message];
    }, 'This chat message is no longer there.'],
    'a post of the owner' => [fn () => [test()->reporter, ...rptItem('post', test()->c['owner'])], 'runs this community, so its team cannot decide on what they write. To report it, write to Example Ltd (Ireland), who runs this platform: operator@example.com.'],
    'a resource that the owner curates' => [fn () => [test()->reporter, ...rptItem('resource', test()->c['owner'])], 'write to Example Ltd (Ireland)'],
    'an event that the owner hosts' => [fn () => [test()->reporter, ...rptItem('event', test()->c['owner'])], 'write to Example Ltd (Ireland)'],
    'the profile of the owner' => [fn () => [test()->c['admin'], KnowiiReportItemKind::Profile, test()->c['owner']], 'write to Example Ltd (Ireland)'],
    'a comment of the owner' => [fn () => [test()->reporter, ...rptItem('comment', test()->c['owner'])], 'write to Example Ltd (Ireland)'],
    'a chat message of the owner' => [fn () => [test()->reporter, ...rptItem('chat message', test()->c['owner'])], 'write to Example Ltd (Ireland)'],
]);

test('the words for the content of the owner say when the owner also runs the platform', function () {
    [, $post] = rptItem('post', $this->c['owner']);

    expect(fn () => rptReport($this->reporter, KnowiiReportItemKind::Post, $post))->not->toThrow(BusinessException::class, 'also runs this platform')
        ->toThrow(BusinessException::class, $this->c['owner']->name.' runs this community');

    config(['legal.operator_account' => mb_strtoupper($this->c['owner']->email)]);
    expect(fn () => rptReport($this->reporter, KnowiiReportItemKind::Post, $post))
        ->toThrow(BusinessException::class, 'The owner of this community also runs this platform. Your email goes to them.');
});

test('the fields: a reason from the list, a text for "Against the law" and "Something else", the statement of good faith for "Against the law"', function (array $fields, string $key) {
    [, $post] = rptItem('post');

    try {
        rptReport($this->reporter, KnowiiReportItemKind::Post, $post, $fields);
        $this->fail('The report was stored');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toBe([$key]);
    }
    expect(ModerationCase::query()->count())->toBe(0);
})->with([
    'no reason' => [['reason' => null], 'reason'],
    'a reason that is not in the list' => [['reason' => 'rude'], 'reason'],
    '"Against the law" without a text' => [['reason' => 'illegal', 'good_faith' => true], 'text'],
    '"Against the law" with a text of spaces only' => [['reason' => 'illegal', 'text' => " \n ", 'good_faith' => true], 'text'],
    '"Against the law" without the statement of good faith' => [['reason' => 'illegal', 'text' => 'It names a home address'], 'good_faith'],
    '"Something else" without a text' => [['reason' => 'other'], 'text'],
    'a text that is too long' => [['text' => str_repeat('a', Constants::REPORT_TEXT_MAX_LENGTH + 1)], 'text'],
]);

test('a field that names no item is a field error', function (array $fields, string $key) {
    try {
        app(ReportsContent::class)->report($this->reporter, $this->c['community'], ['reason' => 'spam', ...$fields]);
        $this->fail('The report was stored');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toBe([$key]);
    }
})->with([
    'no kind' => [['item_cuid' => 'abc'], 'item_kind'],
    'a kind that does not exist' => [['item_kind' => 'page', 'item_cuid' => 'abc'], 'item_kind'],
    'no cuid' => [['item_kind' => 'post'], 'item_cuid'],
]);

test('the text keeps its lines and loses the characters that change the direction of the text', function () {
    [, $post] = rptItem('post');

    $report = rptReport($this->reporter, KnowiiReportItemKind::Post, $post, ['text' => "First line\r\nSecond \u{202E}line"]);

    expect($report->text)->toBe("First line\nSecond line");
});

test('after the team kept a post, the same person reports it again only once it was edited after the decision', function () {
    [, $post] = rptItem('post');
    $case = rptReport($this->reporter, KnowiiReportItemKind::Post, $post)->moderationCase;
    $case->forceFill(['status' => 'decided', 'content_action' => 'kept', 'decided_at' => now(), 'closed_at' => now()])->save();
    $this->travel(1)->minutes();

    expect(fn () => rptReport($this->reporter, KnowiiReportItemKind::Post, $post))->toThrow(BusinessException::class, 'The team kept this post after your report. You can report it again if it changes.');
    // Another person reports it: a new case
    expect(rptReport($this->c['member'], KnowiiReportItemKind::Post, $post)->moderation_case_id)->not->toBe($case->id);

    $post->update(['body' => 'Changed', 'edited_at' => now()]);
    expect(rptReport($this->reporter, KnowiiReportItemKind::Post, $post)->wasRecentlyCreated)->toBeTrue();
});

test('an edit before the decision does not open a new report after "Keep"', function () {
    [, $post] = rptItem('post');
    $case = rptReport($this->reporter, KnowiiReportItemKind::Post, $post)->moderationCase;
    $post->update(['body' => 'Changed', 'edited_at' => now()]);
    $this->travel(1)->minutes();
    $case->forceFill(['status' => 'decided', 'content_action' => 'kept', 'decided_at' => now(), 'closed_at' => now()])->save();

    expect(fn () => rptReport($this->reporter, KnowiiReportItemKind::Post, $post))->toThrow(BusinessException::class, 'The team kept this post');
});

test('after the team kept a resource, an event or a profile, a new report needs another copy: they have no time of edit', function (string $name, Closure $change) {
    [$kind, $item] = rptItem($name);
    $case = rptReport($this->reporter, $kind, $item)->moderationCase;
    $case->forceFill(['status' => 'decided', 'content_action' => 'kept', 'decided_at' => now(), 'closed_at' => now()])->save();

    // A change that the reporters do not see moves `updated_at`, not the copy
    match (true) {
        $item instanceof CommunityResource => $item->update(['is_featured' => ! $item->is_featured]),
        $item instanceof EventModel => $item->update(['capacity' => 20]),
        default => $item->profile->forceFill(['phone' => '+32 2 111 11 11'])->save(),
    };
    expect(fn () => rptReport($this->reporter, $kind, $item->fresh()))->toThrow(BusinessException::class, 'The team kept this '.$kind->label());

    $change($item);
    expect(rptReport($this->reporter, $kind, $item->fresh())->wasRecentlyCreated)->toBeTrue();
})->with([
    'a resource' => ['resource', fn (CommunityResource $resource) => $resource->update(['description' => 'It sells something else'])],
    'an event, its description' => ['event', fn (EventModel $event) => $event->update(['body' => 'Bring cash'])],
    'an event, its date' => ['event', fn (EventModel $event) => $event->update(['starts_at' => $event->starts_at->subHour()])],
    'a profile' => ['profile', fn (User $user) => $user->profile->forceFill(['headline' => 'Seller'])->save()],
]);

test('after a removal, nothing stops a new report', function () {
    [, $post] = rptItem('post');
    $case = rptReport($this->reporter, KnowiiReportItemKind::Post, $post)->moderationCase;
    $case->forceFill(['status' => 'decided', 'content_action' => 'removed', 'ground' => 'policy_spam', 'decided_at' => now(), 'closed_at' => now()])->save();

    expect(rptReport($this->reporter, KnowiiReportItemKind::Post, $post)->wasRecentlyCreated)->toBeTrue();
});

test('a member sends 10 new reports a day in a community: a withdrawn report counts, a second report does not', function () {
    $posts = collect(range(1, Constants::REPORTS_PER_DAY + 1))->map(fn () => rptItem('post')[1]);
    $first = rptReport($this->reporter, KnowiiReportItemKind::Post, $posts[0]);
    app(WithdrawsReports::class)->withdraw($this->reporter, $this->c['community'], $first);
    foreach ($posts->slice(1, Constants::REPORTS_PER_DAY - 1) as $post) {
        rptReport($this->reporter, KnowiiReportItemKind::Post, $post);
        // The same report again: it creates nothing, so it does not count
        rptReport($this->reporter, KnowiiReportItemKind::Post, $post);
    }

    expect(fn () => rptReport($this->reporter, KnowiiReportItemKind::Post, $posts->last()))->toThrow(ThrottleRequestsException::class)
        // A second report on an open case still answers
        ->and(rptReport($this->reporter, KnowiiReportItemKind::Post, $posts[1])->wasRecentlyCreated)->toBeFalse();

    // Another community has its own count, and the count ends after 24 hours
    $other = communityWithMembers();
    $other['community']->users()->attach($this->reporter, ['role' => KnowiiCommunityMemberRole::Member]);
    $this->reporter->unsetRelation('communities');
    $elsewhere = Post::factory()->inSpace(Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $other['community']->id]))->create())->create();
    expect(rptReport($this->reporter, KnowiiReportItemKind::Post, $elsewhere, [], $other['community'])->wasRecentlyCreated)->toBeTrue();
    $this->travel(ReportContent::DAY_SECONDS + 1)->seconds();
    expect(rptReport($this->reporter, KnowiiReportItemKind::Post, $posts->last())->wasRecentlyCreated)->toBeTrue();
});

test('a report "Against the law" mails the operator, without the name, the username or the cuid of the reporter', function () {
    [, $post] = rptItem('post');

    $report = rptReport($this->reporter, KnowiiReportItemKind::Post, $post, ['reason' => 'illegal', 'text' => 'It names the home address of a person.', 'good_faith' => true]);

    expect($report->good_faith)->toBeTrue();
    Mail::assertQueued(IllegalContentReported::class, function (IllegalContentReported $mail) use ($report, $post): bool {
        $rendered = $mail->render();
        foreach ([$this->reporter->name, $this->reporter->username, $this->reporter->cuid, $this->reporter->email] as $secret) {
            expect($rendered)->not->toContain($secret)
                ->and(implode(' ', [$mail->communityName, $mail->itemKind, $mail->itemUrl, $mail->reportText, $mail->caseCuid]))->not->toContain($secret);
        }

        return $mail->hasTo('operator@example.com')
            && $mail->caseCuid === $report->moderationCase->cuid
            && $mail->reportText === 'It names the home address of a person.'
            && str_contains($mail->itemUrl, '/post/'.$post->slug)
            && $mail->itemKind === 'post'
            && $mail->itemCuid === $post->cuid;
    });
});

test('the mail to the operator names an event with its article and the address of its page, never its meeting link', function () {
    [, $event] = rptItem('event');

    rptReport($this->reporter, KnowiiReportItemKind::Event, $event, ['reason' => 'illegal', 'text' => 'It sells stolen goods.', 'good_faith' => true]);

    Mail::assertQueued(IllegalContentReported::class, function (IllegalContentReported $mail) use ($event): bool {
        $rendered = $mail->render();
        expect($rendered)->toContain('reported an event as against the law')
            ->and($rendered)->toContain('Open the page of the event')
            ->and($rendered)->not->toContain('meet.example.com')
            ->and($rendered)->not->toContain('Secret Street');

        return $mail->itemKind === 'event' && str_contains((string) $mail->itemUrl, '/event/'.$event->slug);
    });
});

test('one account causes at most 10 mails "Against the law" to the operator in 24 hours over all its communities; a report over that number is stored without the mail', function () {
    $other = communityWithMembers();
    $other['community']->users()->attach($this->reporter, ['role' => KnowiiCommunityMemberRole::Member]);
    $this->reporter->unsetRelation('communities');
    $otherSpace = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $other['community']->id]))->create();
    $illegal = ['reason' => 'illegal', 'text' => 'It names a home address.', 'good_faith' => true];

    foreach (range(1, 6) as $i) {
        rptReport($this->reporter, KnowiiReportItemKind::Post, rptItem('post')[1], $illegal);
        rptReport($this->reporter, KnowiiReportItemKind::Post, Post::factory()->inSpace($otherSpace)->create(), $illegal, $other['community']);
    }

    expect(Report::query()->where('reporter_id', $this->reporter->id)->count())->toBe(12)
        ->and(ModerationCase::query()->where('status', 'open')->count())->toBe(12);
    Mail::assertQueued(IllegalContentReported::class, 10);

    // Another account has its own count, and the count ends after 24 hours
    rptReport($this->c['member'], KnowiiReportItemKind::Post, rptItem('post')[1], $illegal);
    Mail::assertQueued(IllegalContentReported::class, 11);
    $this->travel(ReportContent::DAY_SECONDS + 1)->seconds();
    rptReport($this->reporter, KnowiiReportItemKind::Post, rptItem('post')[1], $illegal);
    Mail::assertQueued(IllegalContentReported::class, 12);
});

test('the number of mails "Against the law" per account comes from the configuration', function () {
    config(['mail.illegal_reports.per_account_per_day' => 2]);
    $illegal = ['reason' => 'illegal', 'text' => 'It names a home address.', 'good_faith' => true];

    foreach (range(1, 3) as $i) {
        expect(rptReport($this->reporter, KnowiiReportItemKind::Post, rptItem('post')[1], $illegal)->wasRecentlyCreated)->toBeTrue();
    }

    Mail::assertQueued(IllegalContentReported::class, 2);
});

/**
 * A new report "Against the law" of the person on a new post
 */
function rptIllegal(User $user): Report
{
    return rptReport($user, KnowiiReportItemKind::Post, rptItem('post')[1], ['reason' => 'illegal', 'text' => 'It names a home address.', 'good_faith' => true]);
}

test('one account causes at most 10 mails "Against the law" in any 24 hours: the window slides', function () {
    $this->travelTo('2026-11-24 10:00:00');
    rptIllegal($this->reporter);
    $this->travelTo('2026-11-25 09:00:00');
    foreach (range(1, 9) as $i) {
        rptIllegal($this->reporter);
    }
    Mail::assertQueued(IllegalContentReported::class, 10);

    // Hour 25: the mail of hour 0 left the window, the nine of hour 23 did not
    $this->travelTo('2026-11-25 11:00:00');
    rptIllegal($this->reporter);
    Mail::assertQueued(IllegalContentReported::class, 11);
    expect(rptIllegal($this->reporter)->wasRecentlyCreated)->toBeTrue();
    Mail::assertQueued(IllegalContentReported::class, 11);
});

test('the instance sends at most the number of its setting of mails "Against the law" in any 24 hours, for all accounts together', function () {
    config(['mail.illegal_reports.per_instance_per_day' => 3]);
    $this->travelTo('2026-11-24 10:00:00');
    rptIllegal($this->reporter);
    $this->travelTo('2026-11-25 09:00:00');
    rptIllegal($this->reporter);
    rptIllegal($this->c['member']);
    Mail::assertQueued(IllegalContentReported::class, 3);

    // A report over the number is stored and opens its case, with one line in the log: no reporter, no text
    Log::spy();
    $report = rptIllegal($this->c['admin']);
    Mail::assertQueued(IllegalContentReported::class, 3);
    expect($report->wasRecentlyCreated)->toBeTrue()
        ->and($report->moderationCase->status)->toBe(KnowiiModerationCaseStatus::Open);
    Log::shouldHaveReceived('warning')->once()->with(
        'Mail of a report against the law not sent: daily cap of the instance',
        ['community' => $this->c['community']->cuid, 'case' => $report->moderationCase->cuid],
    );

    // Hour 25: one place is free again, and one only
    $this->travelTo('2026-11-25 11:00:00');
    rptIllegal($this->c['admin']);
    Mail::assertQueued(IllegalContentReported::class, 4);
    rptIllegal($this->c['member']);
    Mail::assertQueued(IllegalContentReported::class, 4);
});

test('a mail "Against the law" that is not sent takes no place, of the account or of the instance', function () {
    config(['mail.illegal_reports.per_account_per_day' => 1, 'mail.illegal_reports.per_instance_per_day' => 2]);
    $this->travelTo('2026-11-24 10:00:00');
    // The second one is over the number of the account: the instance keeps its second place, and the log gets one line
    rptIllegal($this->reporter);
    Log::spy();
    $report = rptIllegal($this->reporter);
    Log::shouldHaveReceived('warning')->once()->with(
        'Mail of a report against the law not sent: daily cap of the account',
        ['community' => $this->c['community']->cuid, 'case' => $report->moderationCase->cuid],
    );
    rptIllegal($this->c['member']);
    Mail::assertQueued(IllegalContentReported::class, 2);

    // Over the number of the instance: the account keeps its place for the moment when the instance has room again
    $this->travelTo('2026-11-24 20:00:00');
    rptIllegal($this->c['admin']);
    Mail::assertQueued(IllegalContentReported::class, 2);
    $this->travelTo('2026-11-25 10:00:00');
    rptIllegal($this->c['admin']);
    Mail::assertQueued(IllegalContentReported::class, 3);
});

test('the withdraw of a report "Against the law" gives no place of its mail back', function () {
    config(['mail.illegal_reports.per_account_per_day' => 1]);
    app(WithdrawsReports::class)->withdraw($this->reporter, $this->c['community'], rptIllegal($this->reporter));
    rptIllegal($this->reporter);

    Mail::assertQueued(IllegalContentReported::class, 1);
});

/**
 * A report "Against the law" whose job did not run yet
 */
function rptIllegalWaiting(User $user): Report
{
    Queue::fake();

    return rptIllegal($user);
}

/**
 * Runs the job of the mail of a report as a worker does, for the given try
 */
function rptRunJob(Report $report, int $try = 1): SendIllegalReportMail
{
    $job = (new SendIllegalReportMail($report->cuid))->withFakeQueueInteractions();
    $job->job->attempts = $try;
    $job->handle();

    return $job;
}

/**
 * The lines in the log about the mail of this report hold the community and the case only
 *
 * @return array<string, string>
 */
function rptLogContext(Report $report): array
{
    return ['community' => $report->community->cuid, 'case' => $report->moderationCase->cuid];
}

test('the request stores a report "Against the law" and queues one job after the commit: the job holds the cuid of the report only', function () {
    Queue::fake();
    DB::beginTransaction();
    $report = rptIllegal($this->reporter);
    Queue::assertNotPushed(SendIllegalReportMail::class);
    DB::commit();

    Queue::assertPushed(SendIllegalReportMail::class, 1);
    $job = Queue::pushed(SendIllegalReportMail::class)->first();
    expect($job->reportCuid)->toBe($report->cuid)
        ->and($job)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and(serialize($job))->not->toContain('It names a home address.')
        ->and(serialize($job))->not->toContain($this->reporter->cuid)
        ->and(serialize($job))->not->toContain($this->reporter->name);
    Mail::assertNotQueued(IllegalContentReported::class);

    // The same report again queues nothing more
    rptReport($this->reporter, KnowiiReportItemKind::Post, Post::query()->where('cuid', $report->moderationCase->item_cuid)->firstOrFail(), ['reason' => 'illegal', 'text' => 'It names a home address.', 'good_faith' => true]);
    Queue::assertPushed(SendIllegalReportMail::class, 1);
});

test('a queue that fails changes nothing of the answer to the reporter, and leaves a line in the log', function () {
    [, $post] = rptItem('post');
    config(['queue.default' => 'a-queue-that-is-not-there']);
    Log::spy();

    $this->actingAs($this->reporter)->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_REPORTS, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]), [
        'item_kind' => 'post', 'item_cuid' => $post->cuid, 'reason' => 'illegal', 'text' => 'It names a home address.', 'good_faith' => true,
    ])->assertCreated();

    $report = Report::query()->sole();
    Mail::assertNotQueued(IllegalContentReported::class);
    Log::shouldHaveReceived('warning')->with('Mail of a report against the law not sent: its job was not queued', [...rptLogContext($report), 'error' => InvalidArgumentException::class])->once();
    Log::shouldHaveReceived('warning')->with('Live update of the queue of the reports not sent', [...rptLogContext($report), 'error' => InvalidArgumentException::class])->once();
});

test('a cache that fails in the job: the job tries again, and its last try leaves a line in the log', function () {
    $report = rptIllegalWaiting($this->reporter);
    Log::spy();
    $cache = Cache::getFacadeRoot();
    $broken = Mockery::mock($cache)->makePartial();
    $broken->shouldReceive('lock')->andThrow(new RuntimeException('It names a home address.'));
    Cache::swap($broken);

    rptRunJob($report)->assertReleased();
    Log::shouldNotHaveReceived('warning');
    rptRunJob($report, SendIllegalReportMail::TRIES)->assertNotReleased();
    Log::shouldHaveReceived('warning')->once()->with('Mail of a report against the law not sent: the job ended with an error', ['report' => $report->cuid, 'error' => RuntimeException::class]);
    Mail::assertNotQueued(IllegalContentReported::class);

    // The cache works again
    Cache::swap($cache);
    rptRunJob($report, 2)->assertNotReleased();
    Mail::assertQueued(IllegalContentReported::class, 1);
});

test('while another job holds the counts of the mails "Against the law", the job goes back to the queue; only its last try gives up, with a line in the log', function () {
    $report = rptIllegalWaiting($this->reporter);
    Log::spy();
    $lock = Cache::lock(IllegalReportMailCaps::LOCK, 60);
    expect($lock->get())->toBeTrue();

    rptRunJob($report)->assertReleased();
    rptRunJob($report, SendIllegalReportMail::TRIES - 1)->assertReleased();
    Log::shouldNotHaveReceived('warning');
    rptRunJob($report, SendIllegalReportMail::TRIES)->assertNotReleased();
    Log::shouldHaveReceived('warning')->once()->with('Mail of a report against the law not sent: the counts are busy', rptLogContext($report));
    Mail::assertNotQueued(IllegalContentReported::class);

    $lock->release();
    rptRunJob($report, 2)->assertNotReleased();
    Mail::assertQueued(IllegalContentReported::class, 1);
    // The job gave the lock back
    expect(Cache::lock(IllegalReportMailCaps::LOCK, 1)->get())->toBeTrue();
});

test('the tries of the job last longer than a lock that nobody gives back', function () {
    $waits = 0;
    foreach (range(1, SendIllegalReportMail::TRIES - 1) as $try) {
        Cache::lock(IllegalReportMailCaps::LOCK, 60)->get();
        $waits += rptRunJob($this->waiting ??= rptIllegalWaiting($this->reporter), $try)->job->releaseDelay;
    }

    expect($waits)->toBeGreaterThan(IllegalReportMailCaps::LOCK_SECONDS)
        ->and((new SendIllegalReportMail('a-cuid'))->tries)->toBe(SendIllegalReportMail::TRIES);
});

test('one report never sends two mails: a job that runs again finds the place of its report', function () {
    $report = rptIllegalWaiting($this->reporter);
    rptRunJob($report);
    Mail::assertQueued(IllegalContentReported::class, 1);

    Log::spy();
    rptRunJob($report, 2)->assertNotReleased();
    Mail::assertQueued(IllegalContentReported::class, 1);
    Log::shouldHaveReceived('warning')->once()->with('Mail of a report against the law not sent again: an earlier try of the job took its place', rptLogContext($report));

    // Its place counts once
    config(['mail.illegal_reports.per_account_per_day' => 2]);
    expect(IllegalReportMailCaps::take($this->reporter->id, 'another-report'))->toBeNull()
        ->and(IllegalReportMailCaps::take($this->reporter->id, 'a-third-report'))->toBe(IllegalReportMailCaps::ACCOUNT_CAP);
});

test('an error after the place was taken ends the job with a line in the log: no try sends a second mail', function () {
    $report = rptIllegalWaiting($this->reporter);
    Log::spy();
    Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('operator@example.com'));

    rptRunJob($report)->assertNotReleased();
    rptRunJob($report, 2)->assertNotReleased();

    Log::shouldHaveReceived('warning')->with('Mail of a report against the law not sent: the mail was not queued', [...rptLogContext($report), 'error' => RuntimeException::class])->once();
});

test('a job that the queue gives up leaves a line in the log, without the text of the error', function () {
    Log::spy();
    (new SendIllegalReportMail('the-cuid-of-a-report'))->failed(new RuntimeException('It names a home address.'));

    Log::shouldHaveReceived('warning')->once()->with('Mail of a report against the law not sent: the job ended with an error', ['report' => 'the-cuid-of-a-report', 'error' => RuntimeException::class]);
});

test('a report that was withdrawn before its job, or whose reporter deleted the account, sends no mail and takes no place', function (Closure $gone, string $level, string $line) {
    $report = rptIllegalWaiting($this->reporter);
    $context = $line === 'the report is no longer there' ? ['report' => $report->cuid] : rptLogContext($report);
    $gone($report);
    Log::spy();

    rptRunJob($report)->assertNotReleased();

    Mail::assertNotQueued(IllegalContentReported::class);
    Log::shouldHaveReceived($level)->once()->with('Mail of a report against the law not sent: '.$line, $context);
    expect(Cache::get('illegal-report-mails:instance'))->toBeNull();
})->with([
    'withdrawn' => [fn (Report $report) => app(WithdrawsReports::class)->withdraw(test()->reporter, test()->c['community'], $report), 'info', 'the report is no longer there'],
    'withdrawn, and its case is held' => [function (Report $report) {
        $report->moderationCase->forceFill(['held_at' => now()])->save();
        app(WithdrawsReports::class)->withdraw(test()->reporter, test()->c['community'], $report);
        // The report stays with the case
        expect(Report::query()->withoutGlobalScope(Report::NOT_WITHDRAWN)->whereKey($report->id)->exists())->toBeTrue();
    }, 'info', 'the report is no longer there'],
    'the account is gone' => [fn (Report $report) => app(DeletesAccounts::class)->delete(test()->reporter), 'warning', 'its reporter deleted the account'],
]);

test('a try that stopped before it had its place does not count against its own report, also when the instance is full', function () {
    config(['mail.illegal_reports.per_instance_per_day' => 1]);
    $cache = Cache::getFacadeRoot();
    $broken = Mockery::mock($cache)->makePartial();
    $broken->shouldReceive('put')->with('illegal-report-mails:account:'.$this->reporter->id, Mockery::any(), Mockery::any())->andThrow(new RuntimeException('The cache is gone'));
    Cache::swap($broken);
    expect(fn () => IllegalReportMailCaps::take($this->reporter->id, 'the-report'))->toThrow(RuntimeException::class);

    // The instance counts that report
    Cache::swap($cache);
    expect(IllegalReportMailCaps::take($this->author->id, 'another-report'))->toBe(IllegalReportMailCaps::INSTANCE_CAP)
        ->and(IllegalReportMailCaps::take($this->reporter->id, 'the-report'))->toBeNull();
});

test('each new report sends one live update to the people who may decide on its case; a report that is there already sends none', function () {
    [, $post] = rptItem('post');
    Event::fake([ModerationCasesChanged::class]);
    $report = ['reason' => 'spam'];

    rptReport($this->reporter, KnowiiReportItemKind::Post, $post, $report);
    Event::assertDispatchedTimes(ModerationCasesChanged::class, 1);
    Event::assertDispatched(ModerationCasesChanged::class, fn (ModerationCasesChanged $event): bool => $event->communityCuid === $this->c['community']->cuid
        && collect($event->userCuids)->sort()->values()->all() === collect([$this->c['owner']->cuid, $this->c['admin']->cuid, $this->c['moderator']->cuid])->sort()->values()->all());

    rptReport($this->reporter, KnowiiReportItemKind::Post, $post, $report);
    Event::assertDispatchedTimes(ModerationCasesChanged::class, 1);

    // Another person on the same case
    rptReport($this->c['member'], KnowiiReportItemKind::Post, $post, $report);
    Event::assertDispatchedTimes(ModerationCasesChanged::class, 2);
});

test('the mail says that the item is no longer there when it went before the job; a direct message says who can open it', function () {
    $report = rptIllegalWaiting($this->reporter);
    Post::query()->where('cuid', $report->moderationCase->item_cuid)->firstOrFail()->delete();
    rptRunJob($report);
    $message = rptDirect([$this->author, $this->reporter]);
    rptRunJob(rptReport($this->reporter, KnowiiReportItemKind::DirectMessage, $message, ['reason' => 'illegal', 'text' => 'It threatens.', 'good_faith' => true]));

    [$post, $direct] = Mail::queued(IllegalContentReported::class)->map(fn (IllegalContentReported $mail): string => $mail->render())->all();
    expect($post)->toContain('The post is no longer there. Its copy is in the case.')
        ->and($post)->not->toContain('Only the participants')
        ->and($direct)->toContain('Only the participants of the conversation can open a direct message.')
        ->and($direct)->not->toContain('no longer there');
});

test('the window holds to the last moment of the 24 hours, also with the cache of the database', function (string $store) {
    config(['cache.default' => $store]);
    $first = CarbonImmutable::parse('2026-11-24 10:00:00.900');
    $this->travelTo($first);
    foreach (range(1, 10) as $i) {
        expect(IllegalReportMailCaps::take($this->reporter->id, "report-$i"))->toBeNull();
    }

    foreach ([900, 1] as $milliseconds) {
        $this->travelTo($first->addDay()->subMilliseconds($milliseconds));
        expect(IllegalReportMailCaps::take($this->reporter->id, 'one-more'))->toBe(IllegalReportMailCaps::ACCOUNT_CAP);
    }
    $this->travelTo($first->addDay());
    expect(IllegalReportMailCaps::take($this->reporter->id, 'one-more'))->toBeNull();
})->with(['array', 'database']);

test('the numbers of the mails "Against the law" are whole numbers of at least 1, else 10 for an account and 100 for the instance', function (int|string|null $value, int $account, int $instance) {
    config(['mail.illegal_reports.per_account_per_day' => $value, 'mail.illegal_reports.per_instance_per_day' => $value]);

    expect(MailSettings::illegalReportsPerAccountPerDay())->toBe($account)
        ->and(MailSettings::illegalReportsPerInstancePerDay())->toBe($instance);
})->with([
    'a number' => [25, 25, 25],
    'a numeric string' => [' 40 ', 40, 40],
    'empty' => ['', 10, 100],
    'no value' => [null, 10, 100],
    'zero' => ['0', 10, 100],
    'below zero' => [-5, 10, 100],
    'a word' => ['many', 10, 100],
]);

test('two requests of one person at the same moment on an item without an open case store one report and answer it twice', function () {
    [, $post] = rptItem('post');
    $fired = false;
    // The other request of the same person opens the case and stores its report after this one read that the item has no
    // open case, and before this one opens it
    DB::listen(function ($query) use (&$fired, $post) {
        if ($fired || ! str_contains($query->sql, '"status" = ?') || ! in_array('decided', $query->bindings, true)) {
            return;
        }
        $fired = true;
        $case = ModerationCase::factory()->onPost($post)->create();
        Report::factory()->on($case)->by($this->reporter)->create();
    });

    $report = rptReport($this->reporter, KnowiiReportItemKind::Post, $post);

    expect($fired)->toBeTrue()
        ->and($report->wasRecentlyCreated)->toBeFalse()
        ->and(Report::query()->where('reporter_id', $this->reporter->id)->count())->toBe(1)
        ->and(ModerationCase::query()->count())->toBe(1)
        ->and(RateLimiter::attempts(ReportContent::dailyKey($this->reporter, $this->c['community'])))->toBe(0);
});

test('the daily limit holds when two new reports of one person arrive at the same moment', function () {
    $key = ReportContent::dailyKey($this->reporter, $this->c['community']);
    RateLimiter::increment($key, ReportContent::DAY_SECONDS, Constants::REPORTS_PER_DAY - 1);
    $second = rptItem('post')[1];
    $refused = null;
    $fired = false;
    // The other request arrives while this one stores its report
    DB::listen(function ($query) use (&$fired, &$refused, $second) {
        if ($fired || ! str_starts_with($query->sql, 'insert into "reports"')) {
            return;
        }
        $fired = true;
        try {
            rptReport($this->reporter, KnowiiReportItemKind::Post, $second);
        } catch (ThrottleRequestsException $e) {
            $refused = $e;
        }
    });

    rptReport($this->reporter, KnowiiReportItemKind::Post, rptItem('post')[1]);

    expect($fired)->toBeTrue()
        ->and($refused)->toBeInstanceOf(ThrottleRequestsException::class)
        ->and(Report::query()->where('reporter_id', $this->reporter->id)->count())->toBe(1);
});

test('a value of LEGAL_OPERATOR_ACCOUNT that is not an email address is left out, with a warning', function () {
    Log::spy();
    config(['legal.operator_account' => 'not an address']);
    [, $post] = rptItem('post', $this->c['owner']);

    expect(fn () => rptReport($this->reporter, KnowiiReportItemKind::Post, $post))->not->toThrow(BusinessException::class, 'also runs this platform');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'LEGAL_OPERATOR_ACCOUNT'))->once();
});

test('the other reasons send no mail to the operator', function (string $reason) {
    [, $post] = rptItem('post');

    rptReport($this->reporter, KnowiiReportItemKind::Post, $post, ['reason' => $reason, 'text' => 'Words']);

    Mail::assertNotQueued(IllegalContentReported::class);
})->with(['spam', 'harassment', 'rules', 'other']);

test('a reporter withdraws their report: the last report takes the case with it', function () {
    [, $post] = rptItem('post');
    $mine = rptReport($this->reporter, KnowiiReportItemKind::Post, $post);
    $theirs = rptReport($this->c['member'], KnowiiReportItemKind::Post, $post);

    app(WithdrawsReports::class)->withdraw($this->reporter, $this->c['community'], $mine);
    expect(Report::query()->whereKey($mine->id)->exists())->toBeFalse()
        ->and(ModerationCase::query()->whereKey($theirs->moderation_case_id)->exists())->toBeTrue();

    app(WithdrawsReports::class)->withdraw($this->c['member'], $this->c['community'], $theirs);
    expect(ModerationCase::query()->count())->toBe(0)
        ->and(ModerationCases::hasOpenCase($this->c['community'], KnowiiReportItemKind::Post, $post->cuid))->toBeFalse();
});

test('a report of another person or of another community is the answer of a report that does not exist', function () {
    [, $post] = rptItem('post');
    $theirs = rptReport($this->c['member'], KnowiiReportItemKind::Post, $post);

    expect(fn () => app(WithdrawsReports::class)->withdraw($this->reporter, $this->c['community'], $theirs))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(WithdrawsReports::class)->withdraw($this->c['member'], communityWithMembers()['community'], $theirs))->toThrow(ModelNotFoundException::class)
        ->and(Report::query()->whereKey($theirs->id)->exists())->toBeTrue();
});

test('a closed case keeps its reports', function () {
    [, $post] = rptItem('post');
    $mine = rptReport($this->reporter, KnowiiReportItemKind::Post, $post);
    $mine->moderationCase->forceFill(['status' => 'decided', 'content_action' => 'kept', 'decided_at' => now(), 'closed_at' => now()])->save();

    expect(fn () => app(WithdrawsReports::class)->withdraw($this->reporter, $this->c['community'], $mine))->toThrow(BusinessException::class, WithdrawReport::CLOSED_MESSAGE)
        ->and(Report::query()->whereKey($mine->id)->exists())->toBeTrue();
});

test('a report after the withdraw of the last report opens a new case', function () {
    [, $post] = rptItem('post');
    $mine = rptReport($this->reporter, KnowiiReportItemKind::Post, $post);
    $firstCase = $mine->moderation_case_id;
    app(WithdrawsReports::class)->withdraw($this->reporter, $this->c['community'], $mine);

    $again = rptReport($this->reporter, KnowiiReportItemKind::Post, $post);

    expect($again->wasRecentlyCreated)->toBeTrue()
        ->and($again->moderation_case_id)->not->toBe($firstCase);
});

test('the deletion of an account clears the text of its reports and keeps their reason; a case about its content goes on', function () {
    [, $post] = rptItem('post');
    $report = rptReport($this->reporter, KnowiiReportItemKind::Post, $post, ['reason' => 'other', 'text' => 'Words that name me']);
    $other = rptReport($this->c['member'], KnowiiReportItemKind::Post, $post, ['reason' => 'rules', 'text' => 'Other words']);

    app(DeletesAccounts::class)->delete($this->reporter->fresh(), ['password' => 'password']);
    app(DeletesAccounts::class)->delete($this->author->fresh(), ['password' => 'password']);

    $report->refresh();
    $case = $report->moderationCase;
    expect($report->reporter_id)->toBeNull()
        ->and($report->text)->toBeNull()
        ->and($report->reason)->toBe(KnowiiReportReason::Other)
        ->and($other->fresh()?->text)->toBe('Other words')
        // The author is "Deleted member"; without "Also delete my posts", the post and the case stay
        ->and($case->author_id)->toBeNull()
        ->and($case->status)->toBe(KnowiiModerationCaseStatus::Open)
        ->and($case->content_copy)->toBe("Buy **now**\nat a link");
});
