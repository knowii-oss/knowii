<?php

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFollowReason;
use App\Enums\KnowiiFollowState;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiSpaceNotificationLevel;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\ChatMessage;
use App\Models\Comment;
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
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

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
