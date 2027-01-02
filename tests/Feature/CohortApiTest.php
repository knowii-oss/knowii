<?php

use App\Enums\KnowiiCohortState;
use App\Events\AccessGroups\AccessGroupsChanged;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\Cohort;
use App\Models\CohortHost;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

/*
 * The cohorts of a program by the API (#2062, ADR 0108): who can do what, the fields and their days, the states, and the plan of the community.
 */

const COHORT_FIELDS = ['title' => 'Spring 2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-04-11'];

beforeEach(function () {
    $this->travelTo('2027-02-10 10:00:00');
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->c['manager'] = $this->c['moderator'];
    foreach (['plain moderator' => 'moderator', 'host' => 'member'] as $name => $role) {
        $this->c[$name] = User::factory()->withUserProfile()->create();
        $this->community->users()->attach($this->c[$name], ['role' => $role]);
    }
    $this->program = Program::factory()->published()->create(['community_id' => $this->community->id]);
});

/**
 * Only the manager, of the two moderators, has the right: it is a setting of the community, so the plain one acts in its own request
 */
function cohortCall(string $who, string $method, string $path = '', array $body = []): TestResponse
{
    $t = test();
    $t->community->update(['moderator_permissions' => [...$t->community->moderatorPermissions(), 'manage_spaces' => $who === 'manager']]);
    app('auth')->forgetGuards();

    return $t->actingAs(User::query()->findOrFail($t->c[$who]->id))->json($method, "/api/v1/communities/{$t->community->cuid}/programs/{$t->program->cuid}/cohorts{$path}", $body);
}

function aCohort(string $kind): Cohort
{
    $of = Cohort::factory()->of(test()->program)->hostedBy(test()->c['host']);

    return match ($kind) {
        'draft' => $of->byTheDoor()->create(),
        'open, named' => $of->open()->create(),
        'open, by the door' => $of->open()->byTheDoor()->create(),
        'closed' => $of->closed()->byTheDoor()->create(),
    };
}

// ---------------------------------------------------------------------------------------------------------------------
// Who can do what (section 11 of the design)
// ---------------------------------------------------------------------------------------------------------------------

test('each person gets the answer of their role for each act', function (string $who, array $knows, int $run, int $write, int $make) {
    expect(cohortCall($who, 'POST', '', COHORT_FIELDS)->status())->toBe($make, 'make');
    Cohort::query()->delete();
    foreach (['draft', 'open, named', 'open, by the door', 'closed'] as $kind) {
        $isKnown = in_array($kind, $knows, true);
        $acts = [['GET', '', [], 200], ['PATCH', '', ['places' => 12], $run], ['POST', '/open', [], $run], ['POST', '/close', [], $run], ['PUT', '/hosts', ['hosts' => [$this->c['host']->cuid]], $write], ['DELETE', '', [], $write === 200 ? 204 : $write]];
        foreach ($acts as [$method, $path, $body, $status]) {
            $cohort = aCohort($kind);
            $before = $cohort->fresh()->getAttributes();
            expect(cohortCall($who, $method, "/{$cohort->cuid}{$path}", $body)->status())->toBe(match (true) {
                ! $isKnown => 404,
                $kind === 'draft' && $path === '/close' && $status === 200 => 409,
                default => $status,
            }, "{$who}: {$method} {$path} of {$kind}");
            if (! $isKnown || $status >= 400) {
                expect($cohort->fresh()?->getAttributes())->toBe($before);
            }
        }
        // The list has the ones that the person knows of
        Cohort::query()->delete();
        $cohort = aCohort($kind);
        $list = cohortCall($who, 'GET');
        $who === 'outsider' ? $list->assertNotFound() : expect($list->assertOk()->json('data.*.cuid'))->toBe($isKnown ? [$cohort->cuid] : []);
        // What only the people who run it read
        ! $isKnown || expect(array_key_exists('state', $list->json('data.0')))->toBe($run === 200)->and(array_key_exists('entry', $list->json('data.0')))->toBe($run === 200);
        Cohort::query()->delete();
    }
})->with([
    // The cohorts that they know of, then: change, open and close; name the hosts and delete; make
    'owner' => ['owner', ['draft', 'open, named', 'open, by the door', 'closed'], 200, 200, 201],
    'admin' => ['admin', ['draft', 'open, named', 'open, by the door', 'closed'], 200, 200, 201],
    'moderator who writes the programs' => ['manager', ['draft', 'open, named', 'open, by the door', 'closed'], 200, 200, 201],
    'moderator without the right' => ['plain moderator', ['open, by the door'], 403, 403, 403],
    'host' => ['host', ['draft', 'open, named', 'open, by the door', 'closed'], 200, 403, 403],
    'member' => ['member', ['open, by the door'], 403, 403, 403],
    'person outside' => ['outsider', [], 404, 404, 404],
]);

test('a cohort is under its own program and community only, and a visitor reads nothing', function () {
    $cohort = aCohort('open, by the door');
    $other = Program::factory()->published()->create(['community_id' => $this->community->id]);
    $base = "/api/v1/communities/{$this->community->cuid}/programs";
    $this->getJson("{$base}/{$this->program->cuid}/cohorts/{$cohort->cuid}")->assertUnauthorized();
    $this->actingAs($this->c['owner'])->getJson("{$base}/{$other->cuid}/cohorts/{$cohort->cuid}")->assertNotFound();
    $this->getJson("{$base}/{$this->program->cuid}/cohorts/{$cohort->cuid}")->assertOk();
    $elsewhere = Community::factory()->create(['owner_id' => $this->c['owner']->id]);
    $this->getJson("/api/v1/communities/{$elsewhere->cuid}/programs/{$this->program->cuid}/cohorts/{$cohort->cuid}")->assertNotFound();
});

// ---------------------------------------------------------------------------------------------------------------------
// The fields and the days
// ---------------------------------------------------------------------------------------------------------------------

test('a new cohort is a draft with its defaults, and the person who makes it is the host', function () {
    $this->c['owner']->forceFill(['time_zone' => 'Asia/Tokyo'])->save();
    $answer = cohortCall('owner', 'POST', '', [...COHORT_FIELDS, 'title' => "  Spring\n2027 ", 'state' => 'open', 'slug' => 'mine'])->assertCreated();
    $cohort = Cohort::query()->sole();

    expect($answer->json('data'))->toEqual([
        'cuid' => $cohort->cuid, 'title' => 'Spring 2027', 'slug' => 'spring-2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-04-11', 'entry_until' => '2027-03-08', 'time_zone' => 'Asia/Tokyo',
        'phase' => 'coming', 'places' => null, 'hosts' => [['cuid' => $this->c['owner']->cuid, 'name' => $this->c['owner']->name, 'username' => $this->c['owner']->username, 'avatar_url' => $this->c['owner']->avatar_url]],
        'created_at' => '2027-02-10T10:00:00.000000Z', 'updated_at' => '2027-02-10T10:00:00.000000Z', 'state' => 'draft', 'entry' => 'named', 'opened_at' => null,
        // The person in it, and the places (#2063): a host takes none
        'week' => null, 'weeks' => 6, 'places_left' => null, 'notice' => null, 'people_count' => 0, 'kept_count' => 0,
        'mine' => ['state' => 'host', 'kept_by' => null, 'entered_at' => null, 'notice_at' => null, 'notice_version' => null, 'can_enter' => false, 'refusal' => ['reason' => 'is_host', 'message' => 'A host of this cohort takes no place in it.']],
    ])->and(AccessGroup::query()->where('cohort_id', $cohort->id)->count())->toBe(1)
        ->and(reasonsFor($cohort->accessGroup, $this->c['owner']))->toBe(['cohort']);

    // The same title again: another slug
    cohortCall('owner', 'POST', '', COHORT_FIELDS)->assertJsonPath('data.slug', 'spring-2027-2');
});

test('a wrong field is refused with its name, and nothing is made', function (array $fields, int $status, string $error) {
    cohortCall('owner', 'POST', '', [...COHORT_FIELDS, ...$fields])->assertStatus($status)->assertJsonStructure(['errors' => [$error]]);
    expect(Cohort::query()->count())->toBe(0)->and(AccessGroup::query()->count())->toBe(0);
})->with([
    'no title' => [['title' => ' '], 400, 'title'],
    'a long title' => [['title' => str_repeat('a', 101)], 400, 'title'],
    'a day that does not exist' => [['starts_on' => '2027-02-30'], 400, 'starts_on'],
    'a moment in place of a day' => [['ends_on' => '2027-04-11T10:00:00Z'], 400, 'ends_on'],
    'a last day before the first one' => [['ends_on' => '2027-02-28'], 422, 'ends_on'],
    '732 days' => [['ends_on' => '2029-03-02'], 422, 'ends_on'],
    'an entry after the end' => [['entry_until' => '2027-04-12'], 422, 'entry_until'],
    'a zone that does not exist' => [['time_zone' => 'Mars/Olympus'], 400, 'time_zone'],
    'an entry of another kind' => [['entry' => 'paid'], 400, 'entry'],
    'no place' => [['places' => 0], 400, 'places'],
    '501 places' => [['places' => 501], 400, 'places'],
    'a part of a place' => [['places' => 1.5], 400, 'places'],
    'no host' => [['hosts' => []], 400, 'hosts'],
    'a host who does not exist' => [['hosts' => ['tz4a98xxat96iws9zmbrgj3a']], 400, 'hosts'],
]);

test('the limits are in: one day, 731 days, 500 places, and a short cohort has a short entry', function () {
    cohortCall('owner', 'POST', '', [...COHORT_FIELDS, 'ends_on' => '2027-03-01', 'places' => 500])->assertCreated()->assertJsonPath('data.entry_until', '2027-03-01')->assertJsonPath('data.places', 500);
    cohortCall('owner', 'POST', '', [...COHORT_FIELDS, 'ends_on' => '2029-02-28', 'entry_until' => null])->assertCreated()->assertJsonPath('data.entry_until', null);
});

test('the last day of the entry goes with the first day of the cohort while nobody names it', function () {
    $path = '/'.cohortCall('owner', 'POST', '', COHORT_FIELDS)->json('data.cuid');
    cohortCall('owner', 'PATCH', $path, ['starts_on' => '2027-03-15'])->assertOk()->assertJsonPath('data.entry_until', '2027-03-22');
    cohortCall('owner', 'PATCH', $path, ['ends_on' => '2027-03-20'])->assertJsonPath('data.entry_until', '2027-03-20')->assertJsonPath('data.starts_on', '2027-03-15');
    cohortCall('owner', 'PATCH', $path, ['starts_on' => '2027-03-21'])->assertUnprocessable()->assertJsonStructure(['errors' => ['ends_on']]);
    cohortCall('owner', 'PATCH', $path, ['entry_until' => null, 'starts_on' => '2027-03-10'])->assertJsonPath('data.entry_until', null);
    cohortCall('owner', 'PATCH', $path, ['starts_on' => '2027-03-11'])->assertJsonPath('data.entry_until', null)->assertJsonPath('data.slug', 'spring-2027');
});

test('the phase is the one of today in the time zone of the cohort', function (string $zone, string $start, string $end, array $moments) {
    $cohort = Cohort::factory()->of($this->program)->create(['time_zone' => $zone, 'starts_on' => $start, 'ends_on' => $end]);
    foreach ($moments as $moment => $phase) {
        $this->travelTo($moment);
        expect($cohort->fresh()->phase()->value)->toBe($phase, $moment);
    }
})->with([
    'the first place where a day starts' => ['Pacific/Kiritimati', '2027-03-01', '2027-03-02', ['2027-02-28 09:59:59' => 'coming', '2027-02-28 10:00:00' => 'running', '2027-03-02 09:59:59' => 'running', '2027-03-02 10:00:00' => 'ended']],
    'the last one' => ['Pacific/Pago_Pago', '2027-03-01', '2027-03-01', ['2027-03-01 10:59:59' => 'coming', '2027-03-01 11:00:00' => 'running', '2027-03-02 10:59:59' => 'running', '2027-03-02 11:00:00' => 'ended']],
    // 28 March has 23 hours, and 31 October has 25
    'a day of 23 hours' => ['Europe/Brussels', '2027-03-28', '2027-03-28', ['2027-03-27 22:59:59' => 'coming', '2027-03-27 23:00:00' => 'running', '2027-03-28 21:59:59' => 'running', '2027-03-28 22:00:00' => 'ended']],
    'a day of 25 hours' => ['Europe/Brussels', '2027-10-31', '2027-10-31', ['2027-10-30 21:59:59' => 'coming', '2027-10-30 22:00:00' => 'running', '2027-10-31 22:59:59' => 'running', '2027-10-31 23:00:00' => 'ended']],
    // The clock goes from 23:59:59 to 01:00 on 30 April
    'a day without a midnight' => ['Africa/Cairo', '2027-04-30', '2027-04-30', ['2027-04-29 21:59:59' => 'coming', '2027-04-29 22:00:00' => 'running', '2027-04-30 20:59:59' => 'running', '2027-04-30 21:00:00' => 'ended']],
]);

test('a change with the version of before is refused with the cohort of now, also in the same second', function () {
    $first = cohortCall('owner', 'POST', '', COHORT_FIELDS)->json('data');
    $path = '/'.$first['cuid'];
    $second = cohortCall('owner', 'PATCH', $path, ['title' => 'Spring', 'version_at' => $first['updated_at']])->assertOk()->json('data');

    cohortCall('admin', 'PATCH', $path, ['places' => 9, 'version_at' => $first['updated_at']])->assertConflict()->assertJsonPath('metadata.reason', 'cohort_changed')->assertJsonPath('data.title', 'Spring')->assertJsonPath('data.places', null);
    cohortCall('admin', 'PATCH', $path, ['places' => 9, 'version_at' => '2027-02-31T25:61:00Z'])->assertConflict();
    cohortCall('admin', 'PATCH', $path, ['places' => 9, 'version_at' => $second['updated_at']])->assertOk();
    // Nothing to change is no change
    $at = Cohort::query()->sole()->updated_at;
    cohortCall('admin', 'PATCH', $path, ['places' => 9])->assertOk();
    expect(Cohort::query()->sole()->updated_at->equalTo($at))->toBeTrue();
});

test('each field of a cohort is kept as it was sent, and the limit of places can go again', function () {
    $made = ['entry' => 'door', 'time_zone' => 'America/New_York', 'places' => 12];
    $path = '/'.cohortCall('owner', 'POST', '', [...COHORT_FIELDS, ...$made])->assertCreated()->assertJson(['data' => $made])->json('data.cuid');
    $changed = ['entry' => 'named', 'time_zone' => 'Asia/Tokyo', 'places' => null];
    cohortCall('owner', 'PATCH', $path, $changed)->assertOk()->assertJson(['data' => $changed]);
    cohortCall('owner', 'GET', $path)->assertJson(['data' => $changed]);
});

test('the words for a wrong day say how to write one', function (mixed $day) {
    cohortCall('owner', 'POST', '', [...COHORT_FIELDS, 'starts_on' => $day])->assertBadRequest()->assertJsonPath('errors.starts_on', ['Write a day as 2027-03-01']);
})->with(['another order' => '01/03/2027', 'a number' => 20270301, 'too early' => '1999-12-31', 'too late' => '2100-01-01']);

// ---------------------------------------------------------------------------------------------------------------------
// The states and the hosts
// ---------------------------------------------------------------------------------------------------------------------

test('a cohort opens, closes and opens again, and each second request changes nothing', function () {
    $cohort = aCohort('draft');
    $path = '/'.$cohort->cuid;
    cohortCall('host', 'POST', $path.'/open')->assertOk()->assertJsonPath('data.state', 'open')->assertJsonPath('data.opened_at', '2027-02-10T10:00:00.000000Z');
    $this->travel(1)->days();
    $at = $cohort->fresh()->updated_at;
    cohortCall('host', 'POST', $path.'/open')->assertOk();
    expect($cohort->fresh()->updated_at->equalTo($at))->toBeTrue();
    cohortCall('host', 'POST', $path.'/close')->assertJsonPath('data.state', 'closed');
    cohortCall('host', 'POST', $path.'/close')->assertOk();
    // The date of the first opening stays
    cohortCall('host', 'POST', $path.'/open')->assertJsonPath('data.state', 'open')->assertJsonPath('data.opened_at', '2027-02-10T10:00:00.000000Z');
});

test('the state refuses an opening, with the reason', function (Closure $change, string $reason) {
    $cohort = aCohort('draft');
    $change($cohort);
    cohortCall('owner', 'POST', "/{$cohort->cuid}/open")->assertConflict()->assertJsonPath('metadata.reason', $reason);
    expect($cohort->fresh()->state)->toBe(KnowiiCohortState::Draft);
})->with([
    'the last day is over' => [fn (Cohort $cohort) => $cohort->update(['starts_on' => '2027-01-01', 'ends_on' => '2027-02-09']), 'cohort_ended'],
    'the program is archived' => [fn (Cohort $cohort) => $cohort->program->update(['state' => 'archived']), 'program_not_published'],
    'no host' => [fn (Cohort $cohort) => CohortHost::query()->delete(), 'cohort_no_host'],
]);

test('only a published program gets a cohort, and a program with one stays published or archived', function () {
    foreach (['draft', 'archived'] as $state) {
        $this->program->update(['state' => $state]);
        cohortCall('owner', 'POST', '', COHORT_FIELDS)->assertConflict()->assertJsonPath('metadata.reason', 'program_not_published');
    }
    $this->program->update(['state' => 'published']);
    $cohort = aCohort('draft');
    $program = "/api/v1/communities/{$this->community->cuid}/programs/{$this->program->cuid}";

    foreach ([['DELETE', ''], ['POST', '/unpublish']] as [$method, $path]) {
        $this->actingAs($this->c['owner'])->json($method, $program.$path)->assertConflict()->assertJsonPath('metadata.reason', 'program_has_cohorts');
    }
    $this->postJson($program.'/archive')->assertOk();
    cohortCall('owner', 'GET', '/'.$cohort->cuid)->assertOk();
    cohortCall('owner', 'DELETE', '/'.$cohort->cuid)->assertNoContent();
    $this->deleteJson($program)->assertNoContent();
});

test('a new list of hosts gives and takes the rights and the access at once', function () {
    $cohort = aCohort('draft');
    [$host, $member] = [$this->c['host'], $this->c['member']];
    Event::fake([AccessGroupsChanged::class, SpaceTreeChanged::class]);
    cohortCall('owner', 'PUT', "/{$cohort->cuid}/hosts", ['hosts' => [$member->cuid]])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.cuid', $member->cuid);
    cohortCall('host', 'GET', '/'.$cohort->cuid)->assertNotFound();
    cohortCall('member', 'PATCH', '/'.$cohort->cuid, ['places' => 3])->assertOk();
    expect(reasonsFor($cohort->accessGroup, $host))->toBe([])->and(reasonsFor($cohort->accessGroup, $member))->toBe(['cohort']);

    Event::assertDispatched(AccessGroupsChanged::class, 1);
    Event::assertDispatched(SpaceTreeChanged::class, 1);

    // One person who is no member refuses the whole list, and eleven are too many
    foreach ([[$host->cuid, $this->c['outsider']->cuid], [...array_map(static fn (int $n): string => 'person'.$n, range(1, 11))]] as $hosts) {
        cohortCall('owner', 'PUT', "/{$cohort->cuid}/hosts", ['hosts' => $hosts])->assertBadRequest()->assertJsonStructure(['errors' => ['hosts']]);
    }
    expect($cohort->hosts()->pluck('users.id')->all())->toBe([$member->id]);

    // The open pages hear of the end of the cohort too
    cohortCall('owner', 'DELETE', '/'.$cohort->cuid)->assertNoContent();
    Event::assertDispatched(AccessGroupsChanged::class, 2);
    Event::assertDispatched(SpaceTreeChanged::class, 2);
});

// ---------------------------------------------------------------------------------------------------------------------
// The plan
// ---------------------------------------------------------------------------------------------------------------------

test('without cohorts in the plan, none is made or opened, and an open one goes on', function () {
    plansConfigured();
    $plan = fn (string $key) => DB::table('communities')->where('id', $this->community->id)->update(['plan_key' => $key]);
    [$draft, $open] = [aCohort('draft'), aCohort('open, by the door')];
    $over = Cohort::factory()->of($this->program)->closed()->ended()->hostedBy($this->c['host'])->create();
    $plan('birch');

    cohortCall('owner', 'POST', '', COHORT_FIELDS)->assertForbidden()->assertJsonPath('metadata', ['reason' => 'plan_required', 'feature' => 'cohorts', 'plan' => 'forest', 'plan_url' => route('communities.plan', $this->community->slug)])->assertJsonPath('message', "Cohorts are in the plan \u{2068}Forest\u{2069}.");
    cohortCall('host', 'POST', "/{$draft->cuid}/open")->assertForbidden()->assertJsonPath('metadata', ['reason' => 'not_available'])->assertJsonPath('message', 'This cohort cannot open: this community has no cohorts at the moment. Ask the owner or an admin.');
    cohortCall('owner', 'PATCH', '/'.$over->cuid, ['ends_on' => '2027-05-01'])->assertForbidden();
    expect([$draft->fresh()->state, $over->fresh()->hasEnded()])->toBe([KnowiiCohortState::Draft, true]);

    // What is there stays in the hands of the people who run it
    cohortCall('host', 'POST', "/{$open->cuid}/open")->assertOk();
    cohortCall('member', 'GET', '/'.$open->cuid)->assertOk();
    cohortCall('host', 'PATCH', '/'.$draft->cuid, ['title' => 'Later'])->assertOk();
    cohortCall('owner', 'PUT', "/{$open->cuid}/hosts", ['hosts' => [$this->c['admin']->cuid]])->assertOk();
    cohortCall('owner', 'POST', "/{$open->cuid}/close")->assertOk();
    cohortCall('owner', 'POST', "/{$open->cuid}/open")->assertForbidden();
    cohortCall('owner', 'DELETE', '/'.$draft->cuid)->assertNoContent();

    $plan('forest');
    cohortCall('owner', 'POST', '', COHORT_FIELDS)->assertCreated();
    cohortCall('owner', 'POST', "/{$open->cuid}/open")->assertOk();
    cohortCall('owner', 'PATCH', '/'.$over->cuid, ['ends_on' => '2027-05-01'])->assertOk()->assertJsonPath('data.phase', 'running');
});

test('without cohorts in the plan, a cohort that was opened goes on to the last day that it has', function (string $kind) {
    plansConfigured();
    $cohort = aCohort($kind);
    $cohort->update(['starts_on' => '2027-02-01', 'ends_on' => '2027-03-14', 'entry_until' => '2027-02-20']);
    DB::table('communities')->where('id', $this->community->id)->update(['plan_key' => 'birch']);
    $save = fn (array $days, string $who = 'host') => cohortCall($who, 'PATCH', '/'.$cohort->cuid, $days);

    // A later last day, the same number of days from a later first day, and more days before the same last day
    foreach ([['ends_on' => '2027-03-15'], ['starts_on' => '2027-02-02', 'ends_on' => '2027-03-15'], ['starts_on' => '2027-01-31'], ['starts_on' => '2027-01-20', 'ends_on' => '2027-03-13']] as $days) {
        $save([...$days, 'title' => 'Longer'])->assertForbidden()->assertJsonPath('metadata.reason', 'not_available')->assertJsonPath('message', 'This cohort cannot get longer: this community has no cohorts at the moment. Ask the owner or an admin.');
        $save($days, 'owner')->assertForbidden()->assertJsonPath('metadata.reason', 'plan_required')->assertJsonPath('message', "This cohort cannot get longer: cohorts are in the plan \u{2068}Forest\u{2069}.");
    }
    expect($cohort->fresh()->only(['title', 'starts_on', 'ends_on']))->toEqual($cohort->only(['title', 'starts_on', 'ends_on']));

    // Everything else stays possible, also the same days again
    foreach ([['starts_on' => '2027-02-01', 'ends_on' => '2027-03-14'], ['title' => 'Another name', 'places' => 4], ['entry_until' => '2027-02-15'], ['starts_on' => '2027-02-03'], ['ends_on' => '2027-03-10'], ['starts_on' => '2027-02-01', 'ends_on' => '2027-03-08']] as $change) {
        $save($change)->assertOk()->assertJson(['data' => $change]);
    }
    // The last day that it has is the one that is stored now
    $save(['ends_on' => '2027-03-14'])->assertForbidden();
})->with(['open, named', 'open, by the door', 'closed']);

test('without cohorts in the plan, another time zone does not bring back a cohort that is over', function () {
    plansConfigured();
    // It is the 11th of February on Kiritimati, and the 10th in Brussels
    $cohort = aCohort('open, named');
    $cohort->update(['starts_on' => '2027-02-01', 'ends_on' => '2027-02-10', 'time_zone' => 'Pacific/Kiritimati']);
    DB::table('communities')->where('id', $this->community->id)->update(['plan_key' => 'birch']);
    cohortCall('host', 'GET', '/'.$cohort->cuid)->assertJsonPath('data.phase', 'ended');
    cohortCall('host', 'PATCH', '/'.$cohort->cuid, ['time_zone' => 'Europe/Brussels'])->assertForbidden();
    cohortCall('host', 'PATCH', '/'.$cohort->cuid, ['time_zone' => 'Pacific/Apia'])->assertForbidden();
});

test('a draft gets any days without the plan: its opening asks', function () {
    plansConfigured();
    $draft = aCohort('draft');
    DB::table('communities')->where('id', $this->community->id)->update(['plan_key' => 'birch']);
    cohortCall('host', 'PATCH', '/'.$draft->cuid, ['ends_on' => '2027-06-01'])->assertOk();
    cohortCall('host', 'POST', "/{$draft->cuid}/open")->assertForbidden();
});

test('an open cohort gets longer where no plan holds it, and not while the feature is switched off', function (?string $plan) {
    $plan === null || plansConfigured();
    DB::table('communities')->where('id', $this->community->id)->update(['plan_key' => $plan]);
    $cohort = aCohort('open, named');
    $last = fn (): string => $cohort->fresh()->ends_on->toDateString();
    cohortCall('host', 'PATCH', '/'.$cohort->cuid, ['ends_on' => '2027-05-01'])->assertOk();

    config()->set('features.off', ['cohorts']);
    cohortCall('host', 'PATCH', '/'.$cohort->cuid, ['ends_on' => '2027-06-01'])->assertNotFound();
    expect($last())->toBe('2027-05-01');

    config()->set('features.off', []);
    cohortCall('host', 'PATCH', '/'.$cohort->cuid, ['ends_on' => '2027-06-01'])->assertOk();
    expect($last())->toBe('2027-06-01');

    // The switch gives nothing that the plan does not have
    if ($plan !== null) {
        DB::table('communities')->where('id', $this->community->id)->update(['plan_key' => 'birch']);
        cohortCall('host', 'PATCH', '/'.$cohort->cuid, ['ends_on' => '2027-06-02'])->assertForbidden();
    }
})->with(['an instance without plans' => [null], 'a plan with cohorts' => ['forest']]);

test('a person who leaves, or whose account goes, leaves nothing of a host behind', function (string $way) {
    $cohort = aCohort('open, named');
    $host = $this->c['host'];
    if ($way === 'leaves') {
        $this->actingAs($host)->deleteJson("/api/v1/communities/{$this->community->cuid}/membership")->assertSuccessful();
        // A new membership gives nothing back
        $this->community->users()->attach($host, ['role' => 'member']);
        cohortCall('host', 'GET', '/'.$cohort->cuid)->assertNotFound();
        expect(AccessGroupGrant::query()->where('cohort_id', $cohort->id)->whereNull('ended_at')->count())->toBe(0);
    } else {
        $host->delete();
        expect(AccessGroupGrant::query()->where('cohort_id', $cohort->id)->count())->toBe(0);
    }
    expect(CohortHost::query()->count())->toBe(0)->and($cohort->accessGroup->members()->count())->toBe(0)
        // The cohort goes on, and the people who write the programs name another host
        ->and($cohort->fresh()->state)->toBe(KnowiiCohortState::Open);
    cohortCall('owner', 'PUT', "/{$cohort->cuid}/hosts", ['hosts' => [$this->c['admin']->cuid]])->assertOk();
})->with(['leaves', 'is deleted']);
