<?php

use App\Enums\KnowiiMediaSource;
use App\Enums\KnowiiRecorderEnd;
use App\Support\Rooms\HttpRecorder;
use App\Support\Rooms\LiveKitMediaServer;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\RecordedPerson;
use App\Support\Rooms\RecorderStart;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/*
 * Who is in a film (#1939), with the real media server, recorder and film maker. Three people send one color and one height of sound all the
 * time. Red never says yes. Green says yes, then no, then yes. Blue says yes for the whole time. tools/test/rooms.sh runs the first test,
 * lets FilmMakerContractTest make the film with the order of the application, and gives each picture and the sound of it to the second test.
 */

uses(TestCase::class);

const FILM_ROOM = 'contract-film';
const FILM_RECORDING = 'film0000000001';
const FILM_RED = 'rooms-test-red';
const FILM_GREEN = 'rooms-test-green';
const FILM_BLUE = 'rooms-test-blue';

/**
 * How high each one sounds, in hertz
 */
const FILM_TONES = ['red' => 330, 'green' => 550, 'blue' => 770];

const FILM_WIDTH = 160;
const FILM_HEIGHT = 90;
/**
 * In a second. WARNING: aligned with `fps` of media/internal/film
 */
const FILM_PICTURES = 15;
const FILM_SAMPLES = 8000;

function filmFile(string $name): string
{
    return base_path(getenv('ROOMS_TEST_FILES').'/'.$name);
}

test('the recorder stores one person the whole time, and one until their no and after their next yes', function () {
    $server = new LiveKitMediaServer(new Factory, (string) getenv('ROOMS_TEST_API_URL'), (string) getenv('ROOMS_TEST_API_KEY'), (string) getenv('ROOMS_TEST_API_SECRET'));
    $recorder = new HttpRecorder(new Factory, (string) getenv('ROOMS_TEST_RECORDER_URL'), (string) getenv('ROOMS_TEST_RECORDER_SECRET'));
    $server->makeRoom(FILM_ROOM, 5);
    $there = static fn (): array => array_column(array_filter($server->people(FILM_ROOM), static fn (MediaPerson $person): bool => $person->track(KnowiiMediaSource::Microphone) !== null && $person->track(KnowiiMediaSource::Camera) !== null), 'session', 'identity');
    for ($end = time() + 60; count($there()) < 3; usleep(200_000)) {
        expect(time())->toBeLessThan($end);
    }
    $sessions = $there();
    $may = static fn (string $person): RecordedPerson => new RecordedPerson($sessions[$person], $person, microphone: true, camera: true);
    $clock = static fn (): int => (int) round(microtime(true) * 1000);

    $recorder->start(new RecorderStart(FILM_RECORDING, $server->signRecorder(FILM_ROOM, 'recorder-'.FILM_RECORDING), 0, 600));
    $recorder->people(FILM_RECORDING, 1, [$may(FILM_GREEN), $may(FILM_BLUE)]);
    $recorder->store(FILM_RECORDING, 1);
    sleep(6);
    $no = $clock();
    $recorder->people(FILM_RECORDING, 2, [$may(FILM_BLUE)]);
    sleep(5);
    $yes = $clock();
    $recorder->people(FILM_RECORDING, 3, [$may(FILM_GREEN), $may(FILM_BLUE)]);
    sleep(6);

    expect($recorder->stop(FILM_RECORDING))->end->toBe(KnowiiRecorderEnd::Asked)
        ->and(file_put_contents(filmFile('answers.json'), json_encode(['no' => $no, 'yes' => $yes])))->toBeGreaterThan(0);
})->skip(fn (): bool => getenv('ROOMS_TEST_FILMS_URL') === false, 'No film maker: run bash tools/test/rooms.sh');

/**
 * How many points of each color a picture has. `card`: the ground behind the letters of a person without a camera
 *
 * @return array{red: int, green: int, blue: int, card: int}
 */
function filmColors(string $picture): array
{
    $count = ['red' => 0, 'green' => 0, 'blue' => 0, 'card' => 0];
    foreach (array_count_values(str_split($picture, 3)) as $point => $times) {
        [$red, $green, $blue] = array_map(ord(...), str_split((string) $point));
        $color = match (true) {
            $red > max($green, $blue) + 50 => 'red',
            $green > max($red, $blue) + 50 => 'green',
            $blue > max($red, $green) + 50 => 'blue',
            // 0x3f4957 (media/internal/film/pieces.go)
            abs($red - 0x3F) + abs($green - 0x49) + abs($blue - 0x57) < 12 => 'card',
            default => null,
        };
        if ($color !== null) {
            $count[$color] += $times;
        }
    }

    return $count;
}

/**
 * How loud one height is in a tenth of a second, in decibels
 *
 * @param  list<int>  $samples
 */
function filmLoudness(array $samples, int $hertz): float
{
    $size = count($samples);
    $turn = 2 * M_PI * $hertz / FILM_SAMPLES;
    $before = $last = 0.0;
    foreach ($samples as $at => $sample) {
        $now = $sample / 32768 * (0.5 - 0.5 * cos(2 * M_PI * $at / $size)) + 2 * cos($turn) * $last - $before;
        [$before, $last] = [$last, $now];
    }
    $power = $last ** 2 + $before ** 2 - 2 * cos($turn) * $last * $before;

    return 10 * log10(max($power, 1e-12) * 16 / $size ** 2);
}

/**
 * Whether the recorder has a file of this person at this time, and not only its first or its last moment: a camera needs some time to begin,
 * and the film leaves the last half second out
 *
 * @param  list<array<string, mixed>>  $list
 */
function filmHas(array $list, string $person, string $kind, int $from, int $to): bool
{
    $tracks = array_column(array_filter($list, static fn (array $line): bool => $line['type'] === 'track' && $line['person'] === $person && $line['kind'] === $kind), 'track');
    $files = array_column(array_filter($list, static fn (array $line): bool => $line['type'] === 'file' && in_array($line['track'], $tracks, true)), 'file');

    return array_any($list, static fn (array $line): bool => $line['type'] === 'file_end' && in_array($line['file'], $files, true) && $from >= $line['from'] + 500 && $to <= $line['to'] - 1000);
}

test('no picture and no sound of the film has a person without a yes', function () {
    // The two moments are the ones of this test, and never the ones of the recorder
    $answers = json_decode((string) file_get_contents(filmFile('answers.json')), true);
    $list = array_map(static fn (string $line): array => json_decode($line, true), file(filmFile('recordings/'.FILM_RECORDING.'/list.jsonl'), FILE_IGNORE_NEW_LINES));
    $began = (int) Carbon::parse($list[0]['started_at'])->getTimestampMs();
    [$no, $yes] = [$answers['no'] - $began, $answers['yes'] - $began];

    $pictures = str_split((string) file_get_contents(filmFile('film.rgb')), FILM_WIDTH * FILM_HEIGHT * 3);
    $samples = array_chunk(array_values((array) unpack('s*', (string) file_get_contents(filmFile('film.pcm')))), FILM_SAMPLES / 10);
    // The whole film was read
    expect(count($pictures) / FILM_PICTURES)->toBeGreaterThan(16)->and(count($samples) / 10)->toBeGreaterThan(16);
    // Before the no, and after the next yes
    $seen = $heard = [0, 0];
    foreach ($pictures as $at => $picture) {
        [$from, $to] = [intdiv($at * 1000, FILM_PICTURES), intdiv(($at + 1) * 1000, FILM_PICTURES)];
        $colors = filmColors($picture);
        expect($colors['red'])->toBe(0, "red in the picture at {$from} ms");
        if ($to > $no && $to <= $yes) {
            expect([$colors['green'], $colors['card']])->toBe([0, 0], "a person without a yes in the picture at {$from} ms, after the no at {$no} ms");
        } elseif (filmHas($list, FILM_GREEN, 'camera', $from, $to)) {
            expect($colors['green'])->toBeGreaterThan(500, "no green in the picture at {$from} ms");
            $seen[$to > $no]++;
        }
        if (filmHas($list, FILM_BLUE, 'camera', $from, $to)) {
            expect($colors['blue'])->toBeGreaterThan(500, "no blue in the picture at {$from} ms");
        }
    }
    foreach ($samples as $at => $tenth) {
        [$from, $to] = [$at * 100, ($at + 1) * 100];
        [$red, $green, $blue] = array_map(static fn (int $hertz): float => filmLoudness($tenth, $hertz), array_values(FILM_TONES));
        // 25 decibels under the one who speaks, or as good as silent
        $silent = max(-55.0, $blue - 25);
        expect($red)->toBeLessThan($silent, "red is heard at {$from} ms");
        if (filmHas($list, FILM_BLUE, 'microphone', $from, $to)) {
            expect($blue)->toBeGreaterThan(-45, "blue is not heard at {$from} ms");
        }
        if ($to > $no && $to <= $yes) {
            expect($green)->toBeLessThan($silent, "a person without a yes is heard at {$from} ms, after the no at {$no} ms");
        } elseif (filmHas($list, FILM_GREEN, 'microphone', $from, $to)) {
            expect($green)->toBeGreaterThan(-45, "green is not heard at {$from} ms");
            $heard[$to > $no]++;
        }
    }
    foreach ([0, 1] as $when) {
        expect($seen[$when])->toBeGreaterThan(FILM_PICTURES)->and($heard[$when])->toBeGreaterThan(20);
    }
})->skip(fn (): bool => getenv('ROOMS_TEST_FILMS_URL') === false, 'No film maker: run bash tools/test/rooms.sh');
