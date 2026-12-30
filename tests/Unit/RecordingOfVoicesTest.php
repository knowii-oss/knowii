<?php

use App\Enums\KnowiiMediaSource;
use App\Enums\KnowiiRecorderEnd;
use App\Support\Rooms\HttpRecorder;
use App\Support\Rooms\LiveKitMediaServer;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\RecordedPerson;
use App\Support\Rooms\RecorderStart;
use App\Support\Rooms\RecordingList;
use App\Support\Rooms\RecordingPart;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/*
 * Whose voice is in the files (#1939, ADR 0095 and 0101), with the real media server and the real recorder. Three people send a sound of
 * their own height all the time: one says yes and takes it back, one says no, one says yes late. tools/test/rooms.sh runs the first test,
 * copies the files, runs the second test, and then listens to each file. Without it both are skipped.
 */

uses(TestCase::class);

const VOICES_ROOM = 'contract-voices';
const VOICES_RECORDING = 'voices0000001';
const VOICE_YES = 'rooms-test-low';
const VOICE_NO = 'rooms-test-middle';
const VOICE_LATE = 'rooms-test-high';

test('the recorder follows each answer', function () {
    $server = new LiveKitMediaServer(new Factory, (string) getenv('ROOMS_TEST_API_URL'), (string) getenv('ROOMS_TEST_API_KEY'), (string) getenv('ROOMS_TEST_API_SECRET'));
    $recorder = new HttpRecorder(new Factory, (string) getenv('ROOMS_TEST_RECORDER_URL'), (string) getenv('ROOMS_TEST_RECORDER_SECRET'));
    $server->makeRoom(VOICES_ROOM, 5);
    // The connection of each person whose microphone is there
    $heard = static fn (): array => array_column(array_filter($server->people(VOICES_ROOM), static fn (MediaPerson $person): bool => $person->track(KnowiiMediaSource::Microphone) !== null), 'session', 'identity');
    $wait = static function (Closure $isTrue): void {
        for ($end = time() + 60; ! $isTrue(); usleep(200_000)) {
            expect(time())->toBeLessThan($end);
        }
    };
    $wait(static fn (): bool => count($heard()) === 3);
    $may = static fn (string $person): RecordedPerson => new RecordedPerson($heard()[$person], $person, microphone: true, camera: true);

    $recorder->start(new RecorderStart(VOICES_RECORDING, $server->signRecorder(VOICES_ROOM, 'recorder-'.VOICES_RECORDING), 0, 600));
    $recorder->people(VOICES_RECORDING, 1, [$may(VOICE_YES)]);
    $recorder->store(VOICES_RECORDING, 1);
    sleep(5);

    // A new connection of the person who said yes is in no list. The other two speak all the time
    $first = $heard()[VOICE_YES];
    $server->removePerson(VOICES_ROOM, VOICE_YES);
    $wait(static fn (): bool => ($heard()[VOICE_YES] ?? $first) !== $first);
    sleep(6);

    $recorder->people(VOICES_RECORDING, 2, [$may(VOICE_YES), $may(VOICE_LATE)]);
    sleep(5);
    // The yes is taken back
    $recorder->people(VOICES_RECORDING, 3, [$may(VOICE_LATE)]);
    sleep(6);

    expect($recorder->stop(VOICES_RECORDING))->end->toBe(KnowiiRecorderEnd::Asked);
})->skip(fn (): bool => getenv('ROOMS_TEST_RECORDER_URL') === false, 'No recorder: run bash tools/test/rooms.sh');

test('the list holds the two who said yes, and only for the time of their yes', function () {
    config()->set('filesystems.disks.'.RecordingList::DISK.'.root', base_path((string) getenv('ROOMS_TEST_FILES')));
    Storage::forgetDisk(RecordingList::DISK);
    $list = RecordingList::read(VOICES_RECORDING);
    $of = static fn (string $person): array => array_values(array_filter($list->parts, static fn (RecordingPart $part): bool => $part->person === $person));
    $seconds = static fn (array $parts): float => array_sum(array_map(static fn (RecordingPart $part): int => $part->toMs - $part->fromMs, $parts)) / 1000;

    expect($list->isComplete())->toBeTrue()
        ->and(array_values(array_unique(array_column($list->parts, 'person'))))->toEqualCanonicalizing([VOICE_YES, VOICE_LATE])
        // Twice about five seconds, and nothing of the six between and the six after them
        ->and($of(VOICE_YES))->toHaveCount(2)->and($seconds($of(VOICE_YES)))->toBeBetween(6, 14)
        ->and($of(VOICE_YES)[1]->fromMs - $of(VOICE_YES)[0]->toMs)->toBeGreaterThan(5000)
        ->and($seconds($of(VOICE_LATE)))->toBeBetween(8, 15)
        ->and((string) Storage::disk(RecordingList::DISK)->get(RecordingList::FOLDER.'/'.VOICES_RECORDING.'/'.RecordingList::NAME))->not->toContain(VOICE_NO);
    // For the ears of rooms.sh
    foreach ($list->parts as $part) {
        Storage::disk(RecordingList::DISK)->append('heard.txt', $part->file.' '.str_replace('rooms-test-', '', $part->person));
    }
})->skip(fn (): bool => getenv('ROOMS_TEST_FILES') === false, 'No recorder: run bash tools/test/rooms.sh');
