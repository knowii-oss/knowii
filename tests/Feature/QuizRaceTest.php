<?php

use App\Contracts\Pages\DeletesPages;
use App\Contracts\Quizzes\AttemptsQuizzes;
use App\Contracts\Quizzes\DeletesQuizzes;
use App\Contracts\Quizzes\SavesQuizzes;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiSpaceType;
use App\Models\Community;
use App\Models\LessonProgress;
use App\Models\Page;
use App\Models\Quiz;
use App\Models\QuizResult;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/*
 * The answers of a member and a change of the quiz at the same moment (#1335, ADR 0038): an attempt counts for the questions that it
 * answers. Each test has two real connections.
 */

/**
 * @return array{pass_mark: int, questions: list<array<string, mixed>>}
 */
function quizOfOneQuestion(string $prompt): array
{
    return ['pass_mark' => 100, 'questions' => [['kind' => 'single', 'prompt' => $prompt, 'choices' => [['label' => 'Yes', 'correct' => true], ['label' => 'No', 'correct' => false]]]]];
}

/**
 * A lesson with a quiz, its manager, and the answers as the page of the manager has them (right ones, or wrong ones), outside of the
 * transaction of the test
 *
 * @param  Closure(User, Page, Closure(): QuizResult): void  $test
 */
function quizRace(Closure $test, bool $isRight = true): void
{
    withoutTestTransaction(function () use ($test, $isRight): void {
        $owner = User::factory()->withUserProfile()->create();
        $community = Community::factory()->create(['owner_id' => $owner->id, 'visibility' => KnowiiCommunityVisibility::Private]);
        $course = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['type' => KnowiiSpaceType::Course]);
        $lesson = Page::factory()->inSpace($course)->create();
        $quiz = app(SavesQuizzes::class)->save($owner, $lesson, quizOfOneQuestion('Before?'));
        $question = $quiz->questions->firstOrFail();
        $answers = ['answers' => [['question' => $question->cuid, 'choices' => [$question->choices->where('is_correct', $isRight)->firstOrFail()->cuid]]]];
        // The request read the quiz with its questions before the other change. A query of its own: a model stays on its connection
        $test($owner, $lesson, fn (): QuizResult => app(AttemptsQuizzes::class)->attempt(
            User::query()->findOrFail($owner->id), Quiz::query()->with(['questions.choices', 'page.space'])->findOrFail($quiz->id), $answers,
        ));
    });
}

/**
 * The words of the refusal, or the name of the error, or `done`
 */
function quizRaceAnswer(Closure $act): string
{
    try {
        $act();
    } catch (ValidationException $e) {
        return $e->getMessage();
    } catch (ModelNotFoundException) {
        return 'not found';
    }

    return 'done';
}

const QUIZ_RACE_LESSON = '/from "pages" .* for share$/';

test('answers that wait for new questions are refused, and nothing is stored', function () {
    quizRace(function (User $owner, Page $lesson, Closure $attempt): void {
        $answer = changesAtTheSameMoment(
            fn () => app(SavesQuizzes::class)->save($owner, $lesson, quizOfOneQuestion('After?')),
            fn (): string => quizRaceAnswer($attempt),
            QUIZ_RACE_LESSON,
        );

        expect($answer)->toBe('This question is not part of the quiz.')
            ->and(QuizResult::query()->count())->toBe(0)
            ->and(LessonProgress::query()->count())->toBe(0);
    });
});

test('answers that wait for a new pass mark count with it', function () {
    quizRace(function (User $owner, Page $lesson, Closure $attempt): void {
        $answer = changesAtTheSameMoment(
            fn () => DB::table('pages')->where('id', $lesson->id)->update(['title' => 'New']) && Quiz::query()->update(['pass_mark' => 0]),
            fn (): string => quizRaceAnswer($attempt),
            QUIZ_RACE_LESSON,
        );

        // Wrong answers: they pass with the new mark of 0 only, not with the one that the request read
        expect($answer)->toBe('done')->and(QuizResult::query()->sole()->passed_at)->not->toBeNull();
    }, isRight: false);
});

test('answers that wait for the end of the quiz find none', function () {
    quizRace(function (User $owner, Page $lesson, Closure $attempt): void {
        $answer = changesAtTheSameMoment(
            fn () => app(DeletesQuizzes::class)->delete($owner, Quiz::query()->sole()),
            fn (): string => quizRaceAnswer($attempt),
            QUIZ_RACE_LESSON,
        );

        expect($answer)->toBe('not found')->and(QuizResult::query()->count())->toBe(0);
    });
});

test('new questions and the end of the quiz wait for the answers that came first', function (string $change) {
    quizRace(function (User $owner, Page $lesson, Closure $attempt) use ($change): void {
        changesAtTheSameMoment(
            $attempt,
            fn () => $change === 'save'
                ? app(SavesQuizzes::class)->save(User::query()->findOrFail($owner->id), Page::query()->findOrFail($lesson->id), quizOfOneQuestion('After?'))
                : app(DeletesQuizzes::class)->delete(User::query()->findOrFail($owner->id), Quiz::query()->sole()),
            '/from "pages" .* for no key update$/',
        );

        // The results are about the questions of before: they go with them
        expect(QuizResult::query()->count())->toBe(0);
    });
})->with(['save', 'delete']);

test('the first answers of one person at the same moment, in two tabs, both count', function () {
    quizRace(function (User $owner, Page $lesson, Closure $attempt): void {
        $second = changesAtTheSameMoment($attempt, $attempt, '/^insert into "quiz_results"/');

        expect($second->attempts)->toBe(2)->and(QuizResult::query()->sole()->attempts)->toBe(2);
    });
});

test('later answers of one person at the same moment, in two tabs, both count', function () {
    quizRace(function (User $owner, Page $lesson, Closure $attempt): void {
        $attempt();
        $third = changesAtTheSameMoment($attempt, $attempt, '/from "quiz_results" .* for update$/');

        expect($third->attempts)->toBe(3)->and(QuizResult::query()->sole()->attempts)->toBe(3);
    });
});

test('a save of the quiz that waits for the end of its lesson finds none', function () {
    quizRace(function (User $owner, Page $lesson): void {
        // The request read the lesson before
        $waiting = Page::query()->findOrFail($lesson->id);
        $answer = changesAtTheSameMoment(
            fn () => app(DeletesPages::class)->delete($owner, $lesson),
            fn (): string => quizRaceAnswer(fn () => app(SavesQuizzes::class)->save(User::query()->findOrFail($owner->id), $waiting, quizOfOneQuestion('After?'))),
            '/from "pages" .* for no key update$/',
        );

        expect($answer)->toBe('not found');
    });
});

test('answers that the database ends with a deadlock go again', function () {
    quizRace(function (User $owner, Page $lesson, Closure $attempt): void {
        $ended = deadlockOnce('insert into "quiz_results"');

        expect($attempt()->attempts)->toBe(1)->and($ended)->toHaveCount(1)->and(QuizResult::query()->count())->toBe(1);
    });
});
