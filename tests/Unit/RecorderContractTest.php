<?php

use App\Contracts\Rooms\MediaServer;
use App\Contracts\Rooms\Recorder;
use App\Enums\KnowiiMediaSource;
use App\Enums\KnowiiRecorderEnd;
use App\Enums\KnowiiRecorderPhase;
use App\Enums\KnowiiRecorderRefusal;
use App\Exceptions\RecorderRefusedException;
use App\Exceptions\RecorderRejectedException;
use App\Exceptions\RecorderUnavailableException;
use App\Support\Rooms\HttpRecorder;
use App\Support\Rooms\LiveKitMediaServer;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\MediaPlace;
use App\Support\Rooms\RecordedPerson;
use App\Support\Rooms\RecorderCheck;
use App\Support\Rooms\RecorderStart;
use App\Support\Rooms\RecordingList;
use Illuminate\Http\Client\Factory;
use Tests\Fakes\FakeMediaServer;
use Tests\Fakes\FakeRecorder;
use Tests\TestCase;

/*
 * The contract of the recorder (#1938, ADR 0094): the same cases against the one in memory and against a real one, in the rooms of a real
 * media server. The real ones run with tools/test/rooms.sh. Without it, their cases are skipped.
 */

uses(TestCase::class);

/**
 * The two guests of tools/test/rooms.sh: they come with a microphone as soon as this room exists
 */
const RECORDED_ROOM = 'contract-recorded';
const GUEST_WHO_SAYS_YES = 'rooms-test-yes';
const GUEST_WHO_SAYS_NO = 'rooms-test-no';

/**
 * @return array{Recorder, MediaServer}
 */
function realRecorder(?string $secret = null): array
{
    [$apiUrl, $apiKey, $apiSecret, $url, $own] = array_map(static fn (string $name): string => (string) getenv($name), ['ROOMS_TEST_API_URL', 'ROOMS_TEST_API_KEY', 'ROOMS_TEST_API_SECRET', 'ROOMS_TEST_RECORDER_URL', 'ROOMS_TEST_RECORDER_SECRET']);
    if ($url === '') {
        test()->markTestSkipped('No recorder: run bash tools/test/rooms.sh');
    }

    return [new HttpRecorder(new Factory, $url, $secret ?? $own), new LiveKitMediaServer(new Factory, $apiUrl, $apiKey, $apiSecret)];
}

/**
 * @return array{Recorder, MediaServer}
 */
function recorderInMemory(): array
{
    $server = new FakeMediaServer;

    return [new FakeRecorder($server), $server];
}

function newRecordingName(): string
{
    return 'contract'.bin2hex(random_bytes(8));
}

function startIn(MediaServer $server, string $room, string $recording, int $minFreeBytes = 0, int $maxSeconds = 600): RecorderStart
{
    return new RecorderStart($recording, $server->signRecorder($room, 'recorder-'.$recording), $minFreeBytes, $maxSeconds);
}

/**
 * @param  callable(): bool  $isTrue
 */
function waitForRecorder(callable $isTrue, int $seconds = 20): bool
{
    $end = microtime(true) + $seconds;
    while (! $isTrue()) {
        if (microtime(true) > $end) {
            return false;
        }
        usleep(200_000);
    }

    return true;
}

function refusalOf(callable $call): ?KnowiiRecorderRefusal
{
    try {
        $call();
    } catch (RecorderRejectedException $exception) {
        return $exception->reason;
    }

    return null;
}

dataset('recorders', [
    'in memory' => [fn (): array => recorderInMemory()],
    'real' => [fn (): array => realRecorder()],
]);

test('a recording goes from ready to recording to stopped, and each call can come twice', function (array $both) {
    [$recorder, $server] = $both;
    [$room, $name] = [newRecordingName(), newRecordingName()];
    $server->makeRoom($room, 5);

    expect($recorder->start(startIn($server, $room, $name)))->phase->toBe(KnowiiRecorderPhase::Ready)->end->toBeNull()->storedMs->toBe(0)->bytes->toBe(0)->people->toBe(0)->isMediaServerAway->toBeFalse()
        // The second start uses no place
        ->and($recorder->start(new RecorderStart($name, 'no-place', 0, 600))->phase)->toBe(KnowiiRecorderPhase::Ready)
        ->and($recorder->state($name)?->phase)->toBe(KnowiiRecorderPhase::Ready)
        ->and($recorder->store($name, 0)->phase)->toBe(KnowiiRecorderPhase::Recording)
        ->and($recorder->store($name, 0)->phase)->toBe(KnowiiRecorderPhase::Recording)
        ->and($recorder->start(new RecorderStart($name, 'no-place', 0, 600))->phase)->toBe(KnowiiRecorderPhase::Recording);
    $recorder instanceof FakeRecorder ? $this->travel(2)->seconds() : sleep(2);
    $last = $recorder->stop($name);

    expect($last)->phase->toBe(KnowiiRecorderPhase::Stopped)->end->toBe(KnowiiRecorderEnd::Asked)->people->toBe(0)->isMediaServerAway->toBeFalse()
        ->and($last?->storedMs)->toBeGreaterThanOrEqual(2_000)->toBeLessThan(10_000)
        ->and($recorder->stop($name))->toEqual($last)
        ->and($recorder->state($name)?->storedMs)->toBe($last?->storedMs)
        // Nothing is written over
        ->and(refusalOf(static fn () => $recorder->start(startIn($server, $room, $name))))->toBe(KnowiiRecorderRefusal::Ended)
        ->and(refusalOf(static fn () => $recorder->store($name, 0)))->toBe(KnowiiRecorderRefusal::Ended)
        ->and(waitForRecorder(static fn (): bool => $server->people($room) === []))->toBeTrue();

    $server->endRoom($room);
})->with('recorders');

test('a recording that the recorder does not know has no state', function (array $both) {
    [$recorder] = $both;
    $name = newRecordingName();

    expect($recorder->state($name))->toBeNull()
        ->and($recorder->stop($name))->toBeNull()
        ->and(refusalOf(static fn () => $recorder->people($name, 1, [])))->toBe(KnowiiRecorderRefusal::Unknown)
        ->and(refusalOf(static fn () => $recorder->store($name, 0)))->toBe(KnowiiRecorderRefusal::Unknown);
})->with('recorders');

test('a room that is not there and a place that is no good are refused, and the same recording can start after', function (array $both) {
    [$recorder, $server] = $both;
    [$room, $name] = [newRecordingName(), newRecordingName()];

    expect(refusalOf(static fn () => $recorder->start(startIn($server, $room, $name))))->toBe(KnowiiRecorderRefusal::Refused);
    $server->makeRoom($room, 5);
    expect(refusalOf(static fn () => $recorder->start(new RecorderStart($name, 'a.wrong.place', 0, 600))))->toBe(KnowiiRecorderRefusal::Refused)
        ->and($recorder->state($name))->toBeNull()
        ->and($recorder->start(startIn($server, $room, $name))->phase)->toBe(KnowiiRecorderPhase::Ready);

    $recorder->stop($name);
    $server->endRoom($room);
})->with('recorders');

test('a disk with less space than the application wants starts nothing', function (array $both) {
    [$recorder, $server] = $both;
    [$room, $name] = [newRecordingName(), newRecordingName()];
    $server->makeRoom($room, 5);

    expect(refusalOf(static fn () => $recorder->start(startIn($server, $room, $name, minFreeBytes: PHP_INT_MAX))))->toBe(KnowiiRecorderRefusal::Space)
        ->and($recorder->state($name))->toBeNull()
        ->and($server->people($room))->toBe([]);

    $server->endRoom($room);
})->with('recorders');

test('the end of the room ends the recording', function (array $both) {
    [$recorder, $server] = $both;
    [$room, $name] = [newRecordingName(), newRecordingName()];
    $server->makeRoom($room, 5);
    $recorder->start(startIn($server, $room, $name));
    $recorder->store($name, 0);

    $server->endRoom($room);

    expect(waitForRecorder(static fn (): bool => $recorder->state($name)?->phase === KnowiiRecorderPhase::Stopped))->toBeTrue()
        ->and($recorder->state($name)?->end)->toBe(KnowiiRecorderEnd::RoomEnded);
})->with('recorders');

test('a recording that takes too long ends', function (array $both) {
    [$recorder, $server] = $both;
    [$room, $name] = [newRecordingName(), newRecordingName()];
    $server->makeRoom($room, 5);
    $recorder->start(startIn($server, $room, $name, maxSeconds: 1));
    $recorder->store($name, 0);
    if ($recorder instanceof FakeRecorder) {
        $this->travel(2)->seconds();
    }

    expect(waitForRecorder(static fn (): bool => $recorder->state($name)?->phase === KnowiiRecorderPhase::Stopped, 30))->toBeTrue()
        ->and($recorder->state($name)?->end)->toBe(KnowiiRecorderEnd::TooLong);

    $server->endRoom($room);
})->with('recorders');

test('four recordings run at a time, and no more', function (array $both) {
    [$recorder, $server] = $both;
    $room = newRecordingName();
    $server->makeRoom($room, 5);
    $names = array_map(static fn (): string => newRecordingName(), range(1, 5));
    foreach (array_slice($names, 0, 4) as $name) {
        $recorder->start(startIn($server, $room, $name));
    }

    expect($recorder->health()->running)->toBe(4)
        ->and(refusalOf(static fn () => $recorder->start(startIn($server, $room, $names[4]))))->toBe(KnowiiRecorderRefusal::Busy);
    $recorder->stop($names[0]);
    expect($recorder->start(startIn($server, $room, $names[4]))->phase)->toBe(KnowiiRecorderPhase::Ready);

    array_map($recorder->stop(...), array_slice($names, 1));
    expect($recorder->health()->running)->toBe(0);
    $server->endRoom($room);
})->with('recorders');

test('only what the last list holds is stored, and a new list counts at once', function (array $both) {
    [$recorder, $server] = $both;
    $name = newRecordingName();
    $server->makeRoom(RECORDED_ROOM, 5);
    if ($server instanceof FakeMediaServer) {
        foreach ([GUEST_WHO_SAYS_YES, GUEST_WHO_SAYS_NO] as $guest) {
            $server->join($server->signPlace(new MediaPlace(RECORDED_ROOM, $guest, [KnowiiMediaSource::Microphone])));
            $server->publish(RECORDED_ROOM, $guest, KnowiiMediaSource::Microphone);
        }
    }
    $sessions = static fn (): array => array_column(array_filter($server->people(RECORDED_ROOM), static fn (MediaPerson $person): bool => $person->track(KnowiiMediaSource::Microphone) !== null), 'session', 'identity');
    $people = static fn (int $count): bool => waitForRecorder(static fn (): bool => $recorder->state($name)?->people === $count);
    expect(waitForRecorder(static fn (): bool => count($sessions()) === 2, 40))->toBeTrue();
    [GUEST_WHO_SAYS_YES => $yes, GUEST_WHO_SAYS_NO => $no] = $sessions();
    $ofYes = new RecordedPerson($yes, GUEST_WHO_SAYS_YES, microphone: true);
    $ofBoth = [$ofYes, new RecordedPerson($no, GUEST_WHO_SAYS_NO, microphone: true)];

    $recorder->start(startIn($server, RECORDED_ROOM, $name));
    expect(refusalOf(static fn () => $recorder->store($name, 1)))->toBe(KnowiiRecorderRefusal::List);
    $recorder->people($name, 1, [$ofYes]);
    expect($recorder->state($name)?->people)->toBe(0);
    $recorder->store($name, 1);

    expect($people(1))->toBeTrue();
    // Nobody else comes in with the connection, the person or the source of another one
    foreach ([
        new RecordedPerson($no, GUEST_WHO_SAYS_YES, microphone: true),
        new RecordedPerson('PA_of_before', GUEST_WHO_SAYS_NO, microphone: true),
        new RecordedPerson($no, GUEST_WHO_SAYS_NO, camera: true, screens: ['TR_of_before']),
    ] as $number => $other) {
        $recorder->people($name, $number + 2, [$ofYes, $other]);
        $recorder instanceof FakeRecorder || usleep(500_000);
        expect($recorder->state($name)?->people)->toBe(1);
    }
    $recorder->people($name, 10, $ofBoth);
    // The same people in another order are the same list
    $recorder->people($name, 10, array_reverse($ofBoth));
    expect($people(2))->toBeTrue();
    $recorder->people($name, 12, []);
    expect($recorder->state($name)?->people)->toBe(0);
    // What was on its way changes nothing, and the same call can come twice
    $recorder->people($name, 12, []);
    expect(refusalOf(static fn () => $recorder->people($name, 11, $ofBoth)))->toBe(KnowiiRecorderRefusal::Newer)
        ->and(refusalOf(static fn () => $recorder->people($name, 12, $ofBoth)))->toBe(KnowiiRecorderRefusal::Number)
        ->and(refusalOf(static fn () => $recorder->people($name, 0, [])))->toBe(KnowiiRecorderRefusal::Other)
        ->and(refusalOf(static fn () => $recorder->people($name, 13, [$ofYes, $ofYes])))->toBe(KnowiiRecorderRefusal::Other);
    $recorder instanceof FakeRecorder || usleep(500_000);
    expect($recorder->state($name)?->people)->toBe(0);

    $recorder->stop($name);
    expect(refusalOf(static fn () => $recorder->people($name, 14, $ofBoth)))->toBe(KnowiiRecorderRefusal::Ended);
})->with('recorders');

test('the recorder says how it is', function (array $both) {
    [$recorder] = $both;

    expect($recorder->health())->listVersion->toBe(RecordingList::VERSION)->running->toBe(0)
        ->and($recorder->health()->freeBytes)->toBeGreaterThan(0)
        ->and($recorder->health()->version)->toMatch('/^\d+\.\d+\.\d+$/')
        ->and(version_compare($recorder->health()->version, RecorderCheck::LEAST_VERSION, '>='))->toBeTrue()
        ->and(strlen($recorder->health()->diskMark))->toBeGreaterThan(19);
})->with('recorders');

test('another secret opens nothing', function () {
    [$recorder] = realRecorder('another-secret-of-more-than-32-characters');

    expect(static fn () => $recorder->health())->toThrow(RecorderRefusedException::class)
        ->and(static fn () => $recorder->state(newRecordingName()))->toThrow(RecorderRefusedException::class);
});

test('the recorder in memory can lose the media server: it stores nobody, and it goes on after', function () {
    [$recorder, $server] = recorderInMemory();
    assert($recorder instanceof FakeRecorder);
    [$room, $name] = [newRecordingName(), newRecordingName()];
    $server->makeRoom($room, 5);
    $server->join($server->signPlace(new MediaPlace($room, 'somebody', [KnowiiMediaSource::Microphone])));
    $server->publish($room, 'somebody', KnowiiMediaSource::Microphone);
    $recorder->start(startIn($server, $room, $name));
    $recorder->people($name, 1, [new RecordedPerson($server->people($room)[0]->session, 'somebody', microphone: true)]);
    expect($recorder->store($name, 0))->people->toBe(1)->isMediaServerAway->toBeFalse();

    $recorder->isMediaServerAway = true;
    expect($recorder->state($name))->phase->toBe(KnowiiRecorderPhase::Recording)->people->toBe(0)->isMediaServerAway->toBeTrue();

    $recorder->isMediaServerAway = false;
    expect($recorder->state($name))->people->toBe(1)->isMediaServerAway->toBeFalse();
    $recorder->isMediaServerAway = true;
    expect($recorder->stop($name))->phase->toBe(KnowiiRecorderPhase::Stopped)->isMediaServerAway->toBeFalse();
});

test('the recorder in memory stores each source by its own word, and a screen by its own track', function () {
    $server = new FakeMediaServer;
    $recorder = new FakeRecorder($server);
    [$room, $name] = [newRecordingName(), newRecordingName()];
    $server->makeRoom($room, 5);
    $server->join($server->signPlace(new MediaPlace($room, 'somebody', [KnowiiMediaSource::Camera, KnowiiMediaSource::Screen])));
    $server->publish($room, 'somebody', KnowiiMediaSource::Camera);
    $server->publish($room, 'somebody', KnowiiMediaSource::Screen);
    $recorder->start(startIn($server, $room, $name));
    $recorder->store($name, 0);
    $somebody = $server->people($room)[0];
    $screen = (string) $somebody->track(KnowiiMediaSource::Screen)?->id;
    $count = static function (int $number, RecordedPerson $one) use ($recorder, $name): ?int {
        $recorder->people($name, $number, [$one]);

        return $recorder->state($name)?->people;
    };

    expect($count(1, new RecordedPerson($somebody->session, 'somebody', microphone: true)))->toBe(0)
        ->and($count(2, new RecordedPerson($somebody->session, 'somebody', camera: true)))->toBe(1)
        ->and($count(3, new RecordedPerson($somebody->session, 'somebody', screens: [$screen])))->toBe(1);
    $server->unpublish($room, 'somebody', KnowiiMediaSource::Screen);
    $server->publish($room, 'somebody', KnowiiMediaSource::Screen);
    // The next screen is another track
    expect($recorder->state($name)?->people)->toBe(0);
});

test('the recorder in memory can be away, start again, and have a full disk', function () {
    [$recorder, $server] = recorderInMemory();
    assert($recorder instanceof FakeRecorder);
    [$room, $name] = [newRecordingName(), newRecordingName()];
    $server->makeRoom($room, 5);
    $recorder->start(startIn($server, $room, $name, minFreeBytes: 1_000));
    $recorder->store($name, 0);
    $recorder->fail();
    expect(static fn () => $recorder->state($name))->toThrow(RecorderUnavailableException::class)
        ->and($recorder->state($name)?->phase)->toBe(KnowiiRecorderPhase::Recording);

    $recorder->freeBytes = 999;
    expect($recorder->state($name)?->end)->toBe(KnowiiRecorderEnd::DiskFull);

    $recorder->freeBytes = 1_000;
    // A recording that stored nothing leaves no folder
    $empty = newRecordingName();
    $recorder->start(startIn($server, $room, $empty));
    $recorder->stop($empty);
    $recorder->restart();
    expect($recorder->state($name))->toBeNull()
        ->and($server->people($room))->toBe([])
        ->and(refusalOf(static fn () => $recorder->start(startIn($server, $room, $name))))->toBe(KnowiiRecorderRefusal::Ended)
        ->and($recorder->start(startIn($server, $room, $empty))->phase)->toBe(KnowiiRecorderPhase::Ready);
});
