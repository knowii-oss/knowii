<?php

use App\ApiRoutes;
use App\Contracts\Comments\DeletesComments;
use App\Contracts\Notifications\ListsNotifications;
use App\Contracts\Pages\DeletesPages;
use App\Contracts\Quizzes\SavesQuizzes;
use App\Contracts\Users\BlocksMembers;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiNotificationKind;
use App\Enums\KnowiiReportItemKind;
use App\Enums\KnowiiSpaceNotificationLevel;
use App\Events\Notifications\NotificationsChanged;
use App\Events\Spaces\SpaceContentChanged;
use App\Models\Comment;
use App\Models\MailDelivery;
use App\Models\Notification;
use App\Models\NotificationSpaceLevel;
use App\Models\Page;
use App\Models\User;
use App\Support\ItemReaders;
use App\Support\NotificationMailChoices;
use App\Support\NotificationMailItems;
use App\Support\NotificationMailWords;
use App\Support\ReportableItems;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * Who is told about a comment on a lesson or a page (#1440, ADR 0097): the author of the lesson while they manage the lessons,
 * else the owner of the community. A reply and a mention work as for a post. Nobody is told about a comment that the quiz of the
 * lesson keeps from them: not when it is written, not in the list, not in the count and not in an email.
 *
 * The queue is "sync" in the tests: the jobs run when the caller commits. The moderator wrote the lessons.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-28T09:00:00Z'));
    Event::fake([SpaceContentChanged::class]);
    lessonCommentsSetUp($this);
    foreach ([$this->lesson, $this->quizLesson] as $lesson) {
        $lesson->forceFill(['author_id' => $this->c['moderator']->id])->save();
    }
    $this->c['member']->forceFill(['username' => 'lcn-member'])->save();
});

/**
 * @return Collection<int, Notification>
 */
function lcnRows(string $key, ?KnowiiNotificationKind $kind = null): Collection
{
    return Notification::query()->where('user_id', test()->c[$key]->id)->when($kind !== null, fn ($rows) => $rows->where('kind', $kind))->orderBy('id')->get();
}

/**
 * The list of the member, as the API gives it
 *
 * @return list<array<string, mixed>>
 */
function lcnList(string $key): array
{
    return previewAsk(User::query()->findOrFail(test()->c[$key]->id), 'GET', ApiRoutes::path(ApiRoutes::NOTIFICATIONS))->assertOk()->json('data');
}

function lcnMail(string $key): array
{
    $content = NotificationMailItems::choose(User::query()->findOrFail(test()->c[$key]->id), new NotificationMailChoices('UTC'), CarbonImmutable::now(), 0, false);

    return array_map(fn ($item): array => [$item->item->body, NotificationMailWords::headline($item), NotificationMailWords::reason($item), NotificationMailWords::quoteLabel($item), NotificationMailWords::button($item)], $content->items);
}

test('a first comment tells the author of the lesson, with the title, the target and the reason of the line', function () {
    $comment = lessonComment($this->c['member'], $this->lesson, 'Does this work for a **short** note?');

    $row = lcnRows('moderator')->sole();
    expect($row->kind)->toBe(KnowiiNotificationKind::LessonComment)
        ->and($row->kind->level())->toBe(1)
        ->and($row->comment_id)->toBe($comment->id)
        ->and($row->space_id)->toBe($this->spaces['course']->id)
        ->and($row->dedupe_key)->toBe('lesson_comment:page:'.$this->lesson->id)
        ->and(lcnRows('owner'))->toHaveCount(0)
        ->and(lcnRows('admin'))->toHaveCount(0)
        ->and(lcnRows('member'))->toHaveCount(0);

    $line = lcnList('moderator')[0];
    expect($line)->toMatchArray(['kind' => 'lesson_comment', 'level' => 1, 'reason' => 'wrote_lesson', 'title' => $this->lesson->title, 'excerpt' => 'Does this work for a short note?', 'items_count' => 1])
        ->and($line['space'])->toBe(['cuid' => $this->spaces['course']->cuid, 'slug' => $this->spaces['course']->slug, 'name' => $this->spaces['course']->name, 'type' => 'course'])
        ->and(array_filter($line['target']))->toBe(['comment_cuid' => $comment->cuid, 'page_slug' => $this->lesson->slug])
        ->and(lcnMail('moderator'))->toBe([['Does this work for a **short** note?', $this->c['member']->name.' commented on your lesson', 'You got this because you wrote this lesson.', 'Your lesson:', 'Open the comment from '.$this->c['member']->name]]);
});

test('the owner is told in the place of an author who does not manage the lessons any more', function (string $case) {
    match ($case) {
        'a member now' => $this->c['community']->users()->updateExistingPivot($this->c['moderator']->id, ['role' => KnowiiCommunityMemberRole::Member]),
        'left the community' => $this->c['community']->removeUser($this->c['moderator']),
        'no account any more' => $this->lesson->forceFill(['author_id' => null])->save(),
    };

    lessonComment($this->c['member'], $this->lesson, 'Hello');

    expect(lcnRows('moderator'))->toHaveCount(0)
        ->and(lcnList('owner')[0])->toMatchArray(['kind' => 'lesson_comment', 'reason' => 'manages_lessons'])
        ->and(lcnMail('owner')[0])->toBe(['Hello', $this->c['member']->name.' commented on a lesson', 'You got this because you manage the lessons of '.$this->spaces['course']->name.'.', 'The lesson:', 'Open the comment from '.$this->c['member']->name]);
})->with(['a member now', 'left the community', 'no account any more']);

test('a page of a pages space is a page in the words', function () {
    $page = $this->page;
    $page->forceFill(['author_id' => $this->c['moderator']->id])->save();
    lessonComment($this->c['member'], $page, 'Hello');

    expect(lcnList('moderator')[0]['space']['type'])->toBe('pages')
        ->and(lcnMail('moderator')[0])->toBe(['Hello', $this->c['member']->name.' commented on your page', 'You got this because you wrote this page.', 'Your page:', 'Open the comment from '.$this->c['member']->name]);
});

test('the author gets no line for their own comment, in a muted space, or from a member they blocked, and nobody else gets it', function (string $case) {
    match ($case) {
        'own comment' => null,
        'muted' => NotificationSpaceLevel::query()->create(['user_id' => $this->c['moderator']->id, 'space_id' => $this->spaces['course']->id, 'level' => KnowiiSpaceNotificationLevel::None]),
        'blocked' => app(BlocksMembers::class)->block($this->c['moderator'], $this->c['member']),
    };

    lessonComment($this->c[$case === 'own comment' ? 'moderator' : 'member'], $this->lesson, 'Hello');

    expect(Notification::query()->count())->toBe(0);
})->with(['own comment', 'muted', 'blocked']);

test('the comments of one lesson are one line, and two lessons are two', function () {
    lessonComment($this->c['member'], $this->lesson, 'One');
    lessonComment($this->c['admin'], $this->lesson, 'Two');
    lessonComment($this->c['member'], Page::factory()->inSpace($this->spaces['course'])->create(['author_id' => $this->c['moderator']->id]), 'Three');

    $lines = lcnList('moderator');
    expect(array_column($lines, 'items_count'))->toBe([1, 2])
        ->and(array_column($lines[1]['actors'], 'cuid'))->toBe([$this->c['admin']->cuid, $this->c['member']->cuid]);
});

test('a reply tells the author of the comment, a mention the member, and one comment gives a person one line', function () {
    $question = lessonComment($this->c['member'], $this->lesson, 'A question');
    lessonComment($this->c['moderator'], $this->lesson, 'An answer', $question);
    lessonComment($this->c['admin'], $this->lesson, 'Look @lcn-member', $question);

    expect(lcnRows('member')->pluck('kind')->all())->toBe([KnowiiNotificationKind::CommentReply, KnowiiNotificationKind::Mention])
        // The reply is not a first comment: nothing for the author of the lesson
        ->and(lcnRows('moderator')->pluck('kind')->all())->toBe([KnowiiNotificationKind::LessonComment]);
});

test('a reply to another member tells the author of the lesson nothing', function () {
    $question = lessonComment($this->c['admin'], $this->lesson, 'A question');
    // No open line that could take the reply in
    Notification::query()->delete();

    lessonComment($this->c['member'], $this->lesson, 'An answer', $question);

    expect(lcnRows('moderator'))->toHaveCount(0)
        ->and(lcnRows('admin')->pluck('kind')->all())->toBe([KnowiiNotificationKind::CommentReply]);
});

test('before the quiz, a member gets no line about a comment of the lesson, a mention included', function () {
    lessonComment($this->c['admin'], $this->quizLesson, 'The answer is '.LESSON_COMMENT_SECRET.' @lcn-member');
    expect(lcnRows('member'))->toHaveCount(0);

    // The control: the same words after the quiz
    lessonQuizAnswered($this->quizLesson, $this->c['member']);
    lessonComment($this->c['admin'], $this->quizLesson, 'The answer is '.LESSON_COMMENT_SECRET.' @lcn-member');
    expect(lcnRows('member'))->toHaveCount(1)
        ->and(lcnMail('member'))->toHaveCount(1);
});

test('new questions take the lines of the comments away from the list, the count and the email, and leave the ones of the team', function (string $where) {
    app(SavesQuizzes::class)->save($this->c['admin'], $this->quizLesson, ['pass_mark' => 80, 'questions' => [['kind' => 'single', 'prompt' => 'One?', 'choices' => [['label' => '1', 'correct' => false], ['label' => '2', 'correct' => true]]]]]);
    lessonQuizAnswered($this->quizLesson, $this->c['member']);
    $mine = lessonComment($this->c['member'], $this->quizLesson, 'Mine');
    lessonComment($this->c['admin'], $this->quizLesson, 'It is '.LESSON_COMMENT_SECRET, $mine);
    lessonComment($this->c['admin'], $this->lesson, 'Another lesson for @lcn-member');
    expect(lcnRows('member'))->toHaveCount(2);

    app(SavesQuizzes::class)->save($this->c['admin'], $this->quizLesson, ['pass_mark' => 80, 'questions' => [['kind' => 'single', 'prompt' => 'Another one?', 'choices' => [['label' => '1', 'correct' => false], ['label' => '2', 'correct' => true]]]]]);

    $member = User::query()->findOrFail($this->c['member']->id);
    match ($where) {
        'the list' => expect(array_column(lcnList('member'), 'title'))->toBe([$this->lesson->title]),
        'the count' => expect(app(ListsNotifications::class)->unseenCount($member))->toBe(1),
        'the email' => expect(array_column(lcnMail('member'), 0))->toBe(['Another lesson for @lcn-member']),
    };
    if ($where !== 'the email') {
        expect(lcnRows('member'))->toHaveCount(1);
    }
    expect(array_column(lcnList('moderator'), 'title'))->toBe([$this->lesson->title, $this->quizLesson->title]);
})->with(['the list', 'the count', 'the email']);

test('the check of the lines about comments of lessons runs the same number of queries for one line and for many', function () {
    $count = function (): int {
        $queries = 0;
        $on = true;
        DB::listen(function (QueryExecuted $query) use (&$queries, &$on) {
            $queries += $on ? 1 : 0;
        });
        lcnList('member');
        $on = false;

        return $queries;
    };
    $lesson = function (): void {
        $page = Page::factory()->inSpace($this->spaces['course'])->create();
        lessonQuiz($page);
        lessonQuizAnswered($page, $this->c['member']);
        lessonComment($this->c['admin'], $page, 'For @lcn-member');
    };
    $lesson();
    $count();
    $one = $count();
    $lesson();
    $lesson();

    expect(lcnRows('member'))->toHaveCount(3)->and($count())->toBe($one);
});

test('a comment that goes takes its line, and a lesson that goes takes the lines of all its comments and tells the screens', function () {
    $one = lessonComment($this->c['member'], $this->lesson, 'One');
    lessonComment($this->c['admin'], $this->lesson, 'For @lcn-member');
    app(DeletesComments::class)->delete($this->c['member'], $one, []);
    expect(lcnList('moderator')[0])->toMatchArray(['excerpt' => 'For @'.$this->c['member']->username, 'items_count' => 1]);

    Event::fake([NotificationsChanged::class]);
    app(DeletesPages::class)->delete($this->c['owner'], $this->lesson);

    expect(Notification::query()->count())->toBe(0);
    Event::assertDispatched(NotificationsChanged::class, 2);
});

test('the email of a line that a quiz closed holds nothing, and its try sends nothing', function () {
    lessonQuizAnswered($this->quizLesson, $this->c['member']);
    lessonComment($this->c['admin'], $this->quizLesson, 'The answer is '.LESSON_COMMENT_SECRET.' @lcn-member');
    DB::table('quiz_results')->delete();
    $delivery = MailDelivery::query()->forceCreate(['kind' => 'replies_and_mentions', 'user_id' => $this->c['member']->id, 'status' => 'sending']);

    $content = NotificationMailItems::choose(User::query()->findOrFail($this->c['member']->id), new NotificationMailChoices('UTC'), CarbonImmutable::now(), $delivery->id, false);

    expect($content->isEmpty())->toBeTrue()
        ->and($content->unviewable)->toBe([lcnRows('member')->sole()->id]);
});

test('the people who could report a comment of a graded lesson are the ones who read it', function () {
    $others = User::factory()->withUserProfile()->count(2)->create();
    $others->each(fn (User $user) => $this->c['community']->users()->attach($user, ['role' => 'member']));
    $readers = fn (Page $page): int => ItemReaders::ofItem(ReportableItems::find($this->c['community'], KnowiiReportItemKind::Comment, Comment::factory()->onPage($page)->create(['author_id' => $this->c['member']->id])->cuid));

    // The owner, the admin and the moderator; then one member who answered
    expect($readers($this->quizLesson))->toBe(3);
    lessonQuizAnswered($this->quizLesson, $others[0]);
    expect($readers($this->quizLesson))->toBe(4)
        // The same people as the rule of the page
        ->and(User::query()->with(['communities', 'accessGroups'])->whereKeyNot($this->c['member']->id)->get()->filter(fn (User $user): bool => $user->belongsToCommunity($this->c['community']) && $user->can('viewComments', $this->quizLesson))->count())->toBe(4);
    $this->quizLesson->quiz()->update(['pass_mark' => 0]);
    expect($readers($this->quizLesson))->toBe(5)->and($readers($this->lesson))->toBe(5);
});
