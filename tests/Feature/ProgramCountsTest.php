<?php

use App\ApiRoutes;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ProgramPaths;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * The numbers of a program (#1862): the stages, the required steps and their time. One class makes them, and a list and the
 * page of a program always say the same.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->c['community']->id]);
    $this->space = fn (KnowiiSpaceVisibility $visibility): Space => Space::factory()->inGroup($this->group)->create(['type' => 'pages', 'visibility' => $visibility]);
    $this->program = Program::factory()->published()->create(['community_id' => $this->c['community']->id]);
});

/**
 * Adds a stage to the program, with these steps. `open` and `closed` are pages, `gone` is a page that was deleted, `link` is
 * a web address
 *
 * @param  list<array{string, int|null, bool}>  $steps  What the step points at, its minutes, whether it is required
 */
function programStageWith(Program $program, array $steps): void
{
    $stage = ProgramStage::factory()->ofProgram($program)->create(['position' => $program->stages()->count()]);
    foreach ($steps as $position => [$target, $minutes, $required]) {
        $factory = ProgramStep::factory()->inStage($stage);
        if ($target !== 'link') {
            $space = (test()->space)($target === 'closed' ? KnowiiSpaceVisibility::Groups : KnowiiSpaceVisibility::Members);
            $factory = $factory->toPage($target === 'gone' ? null : Page::factory()->inSpace($space)->create());
        }
        $factory->create(['position' => $position, 'minutes' => $minutes, 'required' => $required]);
    }
}

/**
 * The numbers of the program, from the list and from the program itself
 *
 * @return array{array<string, int|null>, array<string, int|null>}
 */
function programCountsFor(string $role): array
{
    Sanctum::actingAs(User::findOrFail(test()->c[$role]->id), ['*']);
    $list = ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, [ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid]);

    return [test()->getJson($list)->assertOk()->json('data.0.counts'), test()->getJson($list.'/'.test()->program->cuid)->assertOk()->json('data.counts')];
}

test('a list and a program give the same numbers, for a member and for a person who writes the programs', function (array $stages, array $expected, ?int $shownStages = null) {
    foreach ($stages as $steps) {
        programStageWith($this->program, $steps);
    }

    foreach (['member', 'owner'] as $role) {
        [$list, $page] = programCountsFor($role);
        $closed = $role === 'owner' ? 0 : $expected['closed'];
        expect($page)->toBe([...$expected, 'stages' => $role === 'owner' ? $expected['stages'] : $shownStages ?? $expected['stages'], 'closed' => $closed]);
        unset($page['closed']);
        expect($list)->toBe($page);
    }
})->with([
    'no stage' => [[], ['stages' => 0, 'steps' => 0, 'minutes' => null, 'closed' => 0]],
    'a stage without a step' => [[[]], ['stages' => 1, 'steps' => 0, 'minutes' => null, 'closed' => 0]],
    'the time of the required steps' => [[[['open', 10, true], ['link', 25, true]]], ['stages' => 1, 'steps' => 2, 'minutes' => 35, 'closed' => 0]],
    'one required step without a time: no total' => [[[['open', 10, true], ['link', null, true]]], ['stages' => 1, 'steps' => 2, 'minutes' => null, 'closed' => 0]],
    'an optional step is in no number' => [[[['open', 10, true], ['closed', 60, false], ['link', null, false]]], ['stages' => 1, 'steps' => 1, 'minutes' => 10, 'closed' => 0]],
    'optional steps only' => [[[['open', 10, false]]], ['stages' => 1, 'steps' => 0, 'minutes' => null, 'closed' => 0]],
    'a step that lost its target is in no number' => [[[['open', 10, true], ['gone', 60, true], ['gone', null, true]]], ['stages' => 1, 'steps' => 1, 'minutes' => 10, 'closed' => 0]],
    'several stages, one with a lost step only' => [[[['open', 10, true]], [['gone', 5, true]], [['open', 5, true], ['link', 5, true]]], ['stages' => 3, 'steps' => 3, 'minutes' => 20, 'closed' => 0], 2],
    'a closed step counts, with its time' => [[[['open', 10, true], ['closed', 20, true], ['closed', 30, true]]], ['stages' => 1, 'steps' => 3, 'minutes' => 60, 'closed' => 2]],
]);

test('the numbers of a list take two queries, for each number of programs', function () {
    foreach ([1, 12] as $total) {
        while (Program::query()->count() < $total) {
            programStageWith(Program::factory()->published()->create(['community_id' => $this->c['community']->id]), [['open', 10, true], ['link', 5, true]]);
        }
        $programs = Program::query()->get();
        DB::flushQueryLog();
        DB::enableQueryLog();
        ProgramPaths::counts($this->c['member'], $programs);
        DB::disableQueryLog();
        expect(DB::getQueryLog())->toHaveCount(2);
    }

    // Each program has its own numbers
    expect($programs->sortBy('id')->map(fn (Program $program) => $program->counts->steps)->values()->all())->toBe([0, ...array_fill(0, 11, 2)]);
});
