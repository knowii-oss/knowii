<?php

use App\Contracts\Events\SetsEventStates;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiRoomEndReason;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\Event as EventModel;
use App\Models\RoomSession;
use App\Models\Space;
use App\Models\User;
use App\Support\AdvisoryLocks;
use App\Support\Rooms\RoomSessions;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * A room outside of the slot of its event (#1932, ADR 0092, point 8): it opens early or late only when the rooms are free, and a
 * session that runs late closes for the slot of another event, with its warning. Now is Tuesday 10 November 2026, 10:00 in Brussels.
 * `$this->event` is from 10:30 to 11:30, so its slot is from 10:20 to 11:40.
 */

beforeEach(function () {
    roomsSetUp($this);
    $this->c['host']->forceFill(['time_zone' => 'Europe/Brussels'])->save();
});

/**
 * "11:40" today, or "11 00:30", in Brussels
 */
function lateMoment(string $time): CarbonImmutable
{
    return CarbonImmutable::parse('2026-11-'.(str_contains($time, ' ') ? $time : '10 '.$time), 'Europe/Brussels');
}

/**
 * An event with a room in another community, whose owner is the host
 */
function lateEvent(string $from, string $to, array $state = []): EventModel
{
    $space = Space::factory()->create(['type' => 'events']);

    return EventModel::factory()->inSpace($space)->hostedBy($space->community->owner)->withRoom()->create(['starts_at' => lateMoment($from)->utc(), 'ends_at' => lateMoment($to)->utc(), ...$state]);
}

/**
 * At this time, `rooms:settle` runs. With a host in the room, so nobody waits for one
 */
function lateMinute(string $time): void
{
    test()->travelTo(lateMoment($time));
    expect(Artisan::call('rooms:settle'))->toBe(0);
}

/**
 * What the people in the room read about its end
 *
 * @return array{?string, ?string} The time in Brussels, and the reason
 */
function lateWarning(?EventModel $event = null, string $reader = 'member'): array
{
    $room = roomCall('GET', '', $event === null ? $reader : $event->host, event: $event)->assertOk()->json('data');

    return [$room['closes_at'] === null ? null : CarbonImmutable::parse($room['closes_at'])->setTimezone('Europe/Brussels')->format('H:i'), $room['closes_because']];
}

test('a room opens early when nobody booked the time until its slot', function (?array $other, string $now, ?string $free) {
    if ($other !== null) {
        lateEvent(...$other);
    }
    $this->travelTo(lateMoment($now));
    $answer = roomCall('POST', '/sessions', 'host');

    if ($free === null) {
        $answer->assertCreated();
    } else {
        $answer->assertUnprocessable()->assertJsonPath('message', "The rooms are free at {$free}. You can open this one then.")
            ->assertJsonPath('metadata.free_from', lateMoment($free)->utc()->toIso8601ZuluString());
        expect(RoomSession::query()->exists())->toBeFalse()->and($this->media->calls)->toBe([]);
        $this->travelTo(lateMoment($free));
        roomCall('POST', '/sessions', 'host')->assertCreated();
    }
})->with([
    'nothing is booked' => [null, '09:30', null],
    'the other one is over' => [['08:20', '09:20'], '09:30', null],
    'the other one is until 09:42' => [['08:20', '09:32'], '09:31', '09:45'],
    'the other one ends where the slot starts' => [['08:20', '10:10'], '09:31', '10:20'],
    'the other one comes in between' => [['09:55', '10:00'], '09:31', '10:15'],
    'the other one is later' => [['11:50', '12:30'], '09:31', null],
]);

test('an event opens in its slot, whatever the settings became', function () {
    lateEvent('10:30', '11:30');
    lateEvent('09:30', '12:30');
    foreach (['10:20', '11:39'] as $now) {
        $this->travelTo(lateMoment($now));
        roomCall('POST', '/sessions', 'host')->assertCreated();
        roomCall('POST', '/end', 'host')->assertNoContent();
    }
});

test('a room opens again after its slot when the rooms are free for a while', function (?array $other, string $now, ?string $message) {
    if ($other !== null) {
        lateEvent(...$other);
    }
    $this->travelTo(lateMoment($now));
    $answer = roomCall('POST', '/sessions', 'host');

    $message === null ? $answer->assertCreated() : $answer->assertUnprocessable()->assertJsonPath('message', $message);
})->with([
    'nothing is booked' => [null, '13:00', null],
    'fifteen minutes are left' => [['13:25', '14:00'], '13:00', null],
    'fourteen minutes are left' => [['13:24', '13:30'], '13:00', 'The rooms are booked until this event can no longer open. Create a new event to meet again.'],
    'free again in time' => [['12:30', '13:00'], '12:50', 'The rooms are free at 13:15. You can open this one then.'],
]);

test('the words of an opening have the zone of the person, and the day when it is another one', function () {
    $this->event->update(['starts_at' => lateMoment('22:00')->utc(), 'ends_at' => lateMoment('23:00')->utc()]);
    lateEvent('23:30', '11 00:15');
    $this->travelTo(lateMoment('23:45'));

    roomCall('POST', '/sessions', 'host')->assertUnprocessable()->assertJsonPath('message', 'The rooms are free on Wednesday 11 November at 00:30. You can open this one then.');
    $this->c['host']->forceFill(['time_zone' => 'America/New_York'])->save();
    roomCall('POST', '/sessions', 'host')->assertUnprocessable()->assertJsonPath('message', 'The rooms are free at 18:30. You can open this one then.');
});

test('a late session goes on while nobody booked the rooms, to its longest time', function () {
    $session = roomOpen();
    roomEnter('host');
    lateMinute('13:49');
    expect($session->refresh()->ended_at)->toBeNull()->and(lateWarning())->toBe([null, null]);
    $this->travelTo(lateMoment('13:50'));
    expect(lateWarning())->toBe(['14:00', 'too_long']);
    lateMinute('13:59');
    expect($session->refresh()->ended_at)->toBeNull();
    lateMinute('14:00');
    expect($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::TooLong);
});

test('a room that opened early lasts to the end of its slot', function () {
    // The longest event, 50 minutes before its slot
    $this->event->update(['ends_at' => lateMoment('14:10')->utc()]);
    $this->travelTo(lateMoment('09:30'));
    $session = roomOpen();
    roomEnter('host');
    lateMinute('14:19');
    expect($session->refresh()->ended_at)->toBeNull()->and(lateWarning())->toBe(['14:20', 'too_long']);
    lateMinute('14:20');
    expect($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::TooLong);
});

test('a room that opened early lasts to the end of its slot, also when the longest session is over before it', function () {
    config()->set('rooms.max_minutes', 30);
    $this->event->update(['ends_at' => lateMoment('10:40')->utc()]);
    $this->travelTo(lateMoment('09:30'));
    $session = roomOpen();
    roomEnter('host');
    lateMinute('10:49');
    expect($session->refresh()->ended_at)->toBeNull()->and(lateWarning())->toBe(['10:50', 'too_long']);
    lateMinute('10:50');
    expect($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::TooLong);
});

test('a session whose event moved lasts as long as any other one', function () {
    $session = roomOpen();
    roomEnter('host');
    $this->event->update(['starts_at' => lateMoment('17 10:00')->utc(), 'ends_at' => lateMoment('17 11:00')->utc()]);
    lateMinute('13:59');
    expect($session->refresh()->ended_at)->toBeNull();
    lateMinute('14:00');
    expect($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::TooLong);
});

test('no session closes in the slot of its event, also when the event moved after the opening', function () {
    $this->event->update(['ends_at' => lateMoment('14:00')->utc()]);
    $this->travelTo(lateMoment('09:30'));
    $session = roomOpen();
    roomEnter('host');
    // Five minutes later, so the room opened more than an hour before the start
    $this->event->update(['starts_at' => lateMoment('10:35')->utc(), 'ends_at' => lateMoment('14:05')->utc()]);
    lateMinute('14:14');
    expect($session->refresh()->ended_at)->toBeNull()->and(lateWarning())->toBe(['14:15', 'too_long']);
    lateMinute('14:15');
    expect($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::TooLong);
});

test('a late session closes for the slot of another event, and the people read it 15 minutes before', function () {
    $session = roomOpen();
    roomEnter('host');
    roomEnter('member');
    $other = lateEvent('12:30', '13:30');
    lateMinute('12:04');
    expect(lateWarning())->toBe([null, null]);
    $this->travelTo(lateMoment('12:05'));
    foreach (['host', 'member'] as $reader) {
        expect(lateWarning(reader: $reader))->toBe(['12:20', 'booked']);
    }

    // The other event is cancelled, and is back: the warning too
    $other->update(['state' => KnowiiEventState::Cancelled]);
    expect(lateWarning())->toBe([null, null]);
    $other->update(['state' => KnowiiEventState::Published]);

    lateMinute('12:19');
    expect($session->refresh()->ended_at)->toBeNull();
    lateMinute('12:20');
    expect($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::Booked)->and($this->media->rooms())->toBe([]);
    roomOpen($other);
});

test('a session in its slot closes for nobody, and the setting can be lowered meanwhile', function () {
    config()->set('rooms.max_sessions', 2);
    lateEvent('10:30', '11:30');
    lateEvent('11:00', '12:30');
    $session = roomOpen();
    roomEnter('host');
    config()->set('rooms.max_sessions', 1);
    lateMinute('11:39');
    expect($session->refresh()->ended_at)->toBeNull()->and(lateWarning())->toBe(['11:40', 'booked']);
    lateMinute('11:40');
    expect($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::Booked);
});

test('a late session closes also while the media server does not answer', function () {
    $session = roomOpen();
    roomEnter('host');
    lateEvent('12:30', '13:30');
    $this->media->fail(100);
    lateMinute('12:20');
    expect($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::Booked);
});

test('an event opens in its slot at once, before the look of each minute closes the late session', function () {
    $late = roomOpen();
    roomEnter('host');
    $other = lateEvent('12:30', '13:30');
    $this->travelTo(lateMoment('12:20'));
    $session = roomOpen($other);

    expect($late->refresh()->end_reason)->toBe(KnowiiRoomEndReason::Booked)
        ->and($session->ended_at)->toBeNull()
        ->and(array_column($this->media->rooms(), 'name'))->toBe([$session->room_name]);
});

test('an early opening of another event does not close a late session', function () {
    $late = roomOpen();
    roomEnter('host');
    $other = lateEvent('12:30', '13:30');
    $this->travelTo(lateMoment('11:50'));
    $other->host->forceFill(['time_zone' => 'Europe/Brussels'])->save();

    roomCall('POST', '/sessions', $other->host, event: $other)->assertUnprocessable()->assertJsonPath('message', 'The rooms are free at 12:20. You can open this one then.');
    expect($late->refresh()->ended_at)->toBeNull();
    // The late one ends by itself
    roomCall('POST', '/end', 'host')->assertNoContent();
    roomCall('POST', '/sessions', $other->host, event: $other)->assertCreated();
});

test('of two late sessions only the one that is over for longer closes, when one place is needed', function () {
    config()->set('rooms.max_sessions', 2);
    $first = roomOpen();
    roomEnter('host');
    $event = lateEvent('10:30', '11:45');
    $second = roomOpen($event);
    roomEnter($event->host, $event);
    lateEvent('12:30', '13:30');

    $this->travelTo(lateMoment('12:10'));
    expect(lateWarning())->toBe(['12:20', 'booked'])->and(lateWarning($event))->toBe([null, null]);
    lateMinute('12:20');
    expect($first->refresh()->end_reason)->toBe(KnowiiRoomEndReason::Booked)->and($second->refresh()->ended_at)->toBeNull();
    // A second event takes the place of the other one
    lateEvent('13:00', '13:30');
    lateMinute('12:50');
    expect($second->refresh()->end_reason)->toBe(KnowiiRoomEndReason::Booked);
});

test('a room that opened early counts from its opening on, so the late session closes for the next slot', function () {
    config()->set('rooms.max_sessions', 2);
    $late = roomOpen();
    roomEnter('host');
    $early = lateEvent('12:10', '13:00');
    lateEvent('12:00', '13:00');
    $this->travelTo(lateMoment('11:15'));
    $session = roomOpen($early);
    roomEnter($early->host, $early);

    // The slot of the third event is from 11:50, the one of the early room from 12:00
    lateMinute('11:49');
    expect($late->refresh()->ended_at)->toBeNull()->and(lateWarning())->toBe(['11:50', 'booked']);
    lateMinute('11:50');
    expect($late->refresh()->end_reason)->toBe(KnowiiRoomEndReason::Booked)->and($session->refresh()->ended_at)->toBeNull();
});

test('a new booking leaves a late session its warning', function () {
    roomOpen();
    roomEnter('host');
    $this->travelTo(lateMoment('12:00'));
    $draft = lateEvent('12:24', '13:00', ['state' => KnowiiEventState::Draft]);
    $publish = static fn (EventModel $event) => app(SetsEventStates::class)->setState($event->host, $event, ['state' => 'published']);

    expect(static fn () => $publish($draft))->toThrow(BusinessException::class, 'The next free times: Tuesday 10 November at 12:30, Wednesday 11 November at 12:24 (Europe/Brussels).');
    expect(lateWarning())->toBe([null, null]);
    $publish(lateEvent('12:25', '13:00', ['state' => KnowiiEventState::Draft]));
    expect(lateWarning())->toBe(['12:15', 'booked']);
});

test('a booking in the last minutes of a slot leaves the session its warning too', function () {
    roomOpen();
    roomEnter('host');
    $publish = static fn (EventModel $event) => app(SetsEventStates::class)->setState($event->host, $event, ['state' => 'published']);
    // The slot of the session is over at 11:40, 14 minutes from now
    $this->travelTo(lateMoment('11:26'));
    expect(static fn () => $publish(lateEvent('11:50', '12:00', ['state' => KnowiiEventState::Draft])))->toThrow(BusinessException::class, 'The rooms are not free at this time.');
    $publish(lateEvent('11:51', '12:00', ['state' => KnowiiEventState::Draft]));
    expect(lateWarning())->toBe(['11:41', 'booked']);
});

test('an early opening in the last minutes of a slot leaves the session its warning too', function () {
    config()->set('rooms.max_sessions', 2);
    roomOpen();
    roomEnter('host');
    // Its slot is from 11:42, the one of the event that opens early from 12:10
    lateEvent('11:52', '12:30');
    $early = lateEvent('12:20', '13:00');
    $early->host->forceFill(['time_zone' => 'Europe/Brussels'])->save();

    $this->travelTo(lateMoment('11:38'));
    roomCall('POST', '/sessions', $early->host, event: $early)->assertUnprocessable()->assertJsonPath('message', 'The rooms are free at 12:00. You can open this one then.');
    expect(lateWarning())->toBe([null, null]);
    $this->travelTo(lateMoment('11:27'));
    roomOpen($early);
    expect(lateWarning())->toBe(['11:42', 'booked']);
});

test('a session whose event moved away counts too when the next slot comes', function () {
    config()->set('rooms.max_sessions', 2);
    $late = roomOpen();
    roomEnter('host');
    $moved = lateEvent('12:00', '12:20');
    $this->travelTo(lateMoment('12:00'));
    $session = roomOpen($moved);
    roomEnter($moved->host, $moved);
    $moved->update(['starts_at' => lateMoment('17 12:00')->utc(), 'ends_at' => lateMoment('17 13:00')->utc()]);
    lateEvent('12:40', '13:00');

    lateMinute('12:30');
    expect($late->refresh()->end_reason)->toBe(KnowiiRoomEndReason::Booked)->and($session->refresh()->ended_at)->toBeNull();
});

test('an event that is deleted at the moment of an opening or a booking stands in the way of nobody', function (Closure $asks) {
    config()->set('rooms.max_sessions', 3);
    // An earlier session is asked about too, beside the one that goes
    $earlier = lateEvent('08:00', '08:30');
    RoomSession::factory()->of($earlier)->create(['opened_at' => now()]);
    $other = lateEvent('08:00', '08:30');
    $gone = RoomSession::factory()->create(['event_id' => $other->id, 'community_id' => $other->community_id, 'opened_at' => now()]);
    $isDeleted = false;
    DB::listen(static function ($query) use ($other, &$isDeleted): void {
        if (! $isDeleted && str_contains($query->sql, 'from "room_sessions"') && ! str_contains($query->sql, '"event_id"')) {
            $isDeleted = true;
            DB::table('events')->where('id', $other->id)->delete();
        }
    });

    $this->travelTo(lateMoment('10:10'));
    $asks();
    expect($isDeleted)->toBeTrue()->and(RoomSession::query()->whereKey($gone->id)->exists())->toBeFalse();
})->with([
    'an opening' => [static fn () => roomOpen()],
    'a booking' => [static function (): void {
        $draft = lateEvent('10:30', '11:00', ['state' => KnowiiEventState::Draft]);
        app(SetsEventStates::class)->setState($draft->host, $draft, ['state' => 'published']);
    }],
]);

test('a session that an opening ends does not close another one', function () {
    config()->set('rooms.max_sessions', 2);
    config()->set('rooms.max_minutes', 120);
    // Its slot is over at 12:00, with its longest time, and the one of the late session at 11:40
    $long = lateEvent('10:30', '11:50');
    $this->travelTo(lateMoment('09:40'));
    $ended = roomOpen($long);
    $this->travelTo(lateMoment('10:20'));
    $late = roomOpen();
    $next = lateEvent('12:10', '12:40');

    $this->travelTo(lateMoment('12:00'));
    roomOpen($next);
    expect($ended->refresh()->end_reason)->toBe(KnowiiRoomEndReason::TooLong)->and($late->refresh()->ended_at)->toBeNull();
});

test('an opening reads the other sessions one time, however many run late', function () {
    config()->set('rooms.max_sessions', 20);
    foreach (range(1, 6) as $i) {
        $event = lateEvent('08:00', '09:00');
        RoomSession::factory()->of($event)->create(['opened_at' => lateMoment('08:00')->utc()]);
    }
    $this->travelTo(lateMoment('10:10'));
    $reads = 0;
    $isLocked = false;
    DB::listen(static function ($query) use (&$reads, &$isLocked): void {
        $isLocked = $isLocked || str_contains($query->sql, 'pg_advisory_xact_lock');
        $reads += $isLocked && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from "room_sessions"') && ! str_contains($query->sql, '"event_id"') ? 1 : 0;
    });
    RoomSessions::open($this->c['host'], $this->event);
    expect($reads)->toBe(1)->and(RoomSession::query()->open()->count())->toBe(7);
});

test('a room that opened early keeps the rooms until its event', function () {
    $this->travelTo(lateMoment('09:30'));
    $session = roomOpen();
    $publish = static fn (string $from, string $to) => app(SetsEventStates::class)->setState(($event = lateEvent($from, $to, ['state' => KnowiiEventState::Draft]))->host, $event, ['state' => 'published']);

    expect(static fn () => $publish('10:05', '10:10'))->toThrow(BusinessException::class, 'The rooms are not free at this time.');
    expect($session->refresh()->ended_at)->toBeNull();
    $publish('11:50', '12:00');
});

test('an opening outside of the slot and a booking wait for each other', function () {
    withoutTestTransaction(function (): void {
        $make = static function (int $from, KnowiiEventState $state): EventModel {
            $host = User::factory()->withUserProfile()->create();
            $space = Space::factory()->create(['community_id' => Community::factory()->create(['owner_id' => $host->id])->id, 'type' => 'events']);

            return EventModel::factory()->inSpace($space)->hostedBy($host)->withRoom()->create(['starts_at' => now()->addMinutes($from), 'ends_at' => now()->addMinutes($from + 5), 'state' => $state]);
        };
        [$early, $booked] = [$make(60, KnowiiEventState::Published), $make(20, KnowiiEventState::Draft)];
        $default = (string) config('database.default');
        config()->set('database.connections.rooms_second', config('database.connections.'.$default));
        try {
            DB::beginTransaction();
            app(SetsEventStates::class)->setState($booked->host, $booked, ['state' => 'published']);
            DB::setDefaultConnection('rooms_second');
            DB::statement("SET lock_timeout = '300ms'");
            $stopped = null;
            try {
                RoomSessions::open(User::query()->findOrFail($early->host_id), EventModel::query()->findOrFail($early->id));
            } catch (QueryException $e) {
                $stopped = [$e->getCode(), $e->getBindings()];
            }
            expect($stopped)->toBe(['55P03', [AdvisoryLocks::ROOM_BOOKING, 0]]);

            DB::connection($default)->commit();
            expect(static fn () => RoomSessions::open(User::query()->findOrFail($early->host_id), EventModel::query()->findOrFail($early->id)))
                ->toThrow(BusinessException::class, 'The rooms are free at')
                ->and(RoomSession::query()->exists())->toBeFalse();
        } finally {
            DB::setDefaultConnection($default);
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            DB::purge('rooms_second');
        }
    });
});
