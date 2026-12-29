<?php

use App\ApiRoutes;
use App\Enums\KnowiiProgramState;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * The programs of a community whose plan has none (#1910, ADR 0090): a new one, more steps than before and a publication need the
 * plan. Everything that exists goes on: people read, start and follow a program, and the managers correct it. Acorn has no feature,
 * and Birch is the smallest plan with programs.
 */

beforeEach(function () {
    $this->withoutVite();
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    $group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->course = Space::factory()->inGroup($group)->create(['type' => KnowiiSpaceType::Course, 'visibility' => KnowiiSpaceVisibility::Members]);
    $this->pages = Page::factory()->count(3)->inSpace($this->course)->create();
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id, 'title' => 'Notes that work']);
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create();
    $this->steps = $this->pages->take(2)->map(fn (Page $page, int $at) => ProgramStep::factory()->inStage($this->stage)->toPage($page)->create(['position' => $at]));

    plansConfigured();
    DB::table('communities')->update(['plan_key' => 'acorn']);
});

/**
 * A call of the API for the programs of the community, or for one of them
 *
 * @param  array<string, mixed>  $body
 */
function programPlanCall(string $method, ?Program $program, string $rest = '', array $body = [], string $role = 'owner'): TestResponse
{
    app('auth')->forgetGuards();
    $list = '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid]);

    return test()->actingAs(User::query()->findOrFail(test()->c[$role]->id), 'web')->json($method, $list.($program === null ? '' : '/'.$program->cuid).$rest, $body);
}

/**
 * The stored steps of the program
 *
 * @return Builder<ProgramStep>
 */
function programPlanSteps(): Builder
{
    return ProgramStep::query()->where('program_id', test()->program->id);
}

/**
 * The path of the program with these entries in its one stage
 *
 * @param  list<array<string, mixed>>  $steps
 */
function programPlanPath(array $steps): TestResponse
{
    return programPlanCall('PUT', test()->program, '/path', ['stages' => [['cuid' => test()->stage->cuid, 'steps' => $steps]]]);
}

/**
 * @return array<string, mixed>
 */
function programPlanPage(string $role, string $address): array
{
    app('auth')->forgetGuards();

    return test()->actingAs(User::query()->findOrFail(test()->c[$role]->id), 'web')
        ->get($address, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
        ->assertOk()->json('props');
}

test('a new program needs the plan, also from a course', function () {
    programPlanCall('POST', null, body: ['title' => 'A new one'])->assertForbidden()->assertJsonPath('metadata.reason', 'plan_required');
    programPlanCall('POST', null, '/from-course/'.$this->course->cuid)->assertForbidden()->assertJsonPath('metadata.reason', 'plan_required');
    // What is wrong with the course itself comes first, as before
    $this->course->pages()->delete();
    programPlanCall('POST', null, '/from-course/'.$this->course->cuid)->assertUnprocessable();
    expect(Program::query()->count())->toBe(1);
});

test('more steps than before need the plan, and nothing else of a path does', function () {
    [$one, $two] = $this->steps->map(fn (ProgramStep $step): array => ['cuid' => $step->cuid])->all();
    $new = ['target' => ['type' => 'page', 'cuid' => $this->pages[2]->cuid]];
    $refused = static fn (TestResponse $answer) => $answer->assertForbidden()->assertJsonPath('metadata.reason', 'plan_required');

    $refused(programPlanPath([$one, $two, $new]));
    $refused(programPlanPath([$new, $one, $two]));
    $refused(programPlanCall('PATCH', $this->program, body: ['title' => 'Another title', 'stages' => [['cuid' => $this->stage->cuid, 'steps' => [$one, $two, $new]]]]));
    expect($this->program->fresh()->title)->toBe('Notes that work')->and(programPlanSteps()->count())->toBe(2);

    // Another order, other words, another step in the place of one
    programPlanPath([$two, [...$one, 'minutes' => 20]])->assertOk();
    programPlanPath([$two, $new])->assertOk();
    // A step whose page is gone gets another page
    $lost = programPlanSteps()->where('page_id', $this->pages[1]->id)->sole();
    $this->pages[1]->delete();
    programPlanPath([['cuid' => $lost->cuid, 'target' => ['type' => 'page', 'cuid' => $this->pages[0]->cuid]], ['cuid' => programPlanSteps()->where('page_id', $this->pages[2]->id)->sole()->cuid]])->assertOk();
    // Fewer steps, and in a draft a stage without a step
    programPlanCall('POST', $this->program, '/unpublish')->assertOk();
    [$left] = programPlanSteps()->orderBy('position')->pluck('cuid')->all();
    programPlanCall('PATCH', $this->program, body: ['title' => 'Another title', 'stages' => [['cuid' => $this->stage->cuid, 'title' => 'First', 'steps' => [['cuid' => $left]]], ['title' => 'Second', 'steps' => []]]])->assertOk();
    expect($this->program->fresh()->title)->toBe('Another title')->and(programPlanSteps()->count())->toBe(1);
    // The number of now counts: the one that was taken out does not come back
    $refused(programPlanPath([['cuid' => $left], $new]));
});

test('a publication needs the plan, also of a program that was public before', function () {
    foreach (['a draft' => null, 'back to draft' => '/unpublish', 'archived' => '/archive'] as $case => $act) {
        $program = $act === null ? Program::factory()->create(['community_id' => $this->community->id, 'outcome' => 'Ten notes']) : $this->program;
        if ($act !== null) {
            programPlanCall('POST', $program, $act)->assertOk();
        }
        programPlanCall('POST', $program, '/publish')->assertForbidden()->assertJsonPath('metadata.reason', 'plan_required');
        expect($program->fresh()->state)->not->toBe(KnowiiProgramState::Published, $case);

        DB::table('communities')->update(['plan_key' => 'birch']);
        if ($act !== null) {
            programPlanCall('POST', $program, '/publish')->assertOk();
        }
        DB::table('communities')->update(['plan_key' => 'acorn']);
    }
    // A second publish changes nothing, so it asks nothing
    programPlanCall('POST', $this->program, '/publish')->assertOk()->assertJsonPath('data.state', 'published');
});

test('what exists goes on: a program is read, started, followed, corrected and deleted', function () {
    $second = Program::factory()->published()->create(['community_id' => $this->community->id, 'position' => 1]);
    $step = $this->steps->first();

    programPlanCall('GET', null, role: 'member')->assertOk()->assertJsonCount(2, 'data');
    programPlanCall('GET', $this->program, role: 'member')->assertOk()->assertJsonCount(2, 'data.stages.0.steps');
    programPlanCall('PUT', $this->program, '/enrolment', role: 'member')->assertSuccessful();
    programPlanCall('PUT', $this->program, '/steps/'.$step->cuid.'/mark', role: 'member')->assertSuccessful();
    programPlanCall('DELETE', $this->program, '/steps/'.$step->cuid.'/mark', role: 'member')->assertSuccessful();
    expect(ProgramEnrolment::query()->count())->toBe(1);
    programPlanCall('DELETE', $this->program, '/enrolment', role: 'member')->assertSuccessful();

    programPlanCall('PATCH', $this->program, body: ['title' => 'Better words', 'outcome' => 'Twenty notes', 'start_here_for' => 'You are new', 'next_programs' => [['program' => $second->cuid, 'for_whom' => 'You want more']]])->assertOk();
    programPlanCall('GET', $this->program, '/check')->assertOk();
    programPlanCall('POST', null, '/reorder', ['programs' => [$second->cuid, $this->program->cuid]])->assertSuccessful();
    programPlanCall('POST', $second, '/unpublish')->assertOk();
    programPlanCall('POST', $this->program, '/archive')->assertOk();
    programPlanCall('DELETE', $second)->assertNoContent();
    programPlanCall('DELETE', $this->program)->assertNoContent();
    expect(Program::query()->count())->toBe(0);
});

test('the pages of the programs say it before a press, to the people who write them', function () {
    $slug = ['communitySlug' => $this->community->slug];
    $edit = route('programs.edit', [...$slug, 'programSlug' => $this->program->slug]);
    $course = route('spaces.show', [...$slug, 'spaceSlug' => $this->course->slug]);
    $gates = static fn (string $role, string $address): ?array => programPlanPage($role, $address)['closed_gates'];

    foreach (['owner', 'admin', 'moderator'] as $role) {
        $hasLink = $role !== 'moderator';
        foreach (['programs' => [route('programs.index', $slug), route('programs.create', $slug), $course], 'steps' => [$edit]] as $gate => $addresses) {
            foreach ($addresses as $address) {
                $closed = $gates($role, $address);
                expect(array_keys($closed))->toBe([$gate], "{$address} for {$role}")
                    ->and(array_keys($closed[$gate]))->toBe($hasLink ? ['message', 'plan_url'] : ['message']);
            }
        }
    }
    // A member has no button for it, and gets no prop about it, also not an empty one
    foreach ([route('programs.index', $slug), $course] as $address) {
        expect(programPlanPage('member', $address))->not->toHaveKey('closed_gates', message: $address);
    }
    // A page of another kind of space has nothing to close
    $pages = Space::factory()->inGroup($this->course->spaceGroup)->create(['type' => KnowiiSpaceType::Pages, 'visibility' => KnowiiSpaceVisibility::Members]);
    expect(programPlanPage('owner', route('spaces.show', [...$slug, 'spaceSlug' => $pages->slug])))->not->toHaveKey('closed_gates');

    DB::table('communities')->update(['plan_key' => 'birch']);
    foreach ([route('programs.index', $slug), route('programs.create', $slug), $edit, $course] as $address) {
        expect($gates('owner', $address))->toBeNull($address);
    }

    // Without programs on the instance, no plan is the reason
    DB::table('communities')->update(['plan_key' => 'acorn']);
    config()->set('features.off', ['programs']);
    expect($gates('owner', $course))->toBeNull();
});

test('the reload of a part of a page asks for what is closed only by its name', function () {
    $address = route('programs.index', ['communitySlug' => $this->community->slug]);
    $reload = fn (string $only) => $this->actingAs($this->c['owner'], 'web')->get($address, [
        'X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'Programs/Index', 'X-Inertia-Partial-Data' => $only,
    ])->assertOk()->json('props');

    expect($reload('programs'))->not->toHaveKey('closed_gates')
        ->and($reload('programs,closed_gates')['closed_gates'])->toHaveKey('programs');
});
