<?php

use App\ApiRoutes;
use App\Contracts\Events\SetsEventStates;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiSpaceType;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\Event as EventModel;
use App\Models\EventAnswer;
use App\Models\Notification;
use App\Models\Space;
use App\Models\User;
use App\Support\AdvisoryLocks;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;

/*
 * The booking of the live rooms (#1932, ADR 0092, point 8, rule 18 of the design): an event that is published has its slot, and a
 * refusal says when the rooms are free, never who has them. Now is Tuesday 10 November 2026, 10:00 in Brussels. `$this->taken` is an
 * event of another community on Tuesday 17 November from 17:00 to 18:00.
 */

beforeEach(function () {
    roomsSetUp($this);
    $this->taken = slotEvent('17 17:00', '17 18:00', ['title' => 'The secret meeting']);
});

/**
 * "17 17:00": this day of November in Brussels
 */
function slotMoment(string $time): CarbonImmutable
{
    return CarbonImmutable::parse('2026-11-'.$time, 'Europe/Brussels');
}

/**
 * An event with a room of another community, or of the space of the test with `$isOurs`
 */
function slotEvent(string $from, string $to, array $state = [], bool $isOurs = false): EventModel
{
    $factory = EventModel::factory()->withRoom();
    $factory = $isOurs ? $factory->inSpace(test()->space)->hostedBy(test()->c['host']) : $factory;

    return $factory->create(['starts_at' => slotMoment($from)->utc(), 'ends_at' => slotMoment($to)->utc(), ...$state]);
}

/**
 * @param  array<string, bool|int|string|null>  $input
 */
function slotCall(string $method, string $path, array $input, string $reader = 'host'): TestResponse
{
    app('auth')->forgetGuards();
    test()->actingAs(User::query()->findOrFail(test()->c[$reader]->id), 'web');

    return test()->json($method, ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, [ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid, ApiRoutes::PARAM_SPACE => test()->space->cuid]).$path, $input);
}

/**
 * @return array<string, bool|string>
 */
function slotTimes(string $from, string $to): array
{
    return ['starts_at' => slotMoment($from)->toIso8601String(), 'ends_at' => slotMoment($to)->toIso8601String(), 'time_zone' => 'Europe/Brussels'];
}

/**
 * The six ways to a slot, for this time. Each one gives the call and the event
 *
 * @return array{Closure(): TestResponse, ?EventModel}
 */
function slotWay(string $way, string $from, string $to): array
{
    $times = ['starts_at' => slotMoment($from)->utc(), 'ends_at' => slotMoment($to)->utc()];
    $event = match ($way) {
        'a new event' => null,
        'a publication' => slotEvent($from, $to, ['state' => KnowiiEventState::Draft], true),
        'a restore' => slotEvent($from, $to, ['state' => KnowiiEventState::Cancelled], true),
        'a move' => slotEvent('20 09:00', '20 10:00', [], true),
        'another length' => slotEvent($from, $from, ['ends_at' => $times['starts_at']->addMinute()], true),
        'a room' => EventModel::factory()->inSpace(test()->space)->hostedBy(test()->c['host'])->create($times),
    };
    $call = match ($way) {
        'a new event' => static fn (): TestResponse => slotCall('POST', '', ['title' => 'Office hour', 'has_room' => true, 'state' => 'published', ...slotTimes($from, $to)]),
        'a publication', 'a restore' => static fn (): TestResponse => slotCall('PUT', "/{$event->cuid}/state", ['state' => 'published']),
        'a move' => static fn (): TestResponse => slotCall('PATCH', "/{$event->cuid}", slotTimes($from, $to)),
        'another length' => static fn (): TestResponse => slotCall('PATCH', "/{$event->cuid}", ['ends_at' => slotMoment($to)->toIso8601String()]),
        'a room' => static fn (): TestResponse => slotCall('PATCH', "/{$event->cuid}", ['has_room' => true]),
    };

    return [$call, $event];
}

const SLOT_WAYS = ['a new event', 'a publication', 'a restore', 'a move', 'another length', 'a room'];

test('each way to a slot is refused when the rooms are taken, changes nothing and tells nobody', function (string $way) {
    // Free until 16:50: another length starts before it
    [$call, $event] = slotWay($way, '17 16:00', '17 17:30');
    if ($event !== null) {
        EventAnswer::factory()->create(['event_id' => $event->id, 'community_id' => $event->community_id, 'user_id' => test()->c['member']->id, 'answer' => 'yes']);
    }
    $before = $event?->refresh()->getAttributes();
    $count = EventModel::query()->count();
    $answer = $call();

    $answer->assertUnprocessable()->assertJsonPath('message', 'The rooms are not free at this time. The next free times: Tuesday 17 November at 18:30, Wednesday 18 November at 16:00 (Europe/Brussels).')
        ->assertJsonPath('metadata', ['free_starts' => ['2026-11-17T17:30:00Z', '2026-11-18T15:00:00Z']]);
    expect($event?->refresh()->getAttributes())->toBe($before)
        ->and(EventModel::query()->count())->toBe($count)
        ->and(Notification::query()->count())->toBe(0);
    // Not a word about whose event it is
    foreach (['secret', $this->taken->cuid, $this->taken->community->name, $this->taken->community->cuid, $this->taken->community->slug, $this->taken->host->name] as $text) {
        expect(str_contains((string) $answer->getContent(), $text))->toBeFalse($text);
    }
})->with(SLOT_WAYS);

test('each way to a slot passes when the rooms are free', function (string $way) {
    [$call, $event] = slotWay($way, '17 15:00', '17 16:40');
    $answer = $call();

    expect($answer->status())->toBe($event === null ? 201 : 200);
    $answer->assertJsonPath('data.has_room', true)->assertJsonPath('data.state', 'published')->assertJsonPath('data.ends_at', '2026-11-17T15:40:00.000000Z');
})->with(SLOT_WAYS);

test('a free time that a refusal names is free', function () {
    [$call] = slotWay('a new event', '17 16:00', '17 17:30');
    foreach ($call()->json('metadata.free_starts') as $start) {
        $from = CarbonImmutable::parse($start)->setTimezone('Europe/Brussels');
        slotWay('a new event', $from->format('d H:i'), $from->addMinutes(90)->format('d H:i'))[0]()->assertCreated();
    }
});

test('what is no slot stands in the way of nobody', function (array $state) {
    $this->taken->update($state);
    slotWay('a new event', '17 17:00', '17 18:00')[0]()->assertCreated();
})->with([
    'a draft' => [['state' => KnowiiEventState::Draft]],
    'a cancelled event' => [['state' => KnowiiEventState::Cancelled]],
    'an event at a meeting address' => [['has_room' => false]],
]);

test('an event that began already needs the rooms from now on', function (string $otherEnds, int $status) {
    // It is 10:00. The slot of the other event ends ten minutes after it
    slotEvent('10 09:00', $otherEnds);
    $draft = slotEvent('10 09:30', '10 10:10', ['state' => KnowiiEventState::Draft], true);

    slotCall('PUT', "/{$draft->cuid}/state", ['state' => 'published'])->assertStatus($status);
})->with([
    'the other slot is over' => ['10 09:50', 200],
    'one minute of it is left' => ['10 09:51', 422],
]);

test('the setting says how many slots overlap', function () {
    config()->set('rooms.max_sessions', 2);
    slotWay('a new event', '17 17:00', '17 18:00')[0]()->assertCreated();
    slotWay('a new event', '17 17:00', '17 18:00')[0]()->assertUnprocessable();
});

test('an event without a room, a draft and an event that is over ask nothing: no lock and no other event', function () {
    $draft = slotEvent('17 17:00', '17 18:00', ['state' => KnowiiEventState::Draft], true);
    $address = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->create(['starts_at' => slotMoment('17 17:00')->utc(), 'ends_at' => slotMoment('17 18:00')->utc()]);
    $over = slotEvent('09 17:00', '09 18:00', ['state' => KnowiiEventState::Cancelled], true);
    $booked = slotEvent('17 20:00', '17 21:00', [], true);
    $asked = [];
    DB::listen(function ($query) use (&$asked) {
        if (str_contains($query->sql, 'advisory') || str_contains($query->sql, '"has_room" =')) {
            $asked[] = $query->sql;
        }
    });

    slotCall('POST', '', ['title' => 'Walk', 'state' => 'published', ...slotTimes('17 17:00', '17 18:00')])->assertCreated();
    slotCall('PATCH', "/{$address->cuid}", slotTimes('17 17:10', '17 18:00'))->assertOk();
    slotCall('POST', '', ['title' => 'Draft', 'has_room' => true, ...slotTimes('17 17:00', '17 18:00')])->assertCreated();
    slotCall('PATCH', "/{$draft->cuid}", slotTimes('17 17:10', '17 18:00'))->assertOk();
    slotCall('PUT', "/{$over->cuid}/state", ['state' => 'published'])->assertOk();
    // Another title, and a shorter event
    slotCall('PATCH', "/{$booked->cuid}", ['title' => 'Another title', ...slotTimes('17 20:10', '17 20:50')])->assertOk();
    slotCall('PUT', "/{$booked->cuid}/state", ['state' => 'cancelled'])->assertOk();
    expect($asked)->toBe([]);

    slotCall('PATCH', "/{$booked->cuid}", slotTimes('17 22:00', '17 23:00'), 'owner')->assertOk();
    slotCall('PUT', "/{$booked->cuid}/state", ['state' => 'published'], 'owner')->assertOk();
    expect($asked)->toHaveCount(3)->and($asked[0])->toContain('pg_advisory_xact_lock');
});

test('an instance without live rooms books nothing', function (Closure $without) {
    $draft = slotEvent('17 17:00', '17 18:00', ['state' => KnowiiEventState::Draft], true);
    $without();
    $locks = 0;
    DB::listen(function ($query) use (&$locks) {
        $locks += str_contains($query->sql, 'advisory') ? 1 : 0;
    });

    slotCall('PUT', "/{$draft->cuid}/state", ['state' => 'published'])->assertOk();
    expect($locks)->toBe(0);
})->with([
    'by the switch' => [fn () => config()->set('features.off', ['rooms'])],
    'without a media server' => [fn () => config()->set('rooms.url')],
]);

test('an event does not stand in its own way', function () {
    $event = slotEvent('17 20:00', '17 21:00', [], true);

    slotCall('PATCH', "/{$event->cuid}", slotTimes('17 20:10', '17 21:10'))->assertOk();
    slotCall('PATCH', "/{$event->cuid}", slotTimes('17 18:20', '17 21:10'))->assertOk();
    slotCall('PATCH', "/{$event->cuid}", slotTimes('17 18:19', '17 21:10'))->assertUnprocessable();
});

test('the longest event is the longest session without the two margins', function () {
    slotWay('a new event', '18 09:00', '18 12:40')[0]()->assertCreated();
    slotWay('a new event', '19 09:00', '19 12:41')[0]()->assertUnprocessable()
        ->assertJsonPath('message', 'An event in a live room lasts 3 hours and 40 minutes at most. Choose an earlier end, or make two events.')->assertJsonPath('metadata', null);
    config()->set('rooms.max_minutes', 81);
    slotWay('a publication', '19 09:00', '19 10:02')[0]()->assertUnprocessable()->assertJsonPath('message', 'An event in a live room lasts 1 hour and 1 minute at most. Choose an earlier end, or make two events.');
});

test('a community has a number of events ahead at most', function () {
    config()->set('rooms.max_booked', 2);
    // The event of the set up is the first one. An event that is over, a draft and the event of another community do not count
    slotEvent('09 09:00', '09 10:00', [], true);
    slotEvent('19 09:00', '19 10:00', ['state' => KnowiiEventState::Draft], true);
    $second = slotEvent('20 09:00', '20 10:00', [], true);
    $refused = slotWay('a new event', '21 09:00', '21 10:00')[0];
    $refused()->assertUnprocessable()->assertJsonPath('message', 'This community has 2 events in a live room ahead, and 2 is the most. Cancel one, or publish this one later, when fewer are ahead.')->assertJsonPath('metadata', null);

    // An event that is booked already moves
    slotCall('PATCH', "/{$second->cuid}", slotTimes('21 09:00', '21 10:00'))->assertOk();
    // One is over
    $this->travelTo(slotMoment('10 11:40'));
    slotWay('a new event', '22 09:00', '22 10:00')[0]()->assertCreated();
});

test('an event of the past that moves to a later time is a new booking', function () {
    config()->set('rooms.max_booked', 1);
    $over = slotEvent('09 09:00', '09 10:00', [], true);

    slotCall('PATCH', "/{$over->cuid}", slotTimes('21 09:00', '21 10:00'))->assertUnprocessable();
    $this->event->update(['state' => KnowiiEventState::Cancelled]);
    slotCall('PATCH', "/{$over->cuid}", slotTimes('21 09:00', '21 10:00'))->assertOk();
});

test('what an operator lowers keeps the events that are booked', function (string $setting, int $value) {
    $event = slotEvent('17 17:00', '17 18:30', [], true);
    config()->set('rooms.'.$setting, $value);

    // A new title, a shorter event, the same event: nothing is asked. A longer one is
    slotCall('PATCH', "/{$event->cuid}", ['title' => 'Another title'])->assertOk();
    slotCall('PATCH', "/{$event->cuid}", slotTimes('17 17:10', '17 18:20'))->assertOk()->assertJsonPath('data.state', 'published');
    slotCall('PATCH', "/{$event->cuid}", slotTimes('17 17:00', '17 20:40'))->assertUnprocessable();
})->with([['max_sessions', 1], ['max_minutes', 30]]);

test('the answer for a person without the right says nothing of the rooms', function (string $reader, int $status) {
    $draft = slotEvent('17 17:00', '17 18:00', ['state' => KnowiiEventState::Draft], true);
    $published = slotEvent('20 09:00', '20 10:00', [], true);

    expect(slotCall('PUT', "/{$draft->cuid}/state", ['state' => 'published'], $reader)->assertNotFound()->getContent())->not->toContain('free');
    expect(slotCall('PATCH', "/{$published->cuid}", slotTimes('17 17:00', '17 18:00'), $reader)->assertStatus($status)->getContent())->not->toContain('free');
})->with([['member', 403], ['moderator', 403], ['outsider', 404]]);

test('the words have the zone of the event, the year when it is another one, and a sentence when nothing is free', function () {
    $zone = ['time_zone' => 'America/New_York'];
    $call = static fn (string $from, string $to): TestResponse => slotCall('POST', '', ['title' => 'Office hour', 'has_room' => true, 'state' => 'published', 'starts_at' => $from, 'ends_at' => $to, ...$zone]);
    $call('2026-11-17T11:00:00-05:00', '2026-11-17T12:00:00-05:00')->assertUnprocessable()
        ->assertJsonPath('message', 'The rooms are not free at this time. The next free times: Tuesday 17 November at 12:30, Wednesday 18 November at 11:00 (America/New_York).');

    EventModel::factory()->withRoom()->create(['starts_at' => '2026-12-31T20:00:00Z', 'ends_at' => '2027-01-01T04:00:00Z']);
    $call('2026-12-31T22:00:00-05:00', '2026-12-31T23:00:00-05:00')->assertUnprocessable()
        ->assertJsonPath('message', 'The rooms are not free at this time. The next free times: Thursday 31 December at 23:30, Friday 1 January 2027 at 22:00 (America/New_York).');

    foreach (range(0, 15) as $day) {
        EventModel::factory()->withRoom()->create(['starts_at' => CarbonImmutable::parse('2027-02-01T00:00:00Z')->addDays($day), 'ends_at' => CarbonImmutable::parse('2027-02-02T00:00:00Z')->addDays($day)]);
    }
    $call('2027-02-01T11:00:00-05:00', '2027-02-01T12:00:00-05:00')->assertUnprocessable()
        ->assertJsonPath('message', 'The rooms are not free at this time, nor in the 14 days after it. Choose a later date.')->assertJsonPath('metadata', null);
});

test('the two free times are one when they are the same', function () {
    // Free again one day later at the same time
    slotEvent('17 19:00', '18 16:40', ['starts_at' => slotMoment('17 18:10')->utc()]);
    slotWay('a new event', '17 17:00', '17 18:00')[0]()->assertUnprocessable()
        ->assertJsonPath('message', 'The rooms are not free at this time. The next free time: Wednesday 18 November at 17:00 (Europe/Brussels).');
});

test('the refusal reads the slots of two weeks, on the index of the published events', function () {
    DB::statement('SET enable_seqscan = off');
    $plans = [];
    DB::listen(function ($query) use (&$plans) {
        if (str_contains($query->sql, '"has_room" =') && ! str_contains($query->sql, 'count(*)')) {
            $plans[] = $query->toRawSql();
        }
    });
    slotWay('a new event', '17 17:00', '17 18:00')[0]()->assertUnprocessable();

    expect($plans)->toHaveCount(2);
    foreach ($plans as $sql) {
        expect(implode("\n", array_map(static fn (object $row): string => $row->{'QUERY PLAN'}, DB::select('EXPLAIN '.str_replace('"has_room" = 1', '"has_room" = true', $sql)))))->toContain('events_published_starts_at_index');
    }
});

test('each action that publishes an event or moves it books the rooms, as the last step of its transaction', function () {
    $of = static function (string $call): array {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && str_contains(php_strip_whitespace($file->getPathname()), $call)) {
                $files[] = $file->getBasename('.php');
            }
        }
        sort($files);

        return $files;
    };

    // These actions open the reminders of an event: it is published, or it has a new time
    expect($of('RoomSlots::book('))->toBe(['CreateEvent', 'SetEventState', 'UpdateEvent'])->toBe($of('EventReminders::arm('));
    foreach ($of('RoomSlots::book(') as $action) {
        expect(preg_match('/RoomSlots::book\([^;]*\);\s*return [^;]*;\s*}(, [^;]*)?\);/', php_strip_whitespace(app_path("Actions/Events/{$action}.php"))))->toBe(1, $action);
    }
});

test('the second of two publications waits for the first one, and reads it', function () {
    withoutTestTransaction(function (): void {
        [$one, $two] = slotDrafts(2);
        $default = (string) config('database.default');
        config()->set('database.connections.rooms_second', config('database.connections.'.$default));
        $other = DB::connection('rooms_second');
        $second = static function () use ($default, $two): void {
            DB::setDefaultConnection('rooms_second');
            try {
                // From the second connection: a model of a factory remembers the first one
                app(SetsEventStates::class)->setState(User::query()->findOrFail($two->host_id), EventModel::query()->findOrFail($two->id), ['state' => 'published']);
            } finally {
                DB::setDefaultConnection($default);
            }
        };

        try {
            DB::beginTransaction();
            app(SetsEventStates::class)->setState($one->host, $one, ['state' => 'published']);

            $other->statement("SET lock_timeout = '300ms'");
            $stopped = null;
            try {
                $second();
            } catch (QueryException $e) {
                $stopped = [$e->getCode(), $e->getSql(), $e->getBindings()];
            }
            expect($stopped)->toBe(['55P03', 'select pg_advisory_xact_lock(?, ?)', [AdvisoryLocks::ROOM_BOOKING, 0]]);
            $other->statement("SET lock_timeout = '5s'");

            // The first one ends when the second one asks for the lock
            $isOver = false;
            $other->beforeExecuting(static function (string $query) use ($default, &$isOver): void {
                if (! $isOver && str_contains($query, 'pg_advisory_xact_lock')) {
                    $isOver = true;
                    DB::connection($default)->commit();
                }
            });
            expect($second)->toThrow(BusinessException::class, 'The rooms are not free at this time.')
                ->and($isOver)->toBeTrue()
                ->and($one->refresh()->state)->toBe(KnowiiEventState::Published)
                ->and($two->refresh()->state)->toBe(KnowiiEventState::Draft);
        } finally {
            DB::setDefaultConnection($default);
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            DB::purge('rooms_second');
        }
    });
});

test('eight people publish an event for the last slot at the same moment, and one has it', function () {
    withoutTestTransaction(function (): void {
        $drafts = slotDrafts(8);
        $moment = microtime(true) + 6;
        $people = array_map(static function (EventModel $event) use ($moment): Process {
            $process = new Process([PHP_BINARY, base_path('tests/Fixtures/rooms/publish-at.php'), DB::connection()->getDatabaseName(), (string) $event->host_id, (string) $event->id, (string) $moment], base_path());
            $process->start();

            return $process;
        }, $drafts);
        $answers = array_map(static function (Process $process): string {
            $process->wait();

            return $process->isSuccessful() ? $process->getOutput() : $process->getOutput().$process->getErrorOutput();
        }, $people);

        expect(array_count_values($answers))->toEqual(['published' => 1, 'refused' => 7])
            ->and(microtime(true))->toBeGreaterThan($moment)
            ->and(EventModel::query()->where('state', 'published')->count())->toBe(1);
    });
});

/**
 * Drafts at the same time, in communities of their own, for a test with several connections: in a real year, because another process
 * has its own clock
 *
 * @return list<EventModel>
 */
function slotDrafts(int $count): array
{
    $start = CarbonImmutable::createFromTimestamp(time())->addDays(30)->startOfHour();

    return array_map(static function () use ($start): EventModel {
        $host = User::factory()->withUserProfile()->create();
        $space = Space::factory()->create(['community_id' => Community::factory()->create(['owner_id' => $host->id])->id, 'type' => KnowiiSpaceType::Events]);

        return EventModel::factory()->inSpace($space)->hostedBy($host)->withRoom()->draft()->create(['starts_at' => $start, 'ends_at' => $start->addHour()]);
    }, range(1, $count));
}
