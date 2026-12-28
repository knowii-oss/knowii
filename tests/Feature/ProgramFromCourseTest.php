<?php

use App\Actions\Programs\CreateProgramFromCourse;
use App\ApiRoutes;
use App\Constants;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Community;
use App\Models\Page;
use App\Models\Program;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\Markdown;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * "Make a program from this course" (#1865, design 6.5): a draft with one stage for each section and one step for each lesson.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->course = courseSpace(['name' => 'Better notes', 'emoji' => '🌱', 'description' => 'Ten notes in two weeks.']);
});

/**
 * @param  array<string, mixed>  $values
 */
function courseSpace(array $values = []): Space
{
    return Space::factory()->inGroup(test()->group)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Members, ...$values]);
}

/**
 * Fills the course: a title that starts with "#" is a section, every other one a lesson
 *
 * @param  list<string>  $titles
 */
function fillCourse(array $titles): void
{
    foreach ($titles as $position => $title) {
        Page::factory()->inSpace(test()->course)->create([
            'title' => ltrim($title, '#'), 'kind' => str_starts_with($title, '#') ? KnowiiPageKind::Section : KnowiiPageKind::Page, 'position' => $position, 'video_url' => null, 'body' => str_repeat('note ', 300),
        ]);
    }
}

function fromCourse(string $role = 'owner', Space|string|null $course = null, ?Community $community = null): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs(User::findOrFail(test()->c[$role]->id), ['*']);
    $course ??= test()->course;

    return test()->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM_FROM_COURSE, [ApiRoutes::PARAM_COMMUNITY => ($community ?? test()->community)->cuid, ApiRoutes::PARAM_COURSE => $course instanceof Space ? $course->cuid : $course]));
}

/**
 * The stages of the answer: the title of each one with the titles of its steps
 *
 * @return list<array{string|null, list<string>}>
 */
function stagesFrom(TestResponse $answer): array
{
    return array_map(static fn (array $stage): array => [$stage['title'], array_column($stage['steps'], 'title')], $answer->assertCreated()->json('data.stages'));
}

test('a course makes a draft: a stage for each section, a step for each lesson', function (string $role) {
    fillCourse(['#Collect', 'One idea', 'Two ideas', '#Connect', 'A link']);
    $rows = fn (): array => [DB::table('pages')->orderBy('id')->get()->all(), DB::table('spaces')->orderBy('id')->get()->all()];
    $before = $rows();

    $answer = fromCourse($role);

    expect(stagesFrom($answer))->toBe([['Collect', ['One idea', 'Two ideas']], ['Connect', ['A link']]])
        ->and($answer->json('data'))->toMatchArray(['title' => 'Better notes', 'emoji' => '🌱', 'description' => 'Ten notes in two weeks.', 'state' => 'draft', 'outcome' => null, 'counts' => ['stages' => 2, 'steps' => 3, 'minutes' => 6, 'closed' => 0]])
        // The words of the lesson stay its own: the step shows its title of now
        ->and($answer->json('data.stages.0.steps.0'))->toMatchArray(['type' => 'lesson', 'own_title' => null, 'minutes' => 2, 'required' => true])
        ->and($answer->json('data.stages.0.result'))->toBeNull()
        ->and($rows())->toEqual($before);
})->with(['owner', 'admin', 'moderator']);

test('each shape of a course gives its stages', function (array $pages, array $stages) {
    fillCourse($pages);

    expect(stagesFrom(fromCourse()))->toBe($stages);
})->with([
    'no section' => [['One', 'Two'], [[null, ['One', 'Two']]]],
    'one section' => [['#Collect', 'One'], [[null, ['One']]]],
    'lessons before the first section' => [['One', '#Collect', 'Two'], [[null, ['One']], ['Collect', ['Two']]]],
    'a section without a lesson' => [['#Collect', 'One', '#Empty', '#Connect', 'Two', '#The end'], [['Collect', ['One']], ['Connect', ['Two']]]],
    'twelve sections' => [array_merge(...array_map(fn (int $at): array => ['#Part '.$at, 'Lesson '.$at], range(1, 12))), array_map(fn (int $at): array => ['Part '.$at, ['Lesson '.$at]], range(1, 12))],
    'more than twelve sections' => [array_merge(...array_map(fn (int $at): array => ['#Part '.$at, 'Lesson '.$at], range(1, 13))), [[null, array_map(fn (int $at): string => 'Lesson '.$at, range(1, 13))]]],
    'a long title with letters of more than one byte' => [['#'.str_repeat("\u{E9}", 101), 'One', '#Collect', 'Two'], [[str_repeat("\u{E9}", 99)."\u{2026}", ['One']], ['Collect', ['Two']]]],
    'a long title of a section' => [['#'.str_repeat('a', 150), 'One', '#Collect', 'Two'], [[str_repeat('a', 99).'…', ['One']], ['Collect', ['Two']]]],
]);

test('a hundred lessons make a program, and one more is refused with the reason', function () {
    fillCourse(array_map(static fn (int $at): string => 'Lesson '.$at, range(1, Constants::MAX_STEPS_PER_PROGRAM)));
    fromCourse()->assertCreated()->assertJsonPath('data.counts.steps', 100);

    Page::factory()->inSpace($this->course)->create();
    fromCourse()->assertUnprocessable()->assertJsonPath('message', CreateProgramFromCourse::TOO_MANY_LESSONS);
    expect(Program::query()->count())->toBe(1);
});

test('a course without a lesson makes nothing', function () {
    fillCourse(['#Collect']);

    fromCourse()->assertUnprocessable()->assertJsonPath('message', CreateProgramFromCourse::NO_LESSON);
    expect(Program::query()->count())->toBe(0);
});

test('a course with a short name makes a program with a title', function () {
    $this->course->update(['name' => 'Go']);
    fillCourse(['One']);

    fromCourse()->assertCreated()->assertJsonPath('data.title', 'The course Go');
});

test('a lesson that says no time, or more than a step can have, makes a step without one', function () {
    fillCourse(['One', 'Two', 'Three', 'Four']);
    $this->course->pages()->where('title', 'Three')->update(['body' => str_repeat('a ', 290000)]);
    $video = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
    $this->course->pages()->where('title', 'Four')->update(['body' => $video, 'body_html' => Markdown::render($video)]);
    $this->course->pages()->orderBy('position')->firstOrFail()->update(['video_url' => $video]);

    expect(array_column(fromCourse()->json('data.stages.0.steps'), 'minutes'))->toBe([null, 2, null, null]);
});

test('a course that a manager cannot read, another space and a cuid of nothing give one answer', function () {
    $hidden = courseSpace(['visibility' => KnowiiSpaceVisibility::Groups]);
    $guides = courseSpace(['type' => KnowiiSpaceType::Pages]);
    foreach ([$hidden, $guides] as $space) {
        Page::factory()->inSpace($space)->create();
    }
    $elsewhere = Space::factory()->create(['type' => KnowiiSpaceType::Course]);

    foreach ([$hidden, $guides, $elsewhere, 'abcdefghijklmnopqrstuvwx'] as $course) {
        $answers[] = fromCourse('moderator', $course)->assertNotFound()->json('message');
    }
    expect(array_unique($answers))->toHaveCount(1)->and(Program::query()->count())->toBe(0);
});

test('a member who does not write the programs makes none, and learns nothing of the course', function () {
    fillCourse(['One']);
    fromCourse('member')->assertForbidden();
    fromCourse('member', 'abcdefghijklmnopqrstuvwx')->assertForbidden();
    // A community of somebody else
    fromCourse('owner', community: Community::factory()->create())->assertNotFound();

    expect(Program::query()->count())->toBe(0);
});
