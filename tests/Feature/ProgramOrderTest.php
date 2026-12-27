<?php

use App\Actions\Programs\ReorderPrograms;
use App\ApiRoutes;
use App\Contracts\Programs\ReordersPrograms;
use App\Enums\KnowiiCommunityVisibility;
use App\Events\Programs\ProgramsChanged;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The order of the catalog (#1868, design 6.1): the managers put every program that is not archived in its place, in one request.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    $make = fn (string $title, string $state, int $position): Program => ($state === 'draft' ? Program::factory() : Program::factory()->{$state}())->create(['community_id' => $this->community->id, 'title' => $title, 'position' => $position]);
    [$this->notes, $this->old, $this->draft, $this->letters] = [$make('Notes', 'published', 0), $make('Old', 'archived', 1), $make('Draft', 'draft', 2), $make('Letters', 'published', 3)];
});

/**
 * @param  mixed  $programs
 */
function orderCall($programs, string $role = 'owner'): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs(User::findOrFail(test()->c[$role]->id), ['*']);

    return test()->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS_REORDER, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid]), ['programs' => $programs]);
}

/**
 * The titles in the stored order
 *
 * @return list<string>
 */
function storedOrder(): array
{
    return test()->community->programs()->orderBy('position')->orderBy('id')->pluck('title')->all();
}

test('the people who write the programs change the order, and an archived one stands after the others', function (string $role) {
    $before = $this->notes->fresh();
    orderCall([$this->letters->cuid, $this->draft->cuid, $this->notes->cuid], $role)->assertOk()->assertJsonPath('data', null);

    expect(storedOrder())->toBe(['Letters', 'Draft', 'Notes', 'Old'])
        ->and($this->community->programs()->orderBy('position')->pluck('position')->all())->toBe([0, 1, 2, 3])
        // The order is not a part of the program: nobody loses what they write in the editor
        ->and($this->notes->fresh()->version)->toBe($before->version)
        ->and($this->notes->fresh()->updated_at->equalTo($before->updated_at))->toBeTrue();
})->with(['owner', 'admin', 'moderator']);

test('a list that is not every program that is not archived, exactly once, changes nothing', function (Closure $programs, int $status = 422, string $place = 'programs') {
    expect(array_keys(orderCall($programs->call($this))->assertStatus($status)->json('errors')))->toContain($place);
    expect(storedOrder())->toBe(['Notes', 'Old', 'Draft', 'Letters']);
})->with([
    'without a draft' => [fn () => [$this->letters->cuid, $this->notes->cuid]],
    'with an archived one' => [fn () => [$this->letters->cuid, $this->notes->cuid, $this->draft->cuid, $this->old->cuid]],
    'one of them is archived' => [fn () => [$this->letters->cuid, $this->notes->cuid, $this->old->cuid]],
    'one of another community' => [fn () => [$this->letters->cuid, $this->notes->cuid, Program::factory()->published()->create()->cuid]],
    'one of them twice' => [fn () => [$this->letters->cuid, $this->notes->cuid, $this->notes->cuid]],
    'nothing' => [fn () => []],
    'no list' => [fn () => 'notes', 400],
    'no texts' => [fn () => [1, 2, 3], 400, 'programs.0'],
    'more than a community holds' => [fn () => array_map(strval(...), range(1, 51)), 400],
]);

test('the order, the list of what comes next and a new publication hold the row of the community: no other request changes its programs meanwhile', function () {
    $held = function (Closure $change): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $change();
        DB::disableQueryLog();

        return array_values(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $query): bool => str_contains($query, 'from "communities"') && str_ends_with($query, ' for update')));
    };
    $url = fn (string $rest = ''): string => ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ApiRoutes::PARAM_PROGRAM => $this->old->cuid]).$rest;
    foreach ([$this->old, $this->notes] as $program) {
        ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($program)->create())->create();
    }

    expect($held(fn () => orderCall([$this->letters->cuid, $this->draft->cuid, $this->notes->cuid])->assertOk()))->toHaveCount(1)
        ->and($held(fn () => $this->patchJson($url(), ['next_programs' => [['program' => $this->notes->cuid, 'for_whom' => 'For you']]])->assertOk()))->toHaveCount(1)
        ->and($held(fn () => $this->postJson($url('/publish'))->assertOk()))->toHaveCount(1);
});

test('a refused list says what to send', function () {
    orderCall([$this->notes->cuid])->assertUnprocessable()->assertJsonPath('errors.programs', [ReorderPrograms::INCOMPLETE_LIST]);
});

test('nobody else changes the order, also with a wrong list', function () {
    orderCall([], 'member')->assertForbidden();
    orderCall([], 'outsider')->assertNotFound();
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => false]]);
    orderCall([], 'moderator')->assertForbidden();
    $personal = communityWithMembers(KnowiiCommunityVisibility::Personal);
    expect(fn () => app(ReordersPrograms::class)->reorder($personal['owner'], $personal['community'], ['programs' => []]))->toThrow(AuthorizationException::class);
});

test('the members hear of an order that they see: not of the place of a draft, and not of the same order', function () {
    Event::fake([ProgramsChanged::class]);
    orderCall([$this->notes->cuid, $this->draft->cuid, $this->letters->cuid])->assertOk();
    orderCall([$this->draft->cuid, $this->notes->cuid, $this->letters->cuid])->assertOk();
    Event::assertNotDispatched(ProgramsChanged::class);
    orderCall([$this->draft->cuid, $this->letters->cuid, $this->notes->cuid])->assertOk();
    Event::assertDispatchedTimes(ProgramsChanged::class, 1);
});
