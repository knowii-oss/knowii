<?php

use App\Enums\KnowiiMediaSource;
use App\Enums\KnowiiRecorderPhase;
use App\Enums\KnowiiRecorderRefusal;
use App\Exceptions\RecorderRejectedException;
use App\Support\Rooms\HttpRecorder;
use App\Support\Rooms\LiveKitMediaServer;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\RecordedPerson;
use App\Support\Rooms\RecorderCheck;
use App\Support\Rooms\RecorderStart;
use App\Support\Rooms\RecordingList;
use App\Support\Rooms\RecordingPart;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/*
 * What a recorder leaves that is stopped by force (#1938, ADR 0094). tools/test/rooms.sh runs the first test, kills the recorder, starts it
 * again, copies the volume, and runs the second test. Without it both are skipped.
 */

uses(TestCase::class);

const FORCED_ROOM = 'contract-recorded';
const FORCED_RECORDING = 'forced0000001';
const FORCED_YES = 'rooms-test-yes';
const FORCED_NO = 'rooms-test-no';

function forcedRecorder(): HttpRecorder
{
    return new HttpRecorder(new Factory, (string) getenv('ROOMS_TEST_RECORDER_URL'), (string) getenv('ROOMS_TEST_RECORDER_SECRET'));
}

/**
 * @return array{RecorderStart, RecordedPerson}
 */
function forcedStart(): array
{
    $server = new LiveKitMediaServer(new Factory, (string) getenv('ROOMS_TEST_API_URL'), (string) getenv('ROOMS_TEST_API_KEY'), (string) getenv('ROOMS_TEST_API_SECRET'));
    $server->makeRoom(FORCED_ROOM, 5);
    $end = time() + 60;
    do {
        usleep(200_000);
        $ready = array_filter($server->people(FORCED_ROOM), static fn (MediaPerson $person): bool => $person->track(KnowiiMediaSource::Microphone) !== null);
    } while (count($ready) < 2 && time() < $end);
    expect($ready)->toHaveCount(2);

    return [
        new RecorderStart(FORCED_RECORDING, $server->signRecorder(FORCED_ROOM, 'recorder-'.FORCED_RECORDING), 0, 600),
        new RecordedPerson(array_column($ready, 'session', 'identity')[FORCED_YES], FORCED_YES, microphone: true, camera: true),
    ];
}

test('a recording begins and goes on', function () {
    $recorder = forcedRecorder();
    [$start, $yes] = forcedStart();
    $recorder->start($start);
    $recorder->people(FORCED_RECORDING, 1, [$yes]);
    $recorder->store(FORCED_RECORDING, 1);
    // The files are safe on the disk every five seconds
    sleep(13);

    expect($recorder->state(FORCED_RECORDING))->phase->toBe(KnowiiRecorderPhase::Recording)->people->toBe(1)->hadPeopleLeftOut->toBeTrue()
        ->bytes->toBeGreaterThan(10_000);
})->skip(fn (): bool => getenv('ROOMS_TEST_RECORDER_URL') === false, 'No recorder: run bash tools/test/rooms.sh');

test('after the force, the list and the files hold what was safe, and only of the person who said yes', function () {
    config()->set('filesystems.disks.'.RecordingList::DISK.'.root', base_path((string) getenv('ROOMS_TEST_FILES')));
    Storage::forgetDisk(RecordingList::DISK);
    $list = RecordingList::read(FORCED_RECORDING);

    expect($list->isComplete())->toBeFalse()
        ->and([$list->isMissing, $list->isNewer, $list->end, $list->hadPeopleLeftOut])->toBe([false, false, null, true])
        ->and($list->lengthMs)->toBeGreaterThan(9_000)
        ->and(array_unique(array_column($list->parts, 'person')))->toBe([FORCED_YES])
        ->and(array_values(array_unique(array_map(static fn (RecordingPart $part): string => $part->source->name, $list->parts))))->toContain('Microphone');
    $folder = RecordingList::FOLDER.'/'.FORCED_RECORDING.'/';
    foreach ($list->parts as $part) {
        expect(Storage::disk(RecordingList::DISK)->size($folder.$part->file))->toBeGreaterThanOrEqual($part->bytes)
            ->and($part->toMs - $part->fromMs)->toBeGreaterThanOrEqual(0);
    }
    expect(max(array_column($list->parts, 'toMs')))->toBeGreaterThan(7_000)
        ->and(Storage::disk(RecordingList::DISK)->get($folder.RecordingList::NAME))->not->toContain(FORCED_NO);

    // The recorder that began again knows nothing of it, and writes nothing over it
    $recorder = forcedRecorder();
    expect($recorder->state(FORCED_RECORDING))->toBeNull()
        // The health check compares the two
        ->and(trim((string) Storage::disk(RecordingList::DISK)->get(RecorderCheck::MARK)))->toBe($recorder->health()->diskMark);
    try {
        $recorder->start(forcedStart()[0]);
        $this->fail('The recording began again');
    } catch (RecorderRejectedException $exception) {
        expect($exception->reason)->toBe(KnowiiRecorderRefusal::Ended);
    }
})->skip(fn (): bool => getenv('ROOMS_TEST_FILES') === false, 'No recorder: run bash tools/test/rooms.sh');
