<?php

use App\ApiRoutes;
use App\Contracts\Quizzes\AttemptsQuizzes;
use App\Contracts\Quizzes\DeletesQuizzes;
use App\Contracts\Quizzes\SavesQuizzes;
use App\Enums\KnowiiSearchKind;
use App\Events\Spaces\SpaceContentChanged;
use App\Models\Page;
use App\Models\Quiz;
use App\Models\User;
use App\Support\LessonCommentAccess;
use App\Support\LessonComments;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Sleep;

/*
 * The comments of a lesson with a quiz that gives a grade are for the members who answered it once, and for the people who
 * manage the lessons (#1440, ADR 0097). Before, a member reads how many there are, and nothing else. The words of a comment hold
 * LESSON_COMMENT_SECRET: no answer to a person who may not read them has it.
 */

beforeEach(function () {
    Sleep::fake();
    Event::fake([SpaceContentChanged::class]);
    lessonCommentsSetUp($this);
    $this->comment = lessonComment($this->c['owner'], $this->quizLesson, 'The answer is '.LESSON_COMMENT_SECRET);
    lessonComment($this->c['admin'], $this->quizLesson, 'Yes, '.LESSON_COMMENT_SECRET, $this->comment);
});

/**
 * What the page and the API say about the comments of a lesson to one person, with the check that the words stay out when the
 * comments are closed for them
 *
 * @return array{list: int, write: int, react: int, 'who reacted': int, search: int, page: array<string, string|int|null>|null, api: array<string, string|int|null>|null, canComment: bool}
 */
function lessonCommentsAsSeenBy(?User $reader, Page $page): array
{
    $comment = test()->comment->page_id === $page->id ? test()->comment : $page->comments()->firstOrFail();
    $show = previewAsk($reader, 'GET', previewUrl($page))->assertOk();
    $api = previewAsk($reader, 'GET', ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_PAGE, [ApiRoutes::PARAM_COMMUNITY => $page->community->cuid, ApiRoutes::PARAM_SPACE => $page->space->cuid, ApiRoutes::PARAM_PAGE => $page->cuid]))->assertOk();
    $list = previewAsk($reader, 'GET', lessonCommentsPath($page));
    // The search (#123): how many comments with the word of these comments the person finds. Without a membership there is no search
    $search = searchAsk($reader, KnowiiSearchKind::Comment, LESSON_COMMENT_SECRET, [], $page->community);
    $answers = [$show, $api, $list, $search];
    $seen = [
        'list' => $list->status(),
        'write' => ($answers[] = previewAsk($reader, 'POST', lessonCommentsPath($page), ['body' => 'Mine', 'parent_cuid' => $comment->cuid]))->status(),
        'react' => ($answers[] = previewAsk($reader, 'POST', lessonCommentsPath($page, $comment, '/reactions'), ['emoji' => '👍']))->status(),
        'who reacted' => ($answers[] = previewAsk($reader, 'GET', lessonCommentsPath($page, $comment, '/reactions')))->status(),
        'search' => $search->isOk() ? count($search->json('data')) : $search->status(),
        'page' => $show->json('props.comments') === null ? null : array_intersect_key($show->json('props.comments'), ['state' => 0, 'count' => 0]),
        'api' => $api->json('data.comments') === null ? null : array_intersect_key($api->json('data.comments'), ['state' => 0, 'count' => 0]),
        'canComment' => $show->json('props.permissions.canComment'),
    ];
    if ($list->status() !== 200) {
        foreach ($answers as $answer) {
            expect($answer->getContent())->not->toContain(LESSON_COMMENT_SECRET);
        }
        expect($show->json('props.comments.items') ?? [])->toBe([])
            ->and($show->json('props.unseenNotifications'))->toBe([]);
    }

    return $seen;
}

const LESSON_COMMENTS_CLOSED = ['list' => 403, 'write' => 403, 'react' => 403, 'who reacted' => 403, 'search' => 0, 'page' => ['state' => 'after_quiz', 'count' => 2], 'api' => ['state' => 'after_quiz', 'count' => 2], 'canComment' => false];
const LESSON_COMMENTS_OPEN = ['list' => 200, 'write' => 201, 'react' => 200, 'who reacted' => 200, 'search' => 2, 'page' => ['state' => 'open', 'count' => 2], 'api' => ['state' => 'open', 'count' => 2], 'canComment' => true];

test('before the quiz, a member reads how many comments there are, and nothing else', function () {
    expect(lessonCommentsAsSeenBy($this->c['member'], $this->quizLesson))->toBe(LESSON_COMMENTS_CLOSED);
    previewAsk($this->c['member'], 'POST', lessonCommentsPath($this->quizLesson), ['body' => 'Hello'])
        ->assertForbidden()->assertJsonPath('category', 'business')->assertJsonPath('message', 'Answer the quiz first. The comments can give its answers away.');
});

test('one attempt opens the comments, also when the member did not pass', function (bool $passes) {
    $this->quizLesson->quiz->delete();
    app(SavesQuizzes::class)->save($this->c['admin'], $this->quizLesson, ['pass_mark' => 100, 'questions' => [['kind' => 'single', 'prompt' => 'Two?', 'choices' => [['label' => '1', 'correct' => false], ['label' => '2', 'correct' => true]]]]]);
    $quiz = Quiz::query()->where('page_id', $this->quizLesson->id)->with('questions.choices')->firstOrFail();
    expect(lessonCommentsAsSeenBy($this->c['member'], $this->quizLesson))->toBe(LESSON_COMMENTS_CLOSED);

    $question = $quiz->questions->firstOrFail();
    app(AttemptsQuizzes::class)->attempt(User::query()->findOrFail($this->c['member']->id), $quiz, ['answers' => [['question' => $question->cuid, 'choices' => [$question->choices->firstWhere('is_correct', $passes)->cuid]]]]);

    expect(lessonCommentsAsSeenBy($this->c['member'], $this->quizLesson))->toBe(LESSON_COMMENTS_OPEN);
    // The attempt of one member opens nothing for another one
    $other = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($other, ['role' => 'member']);
    previewAsk($other, 'GET', lessonCommentsPath($this->quizLesson))->assertForbidden();
})->with(['a pass' => [true], 'no pass' => [false]]);

test('the people who manage the lessons read the comments without the quiz', function (string $who) {
    expect(lessonCommentsAsSeenBy($this->c[$who], $this->quizLesson))->toBe(LESSON_COMMENTS_OPEN);
})->with(['owner', 'admin', 'moderator']);

test('a moderator who cannot delete the content of others manages the lessons, so reads the comments without the quiz', function () {
    DB::table('communities')->where('id', $this->c['community']->id)->update(['moderator_permissions' => json_encode(['delete_content' => false])]);

    expect(lessonCommentsAsSeenBy($this->c['moderator'], $this->quizLesson))->toBe(LESSON_COMMENTS_OPEN);
});

test('a quiz that gives no grade keeps nothing closed', function () {
    $this->quizLesson->quiz->update(['pass_mark' => 0]);

    expect(lessonCommentsAsSeenBy($this->c['member'], $this->quizLesson))->toBe(LESSON_COMMENTS_OPEN);
});

test('the comments follow each change of the quiz', function () {
    $save = fn (int $passMark, string $prompt) => app(SavesQuizzes::class)->save($this->c['admin'], $this->quizLesson, ['pass_mark' => $passMark, 'questions' => [['kind' => 'single', 'prompt' => $prompt, 'choices' => [['label' => '1', 'correct' => false], ['label' => '2', 'correct' => true]]]]]);
    $list = fn (): int => previewAsk($this->c['member'], 'GET', lessonCommentsPath($this->quizLesson))->status();
    $save(80, 'One?');
    lessonQuizAnswered($this->quizLesson, $this->c['member']);
    expect($list())->toBe(200);
    $mine = lessonComment($this->c['member'], $this->quizLesson, 'Mine');

    // A new pass mark alone keeps the results; other questions delete them, and the member does not even change their own comment
    $save(50, 'One?');
    expect($list())->toBe(200);
    $save(50, 'Another one?');
    expect($list())->toBe(403);
    previewAsk($this->c['member'], 'PATCH', lessonCommentsPath($this->quizLesson, $mine), ['body' => 'Changed'])->assertForbidden();
    previewAsk($this->c['member'], 'DELETE', lessonCommentsPath($this->quizLesson, $mine))->assertForbidden();
    expect(User::query()->findOrFail($this->c['member']->id)->can('update', $mine->fresh()))->toBeFalse();

    $save(0, 'Another one?');
    expect($list())->toBe(200);
    $save(70, 'Another one?');
    expect($list())->toBe(403);
    app(DeletesQuizzes::class)->delete($this->c['admin'], Quiz::query()->where('page_id', $this->quizLesson->id)->firstOrFail());
    expect($list())->toBe(200);
});

test('a lesson that gets a quiz closes its comments for the members who read them before', function () {
    lessonComment($this->c['member'], $this->lesson, 'A '.LESSON_COMMENT_SECRET);
    expect(lessonCommentsAsSeenBy($this->c['member'], $this->lesson)['list'])->toBe(200);

    lessonQuiz($this->lesson);

    expect(lessonCommentsAsSeenBy($this->c['member'], $this->lesson)['page'])->toMatchArray(['state' => 'after_quiz'])
        ->and(lessonCommentsAsSeenBy($this->c['member'], $this->lesson)['list'])->toBe(403);
});

test('the people who did not answer the quiz cost no query each', function () {
    $people = User::factory()->withUserProfile()->count(4)->create();
    $people->each(fn (User $user) => $this->c['community']->users()->attach($user, ['role' => 'member']));
    $pages = [$this->quizLesson, Page::factory()->inSpace($this->spaces['course'])->create(), Page::factory()->inSpace($this->spaces['course'])->create()];
    lessonQuiz($pages[1]);
    lessonQuiz($pages[2]);
    $queriesOf = function (int $persons, int $lessons) use ($people, $pages): int {
        $read = Page::query()->with('space.community')->findMany(array_map(fn (Page $page): int => $page->id, array_slice($pages, 0, $lessons)));
        $pairs = User::query()->with(['communities', 'accessGroups'])->findMany($people->take($persons)->modelKeys())->crossJoin($read)->all();
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(LessonCommentAccess::closedAmong(array_values($pairs)))->toHaveCount($persons * $lessons);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($queriesOf(4, 3))->toBe($queriesOf(1, 1));
});

test('the right to manage the lessons is asked once for a person and a space, whatever the number of lessons (#123)', function () {
    $lessons = [$this->quizLesson];
    foreach (range(1, 4) as $_) {
        lessonQuiz($lessons[] = Page::factory()->inSpace($this->spaces['course'])->create());
    }
    lessonQuiz($this->page);
    $pages = Page::query()->with('space.community')->findMany([...array_column($lessons, 'id'), $this->page->id]);
    $asked = [];
    Gate::after(function (User $user, string $ability, ?bool $result, array $arguments) use (&$asked) {
        if ($ability === 'managePages') {
            $asked[] = $user->id.':'.$arguments[0]->id;
        }
    });

    $closed = LessonCommentAccess::closedAmong(User::query()->with('communities')->findMany([$this->c['member']->id, $this->c['moderator']->id])->crossJoin($pages)->all());

    // Each lesson keeps its own answer: closed for the member, open for the moderator
    expect($closed)->toHaveCount(6)
        ->and($asked)->toHaveCount(4)->toBe(array_values(array_unique($asked)));
});

test('in a public course, a person who is not a member learns nothing of the comments of a graded lesson', function (?string $reader, int $status) {
    $this->comment = lessonComment($this->c['owner'], $this->publicQuizLesson, 'The answer is '.LESSON_COMMENT_SECRET);
    // The result of a person who left the community stays, and opens nothing
    lessonQuizAnswered($this->publicQuizLesson, $this->c['outsider']);

    expect(lessonCommentsAsSeenBy($reader === null ? null : $this->c[$reader], $this->publicQuizLesson))
        ->toBe(['list' => $status, 'write' => $status, 'react' => $status, 'who reacted' => $status, 'search' => $status, 'page' => null, 'api' => null, 'canComment' => false]);
})->with(['a visitor' => [null, 401], 'an outsider' => ['outsider', 403]]);

test('the rule asks a fixed number of queries for any number of people and lessons, and gives each pair its own answer', function () {
    $people = User::factory()->withUserProfile()->count(4)->create();
    $people->each(fn (User $user) => $this->c['community']->users()->attach($user, ['role' => 'member']));
    $second = Page::factory()->inSpace($this->spaces['course'])->create();
    lessonQuiz($second);
    lessonQuizAnswered($this->quizLesson, $people[0]);
    lessonQuizAnswered($second, $people[1]);
    $pages = Page::query()->with('space.community')->findMany([$this->lesson->id, $this->quizLesson->id, $second->id])->keyBy('id');
    $pairs = [];
    foreach (User::query()->with('communities')->findMany($people->modelKeys()) as $user) {
        foreach ($pages as $page) {
            $pairs[] = [$user, $page];
        }
    }
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries) {
        $queries += preg_match('/from "(quizzes|quiz_results)"/', $query->sql);
    });

    $closed = LessonCommentAccess::closedAmong($pairs);

    $key = fn (int $person, Page $page): string => LessonCommentAccess::key($people[$person]->id, $page->id);
    expect($queries)->toBe(2)
        ->and(array_keys($closed))->toEqualCanonicalizing([$key(0, $second), $key(1, $this->quizLesson), $key(2, $this->quizLesson), $key(2, $second), $key(3, $this->quizLesson), $key(3, $second)]);
    foreach ($pairs as [$user, $page]) {
        expect(LessonCommentAccess::isOpenFor($user, $page))->toBe(! isset($closed[LessonCommentAccess::key($user->id, $page->id)]))
            ->and($user->can('viewComments', $page))->toBe(! isset($closed[LessonCommentAccess::key($user->id, $page->id)]));
    }
});

test('a new comment reads the switches and the quiz inside shared locks, the space before the page', function () {
    lessonQuizAnswered($this->quizLesson, $this->c['member']);
    $steps = [];
    DB::listen(function (QueryExecuted $query) use (&$steps) {
        $sql = strtolower($query->sql);
        foreach (['space' => '/from "spaces" where .* for share$/', 'page' => '/from "pages" where .* for share$/', 'quiz' => '/from "quiz_results"/', 'comment' => '/^insert into "comments"/'] as $step => $pattern) {
            if (preg_match($pattern, $sql) === 1) {
                $steps[] = $step;
            }
        }
    });

    lessonComment($this->c['member'], $this->quizLesson, 'Mine');

    // What comes after the comment is its message to the author
    $written = (int) array_search('comment', $steps, true);
    expect(array_slice($steps, max(0, $written - 3), 4))->toBe(['space', 'page', 'quiz', 'comment']);
});

test('a person who tries a free lesson gets no word and no number of its comments', function () {
    freePreviewSetUp($this);
    $comment = lessonComment($this->insider, $this->lesson, 'A '.PREVIEW_SECRET);

    foreach ([['GET', previewUrl($this->lesson)], ['GET', previewPath($this->lesson)], ['GET', lessonCommentsPath($this->lesson)], ['POST', lessonCommentsPath($this->lesson)], ['POST', lessonCommentsPath($this->lesson, $comment, '/reactions')], ['GET', lessonCommentsPath($this->lesson, $comment, '/reactions')], ['PATCH', lessonCommentsPath($this->lesson, $comment)]] as $index => [$method, $url]) {
        $answer = previewAsk($this->c['member'], $method, $url, ['body' => 'Hello', 'emoji' => '👍']);
        expect($answer->status())->toBe($index < 2 ? 200 : 403)
            ->and($answer->getContent())->not->toContain(PREVIEW_SECRET)
            ->and($answer->json('props.comments') ?? $answer->json('data.comments'))->toBeNull()
            ->and((string) $answer->getContent())->not->toContain('"comments"');
    }
    expect($this->c['member']->can('view', $this->lesson))->toBeTrue()
        ->and($this->c['member']->can('viewComments', $this->lesson))->toBeFalse()
        ->and($this->c['member']->can('view', $comment))->toBeFalse()
        ->and(LessonComments::summary($this->c['member'], $this->lesson))->toBeNull();
    // The control: a reader of the course
    expect(previewAsk($this->insider, 'GET', previewUrl($this->lesson))->json('props.comments.count'))->toBe(1);
});
