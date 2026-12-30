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
 * their own height all the time. The first one says yes, loses the line, comes back and takes the yes back later. The second one says no. The
 * third one says yes a moment later, loses the line and says no before they are back. tools/test/rooms.sh runs the first test, cuts the two
 * lines, runs the second test, copies the files, runs the third test, and then listens to each file. Without it all are skipped. They send
 * a picture too, which nobody allows here: each file has one voice.
 */

uses(TestCase::class);

const VOICES_ROOM = 'contract-voices';
const VOICES_RECORDING = 'voices0000001';
const VOICE_YES = 'rooms-test-low';
const VOICE_NO = 'rooms-test-middle';
const VOICE_LATE = 'rooms-test-high';

/**
 * The media server, the recorder, the connection of each person whose microphone is there, and a wait
 *
 * @return array{LiveKitMediaServer, HttpRecorder, Closure(): array<string, string>, Closure(Closure(): bool): void}
 */
function voicesForReal(): array
{
    $server = new LiveKitMediaServer(new Factory, (string) getenv('ROOMS_TEST_API_URL'), (string) getenv('ROOMS_TEST_API_KEY'), (string) getenv('ROOMS_TEST_API_SECRET'));

    return [
        $server,
        new HttpRecorder(new Factory, (string) getenv('ROOMS_TEST_RECORDER_URL'), (string) getenv('ROOMS_TEST_RECORDER_SECRET')),
        static fn (): array => array_column(array_filter($server->people(VOICES_ROOM), static fn (MediaPerson $person): bool => $person->track(KnowiiMediaSource::Microphone) !== null), 'session', 'identity'),
        static function (Closure $isTrue): void {
            for ($end = time() + 60; ! $isTrue(); usleep(200_000)) {
                expect(time())->toBeLessThan($end);
            }
        },
    ];
}

/**
 * The connections of before the cut, for the test after it
 */
function voicesBeforeTheCut(): string
{
    return base_path(getenv('ROOMS_TEST_FILES').'/before.json');
}

test('the recorder begins with the voices of two people who say yes', function () {
    [$server, $recorder, $heard, $wait] = voicesForReal();
    $server->makeRoom(VOICES_ROOM, 5);
    $wait(static fn (): bool => count($heard()) === 3);
    $may = static fn (string $person): RecordedPerson => new RecordedPerson($heard()[$person], $person, microphone: true, camera: false);

    $recorder->start(new RecorderStart(VOICES_RECORDING, $server->signRecorder(VOICES_ROOM, 'recorder-'.VOICES_RECORDING), 0, 600));
    $recorder->people(VOICES_RECORDING, 1, [$may(VOICE_YES)]);
    $recorder->store(VOICES_RECORDING, 1);
    sleep(5);
    $recorder->people(VOICES_RECORDING, 2, [$may(VOICE_YES), $may(VOICE_LATE)]);
    sleep(5);

    expect(file_put_contents(voicesBeforeTheCut(), json_encode($heard())))->toBeGreaterThan(0);
})->skip(fn (): bool => getenv('ROOMS_TEST_RECORDER_URL') === false, 'No recorder: run bash tools/test/rooms.sh');

test('the recorder follows each answer after a cut', function () {
    [, $recorder, $heard, $wait] = voicesForReal();
    $before = json_decode((string) file_get_contents(voicesBeforeTheCut()), true);
    $isBack = static fn (string $person): bool => ($heard()[$person] ?? $before[$person]) !== $before[$person];
    $wait(static fn (): bool => $isBack(VOICE_YES) && $isBack(VOICE_LATE));
    // Both speak again, with a new connection that no list has yet
    sleep(6);

    // One is there again with their yes. The other one said no in between
    $recorder->people(VOICES_RECORDING, 3, [new RecordedPerson($heard()[VOICE_YES], VOICE_YES, microphone: true, camera: false)]);
    sleep(5);
    // The yes is taken back
    $recorder->people(VOICES_RECORDING, 4, []);
    sleep(6);

    expect($recorder->stop(VOICES_RECORDING))->end->toBe(KnowiiRecorderEnd::Asked);
})->skip(fn (): bool => getenv('ROOMS_TEST_RECORDER_URL') === false, 'No recorder: run bash tools/test/rooms.sh');

test('the list holds the two who said yes, and only for the time of their yes', function () {
    config()->set('filesystems.disks.'.RecordingList::DISK.'.root', base_path((string) getenv('ROOMS_TEST_FILES')));
    Storage::forgetDisk(RecordingList::DISK);
    $list = RecordingList::read(VOICES_RECORDING);
    $of = static fn (string $person): array => array_values(array_filter($list->parts, static fn (RecordingPart $part): bool => $part->person === $person));
    $seconds = static fn (RecordingPart $part): float => ($part->toMs - $part->fromMs) / 1000;

    expect($list->isComplete())->toBeTrue()
        ->and(array_values(array_unique(array_column($list->parts, 'person'))))->toEqualCanonicalizing([VOICE_YES, VOICE_LATE])
        ->and($of(VOICE_YES))->toHaveCount(2)->and($of(VOICE_LATE))->toHaveCount(1);
    [$first, $second] = $of(VOICE_YES);
    [$late] = $of(VOICE_LATE);
    // Until the cut, then nothing for six seconds and more, then about five seconds, and nothing of the six after them
    expect($seconds($first))->toBeGreaterThan(8)
        ->and($second->fromMs - $first->toMs)->toBeGreaterThan(5000)
        ->and($seconds($second))->toBeBetween(3, 8)
        // From the late yes until the cut, and never again
        ->and($late->fromMs - $first->fromMs)->toBeGreaterThan(4000)
        ->and($second->fromMs - $late->toMs)->toBeGreaterThan(5000)
        ->and((string) Storage::disk(RecordingList::DISK)->get(RecordingList::FOLDER.'/'.VOICES_RECORDING.'/'.RecordingList::NAME))->not->toContain(VOICE_NO);
    // For the ears of rooms.sh
    foreach ($list->parts as $part) {
        Storage::disk(RecordingList::DISK)->append('heard.txt', $part->file.' '.str_replace('rooms-test-', '', $part->person));
    }
})->skip(fn (): bool => getenv('ROOMS_TEST_FILES') === false, 'No recorder: run bash tools/test/rooms.sh');
