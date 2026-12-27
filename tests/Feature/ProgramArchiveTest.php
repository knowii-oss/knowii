<?php

use App\Actions\Programs\ArchiveProgram;
use App\Actions\Programs\ProgramInputRules;
use App\ApiRoutes;
use App\Contracts\Programs\ArchivesPrograms;
use App\Contracts\Programs\FollowsPrograms;
use App\Contracts\Programs\MarksProgramSteps;
use App\Events\Programs\ProgramsChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AccessGroup;
use App\Models\CommunityMember;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\GettingStarted;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The archive of a program (#1868, ADR 0085, design 6.4): it invites nobody new, stays for the people who started it, and can be
 * published again.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    $this->space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->community->id]))->create(['type' => 'pages', 'visibility' => 'members']);
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id, 'title' => 'Ten days of writing', 'position' => 0, 'start_here_for' => 'You are new here']);
    $stage = ProgramStage::factory()->ofProgram($this->program)->create();
    $this->steps = array_map(fn (int $position) => ProgramStep::factory()->inStage($stage)->toPage(Page::factory()->inSpace($this->space)->create())->create(['position' => $position]), [0, 1]);
    $this->withoutVite();
});

/**
 * @param  array<string, mixed>  $body
 */
function archiveCall(string $method, string $rest = '', string $role = 'owner', array $body = [], ?Program $program = null): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs(User::findOrFail(test()->c[$role]->id), ['*']);

    return test()->json($method, ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_PROGRAM => ($program ?? test()->program)->cuid]).$rest, $body);
}

/**
 * @return array<string, mixed>
 */
function archivePage(string $url, string $role = 'member'): array
{
    app('auth')->forgetGuards();

    return test()->actingAs(User::findOrFail(test()->c[$role]->id), 'web')
        ->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->assertOk()->json('props');
}

test('the people who write the programs archive a published one: the version rises and "Start here" loses it', function (string $role) {
    archiveCall('POST', '/archive', $role)->assertOk()
        ->assertJsonPath('data.state', 'archived')->assertJsonPath('data.archived', true)->assertJsonPath('data.version', 2)->assertJsonPath('data.start_here_for', null);
    // A second request changes nothing
    archiveCall('POST', '/archive', $role)->assertOk()->assertJsonPath('data.version', 2);

    $publishedAt = $this->program->published_at;
    archiveCall('POST', '/publish', $role)->assertOk()->assertJsonPath('data.state', 'published')->assertJsonPath('data.archived', false)->assertJsonPath('data.version', 3)->assertJsonPath('data.start_here_for', null);
    expect($this->program->fresh()->published_at->equalTo($publishedAt))->toBeTrue();
})->with(['owner', 'admin', 'moderator']);

test('nobody else archives a program, and the right comes before the state', function () {
    $draft = Program::factory()->create(['community_id' => $this->community->id]);
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => false]]);
    archiveCall('POST', '/archive', 'member')->assertForbidden();
    archiveCall('POST', '/archive', 'moderator')->assertForbidden();
    archiveCall('POST', '/archive', 'outsider')->assertNotFound();
    expect(fn () => app(ArchivesPrograms::class)->archive($this->c['member'], $draft))->toThrow(AuthorizationException::class)
        ->and($this->program->fresh()->state->value)->toBe('published');
});

test('a draft is not archived, and an archived program does not go back to draft', function () {
    $draft = Program::factory()->create(['community_id' => $this->community->id]);
    archiveCall('POST', '/archive', program: $draft)->assertUnprocessable()->assertJsonPath('message', ArchiveProgram::NOT_PUBLISHED);
    archiveCall('POST', '/archive')->assertOk();
    archiveCall('POST', '/unpublish')->assertOk()->assertJsonPath('data.state', 'archived')->assertJsonPath('data.version', 2);
    expect($draft->fresh()->isDraft())->toBeTrue();
});

test('an archived program goes through the same checks as a draft before it is published again', function () {
    archiveCall('POST', '/archive')->assertOk();
    $this->steps[1]->page->delete();

    archiveCall('POST', '/publish')->assertUnprocessable()->assertJsonPath('errors.stages.0', '1 step lost its page.');
    expect($this->program->fresh()->state->value)->toBe('archived');
});

test('a program that is published again goes to the end of the order, and a draft keeps its place', function () {
    [$draft, $last] = [Program::factory()->create(['community_id' => $this->community->id, 'position' => 1, 'outcome' => 'Ten notes']), Program::factory()->published()->create(['community_id' => $this->community->id, 'position' => 2])];
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($draft)->create())->create();

    archiveCall('POST', '/archive')->assertOk();
    archiveCall('POST', '/publish')->assertOk();
    archiveCall('POST', '/publish', program: $draft)->assertOk();
    expect(Program::query()->where('community_id', $this->community->id)->orderBy('position')->pluck('id')->all())->toBe([$draft->id, $last->id, $this->program->id]);
});

test('an archived program does not come in "Start here", and its other words still change', function () {
    archiveCall('POST', '/archive')->assertOk();
    archiveCall('PATCH', body: ['start_here_for' => 'You are new here'])->assertUnprocessable()->assertJsonPath('errors.start_here_for', [ProgramInputRules::ARCHIVED_STARTS_NOBODY]);
    archiveCall('PATCH', body: ['title' => 'Ten days', 'start_here_for' => null])->assertOk()->assertJsonPath('data.title', 'Ten days');
});

test('an archived program invites nobody new: it is in no list of a member, and nobody can start it', function () {
    CommunityMember::query()->where('user_id', $this->c['member']->id)->update(['getting_started' => 'open']);
    $steps = fn (): array => array_column(GettingStarted::of($this->c['member'], $this->community)?->steps ?? [], 'key');
    expect($steps())->toContain('program');
    archiveCall('POST', '/archive')->assertOk();

    $catalog = route('programs.index', ['communitySlug' => $this->community->slug]);
    expect(archivePage($catalog)['programs'])->toBe([])
        ->and(array_column(archivePage($catalog, 'moderator')['programs'], 'state', 'cuid'))->toBe([$this->program->cuid => 'archived'])
        ->and($steps())->not->toBe([])->not->toContain('program')
        ->and(archivePage(route('communities.show', ['communitySlug' => $this->community->slug]))['runningProgram'])->toBeNull();
    archiveCall('GET', role: 'member')->assertOk()->assertJsonPath('data.archived', true)->assertJsonPath('data.can_start', false)->assertJsonPath('data.way_in', null)->assertJsonMissingPath('data.state');
    archiveCall('PUT', '/enrolment', 'member')->assertForbidden();
    archiveCall('PUT', '/enrolment')->assertForbidden();
    expect(ProgramEnrolment::query()->count())->toBe(0);
});

test('the people who started it go on: they mark, they complete it, and they can leave', function () {
    app(FollowsPrograms::class)->start($this->c['member'], $this->program);
    archiveCall('POST', '/archive')->assertOk();

    archiveCall('GET', role: 'member')->assertOk()->assertJsonPath('data.progress.next_step', $this->steps[0]->cuid);
    foreach ($this->steps as $step) {
        app(MarksProgramSteps::class)->mark($this->c['member'], $this->program, $step->cuid);
    }
    expect(ProgramEnrolment::query()->sole()->completed_at)->not->toBeNull();
    archiveCall('DELETE', '/enrolment', 'member')->assertNoContent();
    expect(ProgramEnrolment::query()->count())->toBe(0);
});

test('the list of an access group names the programs that its people can start, so not an archived one', function () {
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Gold']);
    foreach (['published', 'archived'] as $position => $state) {
        Program::factory()->{$state}()->forGroups($group)->create(['community_id' => $this->community->id, 'title' => $state, 'position' => $position]);
    }
    $groups = $this->actingAs(User::findOrFail($this->c['owner']->id), 'sanctum')->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_ACCESS_GROUPS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->assertOk();

    expect($groups->json('data.0.programs.*.title'))->toBe(['published']);
});

test('the archive and a new publication tell the community once each, and a repeated one tells nothing', function () {
    Event::fake([ProgramsChanged::class]);
    foreach (['/archive' => 1, '/publish' => 2] as $rest => $times) {
        archiveCall('POST', $rest)->assertOk();
        archiveCall('POST', $rest)->assertOk();
        Event::assertDispatchedTimes(ProgramsChanged::class, $times);
    }
});
