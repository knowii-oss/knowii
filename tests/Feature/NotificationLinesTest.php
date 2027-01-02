<?php

use App\Actions\Notifications\LevelTwoWriter;
use App\Contracts\Chat\CreatesChatMessages;
use App\Contracts\Chat\DeletesChatMessages;
use App\Contracts\Comments\CreatesComments;
use App\Contracts\Comments\DeletesComments;
use App\Contracts\Comments\UpdatesComments;
use App\Contracts\Notifications\ChoosesSpaceLevels;
use App\Contracts\Notifications\ListsNotifications;
use App\Contracts\Notifications\MarksNotificationsRead;
use App\Contracts\Notifications\Notifies;
use App\Contracts\Notifications\PrunesNotifications;
use App\Contracts\Pages\CreatesPages;
use App\Contracts\Pages\DeletesPages;
use App\Contracts\Posts\CreatesPosts;
use App\Contracts\Posts\DeletesPosts;
use App\Contracts\Quizzes\SavesQuizzes;
use App\Contracts\Reports\ReportsContent;
use App\Contracts\Users\BlocksMembers;
use App\Contracts\Users\DeletesMemberContent;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiSpaceType;
use App\Events\Notifications\NotificationsChanged;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Event as EventModel;
use App\Models\LessonProgress;
use App\Models\MailDelivery;
use App\Models\MailDeliveryItem;
use App\Models\ModerationCase;
use App\Models\Notification;
use App\Models\Page;
use App\Models\Post;
use App\Models\Space;
use App\Models\User;
use App\Support\NotificationMailChoices;
use App\Support\NotificationMailItem;
use App\Support\NotificationMailItems;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * A line of the notifications holds several items, and one of them goes: the line stays with the items that are left, and it
 * goes with the last one (ADR 0042, point 21). Ada reads; Ben, Cleo and Dan write.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-23T10:00:00Z'));
    nlnStart();
});

function nlnStart(): void
{
    $t = test();
    $t->c = communityWithMembers();
    [$t->ada, $t->ben, $t->cleo, $t->dan] = [$t->c['member'], $t->c['owner'], $t->c['admin'], $t->c['moderator']];
    $t->space_of = static fn (KnowiiSpaceType $type): Space => Space::factory()->create(['community_id' => $t->c['community']->id, 'type' => $type]);
    $t->space = ($t->space_of)(KnowiiSpaceType::Discussion);
}

/**
 * Each item comes one minute after the one before it
 */
function nlnComment(User $author, Post|EventModel|Page $on, string $body, ?Comment $parent = null): Comment
{
    test()->travel(1)->minutes();

    return app(CreatesComments::class)->create($author, $on, ['body' => $body, 'parent_cuid' => $parent?->cuid]);
}

function nlnMessage(User $author, Space $chat, string $body, ?ChatMessage $parent = null): ChatMessage
{
    test()->travel(1)->minutes();

    return app(CreatesChatMessages::class)->create($author, $chat, ['body' => $body, 'parent_cuid' => $parent?->cuid]);
}

function nlnPost(User $author, Space $space, string $title): Post
{
    test()->travel(1)->minutes();

    return app(CreatesPosts::class)->create($author, $space, ['title' => $title, 'body' => 'The text of the post']);
}

/**
 * What writes an item that the lines of a kind hold: Ada gets a line of the kind about it
 *
 * @return Closure(User, string): (Comment|ChatMessage|Post|Page)
 */
function nlnWriter(KnowiiNotificationKind $kind): Closure
{
    $t = test();
    if ($kind === KnowiiNotificationKind::PostComment) {
        $post = nlnPost($t->ada, $t->space, 'The harbour');

        return static fn (User $author, string $body): Comment => nlnComment($author, $post, $body);
    }
    if ($kind === KnowiiNotificationKind::EventComment) {
        $event = EventModel::factory()->create(['community_id' => $t->c['community']->id, 'space_id' => ($t->space_of)(KnowiiSpaceType::Events)->id, 'host_id' => $t->ada->id]);

        return static fn (User $author, string $body): Comment => nlnComment($author, $event, $body);
    }
    if ($kind === KnowiiNotificationKind::LessonComment) {
        // Ada wrote the lesson, and she manages the lessons
        $t->c['community']->users()->updateExistingPivot($t->ada->id, ['role' => 'moderator']);
        $t->ada = User::query()->findOrFail($t->ada->id);
        $lesson = Page::factory()->inSpace(($t->space_of)(KnowiiSpaceType::Course))->create(['author_id' => $t->ada->id]);

        return static fn (User $author, string $body): Comment => nlnComment($author, $lesson, $body);
    }
    if ($kind === KnowiiNotificationKind::CommentReply) {
        $post = nlnPost($t->ben, $t->space, 'The harbour');
        $mine = nlnComment($t->ada, $post, 'A comment of Ada');

        return static fn (User $author, string $body): Comment => nlnComment($author, $post, $body, $mine);
    }
    if ($kind === KnowiiNotificationKind::ThreadComment) {
        $post = nlnPost($t->ben, $t->space, 'The harbour');
        nlnComment($t->ada, $post, 'Ada writes, so she follows the thread');

        return static fn (User $author, string $body): Comment => nlnComment($author, $post, $body);
    }
    if ($kind === KnowiiNotificationKind::ThreadReply) {
        $chat = ($t->space_of)(KnowiiSpaceType::Chat);
        $root = nlnMessage($t->ben, $chat, 'The first message');
        nlnMessage($t->ada, $chat, 'Ada writes, so she follows the thread', $root);

        return static fn (User $author, string $body): ChatMessage => nlnMessage($author, $chat, $body, $root);
    }
    if ($kind === KnowiiNotificationKind::LessonNew) {
        $course = ($t->space_of)(KnowiiSpaceType::Course);
        $lesson = app(CreatesPages::class)->create($t->ben, $course, ['title' => 'The start', 'body' => 'Text']);
        LessonProgress::query()->create(['user_id' => $t->ada->id, 'community_id' => $course->community_id, 'space_id' => $course->id, 'page_id' => $lesson->id, 'completed_at' => now()]);

        return static function (User $author, string $title) use ($course): Page {
            test()->travel(1)->minutes();

            return app(CreatesPages::class)->create($author, $course, ['title' => $title, 'body' => 'Text']);
        };
    }

    $space = $kind === KnowiiNotificationKind::SpaceChat ? ($t->space_of)(KnowiiSpaceType::Chat) : $t->space;
    app(ChoosesSpaceLevels::class)->set($t->ada, $space, ['level' => 'all']);

    return $kind === KnowiiNotificationKind::SpaceChat
        ? static fn (User $author, string $body): ChatMessage => nlnMessage($author, $space, $body)
        : static fn (User $author, string $title): Post => nlnPost($author, $space, $title);
}

/**
 * The author deletes the item
 */
function nlnDelete(Comment|ChatMessage|Post|Page $item): void
{
    $item = $item->fresh();
    match (true) {
        $item instanceof Comment => app(DeletesComments::class)->delete($item->author, $item),
        $item instanceof ChatMessage => app(DeletesChatMessages::class)->delete($item->author, $item),
        $item instanceof Post => app(DeletesPosts::class)->delete($item->author, $item),
        $item instanceof Page => app(DeletesPages::class)->delete($item->author, $item),
    };
}

/**
 * @return Collection<int, Notification>
 */
function nlnLines(User $user, KnowiiNotificationKind $kind): Collection
{
    return Notification::query()->where('user_id', $user->id)->where('kind', $kind->value)->orderBy('id')->get();
}

/**
 * What the list shows about the one line of a kind: the item that it opens, the names, the newest one first, and the count
 *
 * @return array{int|null, list<int>, int}
 */
function nlnShown(User $user, KnowiiNotificationKind $kind): array
{
    $line = app(ListsNotifications::class)->present($user, nlnLines($user, $kind)->sole());

    return [$line->comment_id ?? $line->chat_message_id ?? $line->post_id ?? $line->page_id, $line->bundledActors->modelKeys(), $line->getAttribute('items_count')];
}

/** @return list<string> what the next email holds */
function nlnMailed(User $user): array
{
    $content = NotificationMailItems::choose(User::query()->findOrFail($user->id), new NotificationMailChoices('UTC'), CarbonImmutable::now(), 0, false);

    return array_map(static fn (NotificationMailItem $item): string => $item->item->body, $content->items);
}

dataset('kinds that bundle', [
    KnowiiNotificationKind::PostComment,
    KnowiiNotificationKind::EventComment,
    KnowiiNotificationKind::LessonComment,
    KnowiiNotificationKind::CommentReply,
    KnowiiNotificationKind::ThreadComment,
    KnowiiNotificationKind::ThreadReply,
    KnowiiNotificationKind::SpacePost,
    KnowiiNotificationKind::SpaceChat,
    KnowiiNotificationKind::LessonNew,
]);

test('a line stays with the items that are left, and goes with the last one', function (KnowiiNotificationKind $kind) {
    $write = nlnWriter($kind);
    [$one, $two, $three] = [$write($this->ben, 'one'), $write($this->cleo, 'two'), $write($this->ben, 'three')];
    $line = nlnLines($this->ada, $kind)->sole();
    expect(nlnShown($this->ada, $kind))->toBe([$one->id, [$this->ben->id, $this->cleo->id], 3]);
    $this->travel(5)->minutes();
    Event::fake([NotificationsChanged::class]);

    nlnDelete($one);

    $left = nlnLines($this->ada, $kind)->sole();
    expect(nlnShown($this->ada, $kind))->toBe([$two->id, [$this->ben->id, $this->cleo->id], 2])
        ->and($left->only(['id', 'actor_id', 'seen_at']))->toBe(['id' => $line->id, 'actor_id' => $this->ben->id, 'seen_at' => null])
        ->and($left->updated_at->equalTo($three->created_at))->toBeTrue();
    // The open pages load again. The line is no news: the event names none
    Event::assertDispatched(NotificationsChanged::class, fn (NotificationsChanged $event): bool => $event->userCuid === $this->ada->cuid && $event->notificationCuid === null);

    // The newest one goes: the line has the author and the date of the one before it
    nlnDelete($three);

    $left = nlnLines($this->ada, $kind)->sole();
    expect(nlnShown($this->ada, $kind))->toBe([$two->id, [$this->cleo->id], 1])
        ->and($left->actor_id)->toBe($this->cleo->id)
        ->and($left->updated_at->equalTo($two->created_at))->toBeTrue();

    nlnDelete($two);

    expect(nlnLines($this->ada, $kind))->toHaveCount(0);
})->with('kinds that bundle');

test('the kinds that bundle are all in the test above: every other kind holds one item', function () {
    $single = [KnowiiNotificationKind::Mention, KnowiiNotificationKind::EventNew, KnowiiNotificationKind::ReportNew, KnowiiNotificationKind::Storage, KnowiiNotificationKind::MemberPlaces, KnowiiNotificationKind::OwnershipUnanswered, KnowiiNotificationKind::OwnershipReceived, KnowiiNotificationKind::EventRecording, KnowiiNotificationKind::ReplayGone, KnowiiNotificationKind::ReplayOut, KnowiiNotificationKind::CohortPlace, KnowiiNotificationKind::CohortHost, KnowiiNotificationKind::CohortTakenOut, ...KnowiiNotificationKind::ofEventAnswers(), ...KnowiiNotificationKind::ofModeration(), ...KnowiiNotificationKind::ofAccess()];

    expect(count(KnowiiNotificationKind::cases()))->toBe(count($single) + 9);
});

test('the line stays whoever deletes the first item, and however', function (Closure $delete) {
    $post = nlnPost($this->ada, $this->space, 'The harbour');
    $one = nlnComment($this->dan, $post, 'one');
    $two = nlnComment($this->cleo, $post, 'two');

    $delete->call($this, $one);

    expect(nlnShown($this->ada, KnowiiNotificationKind::PostComment))->toBe([$two->id, [$this->cleo->id], 1])
        ->and(nlnMailed($this->ada))->toBe(['two']);
})->with([
    'the team' => [fn (Comment $one) => app(DeletesComments::class)->delete($this->ben, $one, ['ground' => 'community_rules', 'note' => 'Off the subject'])],
    'its author, and a marker stays for the replies' => [function (Comment $one) {
        nlnComment($this->ben, $one->post, 'an answer to Dan', $one);
        app(DeletesComments::class)->delete($this->dan, $one);
        expect($one->fresh()?->isDeleted())->toBeTrue();
    }],
    'the team, with its replies' => [function (Comment $one) {
        nlnComment($this->cleo, $one->post, 'an answer to Dan', $one);
        app(DeletesComments::class)->delete($this->ben, $one, ['delete_replies' => true, 'ground' => 'community_rules', 'note' => 'Off the subject']);
    }],
    'the account of its author, with what they wrote' => [fn (Comment $one) => app(DeletesMemberContent::class)->delete($this->dan)],
]);

test('the replies of a comment go with it: the line of the thread holds the next comment', function () {
    $write = nlnWriter(KnowiiNotificationKind::ThreadComment);
    $one = $write($this->dan, 'one');
    nlnComment($this->dan, $one->post, 'an answer to one', $one);
    $two = $write($this->cleo, 'two');

    nlnDelete($one);

    expect(nlnShown($this->ada, KnowiiNotificationKind::ThreadComment))->toBe([$two->id, [$this->cleo->id], 1]);
});

test('a post goes with the lines about its comments, and the open pages load again', function () {
    $post = nlnPost($this->dan, $this->space, 'The harbour');
    $mine = nlnComment($this->dan, $post, 'A comment');
    nlnComment($this->dan, $post, 'Hello @'.$this->ada->username, $mine);
    expect(nlnLines($this->ada, KnowiiNotificationKind::Mention))->toHaveCount(1);
    Event::fake([NotificationsChanged::class]);

    nlnDelete($post);

    expect(Notification::query()->where('user_id', $this->ada->id)->count())->toBe(0);
    Event::assertDispatched(NotificationsChanged::class, fn (NotificationsChanged $event): bool => $event->userCuid === $this->ada->cuid);
});

test('the account of an author goes and the text stays: the line holds it, without a name', function () {
    $post = nlnPost($this->ada, $this->space, 'The harbour');
    $one = nlnComment($this->cleo, $post, 'one');
    $two = nlnComment($this->dan, $post, 'two');
    $two->forceFill(['author_id' => null])->save();

    nlnDelete($one);

    $line = nlnLines($this->ada, KnowiiNotificationKind::PostComment)->sole();
    expect([$line->comment_id, $line->actor_id])->toBe([$two->id, null]);
});

test('an item that has a line of its own is not left in another line', function () {
    $write = nlnWriter(KnowiiNotificationKind::CommentReply);
    $one = $write($this->dan, 'one');
    $two = $write($this->cleo, 'two for @'.$this->ada->username);
    expect(nlnLines($this->ada, KnowiiNotificationKind::Mention)->sole()->comment_id)->toBe($two->id);

    nlnDelete($one);

    expect(nlnLines($this->ada, KnowiiNotificationKind::CommentReply))->toHaveCount(0)
        ->and(nlnLines($this->ada, KnowiiNotificationKind::Mention))->toHaveCount(1)
        ->and(nlnMailed($this->ada))->toBe(['two for @'.$this->ada->username]);
});

test('a reply whose mention an edit removed is a reply: the line and the email hold it', function () {
    $write = nlnWriter(KnowiiNotificationKind::CommentReply);
    $one = $write($this->dan, 'one');
    $two = $write($this->cleo, 'two for @'.$this->ada->username);
    app(UpdatesComments::class)->update($this->cleo, $two, ['body' => 'two for nobody']);

    nlnDelete($one);

    expect(nlnLines($this->ada, KnowiiNotificationKind::CommentReply)->sole()->comment_id)->toBe($two->id)
        ->and(nlnMailed($this->ada))->toBe(['two for nobody']);
});

test('the line of a thread that the member follows never takes a reply to the member or a comment on their post', function () {
    // The comment on her post tells Ada at level 1, and she follows her own post
    $post = nlnPost($this->ada, $this->space, 'The harbour');
    $comment = nlnComment($this->ben, $post, 'A comment');
    $mine = nlnComment($this->ada, $post, 'A comment of Ada');
    $one = nlnComment($this->dan, $post, 'an answer to Ben', $comment);
    nlnComment($this->cleo, $post, 'an answer to Ada', $mine);
    nlnComment($this->cleo, $post, 'a comment on the post of Ada');
    $line = nlnLines($this->ada, KnowiiNotificationKind::ThreadComment)->sole();
    expect($line->comment_id)->toBe($one->id);
    // A later answer to Ben, so that the line is younger than all of them
    $last = nlnComment($this->dan, $post, 'one more answer to Ben', $comment);

    nlnDelete($one);
    expect(nlnLines($this->ada, KnowiiNotificationKind::ThreadComment)->sole()->comment_id)->toBe($last->id);

    nlnDelete($last);
    expect(nlnLines($this->ada, KnowiiNotificationKind::ThreadComment))->toHaveCount(0);
});

test('an item whose own job did not run yet stays out: its job writes a new line', function () {
    $post = nlnPost($this->ada, $this->space, 'The harbour');
    $one = nlnComment($this->dan, $post, 'one');
    $this->travel(1)->minutes();
    $two = Comment::factory()->onPost($post)->create(['author_id' => $this->cleo->id, 'body' => 'two']);

    nlnDelete($one);
    expect(nlnLines($this->ada, KnowiiNotificationKind::PostComment))->toHaveCount(0);

    app(Notifies::class)->deliver($two);
    expect(nlnLines($this->ada, KnowiiNotificationKind::PostComment)->sole()->comment_id)->toBe($two->id)
        ->and(nlnMailed($this->ada))->toBe(['two']);
});

test('what the member read before does not come back', function () {
    $post = nlnPost($this->ada, $this->space, 'The harbour');
    $old = nlnComment($this->dan, $post, 'read already');
    app(MarksNotificationsRead::class)->read($this->ada, nlnLines($this->ada, KnowiiNotificationKind::PostComment)->sole());
    $one = nlnComment($this->cleo, $post, 'one');
    expect(nlnLines($this->ada, KnowiiNotificationKind::PostComment))->toHaveCount(2);

    nlnDelete($one);

    expect(nlnLines($this->ada, KnowiiNotificationKind::PostComment)->sole()->comment_id)->toBe($old->id);
});

test('an older reply that joined the line after its first one is left in it', function () {
    $post = nlnPost($this->ada, $this->space, 'The harbour');
    $older = Comment::factory()->onPost($post)->create(['author_id' => $this->cleo->id, 'body' => 'older', 'created_at' => now()->addSeconds(10)]);
    $newer = nlnComment($this->dan, $post, 'newer');
    app(Notifies::class)->deliver($older);
    expect(nlnLines($this->ada, KnowiiNotificationKind::PostComment)->sole()->comment_id)->toBe($newer->id);

    nlnDelete($newer);

    expect(nlnShown($this->ada, KnowiiNotificationKind::PostComment))->toBe([$older->id, [$this->cleo->id], 1])
        ->and(nlnMailed($this->ada))->toBe(['older']);
});

test('a line that the member saw is seen again when its new items go, and new when one of them is left', function () {
    $post = nlnPost($this->ada, $this->space, 'The harbour');
    $one = nlnComment($this->dan, $post, 'one');
    nlnLines($this->ada, KnowiiNotificationKind::PostComment)->sole()->forceFill(['seen_at' => now()])->saveQuietly();
    $two = nlnComment($this->cleo, $post, 'two');
    $three = nlnComment($this->cleo, $post, 'three');
    $count = fn (): int => app(ListsNotifications::class)->unseenCount($this->ada);
    expect($count())->toBe(1);

    nlnDelete($three);
    expect($count())->toBe(1)->and(nlnMailed($this->ada))->toBe(['two']);

    nlnDelete($two);
    expect($count())->toBe(0)
        ->and(nlnShown($this->ada, KnowiiNotificationKind::PostComment))->toBe([$one->id, [$this->dan->id], 1])
        ->and(nlnMailed($this->ada))->toBe([]);
});

test('the line never takes an item of a blocked member', function () {
    $post = nlnPost($this->ada, $this->space, 'The harbour');
    $one = nlnComment($this->dan, $post, 'one');
    nlnComment($this->cleo, $post, 'two');
    $three = nlnComment($this->dan, $post, 'three');
    DB::table('user_blocks')->insert(['blocker_id' => $this->ada->id, 'blocked_id' => $this->cleo->id, 'created_at' => now()]);

    nlnDelete($one);

    expect(nlnShown($this->ada, KnowiiNotificationKind::PostComment))->toBe([$three->id, [$this->dan->id], 1]);
});

test('an email never holds again what an earlier email carried', function () {
    $post = nlnPost($this->ada, $this->space, 'The harbour');
    $one = nlnComment($this->dan, $post, 'one');
    $two = nlnComment($this->cleo, $post, 'two');
    $delivery = MailDelivery::query()->forceCreate(['kind' => 'replies_and_mentions', 'user_id' => $this->ada->id, 'status' => 'sent']);
    MailDeliveryItem::query()->create(['mail_delivery_id' => $delivery->id, 'notification_id' => nlnLines($this->ada, KnowiiNotificationKind::PostComment)->sole()->id, 'through_item_id' => $two->id]);
    nlnComment($this->dan, $post, 'three');

    nlnDelete($one);

    expect(nlnMailed($this->ada))->toBe(['three']);
});

test('the number of queries does not depend on the number of lines', function () {
    Event::fake([NotificationsChanged::class]);
    $readers = User::factory()->count(12)->withUserProfile()->create();
    $this->c['community']->users()->attach($readers->modelKeys(), ['role' => 'member']);
    $queries = function (int $lines) use ($readers): int {
        $space = ($this->space_of)(KnowiiSpaceType::Discussion);
        $readers->take($lines)->each(fn (User $reader) => app(ChoosesSpaceLevels::class)->set($reader, $space, ['level' => 'all']));
        [$one, $two] = [nlnPost($this->dan, $space, 'one'), nlnPost($this->cleo, $space, 'two')];
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(PrunesNotifications::class)->forPosts([$one->id]);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        expect(Notification::query()->where('post_id', $two->id)->count())->toBe($lines);

        return $count;
    };

    expect($queries(2))->toBe($queries(12))->toBeLessThanOrEqual(10);
});

test('a new reply that meets the delete of the line gets its own line', function () {
    $post = nlnPost($this->ada, $this->space, 'The harbour');
    nlnComment($this->dan, $post, 'one');
    // The line goes between the read of the open line and the write
    $isGone = false;
    DB::listen(static function (QueryExecuted $query) use (&$isGone): void {
        if (! $isGone && str_contains($query->sql, '"dedupe_key" = ?') && str_contains($query->sql, 'limit 1')) {
            $isGone = true;
            Notification::query()->delete();
        }
    });

    $two = nlnComment($this->cleo, $post, 'two');

    expect($isGone)->toBeTrue()
        ->and(nlnLines($this->ada, KnowiiNotificationKind::PostComment)->sole()->comment_id)->toBe($two->id)
        ->and(nlnMailed($this->ada))->toBe(['two']);
});

test('the delete of an item and the fan-out of a new one wait for each other on the open lines', function () {
    $write = nlnWriter(KnowiiNotificationKind::SpacePost);
    $one = $write($this->dan, 'one');
    $locked = [];
    DB::listen(static function (QueryExecuted $query) use (&$locked): void {
        if (str_ends_with(trim($query->sql), 'for update') && str_contains($query->sql, 'notifications')) {
            $locked[] = $query->sql;
        }
    });

    $write($this->cleo, 'two');
    expect($locked)->toHaveCount(1);

    nlnDelete($one);
    expect(count($locked))->toBeGreaterThan(1);
});

test('a comment that is only a marker is not left in the line', function () {
    $post = nlnPost($this->ada, $this->space, 'The harbour');
    $one = nlnComment($this->dan, $post, 'one');
    $two = nlnComment($this->cleo, $post, 'two');
    nlnComment($this->dan, $post, 'an answer to Cleo', $two);
    $three = nlnComment($this->ben, $post, 'three');

    nlnDelete($two);
    nlnDelete($one);

    expect($two->fresh()?->isDeleted())->toBeTrue()
        ->and(nlnShown($this->ada, KnowiiNotificationKind::PostComment))->toBe([$three->id, [$this->ben->id], 1]);
});

test('a section is not a lesson: it is not left in the line of a course', function () {
    $write = nlnWriter(KnowiiNotificationKind::LessonNew);
    $one = $write($this->dan, 'one');
    Page::factory()->create(['community_id' => $one->community_id, 'space_id' => $one->space_id, 'author_id' => $this->cleo->id, 'kind' => 'section']);
    $two = $write($this->ben, 'two');

    nlnDelete($one);

    expect(nlnShown($this->ada, KnowiiNotificationKind::LessonNew))->toBe([$two->id, [$this->ben->id], 1]);
});

test('a member blocks another one: the line stays with the items of the others, and goes when none is left', function (KnowiiNotificationKind $kind) {
    $write = nlnWriter($kind);
    [$one, $two, $three] = [$write($this->dan, 'one'), $write($this->cleo, 'two'), $write($this->dan, 'three')];
    $line = nlnLines($this->ada, $kind)->sole();
    Event::fake([NotificationsChanged::class]);

    app(BlocksMembers::class)->block($this->ada, $this->dan);

    $left = nlnLines($this->ada, $kind)->sole();
    expect(nlnShown($this->ada, $kind))->toBe([$two->id, [$this->cleo->id], 1])
        ->and($left->only(['id', 'actor_id']))->toBe(['id' => $line->id, 'actor_id' => $this->cleo->id])
        ->and($left->updated_at->equalTo($two->created_at))->toBeTrue();
    Event::assertDispatched(NotificationsChanged::class, fn (NotificationsChanged $event): bool => $event->userCuid === $this->ada->cuid && $event->notificationCuid === null);
    if ($kind->emailGroup() !== null) {
        expect(nlnMailed($this->ada))->toBe(['two']);
    }

    app(BlocksMembers::class)->block($this->ada, $this->cleo);
    expect(nlnLines($this->ada, $kind))->toHaveCount(0);
})->with('kinds that bundle');

test('a block changes the lines of the member who blocks only', function () {
    $post = nlnPost($this->ben, $this->space, 'The harbour');
    $mine = nlnComment($this->ada, $post, 'A comment of Ada');
    $one = nlnComment($this->dan, $post, 'one');
    nlnComment($this->cleo, $post, 'two', $mine);
    expect(nlnLines($this->ben, KnowiiNotificationKind::PostComment)->sole()->comment_id)->toBe($mine->id);
    $before = Notification::query()->where('user_id', '!=', $this->ada->id)->orderBy('id')->get()->toArray();

    app(BlocksMembers::class)->block($this->ada, $this->dan);

    expect(Notification::query()->where('user_id', '!=', $this->ada->id)->orderBy('id')->get()->toArray())->toBe($before)
        ->and(Notification::query()->where('user_id', $this->ada->id)->where('comment_id', $one->id)->count())->toBe(0);
});

test('a reply that joins a line locks the accounts, then the line, then the row of the mail that waits', function () {
    $post = nlnPost($this->ada, $this->space, 'The harbour');
    nlnComment($this->dan, $post, 'one');
    $order = [];
    DB::listen(static function (QueryExecuted $query) use (&$order): void {
        $order[] = match (true) {
            str_contains($query->sql, '"users"') && str_ends_with($query->sql, 'for key share') => 'accounts',
            str_starts_with(ltrim($query->sql), 'update notifications') => 'line',
            str_contains($query->sql, 'insert into notification_mail_waits') => 'mail',
            default => null,
        };
    });

    nlnComment($this->cleo, $post, 'two');

    // Then the writer of the level 2 kinds takes the account of the author, before the rows
    expect(array_values(array_filter($order)))->toBe(['accounts', 'line', 'mail', 'accounts']);
});

test('a block changes a line that names the blocked member first, or last', function (string $first, string $last) {
    $post = nlnPost($this->ada, $this->space, 'The harbour');
    $items = [$first => nlnComment($this->{$first}, $post, 'one'), $last => nlnComment($this->{$last}, $post, 'two')];

    app(BlocksMembers::class)->block($this->ada, $this->dan);

    expect(nlnShown($this->ada, KnowiiNotificationKind::PostComment))->toBe([$items['cleo']->id, [$this->cleo->id], 1])
        ->and(nlnLines($this->ada, KnowiiNotificationKind::PostComment)->sole()->actor_id)->toBe($this->cleo->id);
})->with(['first' => ['dan', 'cleo'], 'last' => ['cleo', 'dan']]);

test('an account goes with its chat messages: the line stays with the messages of the others', function (KnowiiNotificationKind $kind) {
    $write = nlnWriter($kind);
    $write($this->dan, 'one');
    $two = $write($this->cleo, 'two');

    app(DeletesMemberContent::class)->delete($this->dan);

    expect(nlnShown($this->ada, $kind))->toBe([$two->id, [$this->cleo->id], 1]);
})->with([KnowiiNotificationKind::ThreadReply, KnowiiNotificationKind::SpaceChat, KnowiiNotificationKind::SpacePost]);

test('a reply is not left in a line about first comments or first messages', function (KnowiiNotificationKind $kind) {
    $write = nlnWriter($kind);
    [$one, $two] = [$write($this->dan, 'one'), $write($this->cleo, 'two')];
    if ($two instanceof ChatMessage) {
        nlnMessage($this->ben, $two->space, 'an answer to Cleo', $two);
    } else {
        nlnComment($this->ben, $two->post ?? $two->event ?? $two->page, 'an answer to Cleo', $two);
    }
    $three = $write($this->dan, 'three');

    nlnDelete($two);
    nlnDelete($one);

    // The message or the comment of Cleo is a marker with one answer: only "three" is left
    expect(nlnShown($this->ada, $kind))->toBe([$three->id, [$this->dan->id], 1]);
})->with([KnowiiNotificationKind::PostComment, KnowiiNotificationKind::EventComment, KnowiiNotificationKind::LessonComment, KnowiiNotificationKind::SpaceChat]);

test('an item that mentions the member stays in its own line only, and a mention of another member changes nothing', function (KnowiiNotificationKind $kind) {
    $write = nlnWriter($kind);
    $isPost = $kind === KnowiiNotificationKind::SpacePost;
    // The text of a post holds its mentions, not the title
    $mention = fn (User $author, User $named): Comment|ChatMessage|Post => $isPost
        ? app(CreatesPosts::class)->create($author, $this->space, ['title' => 'A mention', 'body' => 'Hello @'.$named->username])
        : $write($author, 'Hello @'.$named->username);
    $one = $write($this->dan, 'one');
    $this->travel(1)->minutes();
    $mine = $mention($this->cleo, $this->ada);
    $this->travel(1)->minutes();
    $other = $mention($this->cleo, $this->ben);
    // One more, so that the line is younger than all of them
    $last = $write($this->dan, 'last');
    expect(nlnLines($this->ada, KnowiiNotificationKind::Mention)->sole()->getAttribute($isPost ? 'post_id' : ($mine instanceof Comment ? 'comment_id' : 'chat_message_id')))->toBe($mine->id);

    nlnDelete($one);
    expect(nlnLines($this->ada, $kind)->sole()->only(['post_id', 'comment_id', 'chat_message_id']))->toContain($other->id);

    nlnDelete($other);
    expect(nlnLines($this->ada, $kind)->sole()->only(['post_id', 'comment_id', 'chat_message_id']))->toContain($last->id);
    expect(nlnLines($this->ada, KnowiiNotificationKind::Mention))->toHaveCount(1);
})->with([KnowiiNotificationKind::CommentReply, KnowiiNotificationKind::ThreadReply, KnowiiNotificationKind::SpaceChat, KnowiiNotificationKind::SpacePost]);

test('a line about a decision on a report stays as it is when items go, and when a member blocks', function () {
    $write = nlnWriter(KnowiiNotificationKind::PostComment);
    $one = $write($this->dan, 'one');
    $write($this->cleo, 'two');
    $post = nlnPost($this->dan, $this->space, 'A post of Dan');
    $case = ModerationCase::factory()->create(['post_id' => $post->id, 'author_id' => $this->dan->id]);
    foreach (KnowiiNotificationKind::ofModeration() as $kind) {
        Notification::factory()->forCase($case, $this->ada, $kind)->create(['dedupe_key' => $kind->value.':'.$case->id]);
    }
    $lines = fn (): array => Notification::query()->whereNotNull('moderation_case_id')->orderBy('id')->get()->toArray();
    $before = $lines();
    expect($before)->toHaveCount(2);

    nlnDelete($one);
    nlnDelete($post);
    app(BlocksMembers::class)->block($this->ada, $this->dan);
    app(BlocksMembers::class)->block($this->ada, $this->cleo);
    app(DeletesMemberContent::class)->delete($this->dan);

    expect($lines())->toBe($before)
        ->and(Notification::query()->where('user_id', $this->ada->id)->count())->toBe(2);
});

/**
 * What the database locks for the deletes of a callback, in order: "items" or "lines"
 *
 * @return list<string>
 */
function nlnLocks(Closure $delete): array
{
    $locks = [];
    $isOn = true;
    DB::listen(static function (QueryExecuted $query) use (&$locks, &$isOn): void {
        if ($isOn && str_contains($query->sql, 'for update')) {
            $locks[] = str_contains($query->sql, 'notifications') ? 'lines' : 'items';
        }
    });
    $delete();
    $isOn = false;

    return $locks;
}

test('a delete holds its item before the lines', function (KnowiiNotificationKind $kind) {
    $write = nlnWriter($kind);
    [$one] = [$write($this->ben, 'one'), $write($this->cleo, 'two')];

    $locks = nlnLocks(fn () => nlnDelete($one));

    expect($locks[0])->toBe('items')->and($locks)->toContain('lines');
})->with('kinds that bundle');

test('the comments of a post, the replies of a comment and the content of an account are held before the lines about them', function () {
    $post = nlnPost($this->dan, $this->space, 'The harbour');
    $comment = nlnComment($this->dan, $post, 'one');
    nlnComment($this->dan, $post, 'an answer', $comment);

    expect(array_slice(nlnLocks(fn () => app(PrunesNotifications::class)->forCommentsOfPosts([$post->id])), 0, 2))->toBe(['items', 'lines'])
        // The comment, then its replies
        ->and(array_slice(nlnLocks(fn () => nlnDelete($comment)), 0, 3))->toBe(['items', 'items', 'lines'])
        ->and(nlnLocks(fn () => app(DeletesMemberContent::class)->delete($this->dan))[0])->toBe('items');
});

/**
 * A second connection, as another request: it holds rows with a lock until the callback ends
 */
function nlnWhileHeld(string $table, int $id, Closure $callback): void
{
    config(['database.connections.other' => config('database.connections.'.DB::getDefaultConnection())]);
    // A wait is an error, not a test without an end
    DB::statement("set lock_timeout = '3s'");
    $other = DB::connection('other');
    $other->beginTransaction();
    try {
        $other->table($table)->where('id', $id)->lockForUpdate()->value('id');
        $callback();
    } finally {
        $other->rollBack();
        DB::purge('other');
        DB::statement('set lock_timeout = 0');
    }
}

test('a line never takes an item that another request deletes at this moment, and does not wait for it', function (KnowiiNotificationKind $kind) {
    withoutTestTransaction(function () use ($kind): void {
        nlnStart();
        $write = nlnWriter($kind);
        [$one, $two, $three] = [$write($this->ben, 'one'), $write($this->cleo, 'two'), $write($this->ben, 'three')];

        nlnWhileHeld($two->getTable(), $two->id, fn () => nlnDelete($one));

        expect(nlnShown($this->ada, $kind)[0])->toBe($three->id);
        nlnDelete($two);
        expect(nlnShown($this->ada, $kind))->toBe([$three->id, [$this->ben->id], 1]);
    });
})->with('kinds that bundle');

test('the last author of a line is never the one of an item that another request deletes at this moment', function () {
    withoutTestTransaction(function (): void {
        nlnStart();
        $write = nlnWriter(KnowiiNotificationKind::PostComment);
        [$one, $two, $three] = [$write($this->dan, 'one'), $write($this->cleo, 'two'), $write($this->ben, 'three')];

        nlnWhileHeld('comments', $three->id, fn () => nlnDelete($one));

        $line = nlnLines($this->ada, KnowiiNotificationKind::PostComment)->sole();
        expect([$line->comment_id, $line->actor_id])->toBe([$two->id, $this->cleo->id])
            ->and($line->updated_at->equalTo($two->created_at))->toBeTrue();
    });
});

test('a line does not wait for an account that goes: it has no author until the next item', function () {
    withoutTestTransaction(function (): void {
        nlnStart();
        $write = nlnWriter(KnowiiNotificationKind::PostComment);
        [$one, $two] = [$write($this->dan, 'one'), $write($this->cleo, 'two')];

        nlnWhileHeld('users', $this->cleo->id, fn () => nlnDelete($one));

        $line = nlnLines($this->ada, KnowiiNotificationKind::PostComment)->sole();
        expect([$line->comment_id, $line->actor_id])->toBe([$two->id, null]);
    });
});

test('a delete runs again after a deadlock on the lines, and the item goes', function (KnowiiNotificationKind $kind) {
    withoutTestTransaction(function () use ($kind): void {
        nlnStart();
        $write = nlnWriter($kind);
        $one = $write($this->ben, 'one');
        $ended = deadlockOnce('delete from "notifications"');

        nlnDelete($one);

        $left = $one->newQuery()->find($one->id);
        expect($ended)->toHaveCount(1)
            ->and($left === null || $left->deleted_at !== null)->toBeTrue()
            ->and(nlnLines($this->ada, $kind))->toHaveCount(0);
    });
})->with([KnowiiNotificationKind::PostComment, KnowiiNotificationKind::SpaceChat, KnowiiNotificationKind::SpacePost, KnowiiNotificationKind::LessonNew]);

test('a block runs again after a deadlock on the lines, and the line goes', function () {
    withoutTestTransaction(function (): void {
        nlnStart();
        nlnWriter(KnowiiNotificationKind::PostComment)($this->ben, 'one');
        $ended = deadlockOnce('delete from "notifications"');

        app(BlocksMembers::class)->block($this->ada, $this->ben);

        expect($ended)->toHaveCount(1)
            ->and(nlnLines($this->ada, KnowiiNotificationKind::PostComment))->toHaveCount(0);
    });
});

test('an action that keeps the item does not hold it as a delete does: a line would leave it out', function (string $table, Closure $act) {
    $locks = [];
    DB::listen(static function (QueryExecuted $query) use (&$locks, $table): void {
        if (preg_match('/^select .* from "'.$table.'" .*(for (?:no key )?update)$/', $query->sql, $found) === 1) {
            $locks[] = $found[1];
        }
    });

    $act();

    expect(array_unique($locks))->toBe(['for no key update']);
})->with([
    'a first report on a comment' => ['comments', function (): void {
        $comment = nlnComment(test()->dan, nlnPost(test()->ada, test()->space, 'The harbour'), 'one');
        app(ReportsContent::class)->report(test()->ada, test()->c['community'], ['item_kind' => 'comment', 'item_cuid' => $comment->cuid, 'reason' => 'spam']);
    }],
    'the save of a quiz' => ['pages', function (): void {
        $lesson = nlnWriter(KnowiiNotificationKind::LessonNew)(test()->ben, 'one');
        app(SavesQuizzes::class)->save(test()->ben, $lesson, ['questions' => [[
            'kind' => 'single',
            'prompt' => 'What is 2 + 2?',
            'choices' => [['label' => '3', 'correct' => false], ['label' => '4', 'correct' => true]],
        ]]]);
    }],
]);

test('a new item of an account that is gone tells nobody', function () {
    $write = nlnWriter(KnowiiNotificationKind::ThreadComment);
    $write($this->cleo, 'one');
    $before = nlnLines($this->ada, KnowiiNotificationKind::ThreadComment)->toArray();
    $two = Comment::factory()->onPost(Post::query()->sole())->create(['author_id' => $this->cleo->id]);

    app(LevelTwoWriter::class)->write(KnowiiNotificationKind::ThreadComment, $two, $this->c['community'], $this->space, User::query()->max('id') + 1, new Collection([$this->ada, $this->ben]));

    expect(nlnLines($this->ada, KnowiiNotificationKind::ThreadComment)->toArray())->toBe($before)
        ->and(Notification::query()->where('comment_id', $two->id)->count())->toBe(0);
});
