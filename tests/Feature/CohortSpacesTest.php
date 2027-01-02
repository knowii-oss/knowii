<?php

use App\Actions\Spaces\SpaceAccessGroups;
use App\Constants;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\Cohort;
use App\Models\Community;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

/*
 * The steps that are closed for the people of a cohort, who opens them, and what a person can give (#2064, ADR 0108, design 4.1 and 6.3).
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    foreach (['host', 'in'] as $name) {
        $this->c[$name] = User::factory()->withUserProfile()->create();
        $this->community->users()->attach($this->c[$name], ['role' => 'member']);
    }
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id]);
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create();
    $this->space = fn (string $name, KnowiiSpaceVisibility $visibility = KnowiiSpaceVisibility::Groups, KnowiiSpaceType $type = KnowiiSpaceType::Pages): Space => Space::factory()->create(['community_id' => $this->community->id, 'name' => $name, 'visibility' => $visibility, 'type' => $type]);
    $this->step = function (Space|Event $of, array $more = []): ProgramStep {
        $step = ProgramStep::factory()->inStage($this->stage);

        return ($of instanceof Event ? $step->to(KnowiiProgramStepKind::Event, $of) : $step->toPage(Page::factory()->inSpace($of)->create()))->create(['position' => ProgramStep::query()->count(), ...$more]);
    };
    $this->cohort = Cohort::factory()->of($this->program)->hostedBy($this->c['host'])->havingIn($this->c['in'])->create();
});

function spacesCall(string $who, string $method, string $path, array $body = []): TestResponse
{
    $t = test();
    app('auth')->forgetGuards();

    return $t->actingAs(User::query()->findOrFail($t->c[$who]->id))->json($method, "/api/v1/communities/{$t->community->cuid}/programs/{$t->program->cuid}/cohorts{$path}", $body);
}

function openFor(string $who, Space ...$spaces): TestResponse
{
    return spacesCall($who, 'POST', '/'.test()->cohort->cuid.'/open-spaces', ['spaces' => array_map(static fn (Space $space): string => $space->cuid, $spaces)]);
}

function canRead(string $who, Space $space): bool
{
    return User::query()->findOrFail(test()->c[$who]->id)->can('view', $space->fresh());
}

test('the check names each closed step by its space, and who can open it', function () {
    ($this->step)(($this->space)('For all', KnowiiSpaceVisibility::Members));
    $basics = ($this->space)('Note basics');
    $second = ($this->step)($basics, ['title' => 'Write one']);
    $optional = ($this->step)($basics, ['title' => 'More', 'required' => false]);
    $draft = ($this->step)(Event::factory()->inSpace(($this->space)('Events', KnowiiSpaceVisibility::Members, KnowiiSpaceType::Events))->draft()->create(), ['title' => 'The call']);

    foreach (['/check', '/'.$this->cohort->cuid.'/check'] as $path) {
        spacesCall('owner', 'GET', $path)->assertOk()->assertJsonPath('data.closed', [[
            'space' => ['cuid' => $basics->cuid, 'slug' => $basics->slug, 'name' => 'Note basics'],
            'steps' => [['cuid' => $second->cuid, 'number' => 2, 'title' => 'Write one'], ['cuid' => $optional->cuid, 'number' => null, 'title' => 'More']],
        ]])->assertJsonPath('data.drafts.0.cuid', $draft->cuid)->assertJsonPath('data.unknown', [])->assertJsonPath('data.opened_spaces', [])
            ->assertJsonPath('data.can_open_spaces', true)->assertJsonPath('data.can_let_people_in', true)
            ->assertJsonPath('data.openers.0.cuid', $this->c['owner']->cuid)->assertJsonPath('data.openers.1.cuid', $this->c['admin']->cuid)->assertJsonCount(2, 'data.openers');
    }

    // A host cannot open the space: the step has its number, and no title and no space
    $ofHost = spacesCall('host', 'GET', '/'.$this->cohort->cuid.'/check')->assertOk()->assertJsonPath('data.closed', [])->assertJsonPath('data.can_open_spaces', false)
        ->assertJsonPath('data.openers.0.name', $this->c['owner']->name);
    expect($ofHost->json('data.unknown.0'))->toBe(['cuid' => $second->cuid, 'number' => 2])->and($ofHost->getContent())->not->toContain('Write one')->not->toContain('Note basics');

    spacesCall('host', 'GET', '/check')->assertForbidden();
    spacesCall('in', 'GET', '/'.$this->cohort->cuid.'/check')->assertForbidden();
    spacesCall('member', 'GET', '/'.$this->cohort->cuid.'/check')->assertNotFound();
});

test('the owner and the admins open closed spaces for the cohort, and its people read them', function () {
    $basics = ($this->space)('Note basics');
    $other = ($this->space)('Another');
    ($this->step)($basics);
    ($this->step)($other);

    openFor('moderator', $basics)->assertForbidden();
    openFor('host', $basics)->assertForbidden();
    expect(canRead('in', $basics))->toBeFalse();
    openFor('admin', $basics)->assertOk()->assertJsonPath('data.opened_spaces.0.cuid', $basics->cuid)->assertJsonCount(1, 'data.closed');
    openFor('owner', $basics)->assertOk();
    expect(canRead('in', $basics))->toBeTrue()->and(canRead('host', $basics))->toBeTrue()->and(canRead('in', $other))->toBeFalse()->and(canRead('member', $basics))->toBeFalse()
        ->and($this->cohort->accessGroup->spaces()->count())->toBe(1);

    $this->cohort->delete();
    expect(canRead('in', $basics))->toBeFalse();
});

test('only a space for some groups that the program points at is opened, and all of them or none', function (string $which) {
    $basics = ($this->space)('Note basics');
    ($this->step)($basics);
    $forAll = ($this->space)('For all', KnowiiSpaceVisibility::Members);
    ($this->step)($forAll);
    $wrong = ['without a step' => fn () => ($this->space)('Alone'), 'for every member' => fn () => $forAll, 'of another community' => fn () => Space::factory()->create(['visibility' => 'groups'])][$which]();

    openFor('owner', $basics, $wrong)->assertBadRequest()->assertJsonValidationErrors('spaces');
    expect($this->cohort->accessGroup->spaces()->count())->toBe(0);
})->with(['without a step', 'for every member', 'of another community']);

test('a person lets nobody into a cohort that opens a space that they cannot open', function (string $method, string $path, Closure $body) {
    $basics = ($this->space)('Note basics');
    ($this->step)($basics);
    $this->cohort->update(['entry' => $method === 'PATCH' && $path === '' ? 'door' : 'named']);
    $send = fn (string $who): TestResponse => spacesCall($who, $method, '/'.$this->cohort->cuid.$path, $body());

    $this->cohort->accessGroup->spaces()->attach($basics);
    spacesCall('moderator', 'GET', '/'.$this->cohort->cuid.'/check')->assertOk()->assertJsonPath('data.can_let_people_in', false)->assertJsonPath('data.opened_spaces', []);
    $before = DB::table('cohorts')->where('id', $this->cohort->id)->first();
    $send('moderator')->assertConflict()->assertJsonPath('metadata.reason', 'cohort_spaces');
    expect(DB::table('cohorts')->where('id', $this->cohort->id)->first())->toEqual($before)->and(canRead('moderator', $basics))->toBeFalse()
        ->and($this->cohort->hosts()->count())->toBe(1)->and($this->cohort->placesKept()->count())->toBe(0);

    // Another title lets nobody in, and a person who can open the space does all of it
    spacesCall('moderator', 'PATCH', '/'.$this->cohort->cuid, ['title' => 'Another'])->assertOk();
    $send('admin')->assertSuccessful();
})->with([
    'names themself as a host' => ['PUT', '/hosts', fn () => ['hosts' => [test()->c['host']->cuid, test()->c['moderator']->cuid]]],
    'keeps a place' => ['POST', '/places', fn () => ['people' => [test()->c['moderator']->cuid]]],
    'opens the cohort' => ['POST', '/open', fn () => []],
    'opens the door' => ['PATCH', '', fn () => ['entry' => 'door', 'places' => 30]],
]);

test('the check says nothing about an optional step that the reader cannot open, and an event that is gone is no closed step', function () {
    $optional = ($this->step)(($this->space)('Note basics'), ['required' => false, 'title' => null]);
    ($this->step)(Event::factory()->inSpace(($this->space)('Events', type: KnowiiSpaceType::Events))->cancelled()->create());

    spacesCall('host', 'GET', '/'.$this->cohort->cuid.'/check')->assertOk()->assertJsonCount(1, 'data.unknown')->assertJsonPath('data.unknown.0.number', 1);
    spacesCall('owner', 'GET', '/'.$this->cohort->cuid.'/check')->assertOk()->assertJsonCount(1, 'data.closed')->assertJsonPath('data.closed.0.space.name', 'Note basics')
        // A step without a title of its own has the one of its page
        ->assertJsonPath('data.closed.0.steps', [['cuid' => $optional->cuid, 'number' => null, 'title' => $optional->page->title]]);
});

test('the check names the owner and the first admins, not all of them', function () {
    $this->community->users()->attach(User::factory()->count(Constants::MAX_OPENERS_NAMED)->create()->modelKeys(), ['role' => 'admin']);
    spacesCall('owner', 'GET', '/check')->assertOk()->assertJsonCount(Constants::MAX_OPENERS_NAMED, 'data.openers')->assertJsonPath('data.openers.0.cuid', $this->c['owner']->cuid);
});

test('one request opens so many spaces at most, and only in the community of the program', function () {
    $basics = ($this->space)('Note basics');
    ($this->step)($basics);
    $send = fn (string $who, string $community, array $spaces): TestResponse => $this->actingAs(User::query()->findOrFail($this->c[$who]->id))
        ->postJson("/api/v1/communities/{$community}/programs/{$this->program->cuid}/cohorts/{$this->cohort->cuid}/open-spaces", ['spaces' => $spaces]);
    $many = [$basics->cuid, ...array_map(static fn (int $number): string => 'space'.$number, range(1, Constants::MAX_SPACES_OPENED_AT_ONCE))];
    $answer = $send('owner', $this->community->cuid, $many)->assertBadRequest()->assertJsonValidationErrors('spaces');
    expect($answer->json('errors.spaces.0'))->toContain((string) Constants::MAX_SPACES_OPENED_AT_ONCE);

    // The owner of another community has no right here, also by the address of their own community
    $this->c['stranger'] = communityWithMembers()['owner'];
    $theirs = Community::query()->where('owner_id', $this->c['stranger']->id)->sole();
    foreach ([$this->community, $theirs] as $community) {
        $send('stranger', $community->cuid, [$basics->cuid])->assertNotFound();
    }
    expect($this->cohort->accessGroup->spaces()->count())->toBe(0);
});

test('a moderator who cannot open a space of the cohort can take a host away, and names no other', function () {
    $basics = ($this->space)('Note basics');
    $second = User::factory()->withUserProfile()->create();
    $this->community->users()->attach($second, ['role' => 'member']);
    spacesCall('owner', 'PUT', '/'.$this->cohort->cuid.'/hosts', ['hosts' => [$this->c['host']->cuid, $second->cuid]])->assertOk();
    $this->cohort->accessGroup->spaces()->attach($basics);

    spacesCall('moderator', 'PUT', '/'.$this->cohort->cuid.'/hosts', ['hosts' => [$second->cuid]])->assertOk();
    spacesCall('moderator', 'PUT', '/'.$this->cohort->cuid.'/hosts', ['hosts' => [$second->cuid, $this->c['host']->cuid]])->assertConflict()->assertJsonPath('metadata.reason', 'cohort_spaces');
    expect($this->cohort->hosts()->pluck('users.id')->all())->toBe([$second->id]);
});

test('a host lets people into the spaces of the cohort, and a moderator into a cohort without closed spaces', function () {
    $basics = ($this->space)('Note basics');
    ($this->step)($basics);
    spacesCall('moderator', 'POST', '/'.$this->cohort->cuid.'/places', ['people' => [$this->c['member']->cuid]])->assertSuccessful();
    openFor('owner', $basics)->assertOk();
    spacesCall('host', 'POST', '/'.$this->cohort->cuid.'/places', ['people' => [$this->c['moderator']->cuid]])->assertSuccessful();
    spacesCall('host', 'POST', '/'.$this->cohort->cuid.'/open')->assertOk();
});

test('a space that is for every member for a while stays a space of the cohort', function () {
    $basics = ($this->space)('Note basics');
    $club = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Club']);
    $basics->accessGroups()->sync([$club->id, $this->cohort->accessGroup->id]);
    foreach ([KnowiiSpaceVisibility::Members, KnowiiSpaceVisibility::Groups] as $visibility) {
        $basics->update(['visibility' => $visibility]);
        SpaceAccessGroups::sync($basics, null);
    }
    expect($basics->accessGroups()->pluck('access_groups.id')->all())->toBe([$this->cohort->accessGroup->id])->and(canRead('in', $basics))->toBeTrue();
});

test('the page of the program says before a press that the plan has no cohorts, to who can make one', function () {
    plansConfigured();
    DB::table('communities')->where('id', $this->community->id)->update(['plan_key' => 'birch']);
    $page = fn (string $who) => $this->actingAs(User::query()->findOrFail($this->c[$who]->id))->get(route('programs.show', ['communitySlug' => $this->community->slug, 'programSlug' => $this->program->slug]))->assertOk();
    $page('owner')->assertInertia(fn (AssertableInertia $inertia) => $inertia->where('closed_gates.cohorts.message', "Cohorts are in the plan \u{2068}Forest\u{2069}.")->etc());
    $page('member')->assertInertia(fn (AssertableInertia $inertia) => $inertia->missing('closed_gates')->etc());
});
