<?php

use App\ApiRoutes;
use App\Contracts\Programs\FollowsPrograms;
use App\Contracts\Programs\MarksProgramSteps;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiProgramState;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiSpaceVisibility;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramLink;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\Space;
use App\Models\SpaceGroup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * What a person started, in every community (#1868, design 6.4): "Your programs", the start page, the home of a community and the
 * user menu. Each one gives a person their own programs only.
 */

const MINE_SECRET = 'QUOKKA';

beforeEach(function () {
    $this->travelTo(now()->startOfSecond());
    $this->c = communityWithMembers();
    $this->community = tap($this->c['community'])->update(['name' => 'Knowledge Garden']);
    $second = communityWithMembers();
    $this->second = tap($second['community'])->update(['name' => 'Evening Choir']);
    $this->second->users()->attach($this->c['member'], ['role' => 'member']);
    $this->withoutVite();
});

/**
 * A published program with this number of lessons that a member can open
 */
function mineProgram(string $title, int $steps = 2, ?Community $community = null): Program
{
    $community ??= test()->community;
    $space = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $community->id]))->create(['type' => 'course', 'visibility' => KnowiiSpaceVisibility::Members]);
    $program = Program::factory()->published()->create(['community_id' => $community->id, 'title' => $title]);
    $stage = ProgramStage::factory()->ofProgram($program)->create();
    foreach (range(1, $steps) as $position) {
        ProgramStep::factory()->inStage($stage)->toPage(Page::factory()->inSpace($space)->create(['title' => 'Lesson '.$position]))->create(['position' => $position, 'created_at' => now()->subDay()]);
    }

    return $program;
}

/**
 * The person starts the program and does this number of its steps. Each start is a minute after the one before
 */
function mineStart(Program $program, int $done = 0, string $role = 'member'): Program
{
    test()->travel(1)->minutes();
    app(FollowsPrograms::class)->start(test()->c[$role], $program);
    foreach (ProgramStep::query()->where('program_id', $program->id)->orderBy('position')->limit($done)->get() as $step) {
        app(MarksProgramSteps::class)->mark(test()->c[$role], $program, $step->cuid);
    }

    return $program;
}

/**
 * The props of a page for this person
 *
 * @param  list<string>  $only
 * @return array<string, mixed>
 */
function minePage(string $url, string $role = 'member', array $only = [], string $component = ''): array
{
    app('auth')->forgetGuards();

    return test()->actingAs(User::findOrFail(test()->c[$role]->id), 'web')
        ->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            ...($only === [] ? [] : ['X-Inertia-Partial-Component' => $component, 'X-Inertia-Partial-Data' => implode(',', $only)])])->assertOk()->json('props');
}

function mineHome(?Community $community = null, string $role = 'member'): array
{
    return minePage(route('communities.show', ['communitySlug' => ($community ?? test()->community)->slug]), $role);
}

function mineApi(string $query = '', string $role = 'member', array $abilities = ['*']): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs(User::findOrFail(test()->c[$role]->id), $abilities);

    return test()->getJson(ApiRoutes::path(ApiRoutes::USER_PROGRAMS).$query);
}

function mineQueries(Closure $visit): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $visit();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

function mineLink(Program $program, Program ...$next): void
{
    foreach (array_values($next) as $position => $one) {
        ProgramLink::query()->create(['community_id' => $program->community_id, 'program_id' => $program->id, 'next_program_id' => $one->id, 'position' => $position, 'for_whom' => 'For '.$one->title]);
    }
}

// ---------------------------------------------------------------------------------------------------------------------
// "Your programs"
// ---------------------------------------------------------------------------------------------------------------------

test('"Your programs" has what the person started in every community, with its name: the ones that run first, the last activity first', function () {
    $done = mineStart(mineProgram('One good page'), 2);
    $music = mineStart(mineProgram('Read music', 4, $this->second), 1);
    $notes = mineStart(mineProgram('Notes that work', 3));
    mineProgram('Not started');
    mineStart(mineProgram('Of another person'), role: 'admin');

    $page = minePage(route('my-programs.index'));
    $programs = $page['programs']['items'];
    expect(array_column($programs, 'title'))->toBe(['Notes that work', 'Read music', 'One good page'])
        ->and($programs[1])->toMatchArray([
            'is_here' => true, 'cuid' => $music->cuid, 'slug' => $music->slug, 'emoji' => '', 'steps' => 4, 'done' => 1, 'archived' => false, 'completed_at' => null, 'new_steps' => 0,
            'community' => ['cuid' => $this->second->cuid, 'name' => 'Evening Choir', 'slug' => $this->second->slug],
        ])
        ->and($programs[1]['next']['title'])->toBe('Lesson 2')
        ->and($programs[2]['cuid'])->toBe($done->cuid)
        ->and($programs[2]['completed_at'])->not->toBeNull()
        ->and($programs[2]['next'])->toBeNull()
        ->and($page['programs']['pagination']['totalCount'])->toBe(3)
        ->and($page['showCommunity'])->toBeTrue()
        ->and($page['communities'])->toBe([])
        ->and($page['hasPrograms'])->toBeTrue()
        ->and(array_column(mineApi()->assertOk()->json('data'), 'title'))->toBe(array_column($programs, 'title'));

    // Work in the older one brings it up
    $this->travel(1)->hours();
    app(MarksProgramSteps::class)->mark($this->c['member'], $music, ProgramStep::query()->where('program_id', $music->id)->orderByDesc('position')->firstOrFail()->cuid);
    expect(array_column(mineApi()->json('data'), 'title'))->toBe(['Read music', 'Notes that work', 'One good page']);
});

test('a completed program comes after the ones that run, also when it was the last activity, and one that is a draft again says nothing of its completion', function () {
    mineStart(mineProgram('Notes that work', 3), 1);
    $gone = mineStart(mineProgram(MINE_SECRET), 2);
    mineStart(mineProgram('One good page'), 2);
    $gone->update(['state' => KnowiiProgramState::Draft]);

    expect(array_map(static fn (array $program): ?string => $program['title'] ?? null, mineApi()->assertOk()->json('data')))->toBe([null, 'Notes that work', 'One good page']);
});

test('a program that is deleted while the list is read is not in the list', function (string $what) {
    mineStart(mineProgram('Notes that work', 3), 1);
    $gone = mineStart(mineProgram('Deleted'), 1);
    $deletes = true;
    DB::listen(function ($query) use (&$deletes, $gone, $what): void {
        // Right after the read that comes before the one of what goes away
        if ($deletes && str_starts_with($query->sql, 'select * from "'.($what === 'program' ? 'program_enrolments' : 'programs').'"')) {
            $deletes = false;
            $what === 'program' ? $gone->delete() : DB::table('communities')->where('id', $gone->community_id)->delete();
        }
    });

    expect(array_column(mineApi()->assertOk()->json('data'), 'title'))->toBe($what === 'program' ? ['Notes that work'] : [])
        ->and($deletes)->toBeFalse();
})->with(['program', 'community']);

test('a program that is a draft again shows without a word of its content, also to a person who writes it', function (string $role) {
    $gone = mineStart(mineProgram(MINE_SECRET), 1, $role);
    $gone->update(['state' => KnowiiProgramState::Draft, 'emoji' => '🦘']);

    $answers = [minePage(route('my-programs.index'), $role)['programs']['items'], mineApi(role: $role)->json('data')];
    foreach ($answers as $items) {
        expect($items)->toHaveCount(1)
            ->and(array_keys($items[0]))->toEqualCanonicalizing(['is_here', 'cuid', 'community', 'started_at'])
            ->and($items[0]['is_here'])->toBeFalse()
            ->and(json_encode($items))->not->toContain(MINE_SECRET)->not->toContain('Lesson')->not->toContain($gone->slug);
    }
    // It is in no other place
    expect(minePage(route('dashboard'), $role)['programs'])->toBe([])
        ->and(mineHome(role: $role)['runningProgram'])->toBeNull()
        ->and(mineHome(role: $role)['afterProgram'])->toBeNull();

    // The one place to leave it
    $this->deleteJson(ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM_ENROLMENT, [ApiRoutes::PARAM_COMMUNITY => $this->community->cuid, ApiRoutes::PARAM_PROGRAM => $gone->cuid]))->assertNoContent();
    expect(minePage(route('my-programs.index'), $role)['programs']['items'])->toBe([]);
})->with(['member', 'owner']);

test('an archived program stays for the person who started it, on each place', function () {
    $old = mineStart(mineProgram('Ten days of writing'), 1);
    $old->update(['state' => KnowiiProgramState::Archived]);

    foreach ([minePage(route('my-programs.index'))['programs']['items'][0], minePage(route('dashboard'))['programs'][0], mineHome()['runningProgram']] as $program) {
        expect($program)->toMatchArray(['title' => 'Ten days of writing', 'archived' => true, 'done' => 1])->toHaveKey('next.title', 'Lesson 2');
    }
});

test('a program that waits says the day of its event, and one with a closed step says that nothing is open', function () {
    $program = mineProgram('Read it aloud', 1);
    $events = Space::factory()->inGroup(SpaceGroup::factory()->create(['community_id' => $this->community->id]))->create(['type' => 'events', 'visibility' => KnowiiSpaceVisibility::Members]);
    $event = Event::factory()->inSpace($events)->create(['title' => 'Live', 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour()]);
    ProgramStep::factory()->inStage($program->stages()->sole())->to(KnowiiProgramStepKind::Event, $event)->create(['position' => 5]);
    mineStart($program, 1);
    expect(mineApi()->json('data.0.next.event.starts_at'))->not->toBeNull();

    $events->update(['visibility' => KnowiiSpaceVisibility::Groups]);
    expect(mineApi()->json('data.0'))->toMatchArray(['next' => null, 'completed_at' => null]);
});

test('a person who started nothing gets the communities that have a program for them, and nothing else', function () {
    mineProgram('Notes that work');
    mineProgram('One good page');
    Program::factory()->create(['community_id' => $this->second->id, 'title' => MINE_SECRET]);
    Program::factory()->archived()->create(['community_id' => $this->second->id, 'title' => MINE_SECRET]);
    $other = mineProgram(MINE_SECRET, community: communityWithMembers()['community']);

    $page = minePage(route('my-programs.index'));
    expect($page['programs']['items'])->toBe([])
        ->and($page['communities'])->toBe([['cuid' => $this->community->cuid, 'name' => 'Knowledge Garden', 'slug' => $this->community->slug, 'programs_count' => 2]])
        ->and($page['hasPrograms'])->toBeFalse()
        ->and(json_encode([$page['programs'], $page['communities']]))->not->toContain(MINE_SECRET)->not->toContain($other->community->cuid);
});

test('a start in a community that the person is not in any more, and one in a personal community, are in no list', function () {
    $program = mineStart(mineProgram('Read music', community: $this->second), 1);
    // Past the actions: the end of a membership takes the starts with it
    DB::table('community_members')->where('community_id', $this->second->id)->where('user_id', $this->c['member']->id)->delete();
    expect(mineApi()->json('data'))->toBe([])->and(minePage(route('dashboard')))->toMatchArray(['programs' => [], 'hasPrograms' => false]);

    $this->second->users()->attach($this->c['member'], ['role' => 'member']);
    expect(mineApi()->json('data.*.cuid'))->toBe([$program->cuid]);
    $this->second->update(['visibility' => KnowiiCommunityVisibility::Personal]);
    expect(mineApi()->json('data'))->toBe([]);
});

test('the list comes in pages of 20', function () {
    foreach (range(1, 21) as $n) {
        mineStart(mineProgram('Program '.$n, 1));
    }

    expect(minePage(route('my-programs.index'))['programs'])->items->toHaveCount(20)->pagination->toMatchArray(['totalCount' => 21, 'nextOffset' => 20])
        ->and(mineApi('?offset=20')->assertJsonPath('metadata.pagination.totalCount', 21)->json('data.*.title'))->toBe(['Program 1'])
        ->and(mineApi()->json('data'))->toHaveCount(20);
});

test('a visitor signs in first, and a token needs programs:read', function () {
    $this->get(route('my-programs.index'))->assertRedirect(route('login'));
    $this->getJson(ApiRoutes::path(ApiRoutes::USER_PROGRAMS))->assertUnauthorized();
    mineApi(abilities: ['programs:write', 'communities:read'])->assertForbidden();
    mineApi(abilities: ['programs:read'])->assertOk();
});

test('a token without the ability to read pages gets the place of the next step, and not what it is', function () {
    $program = mineStart(mineProgram('Notes that work'));

    $next = mineApi(abilities: ['programs:read'])->json('data.0.next');
    expect($next)->toMatchArray(['cuid' => ProgramStep::query()->where('program_id', $program->id)->orderBy('position')->firstOrFail()->cuid, 'title' => null, 'target' => null])
        ->and(json_encode($next))->not->toContain('Lesson');
});

// ---------------------------------------------------------------------------------------------------------------------
// The dashboard and the home
// ---------------------------------------------------------------------------------------------------------------------

test('the dashboard has the three programs of the last activity that run, of every community', function () {
    foreach (['One', 'Two', 'Three', 'Four'] as $index => $title) {
        mineStart(mineProgram($title, community: $index % 2 === 0 ? $this->community : $this->second));
    }
    mineStart(mineProgram('Completed'), 2);

    $page = minePage(route('dashboard'));
    expect(array_column($page['programs'], 'title'))->toBe(['Four', 'Three', 'Two'])
        ->and($page['programs'][0]['community']['name'])->toBe('Evening Choir')
        ->and($page['showCommunity'])->toBeTrue()
        ->and(minePage(route('dashboard'), 'admin'))->toMatchArray(['programs' => [], 'hasPrograms' => false, 'showCommunity' => false]);
});

test('after a program, the home names the first one after it that the person can start and did not start', function () {
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Gold']);
    $closed = Program::factory()->published()->forGroups($group)->create(['community_id' => $this->community->id, 'title' => 'For a group']);
    [$draft, $letters, $page] = [Program::factory()->create(['community_id' => $this->community->id, 'title' => MINE_SECRET]), mineProgram('Letters'), mineProgram('One good page')];
    mineLink($page, $draft, $closed, $letters);

    mineStart($page, 1);
    expect(mineHome())->toMatchArray(['afterProgram' => null])->toHaveKey('runningProgram.cuid', $page->cuid);
    mineStart($page, 2);
    $home = mineHome();
    expect($home['runningProgram'])->toBeNull()
        ->and($home['afterProgram']['completed'])->toBe(['cuid' => $page->cuid, 'title' => 'One good page'])
        ->and($home['afterProgram']['next'])->toMatchArray(['cuid' => $letters->cuid, 'for_whom' => 'For Letters', 'can_start' => true])
        ->and(json_encode($home['afterProgram']))->not->toContain(MINE_SECRET);

    // 30 days, or another start
    $this->travel(29)->days();
    expect(mineHome()['afterProgram'])->not->toBeNull();
    $this->travel(2)->days();
    expect(mineHome()['afterProgram'])->toBeNull();
});

test('the home passes a next program that the person completed before', function () {
    [$letters, $page, $music] = [mineProgram('Letters'), mineProgram('One good page'), mineProgram('Read music')];
    mineLink($page, $letters, $music);
    mineStart($letters, 2);
    mineStart($page, 2);

    expect(mineHome()['afterProgram']['next']['title'])->toBe('Read music');
});

test('the home names no next program once the person started another one, and none when there is none to start', function () {
    [$letters, $page, $waits] = [mineProgram('Letters'), mineProgram('One good page'), mineProgram('Waits', 1)];
    mineLink($page, $letters);
    mineStart($page, 2);
    expect(mineHome()['afterProgram']['next']['title'])->toBe('Letters');

    // Its only step is closed, so it is not the running one. The person chose it all the same
    Space::query()->whereKey(ProgramStep::query()->where('program_id', $waits->id)->sole()->page->space_id)->update(['visibility' => KnowiiSpaceVisibility::Groups]);
    mineStart($waits);
    expect(mineHome())->toMatchArray(['runningProgram' => null, 'afterProgram' => null]);
    ProgramEnrolment::query()->where('program_id', $waits->id)->delete();

    $waits->delete();
    $letters->update(['state' => KnowiiProgramState::Archived]);
    expect(mineHome()['afterProgram'])->toBeNull();
    $letters->update(['state' => KnowiiProgramState::Published]);
    mineStart($letters, 2);
    expect(mineHome()['afterProgram'])->toBeNull();
});

test('after a program for which the team chose nothing, the home says how many programs the person can start and did not start', function () {
    $group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Gold']);
    Program::factory()->published()->forGroups($group)->create(['community_id' => $this->community->id, 'title' => MINE_SECRET]);
    Program::factory()->create(['community_id' => $this->community->id, 'title' => MINE_SECRET]);
    Program::factory()->published()->create(['community_id' => $this->community->id, 'title' => MINE_SECRET])->update(['state' => KnowiiProgramState::Archived]);
    mineProgram(MINE_SECRET, community: $this->second);
    [$before, $page] = [mineProgram('Done before'), mineProgram('One good page')];
    mineStart($before, 2);
    mineStart($page, 2);
    // Nothing to offer: no card
    expect(mineHome()['afterProgram'])->toBeNull();

    $letters = mineProgram('Letters');
    $home = mineHome()['afterProgram'];
    expect($home)->toBe(['completed' => ['cuid' => $page->cuid, 'title' => 'One good page'], 'next' => null, 'other_programs' => ['count' => 1, 'program' => ['title' => 'Letters', 'slug' => $letters->slug]]])
        ->and(json_encode($home))->not->toContain(MINE_SECRET);

    // A program that the team chose and that the person cannot start or did already is no way on
    mineLink($page, $before);
    mineProgram('Read music');
    expect(mineHome()['afterProgram'])->toMatchArray(['next' => null, 'other_programs' => ['count' => 2, 'program' => null]]);

    // The choice of the team comes first
    ProgramLink::query()->where('program_id', $page->id)->update(['next_program_id' => $letters->id]);
    expect(mineHome()['afterProgram'])->toMatchArray(['other_programs' => null])->toHaveKey('next.title', 'Letters');
});

// ---------------------------------------------------------------------------------------------------------------------
// The queries (design 6.8)
// ---------------------------------------------------------------------------------------------------------------------

test('each place takes the same number of queries for 1 program and for 10, and 20 at most', function () {
    // Each start moves the clock by a minute, and the first visit of a new day writes its date: far from midnight
    $this->travelTo(now()->setTime(12, 0));
    $places = [
        '"Your programs"' => [route('my-programs.index'), 'Programs/Mine', ['programs', 'communities']],
        'the dashboard' => [route('dashboard'), 'Dashboard', ['programs']],
        'the home' => [route('communities.show', ['communitySlug' => $this->community->slug]), 'Communities/Show', ['runningProgram', 'afterProgram']],
    ];
    // On top of the shell: the account, and the community of the address with what its page always reads
    $cost = fn (string $url, string $component, array $only): int => mineQueries(fn () => minePage($url, only: $only, component: $component)) - mineQueries(fn () => minePage($url, only: ['none'], component: $component));
    $with = function () use ($places, $cost): array {
        return array_map(fn (array $place): int => $cost(...$place), $places);
    };
    // The first visit of the day writes its date
    $with();
    $none = $with();
    // The person without a start: nothing on the dashboard but the question itself
    expect($none['the home'])->toBe(1);

    $step = function (Program $program): void {
        // Every kind of step, also in a hidden space and in one that shows its lock
        $group = SpaceGroup::factory()->create(['community_id' => $program->community_id]);
        foreach ([['visibility' => KnowiiSpaceVisibility::Groups], ['visibility' => KnowiiSpaceVisibility::Groups, 'show_locked' => true]] as $space) {
            ProgramStep::factory()->inStage($program->stages()->sole())->toPage(Page::factory()->inSpace(Space::factory()->inGroup($group)->create(['type' => 'pages', ...$space]))->create())->create(['position' => 5]);
        }
        ProgramStep::factory()->inStage($program->stages()->sole())->to(KnowiiProgramStepKind::Event, Event::factory()->inSpace(Space::factory()->inGroup($group)->create(['type' => 'events', 'visibility' => KnowiiSpaceVisibility::Members]))->create())->create(['position' => 6]);
        $resources = Space::factory()->inGroup($group)->create(['type' => 'resources', 'visibility' => KnowiiSpaceVisibility::Members]);
        ProgramStep::factory()->inStage($program->stages()->sole())->to(KnowiiProgramStepKind::Resource, CommunityResource::factory()->create(['space_id' => $resources->id]))->create(['position' => 7]);
        $course = Space::factory()->inGroup($group)->create(['type' => 'course', 'visibility' => KnowiiSpaceVisibility::Members]);
        Page::factory()->inSpace($course)->create();
        ProgramStep::factory()->inStage($program->stages()->sole())->to(KnowiiProgramStepKind::Space, $course)->create(['position' => 8]);
    };
    $first = mineProgram('One');
    $step($first);
    mineStart($first);
    $one = $with();
    foreach (range(2, 10) as $n) {
        $program = mineProgram('Program '.$n, community: $n % 2 === 0 ? $this->community : $this->second);
        $step($program);
        mineStart($program);
    }

    // The numbers of the design, 6.8
    expect($one)->toBe(['"Your programs"' => 20, 'the dashboard' => 18, 'the home' => 17])->and($with())->toBe($one);
});

test('the dashboard of a person without a start takes no query more than on an instance without programs, and one for the cohorts', function () {
    $visit = fn (): int => mineQueries(fn () => minePage(route('dashboard')));
    $visit();
    $with = $visit();
    config()->set('features.off', ['cohorts']);
    expect($visit())->toBe($with - 1);
    config()->set('features.off', ['programs']);

    expect($visit())->toBe($with - 1);
});

test('the end of a program costs the home less than the program did', function () {
    $page = mineProgram('One good page');
    mineLink($page, mineProgram('Letters'));
    $home = fn (): int => mineQueries(fn () => minePage(route('communities.show', ['communitySlug' => $this->community->slug]), only: ['runningProgram', 'afterProgram'], component: 'Communities/Show'));
    mineStart($page, 1);
    $home();
    $running = $home();
    mineStart($page, 2);

    expect($home())->toBeLessThan($running);
    // One query more, whatever the number of programs
    $chosen = $home();
    ProgramLink::query()->delete();
    expect($home())->toBeLessThanOrEqual($chosen + 1);
    mineProgram('Read music');
    expect($home())->toBeLessThanOrEqual($chosen + 1)->toBeLessThan($running);
});
