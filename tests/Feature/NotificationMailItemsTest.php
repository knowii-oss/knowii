<?php

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiFollowReason;
use App\Enums\KnowiiFollowState;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiSpaceNotificationLevel;
use App\Enums\KnowiiSpaceVisibility;
use App\Mail\NeedsYou;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\MailDelivery;
use App\Models\MailDeliveryItem;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\NotificationFollow;
use App\Models\NotificationSpaceLevel;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;
use App\Support\NotificationMailChoices;
use App\Support\NotificationMailContent;
use App\Support\NotificationMailItem;
use App\Support\NotificationMailItems;
use App\Support\NotificationMailWords;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/*
 * What waits for a notification email (#1393, ADR 0084): the items that the planner and the claim of the email find.
 */

beforeEach(function () {
    Carbon::setTestNow(CarbonImmutable::parse('2026-11-23T10:00:00Z'));
    $this->c = communityWithMembers();
    [$this->ada, $this->ben] = [$this->c['member'], $this->c['owner']];
    $this->space = Space::factory()->create(['community_id' => $this->c['community']->id]);
    $this->post = Post::factory()->inSpace($this->space)->create(['author_id' => $this->ada->id, 'title' => 'The harbour']);
    $this->comment = fn (string $body, array $with = []): Comment => Comment::factory()->onPost($this->post)->create(['author_id' => $this->ben->id, 'body' => $body, ...$with]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function nmiLine(User $user, Comment|ChatMessage|Post $item, KnowiiNotificationKind $kind = KnowiiNotificationKind::PostComment, array $with = []): Notification
{
    $space = match (true) {
        $item instanceof Comment => $item->subject()?->space_id,
        default => $item->space_id,
    };

    if ($kind === KnowiiNotificationKind::Mention) {
        $item->mentions()->create(['community_id' => $item->community_id, 'user_id' => $user->id]);
    }

    return Notification::factory()->create([
        'user_id' => $user->id,
        'kind' => $kind,
        'community_id' => $item->community_id,
        'space_id' => $space,
        'actor_id' => $item->author_id,
        'post_id' => $item instanceof Post ? $item->id : null,
        'comment_id' => $item instanceof Comment ? $item->id : null,
        'chat_message_id' => $item instanceof ChatMessage ? $item->id : null,
        'unseen_since' => $item->created_at,
        ...$with,
    ]);
}

function nmiChoose(User $user, ?NotificationMailChoices $choices = null, int $delivery = 0, bool $again = false): NotificationMailContent
{
    return NotificationMailItems::choose(User::query()->findOrFail($user->id), $choices ?? new NotificationMailChoices('UTC'), CarbonImmutable::now(), $delivery, $again);
}

/** @return list<string> */
function nmiBodies(User $user): array
{
    return array_map(static fn (NotificationMailItem $item): string => $item->item->body, nmiChoose($user)->items);
}

function nmiCase(string $kind, string $column, Comment|ChatMessage $item): ModerationCase
{
    return ModerationCase::factory()->create([
        'item_kind' => $kind, 'post_id' => null, $column => $item->id, 'item_cuid' => $item->cuid,
        'community_id' => $item->community_id, 'space_id' => null, 'author_id' => $item->author_id,
    ]);
}

function nmiSince(User $user): ?string
{
    $waiting = NotificationMailItems::waitingSince([$user->id], CarbonImmutable::now())[$user->id] ?? [];

    return $waiting === [] ? null : $waiting[0]['since']->toIso8601ZuluString();
}

test('a line holds its first reply and the later ones, the oldest one first (#1393)', function () {
    $first = ($this->comment)('one', ['created_at' => now()->subMinutes(9)]);
    ($this->comment)('two', ['created_at' => now()->subMinutes(3), 'author_id' => $this->c['admin']->id]);
    nmiLine($this->ada, $first);

    $content = nmiChoose($this->ada);

    expect(nmiBodies($this->ada))->toBe(['one', 'two'])
        ->and(nmiSince($this->ada))->toBe('2026-11-23T09:51:00Z')
        ->and($content->groups())->toBe([KnowiiNotificationEmailGroup::RepliesAndMentions])
        ->and($content->community()?->id)->toBe($this->c['community']->id)
        ->and($content->items[0]->title)->toBe('The harbour')
        ->and($content->items[0]->quoted?->is($this->post))->toBeTrue()
        ->and(count($content->carried))->toBe(1);
});

test('a reply that is not for the email waits for none (#1393)', function (Closure $change) {
    $first = ($this->comment)('one', ['created_at' => now()->subMinutes(9)]);
    $line = nmiLine($this->ada, $first);
    expect(nmiSince($this->ada))->not->toBeNull();

    $change($first, $line);

    expect(nmiSince($this->ada))->toBeNull()->and(nmiChoose($this->ada)->isEmpty())->toBeTrue();
})->with([
    'the line is seen' => [fn (Comment $c, Notification $l) => $l->update(['seen_at' => now()])],
    'the line is read' => [fn (Comment $c, Notification $l) => $l->update(['read_at' => now()])],
    'the line is older than the emails' => [fn (Comment $c, Notification $l) => $l->update(['unseen_since' => null])],
    'the reply is deleted' => [fn (Comment $c) => $c->forceFill(['deleted_at' => now()])->save()],
    'the author has no account' => [fn (Comment $c) => $c->forceFill(['author_id' => null])->save()],
    'the author is the member' => [fn (Comment $c, Notification $l) => $c->forceFill(['author_id' => $l->user_id])->save()],
    'the reply is a day old' => [function (Comment $c, Notification $l): void {
        $c->forceFill(['created_at' => now()->subHours(24)])->save();
        $l->update(['unseen_since' => now()->subHours(24)]);
    }],
    'the kind has no email here' => [fn (Comment $c, Notification $l) => $l->update(['kind' => KnowiiNotificationKind::EventChanged])],
]);

test('the oldest item of all the lines is first (#1393)', function () {
    $other = Post::factory()->inSpace($this->space)->create(['author_id' => $this->ada->id]);
    nmiLine($this->ada, ($this->comment)('young', ['created_at' => now()->subMinutes(2)]));
    nmiLine($this->ada, Comment::factory()->onPost($other)->create(['author_id' => $this->ben->id, 'body' => 'old', 'created_at' => now()->subMinutes(12)]));

    expect(nmiBodies($this->ada))->toBe(['old', 'young']);
});

test('an older reply that joins the line after a newer one is in the email too (#1393)', function () {
    $older = ($this->comment)('older', ['created_at' => now()->subMinutes(9)]);
    $newer = ($this->comment)('newer', ['created_at' => now()->subMinutes(8)]);
    nmiLine($this->ada, $newer, with: ['unseen_since' => $older->created_at]);

    expect(nmiBodies($this->ada))->toBe(['older', 'newer'])->and(nmiSince($this->ada))->toBe('2026-11-23T09:51:00Z');
});

test('a reply to the comment of another member is no reply to the post and no comment on the event (#1393)', function (bool $onEvent) {
    $event = Event::factory()->create(['community_id' => $this->c['community']->id, 'space_id' => $this->space->id, 'host_id' => $this->ada->id]);
    $first = $onEvent ? Comment::factory()->onEvent($event)->create(['author_id' => $this->ben->id, 'body' => 'one']) : ($this->comment)('one');
    $answer = Comment::factory()->replyTo($first)->create(['author_id' => $this->c['admin']->id, 'body' => 'to ben', 'post_id' => $first->post_id, 'event_id' => $first->event_id]);
    nmiLine($this->ada, $first, $onEvent ? KnowiiNotificationKind::EventComment : KnowiiNotificationKind::PostComment);

    expect($answer->only(['post_id', 'event_id']))->toBe($first->only(['post_id', 'event_id']))
        ->and(nmiBodies($this->ada))->toBe(['one']);
})->with(['a post' => [false], 'an event' => [true]]);

test('after a line was seen, only the replies since then wait (#1393)', function () {
    $first = ($this->comment)('one', ['created_at' => now()->subMinutes(9)]);
    $second = ($this->comment)('two', ['created_at' => now()->subMinutes(3)]);
    nmiLine($this->ada, $first, with: ['unseen_since' => $second->created_at]);

    expect(nmiBodies($this->ada))->toBe(['two'])->and(nmiSince($this->ada))->toBe('2026-11-23T09:57:00Z');
});

test('a reply that an email carried waits no more, whatever the answer of the mail server was; one of an email that did not go waits (#1393)', function (string $status, array $left) {
    $first = ($this->comment)('one', ['created_at' => now()->subMinutes(9)]);
    ($this->comment)('two', ['created_at' => now()->subMinutes(3)]);
    $line = nmiLine($this->ada, $first);
    $delivery = MailDelivery::query()->forceCreate(['kind' => 'replies_and_mentions', 'user_id' => $this->ada->id, 'status' => $status]);
    MailDeliveryItem::query()->create(['mail_delivery_id' => $delivery->id, 'notification_id' => $line->id, 'through_item_id' => $first->id]);

    expect(nmiBodies($this->ada))->toBe($left);

    // The email itself: another try finds its own items again, and never a newer one
    $again = nmiChoose($this->ada, delivery: $delivery->id, again: true);
    expect(array_map(static fn (NotificationMailItem $item): string => $item->item->body, $again->items))->toBe(['one']);
})->with([
    ['sent', ['two']],
    ['sending', ['two']],
    ['unsure', ['two']],
    ['failed', ['one', 'two']],
    ['skipped', ['one', 'two']],
]);

test('every kind of the group finds its items (#1393)', function () {
    $mine = Comment::factory()->onPost($this->post)->create(['author_id' => $this->ada->id, 'body' => 'my comment']);
    $answer = Comment::factory()->replyTo($mine)->create(['author_id' => $this->ben->id, 'body' => 'an answer']);
    $event = Event::factory()->create(['community_id' => $this->c['community']->id, 'space_id' => $this->space->id, 'host_id' => $this->ada->id, 'title' => 'The meeting']);
    $onEvent = Comment::factory()->onEvent($event)->create(['author_id' => $this->ben->id, 'body' => 'on the event']);
    $message = ChatMessage::factory()->inSpace($this->space)->create(['author_id' => $this->ben->id, 'body' => 'hello ada']);
    $postOfBen = Post::factory()->inSpace($this->space)->create(['author_id' => $this->ben->id, 'body' => 'a post for ada']);
    nmiLine($this->ada, $answer, KnowiiNotificationKind::CommentReply);
    nmiLine($this->ada, $onEvent, KnowiiNotificationKind::EventComment);
    nmiLine($this->ada, $message, KnowiiNotificationKind::Mention);
    nmiLine($this->ada, $postOfBen, KnowiiNotificationKind::Mention);
    $found = [];
    foreach (nmiChoose($this->ada)->items as $item) {
        $found[$item->item->body] = [$item->kind->value, $item->title, $item->quoted?->is($item->item->parent ?? $event), $item->thread];
    }

    expect($found)->toEqualCanonicalizing([
        'an answer' => ['comment_reply', 'The harbour', true, 'post:'.$this->post->id],
        'on the event' => ['event_comment', 'The meeting', true, 'event:'.$event->id],
        'hello ada' => ['mention', null, null, 'message:'.$message->id],
        'a post for ada' => ['mention', $postOfBen->title, null, 'post:'.$postOfBen->id],
    ]);
});

/*
 * The limit of 35 queries is for the replies to posts and the direct messages (NeedsYouMailTest, DirectMessageMailTest). Each
 * other kind of place reads its own tables: the answered comment, the resource with its curator, the event and the space of
 * the chat. An email with every kind reads them all, once each, for one item of a kind or for three.
 */
test('an email with every kind of item needs the same number of queries for one item of a kind or for three, 39 at most (#1393)', function () {
    config(['mail.default' => 'array', 'mail.rate_limit_per_second' => 0]);
    $count = function (int $times): int {
        $reader = User::factory()->withUserProfile()->create();
        $this->c['community']->users()->attach($reader, ['role' => KnowiiCommunityMemberRole::Member]);
        foreach (range(1, $times) as $_) {
            $at = ['author_id' => User::factory()->withUserProfile()->create()->id, 'created_at' => now()->subMinutes(11)];
            $mine = Comment::factory()->onPost($this->post)->create(['author_id' => $reader->id]);
            $event = Event::factory()->create(['community_id' => $this->c['community']->id, 'space_id' => $this->space->id, 'host_id' => $reader->id]);
            $resource = CommunityResource::factory()->create(['community_id' => $this->c['community']->id, 'space_id' => $this->space->id]);
            nmiLine($reader, Comment::factory()->replyTo($mine)->create($at), KnowiiNotificationKind::CommentReply);
            nmiLine($reader, Comment::factory()->onEvent($event)->create($at), KnowiiNotificationKind::EventComment);
            nmiLine($reader, Comment::factory()->create([...$at, 'post_id' => null, 'community_resource_id' => $resource->id, 'community_id' => $resource->community_id]), KnowiiNotificationKind::Mention);
            nmiLine($reader, ChatMessage::factory()->inSpace($this->space)->create($at), KnowiiNotificationKind::Mention);
            nmiLine($reader, Post::factory()->inSpace($this->space)->create($at), KnowiiNotificationKind::Mention);
            waitingMessage($reader, User::query()->findOrFail($at['author_id']), [], $this->c['community']);
        }
        $mail = new NeedsYou(User::query()->findOrFail($reader->id));
        DB::flushQueryLog();
        DB::enableQueryLog();
        Mail::to($reader)->sendNow($mail);
        DB::disableQueryLog();
        expect(MailDeliveryItem::query()->whereRelation('mailDelivery', 'user_id', $reader->id)->count())->toBe(6 * $times);

        return count(DB::getQueryLog());
    };

    $counts = array_map($count, [1, 3]);

    expect($counts[1])->toBe($counts[0])->and($counts[0])->toBeLessThanOrEqual(39);
});

test('a mention in an answer to the member is in the email once, and both lines are carried (#1393)', function () {
    $first = ($this->comment)('one');
    $lines = [nmiLine($this->ada, $first), nmiLine($this->ada, $first, KnowiiNotificationKind::Mention)];

    $content = nmiChoose($this->ada);

    expect(count($content->items))->toBe(1)
        ->and($content->carried)->toBe([$lines[0]->id => $first->id, $lines[1]->id => $first->id]);
});

test('an item that the member may not have in an email is left out at the send (#1393)', function (Closure $change, bool $isPruned = false) {
    $line = nmiLine($this->ada, ($this->comment)('one'));
    expect(nmiBodies($this->ada))->toBe(['one']);

    $choices = $change->call($this);
    $content = nmiChoose($this->ada, $choices instanceof NotificationMailChoices ? $choices : null);

    expect($content->isEmpty())->toBeTrue()
        ->and($content->carried)->toBe([])
        ->and($content->unviewable)->toBe($isPruned ? [$line->id] : []);
})->with([
    'left the community' => [function () {
        $this->c['community']->users()->detach($this->ada);
    }, true],
    'the space is for a group only' => [function () {
        $this->space->update(['visibility' => KnowiiSpaceVisibility::Groups]);
    }, true],
    'the author is blocked' => [function () {
        DB::table('user_blocks')->insert(['blocker_id' => $this->ada->id, 'blocked_id' => $this->ben->id, 'created_at' => now()]);
    }],
    'the space is muted' => [function () {
        NotificationSpaceLevel::query()->create(['user_id' => $this->ada->id, 'space_id' => $this->space->id, 'level' => KnowiiSpaceNotificationLevel::None]);
    }],
    'the thread is muted' => [function () {
        NotificationFollow::query()->create(['user_id' => $this->ada->id, 'community_id' => $this->c['community']->id, 'post_id' => $this->post->id, 'state' => KnowiiFollowState::Muted, 'reason' => KnowiiFollowReason::Wrote]);
    }],
    'the reply is under a report' => [function () {
        $reply = Comment::query()->where('body', 'one')->sole();
        ModerationCase::factory()->onPost($this->post)->create(['item_kind' => 'comment', 'post_id' => null, 'comment_id' => $reply->id, 'item_cuid' => $reply->cuid]);
    }],
    'the community is stopped' => [fn () => new NotificationMailChoices('UTC', stoppedCommunityIds: [$this->c['community']->id])],
    'the group is off' => [fn () => new NotificationMailChoices('UTC', stoppedGroups: [KnowiiNotificationEmailGroup::RepliesAndMentions])],
]);

test('a mention that the member may not have, or that is gone, is left out (#1393)', function (Closure $change) {
    $root = ChatMessage::factory()->inSpace($this->space)->create(['author_id' => $this->ben->id]);
    $message = ChatMessage::factory()->inSpace($this->space)->create(['author_id' => $this->ben->id, 'parent_id' => $root->id, 'body' => 'hello ada']);
    nmiLine($this->ada, $message, KnowiiNotificationKind::Mention);
    // The mention of another member in the same message is not hers
    $message->mentions()->create(['community_id' => $message->community_id, 'user_id' => $this->c['admin']->id]);
    expect(nmiBodies($this->ada))->toBe(['hello ada']);

    $change->call($this, $message);

    expect(nmiBodies($this->ada))->toBe([]);
})->with([
    'the thread of the chat is muted' => [function (ChatMessage $message) {
        NotificationFollow::query()->create(['user_id' => $this->ada->id, 'community_id' => $message->community_id, 'chat_message_id' => $message->parent_id, 'state' => KnowiiFollowState::Muted, 'reason' => KnowiiFollowReason::Wrote]);
    }],
    'the author has no account' => [fn (ChatMessage $message) => $message->forceFill(['author_id' => null])->save()],
    'the message is under a report' => [fn (ChatMessage $message) => nmiCase('chat_message', 'chat_message_id', $message)],
    'an edit removed the mention' => [fn (ChatMessage $message) => $message->mentions()->where('user_id', $this->ada->id)->delete()],
]);

test('a report that is closed hides nothing (#1393)', function () {
    $message = ChatMessage::factory()->inSpace($this->space)->create(['author_id' => $this->ben->id, 'body' => 'hello ada']);
    nmiLine($this->ada, $message, KnowiiNotificationKind::Mention);
    $case = nmiCase('chat_message', 'chat_message_id', $message);
    expect(nmiBodies($this->ada))->toBe([]);

    $case->forceFill(ModerationCase::factory()->kept()->raw(['item_kind' => 'chat_message', 'post_id' => null, 'item_cuid' => $message->cuid, 'community_id' => $message->community_id, 'space_id' => null, 'author_id' => null]))->save();

    expect(nmiBodies($this->ada))->toBe(['hello ada']);
});

test('a comment of an event that is a draft again is not for a member who cannot see the event (#1393)', function () {
    $event = Event::factory()->create(['community_id' => $this->c['community']->id, 'space_id' => $this->space->id, 'host_id' => $this->ben->id]);
    nmiLine($this->ada, Comment::factory()->onEvent($event)->create(['author_id' => $this->ben->id, 'body' => 'see you there']), KnowiiNotificationKind::Mention);
    expect(nmiBodies($this->ada))->toBe(['see you there']);

    $event->forceFill(['state' => KnowiiEventState::Draft])->save();

    expect(nmiBodies($this->ada))->toBe([]);
});

test('a page that was deleted gives no title and no quote, and the subject names no title (#1393)', function () {
    nmiLine($this->ada, ($this->comment)('one'));
    $this->post->forceFill(['title' => '', 'body' => '', 'body_html' => '', 'deleted_at' => now(), 'author_id' => null])->save();

    $content = nmiChoose($this->ada);

    expect([$content->items[0]->title, $content->items[0]->quoted])->toBe([null, null])
        ->and(NotificationMailWords::subject($content))->toEndWith(' replied to your post in '.$this->space->name);
});

test('a comment of the member under a report is not quoted (#1393)', function () {
    $mine = Comment::factory()->onPost($this->post)->create(['author_id' => $this->ada->id]);
    nmiLine($this->ada, Comment::factory()->replyTo($mine)->create(['author_id' => $this->ben->id]), KnowiiNotificationKind::CommentReply);
    expect(nmiChoose($this->ada)->items[0]->quoted?->is($mine))->toBeTrue();

    nmiCase('comment', 'comment_id', $mine);

    expect(nmiChoose($this->ada)->items[0]->quoted)->toBeNull();
});

test('a resource whose curator is blocked gives no title; the comment stays (#1393)', function () {
    $curator = $this->c['admin'];
    $resource = CommunityResource::factory()->create(['community_id' => $this->c['community']->id, 'space_id' => $this->space->id, 'curator_id' => $curator->profile->id, 'name' => 'A guide to the harbour']);
    nmiLine($this->ada, Comment::factory()->create(['post_id' => null, 'community_resource_id' => $resource->id, 'community_id' => $resource->community_id, 'author_id' => $this->ben->id, 'body' => 'one']), KnowiiNotificationKind::Mention);
    expect(nmiChoose($this->ada)->items[0]->title)->toBe('A guide to the harbour');

    DB::table('user_blocks')->insert(['blocker_id' => $this->ada->id, 'blocked_id' => $curator->id, 'created_at' => now()]);

    expect(nmiChoose($this->ada)->items[0]->title)->toBeNull()->and(nmiBodies($this->ada))->toBe(['one']);
});

test('a page under a report, or whose author is blocked, gives no title and no quote; the reply stays (#1393)', function () {
    $this->post->forceFill(['author_id' => $this->c['admin']->id])->save();
    nmiLine($this->ada, ($this->comment)('one'));
    expect(nmiChoose($this->ada)->items[0]->title)->toBe('The harbour');

    ModerationCase::factory()->onPost($this->post)->create();
    expect([nmiChoose($this->ada)->items[0]->title, nmiChoose($this->ada)->items[0]->quoted])->toBe([null, null]);

    ModerationCase::query()->delete();
    DB::table('user_blocks')->insert(['blocker_id' => $this->ada->id, 'blocked_id' => $this->c['admin']->id, 'created_at' => now()]);
    expect([nmiChoose($this->ada)->items[0]->title, nmiChoose($this->ada)->items[0]->quoted])->toBe([null, null]);
});

test('the space is restricted when not everybody reads it (#1393)', function (KnowiiCommunityVisibility $community, KnowiiSpaceVisibility $space, bool $isRestricted) {
    $this->c['community']->update(['visibility' => $community]);
    $this->space->update(['visibility' => $space]);
    nmiLine($this->c['admin'], ($this->comment)('one'));

    expect(nmiChoose($this->c['admin'])->items[0]->isRestricted)->toBe($isRestricted);
})->with([
    [KnowiiCommunityVisibility::Public, KnowiiSpaceVisibility::Members, false],
    [KnowiiCommunityVisibility::Public, KnowiiSpaceVisibility::Groups, true],
    [KnowiiCommunityVisibility::Private, KnowiiSpaceVisibility::Members, true],
]);

test('the number of queries does not depend on the number of items or of accounts (#1393)', function () {
    $count = function (Closure $work): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    nmiLine($this->ada, ($this->comment)('one'));
    $few = $count(fn () => nmiChoose($this->ada));
    for ($i = 0; $i < 4; $i++) {
        $space = Space::factory()->create(['community_id' => $this->c['community']->id]);
        $post = Post::factory()->inSpace($space)->create(['author_id' => $this->ada->id]);
        $comments = Comment::factory()->onPost($post)->count(5)->create();
        nmiLine($this->ada, $comments[0]);
        nmiLine($this->ben, $comments[0]);
    }

    expect(count(nmiChoose($this->ada)->items))->toBe(21)
        ->and($count(fn () => nmiChoose($this->ada)))->toBe($few)
        ->and($few)->toBeLessThanOrEqual(24)
        ->and($count(fn () => NotificationMailItems::waitingSince([$this->ada->id, $this->ben->id], CarbonImmutable::now())))->toBe(1);
});
