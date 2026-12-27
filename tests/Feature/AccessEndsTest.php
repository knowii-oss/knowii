<?php

use App\Constants;
use App\Contracts\Posts\CreatesPosts;
use App\Enums\KnowiiProgramDoor;
use App\Enums\KnowiiSpaceType;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\AccessGroups\AccessGroupsChanged;
use App\Events\Spaces\SpaceTreeChanged;
use App\Jobs\EndLiveConnections;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\AccessGroupMember;
use App\Models\Program;
use App\Models\Space;
use App\Models\User;
use App\Support\AccessDates;
use App\Support\AccessGroupMemberships;
use App\Support\AccessReason;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/*
 * The clock and the access (#1452, ADR 0088): `access:settle` ends the access whose end passed and opens the one whose start
 * came, each minute. The readers read the row of the person and no date. A run that is late or that comes twice gives the same
 * result, each change settles its own person first, and `access:compare` repairs a difference.
 */

beforeEach(function () {
    $this->travelTo('2027-01-04T10:00:00Z');
    $this->c = communityWithMembers();
    $this->community = $this->c['community'];
    $this->group = AccessGroup::query()->create(['community_id' => $this->community->id, 'name' => 'Qxends Club']);
    $this->space = Space::factory()->create(['community_id' => $this->community->id, 'type' => KnowiiSpaceType::Discussion, 'visibility' => KnowiiSpaceVisibility::Groups]);
    $this->space->accessGroups()->attach($this->group);
});

function byHand(?string $end = null, ?string $start = null): AccessReason
{
    $reason = AccessReason::manual(test()->c['owner']->id);

    return ($end === null ? $reason : $reason->until(CarbonImmutable::parse($end)))->startingAt($start === null ? null : CarbonImmutable::parse($start));
}

function giveClub(?string $end = null, ?User $to = null): ?string
{
    return AccessGroupMemberships::give(test()->group, $to ?? test()->c['member'], byHand($end));
}

/**
 * The two events of a group whose people changed, for each community
 */
function groupNews(int $times): void
{
    Event::assertDispatchedTimes(AccessGroupsChanged::class, $times);
    Event::assertDispatchedTimes(SpaceTreeChanged::class, $times);
}

/**
 * Whether the member comes in, for each reader of the access
 *
 * @return array<string, bool>
 */
function everyReader(Program $program): array
{
    $member = User::query()->findOrFail(test()->c['member']->id);
    $as = fn (User $user) => test()->actingAs(User::query()->findOrFail($user->id));
    $community = test()->community;
    $space = test()->space;
    $lines = fn (): int => DB::table('notifications')->where('user_id', $member->id)->count();
    $before = $lines();
    app(CreatesPosts::class)->create(User::query()->findOrFail(test()->c['owner']->id), $space, ['title' => 'A mention', 'body' => 'Hello @'.$member->username]);

    return [
        'the page of the space' => $as($member)->get("/community/{$community->slug}/space/{$space->slug}")->status() === 200,
        'the API of the space' => $as($member)->getJson("/api/v1/communities/{$community->cuid}/spaces/{$space->cuid}")->status() === 200,
        'the live channel of the space' => withCheckingBroadcaster(fn () => $as($member)->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-community.'.$community->cuid.'.space.'.$space->cuid]))->status() === 200,
        'the members of the group' => in_array($member->cuid, $as(test()->c['owner'])->getJson("/api/v1/communities/{$community->cuid}/access-groups/".test()->group->cuid.'/members')->assertOk()->json('data.*.cuid'), true),
        'the number of the members of the group' => test()->group->loadCount('members')->members_count === 1,
        'the people who get a notification' => $lines() > $before,
        'the program of the group' => Gate::forUser($member)->allows('start', $program->refresh()),
        'the own access' => $as($member)->getJson("/api/v1/communities/{$community->cuid}/membership/access")->assertOk()->json('data.0.state') === 'holds',
    ];

}

test('after its end and the task, every reader refuses the person, and the task again changes nothing', function () {
    $program = Program::factory()->published()->create(['community_id' => $this->community->id, 'door' => KnowiiProgramDoor::Groups]);
    $program->accessGroups()->attach($this->group, ['community_id' => $this->community->id]);
    giveClub('2027-01-28T22:59:59Z');
    expect(array_filter(everyReader($program), static fn (bool $comesIn): bool => ! $comesIn))->toBe([]);

    // The last second of the access
    $this->travelTo('2027-01-28T22:59:58Z');
    $this->artisan('access:settle')->assertSuccessful();
    expect(reasonsFor($this->group, $this->c['member']))->toBe(['manual']);

    $this->travelTo('2027-01-28T23:00:00Z');
    Event::fake([AccessGroupsChanged::class, SpaceTreeChanged::class]);
    $this->artisan('access:settle')->expectsOutput('Access ended: 1 (people who went out: 1), started: 0 (people who came in: 0)')->assertSuccessful();

    expect(array_filter(everyReader($program)))->toBe([]);
    $grant = AccessGroupGrant::query()->sole();
    expect($grant->ended_at?->toIso8601ZuluString())->toBe('2027-01-28T22:59:59Z')->and($grant->ended_by_id)->toBeNull();
    groupNews(1);

    Queue::fake();
    $this->artisan('access:settle')->expectsOutput('Access ended: 0 (people who went out: 0), started: 0 (people who came in: 0)')->assertSuccessful();
    groupNews(1);
    Queue::assertNothingPushed();
    expect(AccessGroupGrant::query()->sole()->getAttributes())->toBe($grant->getAttributes());
});

test('a task that comes days late ends each reason at its own end', function () {
    giveClub('2027-01-05T10:00:00Z');
    giveClub('2027-01-06T10:00:00Z', $this->c['moderator']);
    $this->travelTo('2027-01-10T10:00:00Z');

    expect(AccessDates::settle())->toBe(['ended' => 2, 'started' => 0, 'out' => 2, 'in' => 0])
        ->and(AccessGroupGrant::query()->orderBy('id')->get()->map(static fn (AccessGroupGrant $grant): ?string => $grant->ended_at?->toIso8601ZuluString())->all())
        ->toBe(['2027-01-05T10:00:00Z', '2027-01-06T10:00:00Z'])
        ->and(AccessGroupMember::query()->count())->toBe(0);
});

test('one reason of two ends: the person stays, and nobody hears of it', function (string $other) {
    giveClub('2027-01-05T10:00:00Z');
    AccessGroupMemberships::give($this->group, $this->c['member'], $other === 'a rule' ? AccessReason::rule() : AccessReason::invitation($this->c['owner']->id)->until(CarbonImmutable::parse('2027-02-01T10:00:00Z')));
    $row = AccessGroupMember::query()->sole()->getAttributes();
    $this->travelTo('2027-01-06T10:00:00Z');
    Event::fake([AccessGroupsChanged::class, SpaceTreeChanged::class]);
    Queue::fake();

    expect(AccessDates::settle())->toBe(['ended' => 1, 'started' => 0, 'out' => 0, 'in' => 0])
        ->and(reasonsFor($this->group, $this->c['member']))->toHaveCount(1)
        ->and(AccessGroupMember::query()->sole()->getAttributes())->toBe($row);
    groupNews(0);
    Queue::assertNothingPushed();
})->with(['a rule', 'a later end']);

test('many ends at one moment go in batches: the news once for each community and batch, and only the people who went out connect again', function () {
    $other = communityWithMembers();
    $elsewhere = AccessGroup::query()->create(['community_id' => $other['community']->id, 'name' => 'Qxends Elsewhere']);
    $people = [$this->c['admin'], $this->c['moderator'], $this->c['member'], $this->c['owner']];
    foreach ($people as $person) {
        giveClub('2027-01-05T10:00:00Z', $person);
    }
    AccessGroupMemberships::give($elsewhere, $other['member'], byHand('2027-01-05T10:00:00Z'));
    AccessGroupMemberships::give($elsewhere, $other['admin'], byHand());
    // A second reason keeps the owner in the group
    AccessGroupMemberships::give($this->group, $this->c['owner'], AccessReason::rule());
    $this->travelTo('2027-01-05T10:00:00Z');
    Event::fake([AccessGroupsChanged::class, SpaceTreeChanged::class]);
    Queue::fake();

    expect(AccessDates::settle(2))->toBe(['ended' => 5, 'started' => 0, 'out' => 4, 'in' => 0])
        ->and(AccessGroupMember::query()->pluck('user_id')->sort()->values()->all())->toBe(collect([$this->c['owner']->id, $other['admin']->id])->sort()->values()->all());
    $told = Event::dispatched(AccessGroupsChanged::class)->map(static fn (array $call): string => $call[0]->communityCuid);
    expect($told->unique()->sort()->values()->all())->toBe(collect([$this->community->cuid, $other['community']->cuid])->sort()->values()->all())
        ->and($told->count())->toBeLessThanOrEqual(3);
    $connected = Queue::pushed(EndLiveConnections::class)->flatMap(static fn (EndLiveConnections $job): array => $job->userCuids)->sort()->values()->all();
    expect($connected)->toBe(collect([$this->c['admin'], $this->c['moderator'], $this->c['member'], $other['member']])->map(static fn (User $user): string => $user->cuid)->sort()->values()->all());
});

test('the number of queries of a batch does not grow with its people', function () {
    $queries = function (int $people): int {
        for ($i = 0; $i < $people; $i++) {
            $person = User::factory()->create();
            $this->community->users()->attach($person, ['role' => 'member']);
            giveClub(now()->addMinute()->toIso8601String(), $person);
        }
        $this->travel(2)->minutes();
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(AccessDates::settle()['out'])->toBe($people);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($queries(1))->toBe($queries(12));
});

test('a later start lets nobody in before its moment, and the task opens it once, also when it comes late', function (string $at) {
    Event::fake([AccessGroupsChanged::class, SpaceTreeChanged::class]);
    expect(AccessGroupMemberships::give($this->group, $this->c['member'], byHand(start: '2027-01-14T17:00:00Z')))->toBe(AccessGroupMemberships::WAITS)
        ->and(AccessDates::settle()['started'])->toBe(0);
    $this->travelTo('2027-01-14T16:59:59Z');
    AccessDates::settle();
    expect(reasonsFor($this->group, $this->c['member']))->toBe(['manual'])->and(AccessGroupMember::query()->count())->toBe(0);
    groupNews(0);

    $this->travelTo($at);
    expect(AccessDates::settle())->toBe(['ended' => 0, 'started' => 1, 'out' => 0, 'in' => 1])
        ->and(AccessDates::settle())->toBe(['ended' => 0, 'started' => 0, 'out' => 0, 'in' => 0])
        ->and(reasonsFor($this->group, $this->c['member']))->toBe(['manual'])
        ->and(AccessGroupMember::query()->count())->toBe(1);
    groupNews(1);
})->with(['2027-01-14T17:00:00Z', '2027-01-17T09:00:00Z']);

test('many starts at one moment go in batches', function () {
    foreach ([$this->c['admin'], $this->c['moderator'], $this->c['member']] as $person) {
        AccessGroupMemberships::give($this->group, $person, byHand(start: '2027-01-05T10:00:00Z'));
    }
    $this->travelTo('2027-01-05T10:00:00Z');

    expect(AccessDates::settle(1))->toBe(['ended' => 0, 'started' => 3, 'out' => 0, 'in' => 3]);
});

test('an access that started and ended while the task did not run lets nobody in', function () {
    AccessGroupMemberships::give($this->group, $this->c['member'], byHand('2027-01-15T17:00:00Z', '2027-01-14T17:00:00Z'));
    $this->travelTo('2027-01-20T10:00:00Z');
    Event::fake([AccessGroupsChanged::class, SpaceTreeChanged::class]);

    expect(AccessDates::settle())->toBe(['ended' => 1, 'started' => 0, 'out' => 0, 'in' => 0])
        ->and(AccessGroupGrant::query()->sole()->ended_at?->toIso8601ZuluString())->toBe('2027-01-15T17:00:00Z');
    groupNews(0);
});

test('a person who gets the group by hand before the later start comes in now, with the same reason', function () {
    AccessGroupMemberships::give($this->group, $this->c['member'], byHand('2027-03-01T10:00:00Z', '2027-01-14T17:00:00Z'));

    expect(giveClub())->toBe(AccessGroupMemberships::ADDED)
        ->and(reasonsFor($this->group, $this->c['member']))->toBe(['manual']);
    $grant = AccessGroupGrant::query()->sole();
    expect([$grant->starts_at->toIso8601ZuluString(), $grant->ends_at?->toIso8601ZuluString(), $grant->waits_for_start])->toBe(['2027-01-04T10:00:00Z', '2027-03-01T10:00:00Z', false]);
});

test('a change of one person first ends what is due for this person, and no reason comes back', function (string $change, string $outcome, array $open) {
    giveClub('2027-01-05T10:00:00Z');
    if ($change === 'the end of a rule') {
        AccessGroupMemberships::give($this->group, $this->c['member'], AccessReason::rule());
    }
    giveClub('2027-01-05T10:00:00Z', $this->c['moderator']);
    $this->travelTo('2027-01-05T10:00:30Z');

    expect(match ($change) {
        'a removal' => AccessGroupMemberships::takeAway($this->group, $this->c['member'], $this->c['admin']),
        'the same reason again' => giveClub('2027-02-05T10:00:00Z'),
        'another reason' => AccessGroupMemberships::give($this->group, $this->c['member'], AccessReason::rule()),
        'the end of a rule' => AccessGroupMemberships::releaseRule($this->group->id, $this->c['member']->id),
    })->toBe($outcome);

    $first = AccessGroupGrant::query()->where('user_id', $this->c['member']->id)->orderBy('id')->firstOrFail();
    expect([$first->ends_at?->toIso8601ZuluString(), $first->ended_at?->toIso8601ZuluString(), $first->ended_by_id])->toBe(['2027-01-05T10:00:00Z', '2027-01-05T10:00:00Z', null])
        ->and(reasonsFor($this->group, $this->c['member']))->toBe($open)
        // The task does the other people
        ->and(AccessGroupGrant::query()->where('user_id', $this->c['moderator']->id)->sole()->ended_at)->toBeNull();
})->with([
    ['a removal', AccessGroupMemberships::REMOVED, []],
    ['the same reason again', AccessGroupMemberships::KEPT, ['manual']],
    ['another reason', AccessGroupMemberships::KEPT, ['rule']],
    ['the end of a rule', AccessGroupMemberships::REMOVED, []],
]);

test('a change of one reason first ends another one that is due, at its own end', function (string $change) {
    AccessGroupMemberships::give($this->group, $this->c['member'], AccessReason::invitation($this->c['owner']->id)->until(CarbonImmutable::parse('2027-01-05T10:00:00Z')));
    giveClub();
    $byHand = AccessGroupGrant::query()->where('kind', 'manual')->sole();
    $this->travelTo('2027-01-05T10:00:30Z');

    $change === 'its end'
        ? AccessGroupMemberships::changeEnd($byHand, CarbonImmutable::parse('2027-03-01T10:00:00Z'), $this->c['owner'])
        : AccessGroupMemberships::endReason($byHand, $this->c['owner']);

    expect(AccessGroupGrant::query()->where('kind', 'invitation')->sole()->ended_at?->toIso8601ZuluString())->toBe('2027-01-05T10:00:00Z');
})->with(['its end', 'the reason ends']);

test('in the second of its end, a reason does not change any more', function () {
    giveClub('2027-01-05T10:00:00Z');
    $grant = AccessGroupGrant::query()->sole();
    $this->travelTo('2027-01-05T10:00:00Z');

    expect(AccessGroupMemberships::changeEnd($grant, CarbonImmutable::parse('2027-03-01T10:00:00Z'), $this->c['owner']))->toBeNull()
        ->and($grant->refresh()->ends_at?->toIso8601ZuluString())->toBe('2027-01-05T10:00:00Z');
});

test('in the minute before the task, a reason whose end passed reads as ended', function () {
    giveClub('2027-01-05T10:00:00Z');
    AccessGroupMemberships::give($this->group, $this->c['member'], AccessReason::rule());
    giveClub('2027-01-05T10:00:00Z', $this->c['moderator']);
    $this->travelTo('2027-01-05T10:00:30Z');

    $members = collect($this->actingAs($this->c['owner'])->getJson("/api/v1/communities/{$this->community->cuid}/access-groups/{$this->group->cuid}/members")->assertOk()->json('data'))->keyBy('cuid');
    $member = $members[$this->c['member']->cuid];
    expect(array_column($member['reasons'], 'kind'))->toBe(['rule'])
        ->and(array_map(static fn (array $reason): array => [$reason['kind'], $reason['removable'], CarbonImmutable::parse($reason['ended_at'])->toIso8601ZuluString()], $member['ended_reasons']))->toBe([['manual', false, '2027-01-05T10:00:00Z']])
        ->and($members[$this->c['moderator']->cuid]['reasons'])->toBe([]);
    $own = fn (User $user): array => $this->actingAs($user)->getJson("/api/v1/communities/{$this->community->cuid}/membership/access")->assertOk()->json('data');
    expect(array_column($own($this->c['member'])[0]['reasons'], 'kind'))->toBe(['rule'])
        ->and(array_map(static fn (array $line): array => [$line['state'], $line['reasons']], $own($this->c['moderator'])))->toBe([['ended', []]]);
});

test('the task and a change of the same moment wait for each other', function (string $case, ?string $outcome, array $open) {
    withoutTestTransaction(function () use ($case, $outcome, $open): void {
        $this->c = communityWithMembers();
        $this->group = AccessGroup::query()->create(['community_id' => $this->c['community']->id, 'name' => 'Qxends Club']);
        giveClub('2027-01-05T10:00:00Z');
        $this->travelTo('2027-01-05T10:00:30Z');
        [$groupId, $memberId] = [$this->group->id, $this->c['member']->id];
        $change = fn (): ?string => $case === 'a removal'
            ? AccessGroupMemberships::takeAway(AccessGroup::query()->findOrFail($groupId), User::query()->findOrFail($memberId), User::query()->findOrFail($this->c['admin']->id))
            : AccessGroupMemberships::give(AccessGroup::query()->findOrFail($groupId), User::query()->findOrFail($memberId), byHand());
        DB::connection()->beginTransaction();
        try {
            $change();
            config(['database.connections.ends_second' => config('database.connections.'.config()->string('database.default'))]);
            $default = config()->string('database.default');
            DB::setDefaultConnection('ends_second');
            DB::statement("SET lock_timeout = '300ms'");
            try {
                expect(fn () => AccessGroupMemberships::settleEnds(10))->toThrow(QueryException::class, 'lock timeout');
            } finally {
                DB::setDefaultConnection($default);
                DB::purge('ends_second');
            }
        } finally {
            DB::connection()->commit();
        }

        expect(AccessGroupMemberships::settleEnds(10))->toBe(['pairs' => 0, 'out' => []])
            ->and(reasonsFor($this->group, $this->c['member']))->toBe($open)
            ->and(AccessGroupGrant::query()->orderBy('id')->firstOrFail()->ended_by_id)->toBe($outcome);
    });
})->with([
    ['a removal', null, []],
    ['a new reason', null, ['manual']],
]);

test('the task ends a reason that is due only when it is still due under the lock', function () {
    giveClub('2027-01-05T10:00:00Z');
    $this->travelTo('2027-01-05T10:00:30Z');
    $moved = false;
    // The end moves after the read of the list and before the lock
    DB::listen(function ($query) use (&$moved): void {
        if (! $moved && str_starts_with($query->sql, 'select distinct "community_id", "access_group_id"')) {
            $moved = true;
            DB::table('access_group_grants')->update(['ends_at' => '2027-02-05T10:00:00Z']);
        }
    });

    expect(AccessGroupMemberships::settleEnds(10)['out'])->toBe([])
        ->and($moved)->toBeTrue()
        ->and(reasonsFor($this->group, $this->c['member']))->toBe(['manual']);
});

test('the comparison finds nothing after changes of every kind, and repairs a row without a reason and a reason without a row', function () {
    $errors = [];
    Event::listen(function (MessageLogged $log) use (&$errors): void {
        if ($log->level === 'error') {
            $errors[] = $log->context;
        }
    });
    giveClub('2027-01-05T10:00:00Z');
    AccessGroupMemberships::give($this->group, $this->c['moderator'], AccessReason::rule());
    AccessGroupMemberships::give($this->group, $this->c['admin'], byHand(start: '2027-02-01T10:00:00Z'));
    $this->travelTo('2027-01-06T10:00:00Z');
    $this->artisan('access:compare')->expectsOutput('Access repaired: people who came in: 0, people who went out: 0')->assertSuccessful();
    expect($errors)->toBe([]);

    DB::table('access_group_members')->where('user_id', $this->c['moderator']->id)->delete();
    DB::table('access_group_members')->insert(['access_group_id' => $this->group->id, 'user_id' => $this->c['member']->id, 'created_at' => now()]);
    Event::fake([AccessGroupsChanged::class, SpaceTreeChanged::class]);
    Queue::fake();
    $this->artisan('access:compare')->expectsOutput('Access repaired: people who came in: 1, people who went out: 1')->assertSuccessful();
    // The open pages of the person who went out connect again
    expect(Queue::pushed(EndLiveConnections::class)->flatMap(static fn (EndLiveConnections $job): array => $job->userCuids)->all())->toBe([$this->c['member']->cuid]);

    expect(AccessGroupMember::query()->pluck('user_id')->all())->toBe([$this->c['moderator']->id])
        ->and($errors)->toBe([[
            'came_in' => [['group' => $this->group->cuid, 'member' => $this->c['moderator']->cuid]],
            'went_out' => [['group' => $this->group->cuid, 'member' => $this->c['member']->cuid]],
            'count' => 2,
        ]]);
    groupNews(1);
    $this->artisan('access:compare');
    expect($errors)->toHaveCount(1);
});

test('an end that passes or a start that comes while the comparison runs is no error', function (?string $end, ?string $start) {
    $errors = [];
    Event::listen(function (MessageLogged $log) use (&$errors): void {
        if ($log->level === 'error') {
            $errors[] = $log->message;
        }
    });
    AccessGroupMemberships::give($this->group, $this->c['member'], byHand($end, $start));
    $this->travelTo('2027-01-05T02:50:00Z');
    $isLater = false;
    // The clock moves after the last read of the first settle
    DB::listen(function ($query) use (&$isLater): void {
        if (! $isLater && str_contains($query->sql, '"waits_for_start" =')) {
            $isLater = true;
            test()->travelTo('2027-01-05T02:50:02Z');
        }
    });

    expect(AccessDates::compare())->toBe(['in' => 0, 'out' => 0])
        ->and($isLater)->toBeTrue()
        ->and($errors)->toBe([])
        ->and(AccessGroupMember::query()->count())->toBe($end === null ? 1 : 0);
})->with(['an end' => ['2027-01-05T02:50:01Z', null], 'a start' => [null, '2027-01-05T02:50:01Z']]);

test('the task of the ends runs each minute with a short lock, and the comparison each night', function () {
    $events = (new Collection(app(Schedule::class)->events()))->filter(static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'access:'))
        ->mapWithKeys(static fn (ScheduledEvent $event): array => [substr((string) $event->command, (int) strpos((string) $event->command, 'access:')) => [$event->expression, $event->withoutOverlapping, $event->expiresAt, $event->onOneServer]]);

    expect($events['access:settle'])->toBe(['* * * * *', true, 3, true])
        ->and($events['access:compare'])->toBe(['50 2 * * *', true, 60, true])
        ->and(Constants::SCHEDULER_STALE_MINUTES)->toBe(5);
});

test('the task reads the reasons that are due through the indexes', function () {
    $plans = static function (string $where): string {
        DB::statement('SET LOCAL enable_seqscan = off');

        return implode("\n", array_map(static fn (object $row): string => $row->{'QUERY PLAN'}, DB::select("EXPLAIN SELECT 1 FROM access_group_grants WHERE {$where}")));
    };

    expect($plans("ended_at IS NULL AND ends_at <= '2027-01-05'"))->toContain('access_group_grants_ends_at_index')
        ->and($plans("waits_for_start AND ended_at IS NULL AND starts_at <= '2027-01-05'"))->toContain('access_group_grants_starts_at_index')
        ->and(Schema::hasColumn('access_group_members', 'ends_at'))->toBeFalse();
});
