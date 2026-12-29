<?php

use App\Contracts\Communities\CreatesCommunities;
use App\Enums\KnowiiCommunityJoinPolicy;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiPlanEndKind;
use App\Enums\KnowiiSpaceType;
use App\Events\Communities\CommunityUpdated;
use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Models\Event as EventModel;
use App\Models\Program;
use App\Models\Space;
use App\Models\User;
use App\Support\CommunityPlan;
use App\Support\Plans\Plans;
use App\Support\SchedulerActivity;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

/*
 * Which plan a community has (#1910, ADR 0090): the reasons give it, and the plan of before is kept when it gets smaller. The plans
 * are the ones of plansConfigured(): acorn, birch (programs), oak (programs, rooms, private), forest (everything).
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10T12:00:00Z'));
    plansConfigured();
});

/**
 * A public community that anybody can join: the first plan gives all that it uses
 */
function plainCommunity(array $values = []): Community
{
    return Community::factory()->create(['visibility' => KnowiiCommunityVisibility::Public, 'join_policy' => KnowiiCommunityJoinPolicy::Open, ...$values]);
}

/**
 * A plan by hand, as a row
 */
function planByHand(Community $community, string $plan, ?string $until = null): CommunityPlanGrant
{
    return CommunityPlanGrant::query()->create(['community_id' => $community->id, 'plan_key' => $plan, 'reason' => 'A test', 'starts_on' => CarbonImmutable::now('UTC')->toDateString(), 'ends_on' => $until]);
}

/**
 * What the database holds: the plan, the kept plan and the day
 *
 * @return array{string|null, string|null, string|null}
 */
function planStored(Community $community): array
{
    return array_values((array) DB::table('communities')->where('id', $community->id)->first(['plan_key', 'kept_plan_key', 'plan_lost_on']));
}

/**
 * The run of today for this community
 */
function planSettled(Community $community): array
{
    CommunityPlan::settle($community);

    return planStored($community);
}

test('the largest reason gives the plan, and without a reason it is the first one', function () {
    $community = plainCommunity();
    expect(planSettled($community))->toBe(['acorn', null, null]);

    planByHand($community, 'birch');
    expect(planSettled($community))->toBe(['birch', null, null]);
    planByHand($community, 'forest');
    expect(planSettled($community))->toBe(['forest', null, null]);
    planByHand($community, 'oak');
    expect(planSettled($community))->toBe(['forest', null, null]);
    planByHand($community, 'all');
    expect(planSettled($community))->toBe(['all', null, null]);
});

test('each change between two plans keeps what worked, and only when something is lost', function (string $from, ?string $kept, string $to, ?string $keptAfter, bool $isLostToday) {
    $community = plainCommunity();
    DB::table('communities')->where('id', $community->id)->update(['plan_key' => $from, 'kept_plan_key' => $kept, 'plan_lost_on' => $kept === null ? null : '2027-03-01']);
    if ($to !== 'acorn') {
        planByHand($community, $to);
    }

    $lostOn = $keptAfter === null ? null : ($isLostToday ? '2027-03-10' : '2027-03-01');
    expect(planSettled($community))->toBe([$to, $keptAfter, $lostOn]);
    // The same run again, and the next day, change nothing
    expect(planSettled($community))->toBe([$to, $keptAfter, $lostOn]);
    $this->travel(1)->days();
    expect(planSettled($community))->toBe([$to, $keptAfter, $lostOn]);
})->with([
    'the same' => ['oak', null, 'oak', null, false],
    'larger' => ['acorn', null, 'forest', null, false],
    'smaller' => ['oak', null, 'birch', 'oak', true],
    'to the first one' => ['forest', null, 'acorn', 'forest', true],
    'from everything to a plan that has every feature' => ['all', null, 'forest', null, false],
    'from everything to a smaller one' => ['all', null, 'oak', 'all', true],
    'the kept plan is back' => ['acorn', 'oak', 'oak', null, false],
    'more than the kept plan' => ['acorn', 'oak', 'forest', null, false],
    'larger, but less than the kept plan' => ['acorn', 'oak', 'birch', 'oak', false],
    'smaller again: the largest one is kept, from today' => ['birch', 'oak', 'acorn', 'oak', true],
    'up and down: what was lost last counts when it is larger' => ['forest', 'oak', 'acorn', 'forest', true],
    'a kept exemption' => ['oak', 'all', 'forest', null, false],
    'still less than a kept exemption' => ['oak', 'all', 'oak', 'all', false],
]);

test('a smaller number alone is no loss', function () {
    config()->set('plans.plans.3.features', config('plans.plans.2.features'));
    $community = plainCommunity();
    DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'forest']);
    planByHand($community, 'oak');

    expect(planSettled($community))->toBe(['oak', null, null]);
});

test('a series of acts never takes away what worked, and a second run changes nothing', function (int $seed) {
    mt_srand($seed);
    $community = plainCommunity();
    planSettled($community);
    $keys = ['birch', 'oak', 'forest', 'all'];
    for ($step = 0; $step < 40; $step++) {
        $before = $community->refresh();
        $worked = array_filter([Plans::find($before->plan_key), Plans::find($before->kept_plan_key)]);
        $running = CommunityPlanGrant::query()->where('community_id', $community->id)->running()->pluck('plan_key')->all();
        $free = array_values(array_diff($keys, $running));
        match (true) {
            mt_rand(0, 2) === 0 => $this->travel(mt_rand(1, 6))->days(),
            $free !== [] && mt_rand(0, 1) === 0 => (function () use ($community, $free): void {
                // A row with the same key can wait for its end: the run ends it first
                CommunityPlan::settle($community);
                planByHand($community, $free[array_rand($free)], mt_rand(0, 1) === 0 ? null : CarbonImmutable::now('UTC')->addDays(mt_rand(0, 8))->toDateString());
            })(),
            $running !== [] => CommunityPlanGrant::query()->where('community_id', $community->id)->running()->oldest('id')->first()->update(['ended_at' => now(), 'end_kind' => KnowiiPlanEndKind::ByHand, 'end_reason' => 'A test']),
            default => null,
        };

        $stored = planSettled($community);
        $now = Plans::find($stored[0]);
        $kept = Plans::find($stored[1]);
        $largest = Plans::first();
        foreach (CommunityPlanGrant::query()->where('community_id', $community->id)->running()->pluck('plan_key') as $key) {
            $largest = $largest->orLarger(Plans::find($key));
        }
        expect($now->key)->toBe($largest->key, "step {$step}")
            ->and(($kept === null) === ($stored[2] === null))->toBeTrue("step {$step}");
        foreach ($worked as $plan) {
            expect($now->hasAllOf($plan) || ($kept !== null && $kept->hasAllOf($plan)))->toBeTrue("step {$step}: {$plan->key} is lost");
        }
        // Nothing is kept that the plan has
        expect($kept !== null && $now->hasAllOf($kept))->toBeFalse("step {$step}");
        expect(CommunityPlan::settle($community))->toBeFalse("step {$step}")->and(planStored($community))->toBe($stored);
    }
})->with([1, 2, 3]);

test('the first plans of an instance: a community that uses more than the first plan gives keeps everything', function (Closure $make, bool $keeps) {
    $community = $make();
    // The first run comes when the community is there already: nobody settled it before
    expect(planStored($community))->toBe([null, null, null])
        ->and(planSettled($community))->toBe($keeps ? ['acorn', 'all', '2027-03-10'] : ['acorn', null, null]);
})->with([
    'public and open' => [fn () => plainCommunity(), false],
    'private' => [fn () => plainCommunity(['visibility' => KnowiiCommunityVisibility::Private]), true],
    'by invitation' => [fn () => plainCommunity(['join_policy' => KnowiiCommunityJoinPolicy::Invitation]), true],
    'with a program' => [function () {
        $community = plainCommunity();
        Program::factory()->create(['community_id' => $community->id]);

        return $community;
    }, true],
    'with a coming event in a live room' => [fn () => eventInARoom(CarbonImmutable::parse('2027-03-10T12:00:00Z')), true],
    'with an event in a live room that is over' => [fn () => eventInARoom(CarbonImmutable::parse('2027-03-10T11:59:59Z')), false],
    'with a cancelled event in a live room' => [fn () => eventInARoom(CarbonImmutable::parse('2027-04-10T12:00:00Z'), ['state' => KnowiiEventState::Cancelled]), false],
    'with an event somewhere else' => [fn () => eventInARoom(CarbonImmutable::parse('2027-04-10T12:00:00Z'), ['has_room' => false]), false],
    'with more spaces than the first plan has' => [function () {
        $community = plainCommunity();
        Space::factory()->count(8)->create(['community_id' => $community->id]);

        return $community;
    }, false],
]);

function eventInARoom(CarbonImmutable $endsAt, array $values = []): Community
{
    $community = plainCommunity();
    $space = Space::factory()->create(['community_id' => $community->id, 'type' => KnowiiSpaceType::Events]);
    EventModel::factory()->inSpace($space)->withRoom()->create(['starts_at' => $endsAt->subHour(), 'ends_at' => $endsAt, ...$values]);

    return $community;
}

test('a plan by hand from the first day: the community keeps everything only when this plan has less', function () {
    $private = plainCommunity(['visibility' => KnowiiCommunityVisibility::Private]);
    planByHand($private, 'oak');
    $other = plainCommunity(['visibility' => KnowiiCommunityVisibility::Private]);
    planByHand($other, 'forest');

    expect(planSettled($private))->toBe(['oak', 'all', '2027-03-10'])->and(planSettled($other))->toBe(['forest', null, null]);
});

test('a new community starts on the first plan, and keeps nothing', function () {
    $owner = User::factory()->withUserProfile()->create();
    $community = app(CreatesCommunities::class)->create($owner, ['name' => 'Garden Friends', 'visibility' => KnowiiCommunityVisibility::Private->value]);
    // The caller has the plan too
    expect(planStored($community))->toBe(['acorn', null, null])->and($community->plan_key)->toBe('acorn');

    $personal = app(CreatesCommunities::class)->create($owner, ['name' => 'My own notes', 'visibility' => KnowiiCommunityVisibility::Personal->value]);
    expect(planStored($personal))->toBe([null, null, null]);
});

test('a personal community never gets a plan', function () {
    $community = Community::factory()->create(['visibility' => KnowiiCommunityVisibility::Personal]);
    config()->set('plans.exempt', [['community' => $community->cuid, 'reason' => 'A test', 'until' => null]]);

    expect(planSettled($community))->toBe([null, null, null]);
    $this->artisan('plans:settle')->assertSuccessful();
    expect(planStored($community))->toBe([null, null, null]);
});

test('an exemption of the file gives everything until the end of its last day', function () {
    $community = plainCommunity();
    config()->set('plans.exempt', [['community' => $community->cuid, 'reason' => 'Our own community', 'until' => '2027-03-11']]);
    expect(planSettled($community))->toBe(['all', null, null]);

    $this->travelTo(CarbonImmutable::parse('2027-03-11T23:59:59Z'));
    expect(planSettled($community))->toBe(['all', null, null]);
    $this->travelTo(CarbonImmutable::parse('2027-03-12T00:00:00Z'));
    expect(planSettled($community))->toBe(['acorn', 'all', '2027-03-12']);
});

test('the first plan of the file can get another key, and nobody loses anything', function () {
    $community = plainCommunity();
    $kept = plainCommunity();
    DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'seed']);
    DB::table('communities')->where('id', $kept->id)->update(['plan_key' => 'seed', 'kept_plan_key' => 'oak', 'plan_lost_on' => '2027-03-01']);

    expect(planSettled($community))->toBe(['acorn', null, null])->and(planSettled($kept))->toBe(['acorn', 'oak', '2027-03-01']);
});

// ---------------------------------------------------------------------------------------------------------------------
// `plans:settle`: at the start and each night
// ---------------------------------------------------------------------------------------------------------------------

test('the run ends each plan whose last day is over, at the end of that day, and tells nobody', function () {
    [$over, $last, $open] = [plainCommunity(), plainCommunity(), plainCommunity()];
    [$ended, $today, $running] = [planByHand($over, 'oak', '2027-03-10'), planByHand($last, 'oak', '2027-03-11'), planByHand($open, 'oak')];
    $this->artisan('plans:settle')->expectsOutput('Communities: 3. Their plan changed: 3.')->assertSuccessful();
    $updatedAt = $over->refresh()->updated_at;
    $this->travelTo(CarbonImmutable::parse('2027-03-11T00:10:00Z'));

    Event::fake([CommunityUpdated::class]);
    $this->artisan('plans:settle')->expectsOutput('Communities: 3. Their plan changed: 1.')->assertSuccessful();
    Event::assertNotDispatched(CommunityUpdated::class);

    expect(planStored($over))->toBe(['acorn', 'oak', '2027-03-11'])->and(planStored($last))->toBe(['oak', null, null])->and(planStored($open))->toBe(['oak', null, null])
        ->and($ended->refresh()->ended_at?->toIso8601ZuluString())->toBe('2027-03-11T00:00:00Z')->and($ended->end_kind)->toBe(KnowiiPlanEndKind::LastDay)
        ->and($today->refresh()->ended_at)->toBeNull()->and($running->refresh()->ended_at)->toBeNull()
        ->and($over->refresh()->updated_at->equalTo($updatedAt))->toBeTrue();
});

test('a file without a plan that a community needs stops the run, and nothing changes', function (Closure $prepare, string $key) {
    $untouched = plainCommunity();
    $community = $prepare();
    config()->set('plans.plans', array_values(array_filter(config('plans.plans'), static fn (array $plan): bool => $plan['key'] !== $key)));
    $before = planStored($community);

    $this->artisan('plans:settle')
        ->expectsOutput('The file of the plans does not have a plan that communities need. Nothing changed.')
        ->expectsOutputToContain("- The plan \"{$key}\" is not there, and 1 community has it.")
        ->assertFailed();
    expect(planStored($untouched))->toBe([null, null, null])->and(planStored($community))->toBe($before);
    // An act for this community changes nothing either
    expect(CommunityPlan::settle($community))->toBeFalse()->and(planStored($community))->toBe($before);
})->with([
    'it runs' => [function () {
        planByHand($community = plainCommunity(), 'oak');

        return $community;
    }, 'oak'],
    'it is kept' => [function () {
        $community = plainCommunity();
        DB::table('communities')->where('id', $community->id)->update(['plan_key' => 'acorn', 'kept_plan_key' => 'oak', 'plan_lost_on' => '2027-03-01']);

        return $community;
    }, 'oak'],
    'its last day was yesterday' => [function () {
        planByHand($community = plainCommunity(), 'birch', '2027-03-10');
        CommunityPlan::settle($community);
        test()->travel(1)->days();

        return $community;
    }, 'birch'],
]);

test('the run takes place each night at 00:10 in UTC, on one server', function () {
    $events = array_values(array_filter(app(Schedule::class)->events(), static fn ($event): bool => str_contains((string) $event->command, 'plans:settle')));

    expect($events)->toHaveCount(1)->and($events[0]->expression)->toBe('10 0 * * *')->and($events[0]->onOneServer)->toBeTrue()->and($events[0]->withoutOverlapping)->toBeTrue()
        ->and($events[0]->timezone ?? 'UTC')->toBe('UTC');
    // And at each start of the image, after the migrations and before the service
    $start = (string) file_get_contents(base_path('docker/production/entrypoint.sh'));
    expect($start)->toMatch('/if \[ "\$\{MIGRATE_ON_START:-false\}" = "true" \]; then\n    php artisan migrate --force\n(    #[^\n]*\n)*    php artisan plans:settle\nfi/');
});

test('without plans the run reads nothing and changes nothing, and the plans count again when the file is back', function () {
    $community = plainCommunity();
    planByHand($community, 'oak', '2027-03-10');
    planSettled($community);
    $this->travel(5)->days();

    config()->set('plans', null);
    DB::enableQueryLog();
    $this->artisan('plans:settle')->expectsOutput('This instance has no plans.')->assertSuccessful();
    CommunityPlan::settle($community);
    CommunityPlan::start($community);
    expect(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
    expect(planStored($community))->toBe(['oak', null, null]);

    plansConfigured();
    $this->artisan('plans:settle')->assertSuccessful();
    expect(planStored($community))->toBe(['acorn', 'oak', '2027-03-15']);
});

test('the health check names a plan that is missing and a run that did not come, as a warning', function () {
    Cache::flush();
    SchedulerActivity::record();
    $plans = function (): array {
        Artisan::call('app:health', ['--json' => true]);
        $answer = json_decode(Artisan::output(), true);

        return [array_column($answer['checks'], null, 'name')['plans'] ?? null, $answer['healthy']];
    };
    [$check, $isHealthy] = $plans();
    expect($check['status'])->toBe('warn')->and($check['problem'])->toStartWith('plans:settle did not end for 26 hours')->and($isHealthy)->toBeTrue();

    $this->artisan('plans:settle')->assertSuccessful();
    expect($plans()[0])->toBe(['name' => 'plans', 'status' => 'ok', 'problem' => null]);
    $this->travel(27)->hours();
    SchedulerActivity::record();
    expect($plans()[0]['status'])->toBe('warn');
    $this->artisan('plans:settle')->assertSuccessful();

    planByHand(plainCommunity(), 'oak');
    config()->set('plans.plans', array_values(array_filter(config('plans.plans'), static fn (array $plan): bool => $plan['key'] !== 'oak')));
    expect($plans()[0]['problem'])->toStartWith('The plan "oak" is not there, and 1 community has it');
    $this->artisan('app:health', ['--only' => 'plans'])->assertFailed();

    config()->set('plans', null);
    expect($plans()[0])->toBeNull();
    $this->artisan('app:health', ['--only' => 'plans'])->expectsOutput('This instance has no plans. Nothing was checked.')->assertSuccessful();
});

test('the check of a new file counts who loses something, and refuses a file without a plan that is in use', function () {
    $community = plainCommunity();
    planByHand($community, 'oak');
    planSettled($community);
    $write = static function (Closure $change): string {
        $file = (string) tempnam(sys_get_temp_dir(), 'plans');
        file_put_contents($file, json_encode($change(json_decode((string) file_get_contents(base_path('tests/Fixtures/plans/plans.json')), true))));
        register_shutdown_function(static fn () => @unlink($file));

        return $file;
    };

    $this->artisan('plans:check', ['file' => $write(static fn (array $file): array => array_replace($file, ['plans' => array_map(static fn (array $plan): array => $plan['key'] === 'oak' ? [...$plan, 'features' => ['programs']] : $plan, $file['plans'])]))])
        ->expectsOutput('- The plan "oak" loses: rooms. 1 community has it, and can make nothing new with this from the next start')->assertSuccessful();
    $this->artisan('plans:check', ['file' => $write(static fn (array $file): array => array_replace($file, ['plans' => array_values(array_filter($file['plans'], static fn (array $plan): bool => $plan['key'] !== 'oak'))]))])
        ->expectsOutputToContain('The plan "oak" is not there, and 1 community has it.')->assertFailed();
});

// ---------------------------------------------------------------------------------------------------------------------
// The lock, and who writes
// ---------------------------------------------------------------------------------------------------------------------

test('two runs for one community at the same moment: the second one waits and starts from what the first one left', function () {
    withoutTestTransaction(function (): void {
        $community = plainCommunity();
        CommunityPlan::settle($community);
        planByHand($community, 'oak');
        $id = $community->id;

        $changed = changesAtTheSameMoment(
            static fn () => CommunityPlan::settle(Community::query()->findOrFail($id)),
            static fn () => CommunityPlan::settle(Community::query()->findOrFail($id)),
            '/^select \* from "communities" .* for no key update/',
        );
        expect($changed)->toBeFalse()->and(planStored($community))->toBe(['oak', null, null]);
    });
});

test('the plan of a community is in no answer about it', function () {
    $community = plainCommunity();
    planByHand($community, 'oak');
    CommunityPlan::settle($community);

    expect(array_keys($community->refresh()->toArray()))->not->toContain('plan_key')->not->toContain('kept_plan_key')->not->toContain('plan_lost_on')
        ->and((new Community)->isFillable('plan_key'))->toBeFalse();
});

test('the migration goes back and comes again', function () {
    $migration = require database_path('migrations/2027_01_06_100000_add_the_plan_of_a_community.php');
    $migration->down();
    expect(Schema::hasTable('community_plan_grants'))->toBeFalse()->and(Schema::hasColumn('communities', 'plan_key'))->toBeFalse();
    $migration->up();
    expect(planSettled(plainCommunity()))->toBe(['acorn', null, null]);
});
