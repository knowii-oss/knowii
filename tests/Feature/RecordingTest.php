<?php

use App\Contracts\Rooms\Recorder;
use App\Enums\KnowiiRecordingState;
use App\Enums\KnowiiRoomEndReason;
use App\Jobs\AdvanceRecording;
use App\Jobs\CheckRecordingParts;
use App\Models\Recording;
use App\Models\RoomSession;
use App\Support\Rooms\RecorderList;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomSessions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/*
 * A recording of a live room (#1939, ADR 0094 and 0095): who starts it, the countdown, and each of its ends. Everybody in the room reads
 * the mark before the first word is stored, and as long as something can be stored.
 */

beforeEach(function () {
    Sleep::fake();
    $this->session = recordingSetUp($this, 'host', 'member');
});

test('the people who run the room start and stop, and nobody else', function (?string $reader, int $start, int $stop) {
    roomCall('POST', '/recording', $reader)->assertStatus($start);
    expect(Recording::query()->count())->toBe($start === 201 ? 1 : 0);
    roomCall('DELETE', '/recording', $reader)->assertStatus($stop);
})->with([
    'the host' => ['host', 201, 200], 'an admin' => ['admin', 201, 200], 'the owner' => ['owner', 201, 200],
    'a member' => ['member', 403, 403], 'an outsider' => ['outsider', 404, 404], 'a visitor' => [null, 401, 401],
]);

test('the mark is on every screen before anything is stored, and store names a list that was made after the start', function () {
    Queue::fake([AdvanceRecording::class]);
    $marks = [];
    $note = function (string $call) use (&$marks): void {
        $this->recorder->before($call, function () use ($call, &$marks): void {
            $marks[$call] = recordingMark();
        });
    };
    $note('start');
    $note('store');
    $number = null;
    $this->recorder->before('people', function () use (&$number): void {
        $number = (int) DB::selectOne('SELECT last_value FROM recording_list_numbers')->last_value;
    });

    roomCall('POST', '/recording', 'host')->assertCreated()->assertJsonPath('data.recording.state', 'starting')->assertJsonPath('data.recording.started_by', $this->c['host']->name);
    Queue::assertPushed(AdvanceRecording::class, static fn (AdvanceRecording $job): bool => $job->delay === Recordings::COUNTDOWN_SECONDS);
    $recording = Recording::query()->sole();
    expect(array_column($this->recorder->calls, 0))->toBe(['health', 'start', 'people'])
        ->and($recording->started_at)->toBeNull();
    $this->travel(Recordings::COUNTDOWN_SECONDS - 1)->seconds();
    Recordings::advance($recording);
    expect(array_column($this->recorder->calls, 0))->not->toContain('store');

    $this->travel(1)->seconds();
    Recordings::advance($recording);
    $store = array_last($this->recorder->calls);
    expect($marks)->toBe(['start' => 'starting', 'store' => 'running'])
        ->and($store[0])->toBe('store')
        ->and($store[2])->toBe($number)->toBe($recording->refresh()->first_list)
        ->and($recording->state)->toBe(KnowiiRecordingState::Running)
        ->and($recording->started_at?->equalTo(now()))->toBeTrue()
        ->and(recordingMark())->toBe('running');
});

test('a clock that goes back during the countdown begins it again', function () {
    Queue::fake([AdvanceRecording::class]);
    roomCall('POST', '/recording', 'host')->assertCreated();
    $recording = Recording::query()->sole();
    $this->travel(-10)->minutes();
    Recordings::advance($recording);
    expect(array_column($this->recorder->calls, 0))->not->toContain('store')->and($recording->refresh()->created_at?->equalTo(now()->startOfSecond()))->toBeTrue();
    Queue::assertPushed(AdvanceRecording::class, 2);

    $this->travel(Recordings::COUNTDOWN_SECONDS)->seconds();
    Recordings::advance($recording);
    expect($recording->refresh()->state)->toBe(KnowiiRecordingState::Running);
});

test('a list from before the start is never the one that a recording begins with', function () {
    // Somebody comes in between the row and the answer of the recorder: this look sends no list
    $this->recorder->before('start', function (): void {
        RoomSessions::settle($this->session->refresh());
        expect(array_column($this->recorder->calls, 0))->not->toContain('people')
            ->and(Recording::query()->sole()->first_list)->toBeNull();
    });
    $recording = recordingRuns();
    $calls = array_column($this->recorder->calls, 0);
    $first = array_find($this->recorder->calls, static fn (array $call): bool => $call[0] === 'people');

    expect(array_search('start', $calls, true))->toBeLessThan(array_search('people', $calls, true))
        ->and($first[2])->toBe($recording->first_list)->toBeGreaterThan(0);
});

test('without the number of a first list nothing is stored', function () {
    $recording = Recording::factory()->create(['room_session_id' => $this->session->id, 'state' => 'starting', 'started_at' => null, 'first_list' => null, 'created_at' => now()->subSeconds(6)]);
    Recordings::advance($recording);
    expect(array_column($this->recorder->calls, 0))->not->toContain('store')->and($recording->refresh()->state->value)->toBe('starting');

    // And after its time, it does not begin any more
    $this->travel(Recordings::BEGINS_WITHIN_SECONDS)->seconds();
    Recordings::advance($recording);
    expect(array_column($this->recorder->calls, 0))->not->toContain('store')->and($recording->refresh()->state->value)->toBe('failed');
});

test('without a mark in the room nothing is stored', function () {
    Queue::fake([AdvanceRecording::class]);
    roomCall('POST', '/recording', 'host')->assertCreated();
    $recording = Recording::query()->sole();
    // The media server lost the room while the page counted down
    $this->media->endRoom($this->session->room_name);
    $this->travel(Recordings::COUNTDOWN_SECONDS)->seconds();
    Recordings::advance($recording);

    expect(array_column($this->recorder->calls, 0))->not->toContain('store')
        ->and($recording->refresh()->started_at)->toBeNull()
        ->and($recording->stop_reason?->value)->toBe('not_started');
});

test('each start is a new recording with a new name', function () {
    $names = [];
    $this->recorder->before('people', fn () => $this->recorder->fail(1000));
    roomCall('POST', '/recording', 'host')->assertServiceUnavailable()->assertJsonPath('message', 'The recording did not start. The session goes on.');
    $first = Recording::query()->sole();
    roomCall('POST', '/recording', 'host')->assertUnprocessable()->assertJsonPath('message', 'The recording before is not over yet. Try again in a moment.');
    $this->recorder->fail(0);
    RoomSessions::settle($this->session->refresh());
    expect($first->refresh()->state->value)->toBe('failed')->and($first->stop_reason->value)->toBe('not_started')->and(recordingMark())->toBeNull();

    $second = recordingRuns();
    $starts = array_values(array_filter($this->recorder->calls, static fn (array $call): bool => $call[0] === 'start'));
    expect(array_column($starts, 1))->toBe([$first->cuid, $second->cuid])->and($first->cuid)->not->toBe($second->cuid);
});

test('two people who press at the same moment get one recording', function () {
    $this->recorder->before('start', fn () => roomCall('POST', '/recording', 'admin')->assertOk()->assertJsonPath('data.recording.state', 'starting'));
    roomCall('POST', '/recording', 'host')->assertCreated();

    expect(Recording::query()->count())->toBe(1)
        ->and(fn () => Recording::factory()->create(['room_session_id' => $this->session->id]))->toThrow(UniqueConstraintViolationException::class);
});

test('a start that cannot be is refused before anybody reads a mark', function (Closure $break, int $status, string $message) {
    $break->call($this);
    roomCall('POST', '/recording', 'host')->assertStatus($status)->assertJsonPath('message', $message);

    expect(Recording::query()->active()->count())->toBe(0)->and(recordingMark())->toBeNull();
})->with([
    'no recorder answers' => [fn () => $this->recorder->fail(1), 503, 'The recording did not start. The session goes on.'],
    'an older recorder' => [fn () => $this->recorder->version = '0.0.1', 503, 'The recording did not start. The session goes on.'],
    'too little space' => [fn () => $this->recorder->freeBytes = 1, 422, 'The server has too little space to record now.'],
    'a full storage' => [fn () => config()->set('communities.storage_bytes', 0), 422, 'Your storage is full. This session cannot be recorded. Free some space first.'],
]);

test('a full storage is said before somebody presses, and a recording that runs goes on', function () {
    config()->set('communities.storage_bytes', 1000);
    roomCall('GET', '', 'host')->assertJsonPath('data.recording.cannot_start', null);
    $recording = recordingRuns();
    $this->travel(30)->seconds();
    RoomSessions::settle($this->session->refresh());
    expect($recording->refresh()->state->value)->toBe('running')->and($recording->size_bytes)->toBeGreaterThan(1000);

    roomCall('DELETE', '/recording', 'host')->assertOk()->assertJsonPath('data.recording.state', null);
    Recording::query()->update(['size_bytes' => 1000]);
    roomCall('GET', '', 'host')->assertJsonPath('data.recording.cannot_start.message', 'Your storage is full. This session cannot be recorded. Free some space first.');
});

test('a plan without recordings refuses a new one before somebody presses, and the one that runs goes on', function () {
    plansConfigured();
    $plan = fn (string $key) => DB::table('communities')->update(['plan_key' => $key]);
    $plan('oak');
    $this->event->update(['replay_expected' => true]);
    $owner = "This session cannot be recorded: recordings are in the plan \u{2068}Forest\u{2069}.";
    $others = 'This session cannot be recorded: this community has no recordings at the moment. Ask the owner or an admin.';
    roomCall('GET', '', 'owner')->assertJsonPath('data.recording.cannot_start.message', $owner)->assertJsonPath('data.recording.is_planned', false);
    roomCall('GET', '', 'host')->assertJsonPath('data.recording.cannot_start', ['message' => $others]);
    roomCall('POST', '/recording', 'owner')->assertForbidden()->assertJsonPath('message', $owner)->assertJsonPath('metadata.feature', 'recordings');
    roomCall('POST', '/recording', 'host')->assertForbidden()->assertJsonPath('message', $others);
    expect(Recording::query()->count())->toBe(0);

    $plan('forest');
    $this->event->update(['replay_expected' => false]);
    $recording = recordingRuns();
    $plan('oak');
    RoomSessions::settle($this->session->refresh());
    expect($recording->refresh()->state->value)->toBe('running');
    roomCall('POST', '/recording', 'host')->assertOk();
    recordingAnswer('member', true)->assertOk()->assertJsonPath('data.in_recording', true);
});

test('a room that is not open is not recorded', function () {
    roomCall('POST', '/end', 'host')->assertNoContent();
    roomCall('POST', '/recording', 'host')->assertStatus(422);
    roomCall('DELETE', '/recording', 'host')->assertOk()->assertJsonPath('data.recording.state', null);
});

test('the mark goes after the recorder stopped', function () {
    Queue::fake([CheckRecordingParts::class]);
    $recording = recordingRuns();
    $this->travel(90)->seconds();
    $mark = null;
    $this->recorder->before('stop', function () use (&$mark): void {
        $mark = recordingMark();
    });
    roomCall('DELETE', '/recording', 'host')->assertOk()->assertJsonPath('data.recording.state', null)->assertJsonPath('data.recording.last_ended_because', 'asked');

    expect($mark)->toBe('running')->and(recordingMark())->toBeNull();
    $recording->refresh();
    expect([$recording->state->value, $recording->stored_seconds])->toBe(['stopped', 90])->and($recording->size_bytes)->toBe(9_000_000);
});

test('while the recorder does not answer the recording is not over, and it goes out of the room by the other way', function () {
    $recording = recordingRuns();
    $this->recorder->fail(1000);
    roomCall('DELETE', '/recording', 'host')->assertOk()->assertJsonPath('data.recording.state', 'stopping')->assertJsonPath('data.recording.has_no_answer', true);
    expect(recordingMark())->toBe('running')
        ->and(array_find($this->media->people($this->session->room_name), static fn ($person): bool => $person->isHidden))->toBeNull();
    roomCall('POST', '/recording', 'host')->assertUnprocessable();

    $this->recorder->fail(0);
    RoomSessions::settle($this->session->refresh());
    expect($recording->refresh()->state->value)->toBe('stopped')->and(recordingMark())->toBeNull();
});

test('a silent media server keeps the mark, so the recording is not over', function () {
    $recording = recordingRuns();
    $this->recorder->before('stop', fn () => $this->media->fail(1));
    roomCall('DELETE', '/recording', 'host')->assertOk()->assertJsonPath('data.recording.state', 'stopping');
    RoomSessions::settle($this->session->refresh());

    expect($recording->refresh()->ended_at)->not->toBeNull()->and(recordingMark())->toBeNull();
});

test('the ends that the recorder says', function (Closure $end, string $reason, string $state) {
    $recording = recordingRuns();
    $this->travel(20)->seconds();
    $end->call($this);
    RoomSessions::settle($this->session->refresh());
    $recording->refresh();

    expect([$recording->stop_reason?->value, $recording->state->value])->toBe([$reason, $state])->and(recordingMark())->toBeNull();
    roomCall('GET', '', 'host')->assertJsonPath('data.recording.last_ended_because', $reason);
    expect(roomCall('GET', '', 'member')->json('data.recording'))->not->toHaveKey('last_ended_because');
})->with([
    'the disk is full' => [fn () => $this->recorder->freeBytes = 1, 'disk', 'stopped'],
    'the recorder started again' => [fn () => $this->recorder->restart(), 'recorder', 'lost'],
    'it lost the room' => [fn () => $this->media->leave($this->session->room_name, Recording::query()->sole()->cuid), 'connection', 'stopped'],
]);

test('without somebody who can run the room it stops after a minute, and one who comes back in time changes nothing', function () {
    Queue::fake([AdvanceRecording::class]);
    $recording = recordingRuns();
    RoomSessions::settle($this->session->refresh());
    $leave = function (): void {
        $this->media->leave($this->session->room_name, $this->c['host']->cuid);
        RoomSessions::settle($this->session->refresh());
    };
    $leave();
    Queue::assertPushed(AdvanceRecording::class, static fn (AdvanceRecording $job): bool => $job->delay instanceof DateTimeInterface && (int) now()->diffInSeconds($job->delay) === Recordings::WITHOUT_HOST_SECONDS);
    $this->travel(59)->seconds();
    new AdvanceRecording($recording->cuid)->handle();
    expect($recording->refresh()->state->value)->toBe('running');
    recordingEnter('host', false);
    $this->travel(5)->seconds();
    new AdvanceRecording($recording->cuid)->handle();
    expect($recording->refresh()->state->value)->toBe('running');

    $leave();
    $this->travel(Recordings::WITHOUT_HOST_SECONDS)->seconds();
    new AdvanceRecording($recording->cuid)->handle();
    expect($recording->refresh()->state->value)->toBe('stopped')->and($recording->stop_reason->value)->toBe('no_host')
        // The session has a longer time of its own
        ->and($this->session->refresh()->ended_at)->toBeNull();
});

test('the end of the session stops the recorder before the room goes', function () {
    $recording = recordingRuns();
    $isThere = null;
    $this->recorder->before('stop', function () use (&$isThere): void {
        $isThere = array_column($this->media->rooms(), 'name') === [$this->session->room_name];
    });
    roomCall('POST', '/end', 'host')->assertNoContent();

    expect($isThere)->toBeTrue()->and($this->media->rooms())->toBe([])
        ->and($recording->refresh()->state->value)->toBe('stopped')->and($recording->stop_reason->value)->toBe('session');
});

test('a session that ends while the recorder is silent is finished by the check of each minute', function () {
    $recording = recordingRuns();
    $this->recorder->fail(1000);
    roomCall('POST', '/end', 'host')->assertNoContent();
    expect($recording->refresh()->state->value)->toBe('stopping')->and($this->media->rooms())->toBe([]);
    $this->recorder->fail(0);
    $this->artisan('rooms:settle')->assertSuccessful();

    expect($recording->refresh()->state->value)->toBe('stopped');
});

test('a room that is made again has no recording, and the next one is new', function () {
    $recording = recordingRuns();
    $this->media->restart();
    RoomSessions::settle($this->session->refresh());
    RoomSessions::withRoom($this->session->refresh());
    expect($recording->refresh()->ended_at)->not->toBeNull()
        ->and($this->session->refresh()->room_name)->not->toBe($recording->room_name);

    recordingEnter('host', true);
    expect(recordingRuns()->cuid)->not->toBe($recording->cuid)->and(recordedPeople())->toBe(['host']);
});

test('an operator who takes the recorder away ends the recording, and the rooms go on', function (Closure $off) {
    $recording = recordingRuns();
    $off->call($this);
    RoomSessions::settle($this->session->refresh());

    expect($recording->refresh()->ended_at)->not->toBeNull()->and($recording->stop_reason->value)->toBe('off')->and(recordingMark())->toBeNull()
        ->and($this->session->refresh()->ended_at)->toBeNull();
    roomCall('POST', '/recording', 'host')->assertNotFound();
    roomCall('PUT', '/answer', 'member', ['recorded' => false])->assertNotFound();
})->with([
    'no address of the recorder' => [fn () => config()->set('recorder.url', null)],
    'the feature is off' => [fn () => config()->set('features.off', ['recordings'])],
]);

test('the recorder is no person of the room, and only while its recording is not over', function () {
    $recording = recordingRuns();
    $room = roomCall('GET', '', 'host')->assertOk();
    expect($room->json('data.people'))->toHaveCount(2)->and(roomPeople())->not->toContain($recording->cuid);
    RoomSessions::settle($this->session->refresh());
    expect($recording->refresh()->state->value)->toBe('running');

    // Somebody hidden without a row is taken out
    Recording::query()->update(['state' => 'stopped', 'stop_reason' => 'asked', 'ended_at' => now()]);
    RoomSessions::settle($this->session->refresh());
    expect(array_find($this->media->people($this->session->room_name), static fn ($person): bool => $person->isHidden))->toBeNull();
});

test('a room with nobody but the recorder is empty', function () {
    recordingRuns();
    foreach (['host', 'member'] as $name) {
        $this->media->leave($this->session->room_name, $this->c[$name]->cuid);
    }
    RoomSessions::settle($this->session->refresh());

    expect($this->session->refresh()->empty_since)->not->toBeNull();
});

test('one yes or no says whether somebody was left out', function (array $answers, bool $expected) {
    foreach ($answers as $name => $isYes) {
        recordingAnswer($name, $isYes)->assertOk();
    }
    $recording = recordingRuns();
    RoomSessions::settle($this->session->refresh());
    roomCall('DELETE', '/recording', 'host')->assertOk();

    expect($recording->refresh()->had_people_left_out)->toBe($expected);
})->with([
    'everybody said yes' => [['host' => true, 'member' => true], false],
    'one said no' => [['host' => true, 'member' => false], true],
    'one said nothing' => [['host' => true], true],
]);

test('a person who left before the end counts too, with their last answer', function (?bool $isYes, bool $expected) {
    recordingAnswer('host', true)->assertOk();
    recordingEnter('member', true);
    $recording = recordingRuns();
    RoomSessions::settle($this->session->refresh());
    if ($isYes !== null) {
        recordingAnswer('member', $isYes)->assertOk();
    }
    roomCall('DELETE', '/place', 'member')->assertNoContent();
    RoomSessions::settle($this->session->refresh());
    roomCall('POST', '/end', 'host')->assertNoContent();

    expect($recording->refresh()->had_people_left_out)->toBe($expected);
})->with(['with the yes of the door' => [null, false], 'with a no' => [false, true]]);

test('a session that ends says it too', function () {
    recordingAnswer('host', true)->assertOk();
    $recording = recordingRuns();
    RoomSessions::settle($this->session->refresh());
    RoomSessions::end($this->session->refresh(), KnowiiRoomEndReason::Host);

    expect($recording->refresh()->had_people_left_out)->toBeTrue();
});

test('the numbers of the lists never go back', function () {
    $recording = recordingRuns();
    $number = fn (): int => RecorderList::send($recording, $this->session)[0];
    $first = $number();
    try {
        DB::transaction(static function () use ($number): void {
            $number();
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect($number())->toBe($first + 2);
});

test('each minute a recording that runs is asked, also when the media server gives no answer', function () {
    recordingAnswer('member', true)->assertOk();
    $recording = recordingRuns();
    $calls = count($this->recorder->calls);
    $this->media->fail(1000);
    Artisan::call('rooms:settle');

    // A recorder that nobody asks stops by itself
    expect(Artisan::output())->toContain('not checked')->and(array_map(static fn (array $call): array => [$call[0], $call[1]], array_slice($this->recorder->calls, $calls)))->toContain(['state', $recording->cuid]);
});

test('an instance without a recorder is as before', function () {
    config()->set('recorder.url', null);
    app()->forgetInstance(Recorder::class);
    $this->event->update(['replay_expected' => true]);
    $room = roomCall('GET', '', 'host')->assertOk();
    expect($room->json('data'))->not->toHaveKey('recording');
    $place = roomCall('POST', '/place', 'member', ['device' => 'one', 'recorded' => 'nonsense', 'notice_version' => 'nonsense'])->assertCreated();
    expect(array_keys($place->json('data')))->toBe(['url', 'token', 'expires_at'])
        ->and(json_decode(base64_decode(explode('.', $place->json('data.token'))[1] ?? ''), true) ?? [])->not->toHaveKey('metadata');
    foreach ([['POST', '/recording'], ['DELETE', '/recording'], ['PUT', '/answer']] as [$method, $path]) {
        roomCall($method, $path, 'host')->assertNotFound();
    }
    $calls = $this->recorder->calls;
    RoomSessions::settle($this->session->refresh());
    roomCall('DELETE', '/place', 'member')->assertNoContent();
    roomCall('POST', '/end', 'host')->assertNoContent();
    Artisan::call('rooms:settle');

    expect(Artisan::output())->toStartWith('Live rooms open: 0, ended: 0, ')
        ->and($this->recorder->calls)->toBe($calls)->and(RoomSession::query()->sole()->ended_at)->not->toBeNull();
});
