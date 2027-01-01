<?php

use App\ApiRoutes;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\Rooms\RecordsRooms;
use App\Enums\KnowiiRoomEndReason;
use App\Models\Event;
use App\Models\Recording;
use App\Models\RecordingPerson;
use App\Models\Replay;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\Rooms\RecorderCheck;
use App\Support\Rooms\RecordingNotice;
use App\Support\Rooms\RecordingParts;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/*
 * A session that is to be recorded, and is not (#1939, rooms design 3.2 and 7.3): everybody in the room reads it, the team can say "Not this
 * time", and after the session nobody speaks of a replay that cannot come.
 */

beforeEach(function () {
    Sleep::fake();
    $this->session = recordingSetUp($this, 'host', 'member');
    $this->event->update(['replay_expected' => true]);
});

/**
 * What a reader of the room gets about its recording
 *
 * @return array<string, mixed>
 */
function readsRecording(string $reader = 'member'): array
{
    return roomCall('GET', '', $reader)->assertOk()->json('data.recording');
}

/**
 * What a reader of the event gets about its replay
 *
 * @return array<string, mixed>
 */
function readsReplay(string $reader = 'member'): array
{
    $event = test()->event;
    app('auth')->forgetGuards();

    return test()->actingAs(test()->c[$reader]->fresh(), 'web')->getJson('/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_REPLAY, [
        ApiRoutes::PARAM_COMMUNITY => $event->community->cuid, ApiRoutes::PARAM_SPACE => $event->space->cuid, ApiRoutes::PARAM_EVENT => $event->cuid,
    ]))->assertOk()->json('data');
}

test('everybody in the room reads whether a recording began, and the door says what is true now, with one version of the notice', function () {
    $reads = static function (): array {
        $now = readsRecording();

        return [$now['state'], $now['began'], $now['can_start'], $now['notice']['title'], $now['notice']['version']];
    };
    [$plans, $runs, $version] = ['The host plans to record this session:', 'This session is recorded:', RecordingNotice::version()];
    expect($reads())->toBe([null, false, true, $plans, $version]);

    roomCall('POST', '/recording', 'host')->assertCreated();
    expect($reads())->toBe(['starting', false, true, $runs, $version]);
    $this->travel(Recordings::COUNTDOWN_SECONDS)->seconds();
    Recordings::advance(Recording::query()->sole());
    expect($reads())->toBe(['running', true, true, $runs, $version]);
    roomCall('DELETE', '/recording', 'host')->assertOk();
    expect($reads())->toBe([null, true, true, $plans, $version]);

    // The next one does not begin: the one before counts
    $this->recorder->before('start', fn () => $this->recorder->fail(1));
    roomCall('POST', '/recording', 'host')->assertStatus(503);
    expect($reads())->toBe([null, true, true, $plans, $version]);

    // The team says "Not this time": nobody plans a recording any more
    roomCall('POST', '/recording/skip', 'host')->assertOk();
    expect($reads())->toBe([null, true, true, 'A recording of this session holds:', $version]);
});

test('a later session of a recorded event reads that there is a recording, as long as its files are there', function () {
    expect(readsRecording())->toMatchArray(['began' => false, 'began_before' => false]);
    recordedSession($this->event, 'member');
    // This one is not recorded yet: the team is reminded all the same
    expect(readsRecording())->toMatchArray(['state' => null, 'began' => false, 'began_before' => true]);
    RecordingParts::removeWithReplay($this->event);
    expect(readsRecording()['began_before'])->toBeFalse();

    // What this session records is not before it
    $recording = recordingRuns();
    $recording->update(['size_bytes' => 100]);
    expect(readsRecording())->toMatchArray(['began' => true, 'began_before' => false]);
});

test('the people who run the room say "Not this time", and nobody else', function (?string $reader, int $status) {
    roomCall('POST', '/recording/skip', $reader)->assertStatus($status);
    expect($this->session->refresh()->recording_skipped_at !== null)->toBe($status === 200);
})->with([
    'the host' => ['host', 200], 'an admin' => ['admin', 200], 'the owner' => ['owner', 200],
    'a moderator' => ['moderator', 403], 'a member' => ['member', 403], 'an outsider' => ['outsider', 404], 'a visitor' => [null, 401],
]);

test('"Not this time" is for everybody until somebody records all the same', function () {
    roomCall('POST', '/place', 'other')->assertConflict();
    $mark = fn (): string => $this->media->rooms()[0]->mark;
    expect($mark())->toBe('');

    roomCall('POST', '/recording/skip', 'host')->assertOk()->assertJsonPath('data.recording.is_skipped', true);
    // The pages in the room ask our server when this text changes
    expect(readsRecording())->toMatchArray(['is_skipped' => true, 'is_planned' => true, 'began' => false])->and($mark())->toBe('{"recording":null}');
    // Nothing is planned any more: the door has one button
    recordingEnter('other');
    $at = $this->session->refresh()->recording_skipped_at;
    $this->travel(1)->minutes();
    roomCall('POST', '/recording/skip', 'admin')->assertOk();
    expect($this->session->refresh()->recording_skipped_at->equalTo($at))->toBeTrue();

    recordingRuns('admin');
    expect(readsRecording()['is_skipped'])->toBeFalse();
    roomCall('POST', '/recording/skip', 'host')->assertOk();
    expect(readsRecording())->toMatchArray(['is_skipped' => false, 'state' => 'running'])->and(recordingMark())->toBe('running');

    roomCall('POST', '/end', 'host')->assertSuccessful();
    roomCall('POST', '/recording/skip', 'host')->assertUnprocessable();
});

/**
 * A room with these people in it, whose rows two connections can read
 *
 * @param  Closure(RoomSession): void  $test
 */
function notRecordedRace(TestCase $of, Closure $test): void
{
    withoutTestTransaction(function () use ($of, $test): void {
        $session = recordingSetUp($of, 'host', 'admin', 'member');
        $of->event->update(['replay_expected' => true]);
        $test($session);
    });
}

test('"Record" at the same moment as "Not this time" comes after it, and its mark stays', function () {
    notRecordedRace($this, function (RoomSession $session): void {
        $default = (string) config('database.default');
        config(['database.connections.second_change' => config('database.connections.'.$default)]);
        $record = static function (): ?string {
            try {
                Recordings::start(User::query()->findOrFail(test()->c['admin']->id), Event::query()->findOrFail(test()->event->id));
            } catch (QueryException $exception) {
                return $exception->getCode();
            }

            return null;
        };
        // The mark of "Not this time" is on its way
        $met = [];
        $this->media->before('markRoom', function () use ($default, $record, &$met): void {
            DB::connection('second_change')->statement("SET lock_timeout = '300ms'");
            DB::setDefaultConnection('second_change');
            $met[] = $record();
            DB::setDefaultConnection($default);
        });
        roomCall('POST', '/recording/skip', 'host')->assertOk();
        DB::purge('second_change');
        expect($met)->toBe(['55P03'], 'it waits for the row of the session');

        expect($record())->toBeNull()->and(recordingMark())->toBe('starting')->and(readsRecording())->toMatchArray(['state' => 'starting', 'is_skipped' => false]);
        $this->travel(Recordings::COUNTDOWN_SECONDS)->seconds();
        Recordings::advance(Recording::query()->sole());
        expect(recordingMark())->toBe('running');
    });
});

test('"Record" after the press on "Not this time", and before its mark, keeps its mark', function () {
    notRecordedRace($this, function (RoomSession $session): void {
        $isRecorded = false;
        $this->app['events']->listen(TransactionCommitted::class, static function () use ($session, &$isRecorded): void {
            if (! $isRecorded && $session->fresh()?->recording_skipped_at !== null) {
                $isRecorded = true;
                Recordings::start(User::query()->findOrFail(test()->c['admin']->id), Event::query()->findOrFail(test()->event->id));
            }
        });
        roomCall('POST', '/recording/skip', 'host')->assertOk();
        expect($isRecorded)->toBeTrue()->and(recordingMark())->toBe('starting')->and(readsRecording())->toMatchArray(['state' => 'starting', 'is_skipped' => false]);
    });
});

test('a right that ends at the same moment as "Not this time" counts', function () {
    notRecordedRace($this, function (RoomSession $session): void {
        $newHost = static fn () => app(UpdatesEvents::class)->update(User::query()->findOrFail(test()->c['owner']->id), Event::query()->findOrFail(test()->event->id), ['host_cuid' => test()->c['member']->cuid]);
        $skip = static function (): string {
            try {
                app(RecordsRooms::class)->skip(User::query()->findOrFail(test()->c['host']->id), Event::query()->findOrFail(test()->event->id));
            } catch (AuthorizationException) {
                return 'may not';
            }

            return 'done';
        };
        expect(changesAtTheSameMoment($newHost, $skip, '/from "events" .* for (share|update)$/'))->toBe('may not')
            ->and($session->refresh()->recording_skipped_at)->toBeNull();
    });
});

test('before the press, the team reads why nobody can record, and the others only that nobody can', function (Closure $break, string $why) {
    $settle = function (): void {
        $this->travel(1)->minutes();
        $this->artisan('rooms:settle')->assertSuccessful();
    };
    $settle();
    expect(readsRecording()['can_start'])->toBeTrue();

    $break->call($this);
    $settle();
    // The next question is a minute away, and can come late
    $this->travel(90)->seconds();
    $asked = count($this->recorder->calls);
    expect(readsRecording('host')['cannot_start'])->toBe(['message' => $why])
        ->and(readsRecording())->toMatchArray(['can_start' => false])->not->toHaveKey('cannot_start')
        // To read the room asks the recorder nothing
        ->and($this->recorder->calls)->toHaveCount($asked);

    [$this->recorder->freeBytes, $this->recorder->version] = [100_000_000_000, RecorderCheck::LEAST_VERSION];
    $settle();
    expect(readsRecording('host')['cannot_start'])->toBeNull()->and(readsRecording()['can_start'])->toBeTrue();
})->with([
    'the recorder does not answer' => [fn () => $this->recorder->fail(1), Recordings::NO_RECORDER_MESSAGE],
    'it is older' => [fn () => $this->recorder->version = '0.0.1', Recordings::NO_RECORDER_MESSAGE],
    'the disk is full' => [fn () => $this->recorder->freeBytes = 1, Recordings::NO_SPACE_MESSAGE],
]);

test('after the session, a replay is planned only when it can come', function (Closure $session, string $members, ?string $reason) {
    $this->travelTo($this->event->starts_at->copy()->addMinutes(20));
    $session->call($this);
    expect(readsReplay()['state'])->toBe($members)
        ->and(readsReplay('host')['team'])->toMatchArray(['reason' => $reason])
        ->and(readsReplay('host')['planned_until'] !== null)->toBe($members === 'planned');
    // The same after the planned end, in a list too
    $this->travelTo($this->event->ends_at->copy()->addHour());
    expect(readsReplay()['state'])->toBe($members);
})->with([
    'nobody recorded' => [fn () => RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host), 'absent', 'not_recorded'],
    '"Not this time"' => [function () {
        roomCall('POST', '/recording/skip', 'host')->assertOk();
        RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
    }, 'unavailable', 'not_recorded'],
    'it did not begin' => [function () {
        $this->recorder->before('start', fn () => $this->recorder->fail(1));
        roomCall('POST', '/recording', 'host')->assertStatus(503);
        RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
    }, 'absent', 'not_recorded'],
    'it was recorded' => [function () {
        recordingRuns();
        RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
        Recording::query()->update(['size_bytes' => 100]);
    }, 'planned', null],
    'nobody said yes' => [function () {
        recordingRuns();
        RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
        Recordings::finishEnded();
        Recording::query()->update(['parts_checked_at' => now(), 'size_bytes' => 0]);
    }, 'absent', 'empty'],
    'the session goes on' => [fn () => null, 'planned', null],
    'a link that is not published' => [function () {
        RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
        Replay::factory()->of($this->event)->unpublished()->create();
    }, 'absent', null],
    'the team deleted the film' => [function () {
        $recording = recordedSession($this->event, 'host');
        RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
        expect($recording->people()->count())->toBe(1);
        RecordingParts::removeWithReplay($this->event);
    }, 'planned', null],
    'a film whose recordings are gone' => [function () {
        RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
        Replay::factory()->of($this->event)->film()->unpublished()->create();
    }, 'planned', null],
    '"Not this time", and the room opens again' => [function () {
        roomCall('POST', '/recording/skip', 'host')->assertOk();
        RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
        roomOpen();
        RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
    }, 'unavailable', 'not_recorded'],
    'the event is at another address' => [function () {
        RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
        $this->event->update(['has_room' => false]);
    }, 'planned', null],
    'an instance without a recorder' => [function () {
        RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
        config()->set('recorder.url', null);
    }, 'planned', null],
]);

test('a try before the start ends no plan, and an event that nobody opened has no replay after its end', function () {
    RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
    expect(readsReplay()['state'])->toBe('planned');
    RoomSession::query()->delete();
    $this->travelTo($this->event->ends_at->copy()->subSecond());
    expect(readsReplay()['state'])->toBe('planned');
    $this->travel(2)->seconds();
    expect(readsReplay()['state'])->toBe('absent');
});

test('a replay that the team deleted was recorded: whoever was in it reads that it is deleted, and nobody reads that nothing was recorded', function () {
    recordedSession($this->event, 'member', 'host');
    RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
    $this->travelTo($this->event->ends_at->copy()->addHour());
    // The members were told that it is there
    $this->event->update(['replay_notified_at' => now()]);
    RecordingParts::removeWithReplay($this->event);
    $reads = fn (): array => [readsReplay()['mine']['replay'] ?? null, readsReplay('other')['mine'], readsReplay('other')['state'], readsReplay('host')['mine']['replay'] ?? null, readsReplay('host')['team']['reason']];
    expect($reads())->toBe(['deleted', null, 'planned', 'deleted', null]);

    // Another session of it that nobody records changes nothing of that
    RoomSession::factory()->of($this->event)->ended()->create(['recording_skipped_at' => now(), 'ended_at' => now()]);
    expect($reads())->toBe(['deleted', null, 'planned', 'deleted', null]);

    // The same when nobody of it has an account any more
    RecordingPerson::query()->update(['user_id' => null]);
    expect($reads())->toBe([null, null, 'planned', null, null]);
});

test('"Not this time" in a try before the start says nothing about the session that nobody opened', function () {
    roomCall('POST', '/recording/skip', 'host')->assertOk();
    RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
    expect(readsReplay()['state'])->toBe('planned');
    $this->travelTo($this->event->ends_at->copy()->addSecond());
    expect(readsReplay()['state'])->toBe('absent')
        ->and(readsReplay('host')['team'])->toMatchArray(['reason' => 'not_recorded']);
});

test('the recorder is asked before the press only while a room is open', function () {
    $this->artisan('rooms:settle')->assertSuccessful();
    $asked = count($this->recorder->calls);
    expect($asked)->toBeGreaterThan(0);
    RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
    $this->artisan('rooms:settle')->assertSuccessful();
    expect($this->recorder->calls)->toHaveCount($asked);
});

test('a list asks once for what was recorded of all its events', function () {
    RoomSessions::endOf($this->event, KnowiiRoomEndReason::Host);
    $more = fn () => Event::factory()->inSpace($this->space)->hostedBy($this->c['host'])->withRoom()->create(['starts_at' => now()->subHours(3), 'ends_at' => now()->subHours(2), 'replay_expected' => true]);
    $more();
    $this->travelTo($this->event->ends_at->copy()->addHour());
    $queries = function (): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $rows = $this->actingAs($this->c['member']->fresh())->getJson('/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid]).'?scope=past')->assertOk()->json('data');

        return [count(DB::getQueryLog()), array_count_values(array_column(array_column($rows, 'replay'), 'state'))];
    };
    [$before, $states] = $queries();
    expect($states)->toBe(['absent' => 2]);
    $more();
    $more();
    expect($queries())->toBe([$before, ['absent' => 4]]);

    // The picker of a program reads them too
    $found = $this->actingAs($this->c['owner']->fresh())->getJson('/'.ApiRoutes::path(ApiRoutes::COMMUNITY_PROGRAM_TARGETS, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid]))->assertOk()->json('data.events');
    expect(array_count_values(array_column(array_column($found, 'event'), 'replay')))->toBe(['absent' => 4]);
});
