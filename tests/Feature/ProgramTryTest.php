<?php

use App\Actions\Programs\MarkProgramSteps;
use App\ApiRoutes;
use App\Contracts\Pages\TracksLessonProgress;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\Event;
use App\Models\LessonProgress;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramMark;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\StartedProgram;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The person who tries a program (#1881, ADR 0086, design free-preview.md, rules 16 to 18): a member whom its door does not let
 * in marks the free lessons and pages, without a start. The path: a free lesson, a page of the members, a closed lesson, an
 * event of the members, a web address, a whole course of the members.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->gold = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Goldfinch']);
    $group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $space = fn (KnowiiSpaceType $type, KnowiiSpaceVisibility $visibility): Space => Space::factory()->inGroup($group)->create(['type' => $type, 'visibility' => $visibility]);
    $this->course = $space(KnowiiSpaceType::Course, KnowiiSpaceVisibility::Groups);
    $this->course->accessGroups()->attach($this->gold);
    $open = $space(KnowiiSpaceType::Course, KnowiiSpaceVisibility::Members);
    Page::factory()->inSpace($open)->create();
    $live = $space(KnowiiSpaceType::Events, KnowiiSpaceVisibility::Members);

    $this->program = Program::factory()->published()->forGroups($this->gold)->create(['community_id' => $this->community->id]);
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create(['result' => 'Ten notes']);
    $step = fn (): object => ProgramStep::factory()->inStage($this->stage);
    $at = fn (int $position): array => ['position' => $position, 'created_at' => now()->subDay()];
    $this->steps = [
        'free lesson' => $step()->toPage(Page::factory()->inSpace($this->course)->create())->create($at(0)),
        'open page' => $step()->toPage(Page::factory()->inSpace($space(KnowiiSpaceType::Pages, KnowiiSpaceVisibility::Members))->create())->create($at(1)),
        'closed lesson' => $step()->toPage(Page::factory()->inSpace($this->course)->create())->create($at(2)),
        'event' => $step()->to(KnowiiProgramStepKind::Event, Event::factory()->inSpace($live)->create(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]))->create($at(3)),
        'web address' => $step()->create($at(4)),
        'course' => $step()->to(KnowiiProgramStepKind::Space, $open)->create($at(5)),
    ];
    tryFree('free lesson', true);
});

function tryFree(string $step, bool $isFree): void
{
    Page::query()->toBase()->where('id', test()->steps[$step]->page_id)->update(['free_preview' => $isFree]);
}

/**
 * @param  list<string>  $abilities
 */
function tryCall(string $method, string $rest = '', array $abilities = ['*'], string $role = 'member'): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs(User::findOrFail(test()->c[$role]->id), $abilities);

    return test()->json($method, ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_PROGRAM => test()->program->cuid]).$rest);
}

function tryMark(string $step, string $method = 'PUT'): TestResponse
{
    return tryCall($method, '/steps/'.test()->steps[$step]->cuid.'/mark');
}

/**
 * The names of the steps that are done, as the answer gives them
 *
 * @return list<string>
 */
function tryDone(TestResponse $answer): array
{
    $done = array_column($answer->json('data.stages.0.steps'), 'done', 'cuid');

    return array_keys(array_filter(test()->steps, static fn (ProgramStep $step): bool => $done[$step->cuid] === true));
}

test('a person who tries marks a free lesson and an open page, and has no start', function (string $step, string $table) {
    $answer = tryMark($step)->assertOk();

    expect(tryDone($answer))->toBe([$step])
        ->and($answer->json('data.way_in'))->not->toBeNull()
        ->and($answer->json('data.progress.started_at'))->toBeNull()
        ->and([LessonProgress::query()->count(), ProgramMark::query()->count()])->toBe($table === 'lessons' ? [1, 0] : [0, 1])
        ->and(ProgramEnrolment::query()->count())->toBe(0);

    // Again: nothing changes
    expect(tryDone(tryMark($step)->assertOk()))->toBe([$step]);
    expect(tryDone(tryMark($step, 'DELETE')->assertOk()))->toBe([]);
})->with([['free lesson', 'lessons'], ['open page', 'marks']]);

test('a person who tries marks nothing else', function (string $step, string $message) {
    tryMark($step)->assertForbidden()->assertJsonPath('message', $message);

    expect([LessonProgress::query()->count(), ProgramMark::query()->count(), ProgramEnrolment::query()->count()])->toBe([0, 0, 0]);
})->with([
    ['closed lesson', MarkProgramSteps::CLOSED],
    ['event', MarkProgramSteps::NOT_TO_TRY],
    ['web address', MarkProgramSteps::NOT_TO_TRY],
    ['course', MarkProgramSteps::NOT_TO_TRY],
]);

test('the start, "I know this already" and "I have the result" stay behind the door', function (string $rest) {
    tryCall('PUT', str_replace('{stage}', $this->stage->cuid, $rest))->assertForbidden();

    expect([LessonProgress::query()->count(), ProgramMark::query()->count(), ProgramEnrolment::query()->count()])->toBe([0, 0, 0]);
})->with(['/enrolment', '/stages/{stage}/marks', '/stages/{stage}/result']);

test('without a start, only a person who tries marks a step', function (string $case) {
    match ($case) {
        'in the group' => $this->gold->members()->attach($this->c['member']),
        'every member' => $this->program->update(['door' => 'members']),
        'archived' => $this->program->update(['state' => 'archived']),
        'a manager' => null,
    };
    $role = $case === 'a manager' ? 'owner' : 'member';
    foreach (['/steps/'.$this->steps['free lesson']->cuid.'/mark', '/stages/'.$this->stage->cuid.'/marks', '/stages/'.$this->stage->cuid.'/result'] as $rest) {
        tryCall('PUT', $rest, role: $role)->assertUnprocessable()->assertJsonPath('message', StartedProgram::START_FIRST);
    }

    expect([LessonProgress::query()->count(), ProgramMark::query()->count()])->toBe([0, 0]);
})->with(['in the group', 'every member', 'archived', 'a manager']);

test('a person who started marks every kind of step, also after they left the group', function () {
    $this->gold->members()->attach($this->c['member']);
    tryCall('PUT', '/enrolment')->assertOk();
    $this->gold->members()->detach($this->c['member']);

    foreach (['event', 'web address'] as $step) {
        tryMark($step)->assertOk();
    }
    tryMark('closed lesson')->assertForbidden()->assertJsonPath('message', MarkProgramSteps::CLOSED);
});

test('a closed step says that it is closed, whatever its kind', function () {
    Space::query()->whereKey($this->steps['event']->event->space_id)->update(['visibility' => KnowiiSpaceVisibility::Groups]);

    tryMark('event')->assertForbidden()->assertJsonPath('message', MarkProgramSteps::CLOSED);
});

test('a person outside the community gets the answer of an unknown program', function () {
    $this->c['stranger'] = User::factory()->create();

    tryCall('PUT', '/steps/'.$this->steps['free lesson']->cuid.'/mark', role: 'stranger')->assertNotFound();
    expect(LessonProgress::query()->count())->toBe(0);
});

test('a token marks a free lesson with the ability to read pages only', function () {
    $rest = '/steps/'.$this->steps['free lesson']->cuid.'/mark';

    tryCall('PUT', $rest, ['programs:read'])->assertForbidden();
    expect(LessonProgress::query()->count())->toBe(0);
    tryCall('PUT', $rest, ['programs:read', 'pages:read'])->assertOk();
});

test('what the person did counts when they get the access and start', function () {
    tryMark('free lesson')->assertOk();
    tryMark('open page')->assertOk();
    // A lesson that was done on its own page counts too, and the group opens the closed one
    $this->gold->members()->attach($this->c['member']);
    app(TracksLessonProgress::class)->complete($this->c['member']->fresh(), $this->steps['closed lesson']->page);

    $answer = tryCall('PUT', '/enrolment')->assertOk();
    expect(tryDone($answer))->toBe(['free lesson', 'open page', 'closed lesson'])
        ->and($answer->json('data.progress.done'))->toBe(3)
        ->and($answer->json('data.progress.started_at'))->not->toBeNull()
        ->and($answer->json('data.way_in'))->toBeNull();
});

test('the mark stays when the lesson is closed again, and the person takes it back', function () {
    tryMark('free lesson')->assertOk();
    tryFree('free lesson', false);

    expect(tryDone(tryCall('GET')->assertOk()))->toBe(['free lesson']);
    tryMark('free lesson')->assertForbidden();
    expect(tryDone(tryMark('free lesson', 'DELETE')->assertOk()))->toBe([]);
});

test('an open lesson or page says whether only its free preview opens it', function (string $role, bool $isFree) {
    $steps = array_combine(array_keys($this->steps), tryCall('GET', role: $role)->assertOk()->json('data.stages.0.steps'));

    expect($steps['free lesson'])->toHaveKey('free_preview', $isFree)
        ->and($steps['open page'])->toHaveKey('free_preview', false);
    foreach (['event', 'web address', 'course', ...($role === 'member' ? ['closed lesson'] : [])] as $other) {
        expect($steps[$other])->not->toHaveKey('free_preview');
    }
})->with([['member', true], ['owner', false]]);

test('a token without the ability to read pages does not learn how a step is open', function () {
    expect(tryCall('GET', abilities: ['programs:read'])->assertOk()->content())->not->toContain('free_preview');
});
