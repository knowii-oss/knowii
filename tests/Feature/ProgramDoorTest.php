<?php

use App\Actions\Programs\ProgramDoor;
use App\Actions\Programs\ProgramPublication;
use App\ApiRoutes;
use App\Contracts\Programs\FollowsPrograms;
use App\Enums\KnowiiProgramDoor;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\ProgramPaths;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The door of a program (#1867, ADR 0085, point 7): who can start it, who writes the door, and who reads its groups.
 */

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    [$this->gold, $this->silver] = array_map(fn (string $name) => AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => $name]), ['Goldfinch', 'Silverfish']);
    $this->space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->community->id]))->create(['type' => 'pages', 'visibility' => KnowiiSpaceVisibility::Members]);
    $this->program = Program::factory()->published()->forGroups($this->gold, $this->silver)->create(['community_id' => $this->community->id, 'outcome' => 'Ten notes']);
    $this->step = ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($this->program)->create())->toPage(Page::factory()->inSpace($this->space)->create())->create();
    $this->withoutVite();
});

/**
 * @param  array<string, mixed>  $body
 * @param  list<string>  $abilities
 */
function doorCall(string $method, string $rest = '', array $body = [], string $role = 'owner', array $abilities = ['*'], ?Program $program = null): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs(User::findOrFail(test()->c[$role]->id), $abilities);
    $program ??= test()->program;

    return test()->json($method, ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_PROGRAM => $program->cuid]).$rest, $body);
}

/**
 * The door of the program, as the database holds it
 *
 * @return array{string, list<string>, string|null, string|null}
 */
function storedDoor(?Program $program = null): array
{
    $program = ($program ?? test()->program)->fresh();

    return [$program->door->value, $program->accessGroups->pluck('name')->all(), $program->way_in_name, $program->way_in_url];
}

test('the door lets in the people of one of its groups, and the people who write the programs', function (?string $group, string $role, bool $starts) {
    if ($group !== null) {
        $this->{$group}->members()->attach($this->c[$role]);
    }

    doorCall('GET', role: $role)->assertOk()->assertJsonPath('data.can_start', $starts);
    doorCall('PUT', '/enrolment', role: $role)->assertStatus($starts ? 200 : 403);
    expect(DB::table('program_enrolments')->count())->toBe($starts ? 1 : 0);
})->with([
    'a member of no group' => [null, 'member', false],
    'a member of the first group' => ['gold', 'member', true],
    'a member of the last group' => ['silver', 'member', true],
    'a moderator who manages the spaces' => [null, 'moderator', true],
    'an admin' => [null, 'admin', true],
    'the owner' => [null, 'owner', true],
]);

test('a group that is not in the door, and one of another community, let nobody in', function () {
    AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Bronze'])->members()->attach($this->c['member']);
    AccessGroup::query()->create(['community_id' => communityWithMembers()['community']->id, 'name' => 'Goldfinch'])->members()->attach($this->c['member']);

    doorCall('PUT', '/enrolment', role: 'member')->assertForbidden();
});

test('a moderator without the right to manage the spaces starts by a group only', function () {
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => false]]);
    doorCall('PUT', '/enrolment', role: 'moderator')->assertForbidden();

    $this->gold->members()->attach($this->c['moderator']);
    doorCall('PUT', '/enrolment', role: 'moderator')->assertOk();
});

test('the door for every member does not ask for a group, and a draft or an archived program does not start', function () {
    $create = fn (string $state): Program => Program::factory()->{$state}()->create(['community_id' => $this->community->id]);
    doorCall('PUT', '/enrolment', role: 'member', program: $create('published'))->assertOk();

    $this->gold->members()->attach($this->c['member']);
    $this->program->update(['state' => 'archived']);
    doorCall('PUT', '/enrolment', role: 'member')->assertForbidden();
    doorCall('PUT', '/enrolment', role: 'member', program: $create('archived'))->assertForbidden();
});

test('a person who started goes on without the group, and marks the steps', function () {
    $this->gold->members()->attach($this->c['member']);
    doorCall('PUT', '/enrolment', role: 'member')->assertOk();
    $this->gold->members()->detach($this->c['member']);

    doorCall('PUT', '/steps/'.$this->step->cuid.'/mark', role: 'member')->assertOk();
    doorCall('GET', role: 'member')->assertOk()->assertJsonPath('data.can_start', false)->assertJsonPath('data.progress.done', 1);
});

test('the groups are read again at the start: a group that went away meanwhile lets nobody in', function () {
    $this->gold->members()->attach($this->c['member']);
    $read = Program::query()->with('accessGroups', 'community')->findOrFail($this->program->id);
    $this->program->accessGroups()->detach($this->gold);

    expect(fn () => app(FollowsPrograms::class)->start(User::findOrFail($this->c['member']->id), $read))->toThrow(AuthorizationException::class);
});

test('the door opens no step', function () {
    $closed = Space::factory()->inGroup($this->space->spaceGroup)->create(['type' => 'pages', 'visibility' => KnowiiSpaceVisibility::Groups]);
    ProgramStep::factory()->inStage($this->step->stage)->toPage(Page::factory()->inSpace($closed)->create())->create(['position' => 1]);
    $this->gold->members()->attach($this->c['member']);

    doorCall('GET', role: 'member')->assertOk()->assertJsonPath('data.can_start', true)->assertJsonPath('data.stages.0.steps.0.can_open', true)->assertJsonPath('data.stages.0.steps.1.can_open', false);
});

test('a member reads no group, no number of groups and no field of the door, in the program, in the list and on the pages', function () {
    $program = ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]);
    $member = User::findOrFail($this->c['member']->id);
    $read = [
        doorCall('GET', role: 'member')->assertOk()->json('data'),
        $this->actingAs($member, 'sanctum')->getJson($program)->assertOk()->json('data.0'),
        $this->actingAs($member)->get('/community/'.$this->community->slug.'/program/'.$this->program->slug)->assertOk()->viewData('page')['props']['program'],
        $this->actingAs($member)->get('/community/'.$this->community->slug.'/programs')->assertOk()->viewData('page')['props'],
    ];

    foreach ($read as $answer) {
        $words = json_encode($answer);
        expect($words)->toContain($this->program->cuid);
        foreach (['Goldfinch', $this->gold->cuid, '"door"', '"access_groups"', '"way_in_name"', '"way_in_url"'] as $secret) {
            expect($words)->not->toContain($secret);
        }
    }
});

test('the people who write the programs read the door, and a token needs the ability to read the groups', function (string $role) {
    $groups = [['cuid' => $this->gold->cuid, 'name' => 'Goldfinch'], ['cuid' => $this->silver->cuid, 'name' => 'Silverfish']];
    doorCall('GET', role: $role)->assertOk()->assertJsonPath('data.door', 'groups')->assertJsonPath('data.access_groups', $groups)->assertJsonPath('data.way_in_name', null)->assertJsonPath('data.way_in_url', null);
    doorCall('GET', role: $role, abilities: ['programs:read', 'groups:read'])->assertOk()->assertJsonPath('data.access_groups', $groups);
    $answer = doorCall('GET', role: $role, abilities: ['programs:read'])->assertOk()->assertJsonPath('data.door', 'groups')->json('data');
    expect($answer)->toHaveKey('access_groups', null);
})->with(['owner', 'admin', 'moderator']);

test('a save writes the door and its groups, replaces them, and raises the version once', function () {
    $program = Program::factory()->create(['community_id' => $this->community->id]);
    $save = fn (array $body): TestResponse => doorCall('PATCH', body: $body, program: $program);

    $save(['door' => 'groups', 'access_groups' => [$this->silver->cuid, $this->gold->cuid, $this->gold->cuid]])->assertOk()
        ->assertJsonPath('data.door', 'groups')->assertJsonPath('data.access_groups.*.name', ['Goldfinch', 'Silverfish'])->assertJsonPath('data.version', 2);
    $save(['access_groups' => [$this->gold->cuid]])->assertOk()->assertJsonPath('data.access_groups.*.name', ['Goldfinch'])->assertJsonPath('data.version', 3);
    // One group more, then one less
    $save(['access_groups' => [$this->gold->cuid, $this->silver->cuid]])->assertOk()->assertJsonPath('data.version', 4);
    $save(['access_groups' => [$this->gold->cuid]])->assertOk()->assertJsonPath('data.version', 5);
    // The same list again, and a save of another field
    $save(['access_groups' => [$this->gold->cuid]])->assertOk()->assertJsonPath('data.version', 5);
    $save(['title' => 'Notes that stay'])->assertOk()->assertJsonPath('data.access_groups.*.name', ['Goldfinch'])->assertJsonPath('data.version', 6);
    // The door for every member clears the groups
    $save(['door' => 'members'])->assertOk()->assertJsonPath('data.access_groups', [])->assertJsonPath('data.version', 7);
    expect(storedDoor($program))->toBe(['members', [], null, null])
        ->and(DB::table('access_group_program')->where('program_id', $program->id)->count())->toBe(0);
});

test('a new program is for every member, or gets its door with its title', function () {
    $create = fn (array $body): TestResponse => $this->actingAs(User::findOrFail($this->c['owner']->id), 'sanctum')->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]), $body);

    $create(['title' => 'Notes that work'])->assertCreated()->assertJsonPath('data.door', 'members')->assertJsonPath('data.access_groups', []);
    $create(['title' => 'Notes for some', 'door' => 'groups', 'access_groups' => [$this->gold->cuid]])->assertCreated()->assertJsonPath('data.access_groups.*.name', ['Goldfinch']);
    $create(['title' => 'Notes for nobody', 'door' => 'groups', 'access_groups' => ['tz4a98xxat96iws9zmbrgj3a']])->assertUnprocessable();
    expect(Program::query()->where('title', 'Notes for nobody')->exists())->toBeFalse();
});

test('a refused door saves nothing', function (Closure $body, int $status, string $place) {
    $program = Program::factory()->forGroups($this->gold)->create(['community_id' => $this->community->id, 'title' => 'Notes that work']);

    doorCall('PATCH', body: ['title' => 'Another title', ...$body->call($this)], program: $program)->assertStatus($status)->assertJsonStructure(['errors' => [$place]]);
    expect(storedDoor($program))->toBe(['groups', ['Goldfinch'], null, null])
        ->and($program->fresh()->title)->toBe('Notes that work');
})->with([
    'a door that does not exist' => [fn () => ['door' => 'everyone'], 400, 'door'],
    'no door' => [fn () => ['door' => null], 400, 'door'],
    'no list of groups' => [fn () => ['access_groups' => 'gold'], 400, 'access_groups'],
    'more groups than a door holds' => [fn () => ['access_groups' => array_map('strval', range(1, 21))], 400, 'access_groups'],
    'a group that does not exist' => [fn () => ['access_groups' => [$this->gold->cuid, 'tz4a98xxat96iws9zmbrgj3a']], 422, 'access_groups'],
    'a group of another community' => [fn () => ['access_groups' => [AccessGroup::query()->create(['community_id' => communityWithMembers()['community']->id, 'name' => 'Gold'])->cuid]], 422, 'access_groups'],
]);

test('a group of another community and a group that does not exist get one answer', function () {
    $foreign = AccessGroup::query()->create(['community_id' => communityWithMembers()['community']->id, 'name' => 'Gold']);
    $answers = array_map(fn (string $cuid) => doorCall('PATCH', body: ['access_groups' => [$cuid]])->assertUnprocessable()->json(), [$foreign->cuid, 'tz4a98xxat96iws9zmbrgj3a']);

    expect($answers[0]['errors'])->toBe(['access_groups' => [ProgramDoor::NO_SUCH_GROUP]])->toBe($answers[1]['errors'])
        ->and($answers[0]['message'])->toBe($answers[1]['message']);
});

test('a member does not write the door, and a token needs programs:write', function () {
    doorCall('PATCH', body: ['door' => 'members'], role: 'member')->assertForbidden();
    doorCall('PATCH', body: ['door' => 'members'], abilities: ['programs:read', 'groups:write'])->assertForbidden();
    expect(storedDoor()[0])->toBe('groups');
});

test('a program without a group for its door is not published, and says so with the other lines', function () {
    $program = Program::factory()->create(['community_id' => $this->community->id, 'outcome' => null, 'door' => KnowiiProgramDoor::Groups]);

    $errors = doorCall('POST', '/publish', program: $program)->assertUnprocessable()->json('errors');
    expect($errors['access_groups'])->toBe([ProgramPublication::NO_GROUP])
        ->and($errors)->toHaveKey('outcome')
        ->and($program->fresh()->isDraft())->toBeTrue();
});

test('a published program keeps a group: the save that takes the last one is refused', function (array $body) {
    doorCall('PATCH', body: ['title' => 'Another title', ...$body])->assertUnprocessable()->assertJsonPath('errors', ['access_groups' => [ProgramPublication::NO_GROUP]]);
    expect(storedDoor())->toBe(['groups', ['Goldfinch', 'Silverfish'], null, null])
        ->and($this->program->fresh()->title)->not->toBe('Another title');

    $open = Program::factory()->published()->create(['community_id' => $this->community->id]);
    ProgramStep::factory()->inStage(ProgramStage::factory()->ofProgram($open)->create())->create();
    doorCall('PATCH', body: ['door' => 'groups', 'access_groups' => []], program: $open)->assertUnprocessable();
    expect(storedDoor($open)[0])->toBe('members');
})->with(['an empty list' => [['access_groups' => []]], 'an empty list with the door' => [['door' => 'groups', 'access_groups' => []]]]);

test('after the delete of its last group, the other fields of a published program still change', function () {
    DB::table('access_groups')->where('community_id', $this->community->id)->delete();

    doorCall('PATCH', body: ['title' => 'Another title'])->assertOk()->assertJsonPath('data.access_groups', []);
    $this->gold = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Gold']);
    doorCall('PATCH', body: ['access_groups' => [$this->gold->cuid]])->assertOk()->assertJsonPath('data.access_groups.*.name', ['Gold']);
    doorCall('PATCH', body: ['access_groups' => []])->assertUnprocessable();
});

test('the door takes one query more for a list of any length', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs(User::findOrFail($this->c['owner']->id), 'sanctum')->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->assertOk();

        return count(DB::getQueryLog());
    };
    $one = $count();
    Program::factory()->count(5)->published()->forGroups($this->gold)->create(['community_id' => $this->community->id]);

    expect($count())->toBe($one);
});

test('a draft can lose its last group, and an archived program keeps one', function () {
    $draft = Program::factory()->forGroups($this->gold)->create(['community_id' => $this->community->id]);
    doorCall('PATCH', body: ['access_groups' => []], program: $draft)->assertOk()->assertJsonPath('data.access_groups', []);

    $this->program->update(['state' => 'archived']);
    doorCall('PATCH', body: ['access_groups' => []])->assertUnprocessable();
    expect(storedDoor()[1])->toBe(['Goldfinch', 'Silverfish']);
});

test('a save holds the chosen groups until its end, in the order of the id, after the row of the program', function () {
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks) {
        if (preg_match('/from "(programs|access_groups)" where .* (for update|order by "id" asc for key share)$/', strtolower($query->sql), $match) === 1) {
            $locks[] = $match[1];
        }
    });
    doorCall('PATCH', body: ['access_groups' => [$this->silver->cuid]])->assertOk();

    expect($locks)->toBe(['programs', 'access_groups']);
});

test('the doors of several programs are one query', function () {
    $member = User::findOrFail($this->c['member']->id);
    $queries = function () use ($member): int {
        $programs = Program::query()->with('community')->get();
        $member->unsetRelations();
        DB::flushQueryLog();
        DB::enableQueryLog();
        ProgramPaths::load($member, $programs, false);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $one = $queries();
    Program::factory()->count(3)->published()->forGroups($this->gold)->create(['community_id' => $this->community->id]);

    expect($queries())->toBe($one);
});

test('a member who follows a program reads no group on the home and beside a step', function () {
    $this->gold->members()->attach($this->c['member']);
    doorCall('PUT', '/enrolment', role: 'member')->assertOk();
    $page = $this->step->page;

    foreach ([
        [route('communities.show', ['communitySlug' => $this->community->slug]), 'runningProgram'],
        [route('pages.show', ['communitySlug' => $this->community->slug, 'spaceSlug' => $this->space->slug, 'pageSlug' => $page->slug, 'program' => $this->program->slug]), 'program'],
    ] as [$url, $prop]) {
        app('auth')->forgetGuards();
        $answer = $this->actingAs(User::findOrFail($this->c['member']->id), 'web')->get($url)->assertOk()->viewData('page')['props'][$prop];
        $words = json_encode($answer);
        expect($words)->toContain($this->program->cuid);
        foreach (['Goldfinch', $this->gold->cuid, '"door"', '"access_groups"', '"way_in_name"', '"way_in_url"'] as $secret) {
            expect($words)->not->toContain($secret);
        }
    }
});
