<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Cohort;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\Program;
use App\Models\User;
use App\Support\CohortNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->travelTo('2027-02-10 10:00:00');
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    foreach (['host', 'kept', 'in'] as $name) {
        $this->c[$name] = User::factory()->withUserProfile()->create(['name' => "Qx{$name}"]);
        $this->community->users()->attach($this->c[$name], ['role' => 'member']);
    }
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id]);
});

/** A cohort with its host. Each one of these people said yes to it */
function pageCohort(string $title, string $from, string $to, array $fields = [], array $in = [], ?Program $program = null): Cohort
{
    $of = Cohort::factory()->of($program ?? test()->program)->hostedBy(test()->c['host'])->open();

    return ($in === [] ? $of : $of->havingIn(...$in))->create(['title' => $title, 'starts_on' => $from, 'ends_on' => $to, ...$fields]);
}

/** The page of a person: a visit, or the reload of these props */
function cohortPage(string $who, string $route, array $of = [], array $only = [], string $component = ''): TestResponse
{
    $t = test();
    app('auth')->forgetGuards();
    $in = ['communitySlug' => $t->community->slug, 'programSlug' => $t->program->slug, ...$of];
    $address = route($route, in_array($route, ['dashboard', 'my-programs.index'], true) ? [] : ($route === 'communities.show' ? ['communitySlug' => $in['communitySlug']] : $in));

    return $t->actingAs(User::query()->findOrFail($t->c[$who]->id), 'web')->get($address, [
        'X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        ...($only === [] ? [] : ['X-Inertia-Partial-Component' => $component, 'X-Inertia-Partial-Data' => implode(',', $only)]),
    ]);
}

/** @return list<string> The cohorts that a page shows, in its order */
function cohortsOn(string $who, string $route, array $of = []): array
{
    return array_column(cohortPage($who, $route, $of)->assertOk()->json('props.cohorts'), 'title');
}

test('without a cohort no page shows one, and a cohort of another program or of another community is not there', function () {
    $elsewhere = communityWithMembers();
    $elsewhere['community']->users()->attach($this->c['member'], ['role' => 'member']);
    pageCohort('Of the other program', '2027-02-03', '2027-03-12', ['entry' => 'door'], program: Program::factory()->published()->create(['community_id' => $this->community->id]));
    Cohort::factory()->of(Program::factory()->published()->create(['community_id' => $elsewhere['community']->id]))->open()->keepingPlacesFor($this->c['member'])->create(['title' => 'Elsewhere']);

    expect(cohortsOn('owner', 'programs.show'))->toBe([])->and(cohortsOn('member', 'programs.show'))->toBe([])
        ->and(cohortsOn('member', 'communities.show'))->toBe([])
        ->and(cohortsOn('member', 'dashboard'))->toBe(['Elsewhere'])->and(cohortsOn('owner', 'dashboard'))->toBe([]);

    config()->set('features.off', ['cohorts']);
    expect(cohortsOn('member', 'dashboard'))->toBe([])->and(cohortsOn('owner', 'programs.show'))->toBe([]);
});

test('the page of a program gives each reader the cohorts that they can use, in one order', function (string $who, array $titles) {
    pageCohort('With a place', '2027-02-10', '2027-03-20', ['entry' => 'door']);
    pageCohort('Full', '2027-02-09', '2027-03-20', ['entry' => 'door', 'places' => 1], [$this->c['owner']]);
    pageCohort('Entry over', '2027-02-01', '2027-03-20', ['entry' => 'door', 'entry_until' => '2027-02-09']);
    pageCohort('Named', '2027-02-15', '2027-03-20', in: [$this->c['in']]);
    Cohort::factory()->of($this->program)->open()->keepingPlacesFor($this->c['kept'])->create(['title' => 'Kept', 'starts_on' => '2027-03-01', 'ends_on' => '2027-04-01']);
    pageCohort('Draft', '2027-02-20', '2027-03-20', ['state' => 'draft']);
    pageCohort('Over', '2026-12-01', '2027-02-09', ['entry' => 'door'], [$this->c['member']]);

    expect(cohortsOn($who, 'programs.show'))->toBe($titles);
})->with([
    'a member who was in one that is over' => ['member', ['Over', 'With a place', 'Full']],
    'a person with a kept place' => ['kept', ['Kept', 'With a place', 'Full']],
    'a person who is in one' => ['in', ['Named', 'With a place', 'Full']],
    'a host' => ['host', ['Entry over', 'Full', 'With a place', 'Named', 'Draft']],
    'who writes the programs, and is in one' => ['owner', ['Full', 'With a place', 'Entry over', 'Named', 'Draft', 'Kept']],
]);

test('of several cohorts of one person, a page shows the one that runs, else the next one, else the last one that ended', function (array $cohorts, array $shown) {
    foreach ($cohorts as $title => [$from, $to]) {
        pageCohort($title, $from, $to, in: [$this->c['in']]);
        $this->travel(1)->minutes();
    }
    expect(cohortsOn('in', 'programs.show'))->toBe($shown)->and(cohortsOn('in', 'communities.show'))->toBe([$shown[0]])->and(cohortsOn('in', 'my-programs.index'))->toBe([$shown[0]]);
})->with([
    'the one that runs' => [['Next' => ['2027-02-15', '2027-03-15'], 'Now' => ['2027-02-01', '2027-02-20'], 'Last' => ['2027-01-01', '2027-02-01']], ['Now', 'Next']],
    'the next one' => [['Later' => ['2027-03-15', '2027-04-15'], 'Next' => ['2027-02-15', '2027-03-15'], 'Last' => ['2027-01-01', '2027-02-01']], ['Next', 'Later']],
    'the last one that ended' => [['Last' => ['2026-10-01', '2027-02-01'], 'Older' => ['2026-11-01', '2027-01-15']], ['Last']],
    'the latest entry' => [['First' => ['2027-02-01', '2027-02-20'], 'Second' => ['2027-01-20', '2027-02-25']], ['Second', 'First']],
]);

test('the address of a cohort is the page of the program for who is in it, and the page with the notice for the others who know of it', function () {
    $now = pageCohort('Now', '2027-02-01', '2027-03-15', ['places' => 3], [$this->c['in']]);
    $over = pageCohort('Over', '2026-12-01', '2027-02-01', in: [$this->c['in']]);
    $now->placesKept()->create(['cohort_id' => $now->id, 'community_id' => $this->community->id, 'user_id' => $this->c['kept']->id, 'given_by_id' => $this->c['host']->id, 'given_at' => now()]);
    $address = ['cohortSlug' => $over->slug];
    cohortPage('in', 'programs.cohort', $address)->assertOk()->assertJsonPath('component', 'Programs/Show')->assertJsonPath('props.cohorts.0.title', 'Over')->assertJsonPath('props.cohorts.1.title', 'Now');
    cohortPage('in', 'programs.cohort', $address, ['cohorts'], 'Programs/Show')->assertOk()->assertJsonPath('props.cohorts.0.title', 'Over');
    $address = ['cohortSlug' => $now->slug];
    cohortPage('kept', 'programs.cohort', $address)->assertOk()->assertJsonPath('component', 'Programs/Cohort')->assertJsonPath('props.cohort.mine.state', 'kept')->assertJsonPath('props.cohort.mine.kept_by', 'Qxhost')
        ->assertJsonPath('props.cohort.notice.key', CohortNotice::key($now))->assertJsonPath('props.program.title', $this->program->title)->assertJsonPath('props.program.can_start', true)->assertJsonPath('props.program.counts.steps', 0);
    cohortPage('host', 'programs.cohort', $address)->assertOk()->assertJsonPath('component', 'Programs/Cohort')->assertJsonPath('props.cohort.mine.state', 'host')->assertJsonPath('props.cohort.kept_count', 1);
    // Nobody else learns that it exists, and who left knows of it no more than they do
    CohortMember::query()->where('cohort_id', $now->id)->update(['ended_at' => now(), 'end_reason' => 'taken_out']);
    foreach (['member', 'in'] as $who) {
        cohortPage($who, 'programs.cohort', $address)->assertNotFound();
        cohortPage($who, 'programs.cohort', ['cohortSlug' => 'no-such-cohort'])->assertNotFound();
    }
    $now->update(['entry' => 'door']);
    cohortPage('in', 'programs.cohort', $address)->assertOk()->assertJsonPath('component', 'Programs/Cohort')->assertJsonPath('props.cohort.mine.refusal.reason', 'taken_out');
    cohortPage('outsider', 'programs.cohort', $address)->assertForbidden();
});

test('a kept place without a name to show is there all the same', function () {
    Cohort::factory()->of($this->program)->hostedBy($this->c['host'])->open()->keepingPlacesFor($this->c['kept'])->create(['starts_on' => '2027-02-05', 'ends_on' => '2027-03-15']);
    CohortPlace::query()->update(['given_by_id' => $this->c['host']->id]);
    $mine = fn (): array => cohortPage('kept', 'dashboard')->assertOk()->json('props.cohorts.0.mine');
    $this->c['host']->blockedUsers()->attach($this->c['kept'], ['created_at' => now()]);
    expect($mine())->toMatchArray(['state' => 'kept', 'kept_by' => 'Qxhost', 'can_enter' => true]);
    $this->c['kept']->blockedUsers()->attach($this->c['host'], ['created_at' => now()]);
    expect($mine())->toMatchArray(['state' => 'kept', 'kept_by' => null, 'can_enter' => true]);
});

test('the cards are the kept places first, then one cohort for each program of the person, and no cohort that they only host', function () {
    $other = Program::factory()->published()->create(['community_id' => $this->community->id]);
    pageCohort('In', '2027-02-01', '2027-03-15', in: [$this->c['kept']]);
    pageCohort('In, later', '2027-03-20', '2027-04-15', in: [$this->c['kept']]);
    pageCohort('In, of the other program', '2027-02-01', '2027-03-15', in: [$this->c['kept']], program: $other);
    foreach (['Kept' => '2027-03-15', 'Kept and over' => '2027-02-09'] as $title => $until) {
        Cohort::factory()->of($this->program)->open()->keepingPlacesFor($this->c['kept'])->create(['title' => $title, 'starts_on' => '2027-02-05', 'ends_on' => $until]);
    }

    $home = cohortPage('kept', 'communities.show')->assertOk()->assertJsonPath('props.cohorts.0.program.slug', $this->program->slug)->assertJsonPath('props.cohorts.0.community.slug', $this->community->slug)->json('props.cohorts');
    expect(array_column($home, 'title'))->toBe(['Kept', 'In', 'In, of the other program'])
        ->and(cohortsOn('kept', 'dashboard'))->toBe(array_column($home, 'title'))->and(cohortsOn('kept', 'my-programs.index'))->toBe(array_column($home, 'title'))
        ->and(cohortsOn('host', 'communities.show'))->toBe([]);
});

test('the form of a new cohort is for who writes the programs, and for a published program', function () {
    $new = fn (string $who): TestResponse => cohortPage($who, 'programs.cohort.create');
    $new('owner')->assertOk()->assertJsonPath('component', 'Programs/CohortForm')->assertJsonPath('props.cohort', null)->assertJsonPath('props.program.cuid', $this->program->cuid);
    pageCohort('Now', '2027-02-01', '2027-03-15', ['entry' => 'door'], [$this->c['in']]);
    foreach (['host', 'in', 'member', 'outsider'] as $who) {
        $new($who)->assertForbidden();
    }
    // The page of the program says who gets the button. No other page works it out
    $button = fn (string $who): ?bool => cohortPage($who, 'programs.show')->assertOk()->json('props.canMakeCohort');
    expect($button('owner'))->toBeTrue()->and($button('host'))->toBeFalse()->and($button('member'))->toBeFalse();
    $this->program->update(['state' => 'archived']);
    expect($button('owner'))->toBeFalse();
    $new('owner')->assertRedirect(route('programs.show', ['communitySlug' => $this->community->slug, 'programSlug' => $this->program->slug]))->assertStatus(303);

    config()->set('features.off', ['cohorts']);
    $this->program->update(['state' => 'published']);
    expect($button('owner'))->toBeFalse();
    $new('owner')->assertNotFound();
});

test('the settings of a cohort are for its hosts and for who writes the programs, and only the second ones manage it', function () {
    $cohort = pageCohort('Now', '2027-02-01', '2027-03-15', [], [$this->c['in']]);
    $address = ['cohortSlug' => $cohort->slug];
    foreach (['owner' => true, 'host' => false] as $who => $manages) {
        cohortPage($who, 'programs.cohort.edit', $address)->assertOk()->assertJsonPath('component', 'Programs/CohortForm')->assertJsonPath('props.cohort.cuid', $cohort->cuid)->assertJsonPath('props.cohort.state', 'open');
        cohortPage($who, 'programs.cohort', $address)->assertOk()->assertJsonPath('props.canManage', $manages);
    }
    cohortPage('in', 'programs.cohort.edit', $address)->assertForbidden();
    cohortPage('member', 'programs.cohort.edit', $address)->assertNotFound();
    cohortPage('owner', 'programs.cohort.edit', ['cohortSlug' => 'no-such-cohort'])->assertNotFound();
});

test('each page of a cohort is for the people who may read it, whoever asks', function (string $who, array $pages) {
    $this->community->update(['moderator_permissions' => [...$this->community->moderatorPermissions(), 'manage_spaces' => $who === 'moderator with the right']]);
    $this->c['moderator with the right'] = $this->c['moderator'];
    $this->c['manager in it'] = $this->c['admin'];
    $cohort = pageCohort('Now', '2027-02-01', '2027-03-15', [], [$this->c['in'], ...($who === 'manager in it' ? [$this->c['admin']] : [])]);
    $cohort->placesKept()->create(['cohort_id' => $cohort->id, 'community_id' => $this->community->id, 'user_id' => $this->c['kept']->id, 'given_by_id' => $this->c['host']->id, 'given_at' => now()]);
    $asked = [];
    foreach (['programs.cohort', 'programs.cohort.host', 'programs.cohort.edit', 'programs.cohort.create'] as $route) {
        $answer = cohortPage($who, $route, $route === 'programs.cohort.create' ? [] : ['cohortSlug' => $cohort->slug]);
        $asked[] = $answer->status() === 200 ? $answer->json('component').match ($answer->json('props.canManage')) {
            true => ', all', false => '', default => ''
        } : $answer->status();
    }
    expect($asked)->toBe($pages);
})->with([
    'the owner' => ['owner', ['Programs/Cohort, all', 'Programs/Cohort, all', 'Programs/CohortForm', 'Programs/CohortForm']],
    'an admin' => ['admin', ['Programs/Cohort, all', 'Programs/Cohort, all', 'Programs/CohortForm', 'Programs/CohortForm']],
    'an admin who is in it' => ['manager in it', ['Programs/Show', 'Programs/Cohort, all', 'Programs/CohortForm', 'Programs/CohortForm']],
    'a moderator with the right' => ['moderator with the right', ['Programs/Cohort, all', 'Programs/Cohort, all', 'Programs/CohortForm', 'Programs/CohortForm']],
    'a moderator without it' => ['moderator', [404, 404, 404, 403]],
    'a host who is a member' => ['host', ['Programs/Cohort', 'Programs/Cohort', 'Programs/CohortForm', 403]],
    'a person who is in it' => ['in', ['Programs/Show', 403, 403, 403]],
    'a person with a kept place' => ['kept', ['Programs/Cohort', 403, 403, 403]],
    'a member' => ['member', [404, 404, 404, 403]],
    'a person of another community' => ['outsider', [403, 403, 403, 403]],
]);

test('the cohorts that are over are there for who runs them, the last one first, and for nobody else', function () {
    $ended = ['entry' => 'door'];
    pageCohort('Long ago', '2026-10-01', '2026-11-01', $ended, [$this->c['in'], $this->c['admin']]);
    pageCohort('Over', '2026-12-01', '2027-02-09', $ended, [$this->c['in']]);
    pageCohort('Last day', '2026-12-01', '2027-02-10', $ended, [$this->c['in']]);
    Cohort::factory()->of($this->program)->open()->keepingPlacesFor($this->c['kept'])->create(['title' => 'Of another host', 'starts_on' => '2026-12-20', 'ends_on' => '2027-01-10']);
    $over = fn (string $who): array => array_column(cohortPage($who, 'programs.show')->assertOk()->json('props.cohortsOver'), 'title');
    foreach (['owner', 'admin'] as $who) {
        expect($over($who))->toBe(['Over', 'Of another host', 'Long ago'], $who);
    }
    expect($over('host'))->toBe(['Over', 'Long ago']);
    foreach (['in', 'kept', 'member', 'moderator'] as $who) {
        expect($over($who))->toBe([], $who);
    }
    // The page says where each one leads: a person who was in it has another address for the page of its hosts
    expect(array_column(array_column(cohortPage('admin', 'programs.show')->json('props.cohortsOver'), 'mine'), 'state'))->toBe(['none', 'none', 'in']);
    config()->set('features.off', ['cohorts']);
    expect($over('owner'))->toBe([]);
});

test('the page of the program has no cohort that the reader does not know of', function () {
    // A place in a draft is one that nobody told them of
    Cohort::factory()->of($this->program)->hostedBy($this->c['host'])->keepingPlacesFor($this->c['kept'])->create(['title' => 'A draft', 'state' => 'draft', 'starts_on' => '2027-03-01', 'ends_on' => '2027-04-01']);
    pageCohort('By name', '2027-03-02', '2027-04-02', ['entry' => 'named']);
    pageCohort('By the door', '2027-03-03', '2027-04-03', ['entry' => 'door']);
    $shown = fn (string $who): array => array_column(cohortPage($who, 'programs.show')->assertOk()->json('props.cohorts'), 'title');
    foreach (['member', 'moderator', 'kept'] as $who) {
        expect($shown($who))->toBe(['By the door'], $who);
    }
    foreach (['owner', 'admin', 'host'] as $who) {
        expect($shown($who))->toEqualCanonicalizing(['By the door', 'A draft', 'By name']);
    }
});

test('the page of the program asks at most 4 queries more, for 8 and for 60 people', function (string $who) {
    $ask = function () use ($who): int {
        // The first page of a process reads things that no later one reads
        cohortPage($who, 'programs.show')->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        cohortPage($who, 'programs.show')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $without = $ask();
    $cohort = pageCohort('Now', '2027-02-01', '2027-03-15', ['entry' => 'door', 'places' => 100], [$this->c['in']]);
    $fill = function (int $people) use ($cohort): void {
        $new = User::factory()->count($people)->create();
        CohortMember::query()->insert($new->map(fn (User $person): array => ['cohort_id' => $cohort->id, 'community_id' => $this->community->id, 'user_id' => $person->id, 'notice_at' => now(), 'notice_version' => 1, 'entered_at' => now()])->all());
    };
    // Who is in it has the access of the cohort from now on: the rest of the page is the one of before
    $fill(7);
    $small = $ask();
    $fill(52);
    expect($ask())->toBe($small)->and($small - $without)->toBeGreaterThan(0)->toBeLessThanOrEqual(4);
})->with(['member', 'in', 'host', 'owner']);
