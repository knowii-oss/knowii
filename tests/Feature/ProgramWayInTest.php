<?php

use App\Actions\Programs\ProgramDoor;
use App\ApiRoutes;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroup;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use App\Support\GettingStarted;
use App\Support\ProgramContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The way to get access for a person whom the door of a program does not let in (#1867, design 6.2): the link of the managers,
 * else the lock screen of the first closed step whose space shows itself locked, else the team.
 */

const WAY_IN_LINK = ['type' => 'link', 'name' => 'See what Gold gives you', 'url' => 'https://example.com/gold'];

beforeEach(function () {
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => true]]);
    $this->gold = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Goldfinch']);
    $this->group = SpaceGroup::factory()->create(['community_id' => $this->community->id]);
    $this->program = Program::factory()->published()->forGroups($this->gold)->create(['community_id' => $this->community->id, 'outcome' => 'Ten notes']);
    $this->stage = ProgramStage::factory()->ofProgram($this->program)->create();
    $this->step = fn (array $space, array $step = []): ProgramStep => ProgramStep::factory()->inStage($this->stage)
        ->toPage(Page::factory()->inSpace(Space::factory()->inGroup($this->group)->create(['type' => 'pages', 'visibility' => KnowiiSpaceVisibility::Groups, ...$space]))->create())
        ->create(['position' => ProgramStep::query()->count(), ...$step]);
    ($this->step)(['visibility' => KnowiiSpaceVisibility::Members]);
});

/**
 * @param  array<string, mixed>  $body
 * @param  list<string>  $abilities
 */
function wayInCall(string $method = 'GET', array $body = [], string $role = 'member', array $abilities = ['*'], string $rest = ''): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs(User::findOrFail(test()->c[$role]->id), $abilities);

    return test()->json($method, ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM, [ApiRoutes::PARAM_COMMUNITY => test()->community->cuid, ApiRoutes::PARAM_PROGRAM => test()->program->cuid]).$rest, $body);
}

function giveTheLink(): void
{
    test()->program->update(['way_in_name' => WAY_IN_LINK['name'], 'way_in_url' => WAY_IN_LINK['url']]);
}

test('the way in is the link, else the first closed required step whose space shows its lock, else the team', function () {
    expect(wayInCall()->assertOk()->json('data.way_in'))->toBe(['type' => 'team']);

    // A closed space that does not show itself, and an optional step, give no way in
    ($this->step)(['name' => 'Hidden heron', 'show_locked' => false]);
    ($this->step)(['name' => 'Extra emu', 'show_locked' => true], ['required' => false]);
    $answer = wayInCall()->assertOk();
    expect($answer->json('data.way_in'))->toBe(['type' => 'team'])
        ->and($answer->content())->not->toContain('Hidden heron');

    $first = ($this->step)(['name' => 'Writers circle', 'show_locked' => true])->page->space;
    ($this->step)(['name' => 'Later lynx', 'show_locked' => true]);
    expect(wayInCall()->json('data.way_in'))->toBe(['type' => 'locked_space', 'space' => [
        'cuid' => $first->cuid, 'name' => 'Writers circle', 'slug' => $first->slug, 'emoji' => $first->emoji ?? '', 'type' => 'pages', 'space_group_cuid' => $this->group->cuid, 'locked' => true,
    ]]);

    giveTheLink();
    expect(wayInCall()->json('data.way_in'))->toBe(WAY_IN_LINK);
});

test('the way in names no group', function () {
    giveTheLink();
    expect(wayInCall()->assertOk()->content())->not->toContain('Goldfinch')->not->toContain($this->gold->cuid);
});

test('a token that does not read the kind of a step gets no space from it', function () {
    ($this->step)(['name' => 'Writers circle', 'show_locked' => true]);

    expect(wayInCall(abilities: ['programs:read', 'pages:read'])->assertOk()->json('data.way_in.type'))->toBe('locked_space')
        ->and(wayInCall(abilities: ['programs:read'])->assertOk()->json('data.way_in'))->toBe(['type' => 'team']);
});

test('only a person who tries gets a way in', function (Closure $change, string $role) {
    giveTheLink();
    $change->call($this);

    $answer = wayInCall(role: $role)->assertOk()->json('data');
    expect($answer)->toHaveKey('way_in', null);
    $list = $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->assertOk()->json('data.0');
    expect($list === null ? null : $list['way_in'])->toBeNull();
})->with([
    'a person in the group' => [fn () => $this->gold->members()->attach($this->c['member']), 'member'],
    'a person who started, and lost the group' => [function () {
        $this->gold->members()->attach($this->c['member']);
        wayInCall('PUT', rest: '/enrolment')->assertOk();
        $this->gold->members()->detach($this->c['member']);
    }, 'member'],
    'an archived program' => [fn () => $this->program->update(['state' => 'archived']), 'member'],
    'a program that went back to draft' => [fn () => $this->program->update(['state' => 'draft']), 'owner'],
    'a person who writes the programs' => [fn () => null, 'moderator'],
    'a program for every member' => [fn () => $this->program->update(['door' => 'members']), 'member'],
]);

test('the person who tries is one definition: a member, a published program, no start, and a door that does not let them in', function () {
    $tries = fn (string $role, bool $started = false): bool => ProgramContext::tries(User::findOrFail($this->c[$role]->id), $this->program->fresh(), $started);
    expect($tries('member'))->toBeTrue()
        ->and($tries('member', true))->toBeFalse()
        ->and($tries('owner'))->toBeFalse()
        ->and($tries('outsider'))->toBeFalse();

    $this->gold->members()->attach($this->c['member']);
    expect($tries('member'))->toBeFalse();
    $this->gold->members()->detach($this->c['member']);
    foreach (['archived', 'draft'] as $state) {
        $this->program->update(['state' => $state]);
        expect($tries('member'))->toBeFalse();
    }
});

test('the list says who can start, and gives the link only', function () {
    ($this->step)(['name' => 'Writers circle', 'show_locked' => true]);
    $read = fn (string $role): array => (function () use ($role): array {
        Sanctum::actingAs(User::findOrFail($this->c[$role]->id), ['*']);

        return $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->assertOk()->json('data.0');
    })();

    expect($read('member'))->toMatchArray(['can_start' => false, 'way_in' => null])
        ->and($read('owner'))->toMatchArray(['can_start' => true, 'way_in' => null]);
    giveTheLink();
    expect($read('member'))->toMatchArray(['can_start' => false, 'way_in' => WAY_IN_LINK])
        ->and(json_encode($read('member')))->not->toContain('Goldfinch')
        ->and($read('owner')['way_in'])->toBeNull();
});

test('the list takes the same number of queries for each number of programs with a door', function (string $role) {
    $count = function () use ($role): int {
        Sanctum::actingAs(User::findOrFail($this->c[$role]->id), ['*']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]))->assertOk();

        return count(DB::getQueryLog());
    };
    $one = $count();
    Program::factory()->count(12)->published()->forGroups($this->gold)->create(['community_id' => $this->community->id]);

    expect($count())->toBe($one);
})->with(['owner', 'moderator', 'member']);

test('a save writes the link, cleans its words and its address, and clears it with the door for every member', function () {
    $save = fn (array $body): TestResponse => wayInCall('PATCH', $body, 'owner');

    $save(['way_in_name' => " See  what\u{202E} Gold gives you\n", 'way_in_url' => "https://example.com/go\u{200B}ld"])->assertOk()
        ->assertJsonPath('data.way_in_name', 'See what Gold gives you')->assertJsonPath('data.way_in_url', 'https://example.com/gold')->assertJsonPath('data.version', 2);
    $save(['title' => 'Notes that stay'])->assertOk()->assertJsonPath('data.way_in_name', 'See what Gold gives you');
    $save(['way_in_name' => null, 'way_in_url' => ''])->assertOk()->assertJsonPath('data.way_in_name', null)->assertJsonPath('data.way_in_url', null);

    giveTheLink();
    $save(['door' => 'members', 'way_in_name' => 'Another link', 'way_in_url' => 'https://example.com'])->assertOk()->assertJsonPath('data.way_in_name', null)->assertJsonPath('data.way_in_url', null);
    expect($this->program->fresh()->only(['way_in_name', 'way_in_url']))->toBe(['way_in_name' => null, 'way_in_url' => null]);
});

test('a refused link saves nothing', function (array $body, int $status, string $place, ?string $line = null) {
    wayInCall('PATCH', ['title' => 'Another title', ...$body], 'owner')->assertStatus($status)->assertJsonPath("errors.$place.0", $line ?? fn (string $words) => $words !== '');
    expect($this->program->fresh()->only(['title', 'way_in_name', 'way_in_url']))->toBe(['title' => $this->program->title, 'way_in_name' => null, 'way_in_url' => null]);
})->with([
    'the words without the address' => [['way_in_name' => 'See what Gold gives you'], 422, 'way_in_url', ProgramDoor::WAY_IN_WITHOUT_ADDRESS],
    'the address without the words' => [['way_in_url' => 'https://example.com/gold'], 422, 'way_in_name', ProgramDoor::WAY_IN_WITHOUT_WORDS],
    'words of blanks' => [['way_in_name' => "\u{200B} ", 'way_in_url' => 'https://example.com/gold'], 422, 'way_in_name', ProgramDoor::WAY_IN_WITHOUT_WORDS],
    'long words' => [['way_in_name' => str_repeat('a', 81), 'way_in_url' => 'https://example.com/gold'], 400, 'way_in_name'],
    'a long address' => [['way_in_name' => 'Gold', 'way_in_url' => 'https://example.com/'.str_repeat('a', 2048)], 400, 'way_in_url'],
    'an address that is not of the web' => [['way_in_name' => 'Gold', 'way_in_url' => 'javascript:alert(1)'], 400, 'way_in_url'],
    'data' => [['way_in_name' => 'Gold', 'way_in_url' => 'data:text/html,hello'], 400, 'way_in_url'],
    'no address at all' => [['way_in_name' => 'Gold', 'way_in_url' => 'gold'], 400, 'way_in_url'],
]);

test('a new program gets its link with its door, and never one alone', function () {
    $create = function (array $body): TestResponse {
        Sanctum::actingAs(User::findOrFail($this->c['owner']->id), ['*']);

        return $this->postJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAMS, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid]), ['title' => 'Notes for some', ...$body]);
    };
    $door = ['door' => 'groups', 'access_groups' => [$this->gold->cuid]];

    $create([...$door, 'way_in_name' => WAY_IN_LINK['name'], 'way_in_url' => WAY_IN_LINK['url']])->assertCreated()->assertJsonPath('data.way_in_name', WAY_IN_LINK['name'])->assertJsonPath('data.way_in_url', WAY_IN_LINK['url']);
    $create([...$door, 'way_in_name' => WAY_IN_LINK['name']])->assertUnprocessable()->assertJsonStructure(['errors' => ['way_in_url']]);
    $create(['way_in_name' => WAY_IN_LINK['name'], 'way_in_url' => WAY_IN_LINK['url']])->assertCreated()->assertJsonPath('data.way_in_name', null)->assertJsonPath('data.way_in_url', null);
});

test('a step whose event is a draft is in no number and no way in of a member', function () {
    $space = Space::factory()->inGroup($this->group)->create(['type' => 'events', 'visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => true, 'name' => 'Live lemur']);
    $event = Event::factory()->inSpace($space)->create(['state' => 'draft', 'title' => 'Secret session']);
    ProgramStep::factory()->inStage($this->stage)->to(KnowiiProgramStepKind::Event, $event)->create(['position' => 9, 'title' => null]);

    $answer = wayInCall()->assertOk();
    expect($answer->json('data.way_in'))->toBe(['type' => 'team'])
        ->and($answer->json('data.counts.steps'))->toBe(1)
        ->and($answer->content())->not->toContain('Live lemur')->not->toContain('Secret session');
});

test('"Getting started" names a program only when its door lets the member in', function () {
    $this->program->update(['start_here_for' => 'You are new', 'way_in_name' => WAY_IN_LINK['name'], 'way_in_url' => WAY_IN_LINK['url']]);
    $step = function (): ?array {
        $method = new ReflectionMethod(GettingStarted::class, 'programStep');

        return $method->invoke(null, User::findOrFail($this->c['member']->id), $this->community->fresh());
    };
    expect($step())->toBeNull();

    $open = Program::factory()->published()->create(['community_id' => $this->community->id, 'start_here_for' => 'You read a lot', 'position' => 5]);
    expect($step())->toMatchArray(['programs' => 1, 'program' => ['cuid' => $open->cuid, 'title' => $open->title, 'slug' => $open->slug]]);
    $this->gold->members()->attach($this->c['member']);
    expect($step())->toMatchArray(['programs' => 2]);
});
