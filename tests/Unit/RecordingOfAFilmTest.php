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

/**
 * How far from each height of tone the test listens too, in hertz. Nobody sounds there
 */
const FILM_BESIDE = [-140, -100, -60, -40, 40, 60, 100, 140];
/**
 * In decibels: a tone under the first one is not looked at, and one that is there is so much louder than the heights beside it
 */
const FILM_FAINTEST = -65.0;
const FILM_STANDS_OUT = 6.0;
/**
 * The edge of a tone is never so loud at the height of another person: from here on a height is heard, whatever is beside it
 */
const FILM_NO_EDGE = -43.0;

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
    sleep(7);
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
 * @param  array<int, int>  $samples
 */
function filmLoudness(array $samples, int $hertz, int $from = 0): float
{
    static $window = null;
    $size = intdiv(FILM_SAMPLES, 10);
    $window ??= array_map(static fn (int $at): float => (0.5 - 0.5 * cos(2 * M_PI * $at / $size)) / 32768, range(0, $size - 1));
    $turn = 2 * cos(2 * M_PI * $hertz / FILM_SAMPLES);
    $before = $last = 0.0;
    foreach ($window as $at => $weight) {
        [$before, $last] = [$last, ($samples[$from + $at] ?? 0) * $weight + $turn * $last - $before];
    }

    return 10 * log10(max($last ** 2 + $before ** 2 - $turn * $last * $before, 1e-12) * 16 / $size ** 2);
}

/**
 * Where one height is heard, between two moments in milliseconds. A tone that begins or ends inside a tenth of a second is in all heights at
 * that moment, so its loudness alone says nothing: a height is heard when it stands out over the ones beside it, or when it is louder than an
 * edge can be. A tenth begins every 10 ms, so for a short tone there is one that has the most of it. The first one begins before the sound and
 * the last one ends behind it, in silence
 *
 * @param  array<int, int>  $samples
 * @return list<string>
 */
function filmHears(array $samples, int $hertz, int $from = -100, int $to = PHP_INT_MAX): array
{
    $heard = [];
    for ($at = $from; $at + 100 <= $to && $at * FILM_SAMPLES / 1000 < count($samples); $at += 10) {
        $first = intdiv($at * FILM_SAMPLES, 1000);
        $loud = filmLoudness($samples, $hertz, $first);
        if ($loud <= FILM_FAINTEST) {
            continue;
        }
        $beside = max(array_map(static fn (int $far): float => filmLoudness($samples, $hertz + $far, $first), FILM_BESIDE));
        if ($loud > min($beside + FILM_STANDS_OUT, FILM_NO_EDGE)) {
            $heard[] = sprintf('%d ms: %.1f dB, and %.1f dB beside it', $at, $loud, $beside);
        }
    }

    return $heard;
}

test('a person is heard also for a moment and where others begin, and the edge of a tone is nobody', function (?int $decibels, string $where, int $lasts = 100) {
    // Half a second with the tones of green and blue, as loud as in a film. Each round has other moments and other phases
    for ($round = 0; $round < 40; $round++) {
        $blue = 1600 + $round * 21;
        $green = $blue + ($round * 37) % 400 - 200;
        $red = match ($where) {
            'first' => 0,
            'middle' => 2800 + $round * 7,
            default => $blue + ($round * 53) % 800 - 400,
        };
        $samples = [];
        for ($at = 0; $at < 4000; $at++) {
            $sound = 0.18 * (($at >= $blue ? sin(2 * M_PI * 770 * $at / FILM_SAMPLES + $round) : 0) + ($at >= $green ? sin(2 * M_PI * 550 * $at / FILM_SAMPLES + 2 * $round) : 0));
            if ($decibels !== null && $at >= $red && $at < $red + $lasts * FILM_SAMPLES / 1000) {
                $sound += 10 ** ($decibels / 20) * sin(2 * M_PI * 330 * $at / FILM_SAMPLES + 3 * $round);
            }
            $samples[] = (int) round($sound * 32767);
        }
        expect(filmHears($samples, FILM_TONES['red']) !== [])->toBe($decibels !== null, "round {$round}");
    }
})->with([
    'nobody' => [null, 'nowhere'],
    '-50 dB, at the start of blue' => [-50, 'start'],
    '-50 dB, in the middle' => [-50, 'middle'],
    '-55 dB, at the start of blue' => [-55, 'start'],
    '-55 dB, in the middle' => [-55, 'middle'],
    '-60 dB, in the middle' => [-60, 'middle'],
    'one packet, as the first sound of all' => [-30, 'first', 20],
    'one packet, at the start of blue' => [-30, 'start', 20],
    'one packet, in the middle' => [-45, 'middle', 20],
    'half a packet, loud' => [-15, 'middle', 10],
]);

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
    $sound = array_values((array) unpack('s*', (string) file_get_contents(filmFile('film.pcm'))));
    $samples = array_chunk($sound, FILM_SAMPLES / 10);
    // The whole film was read
    expect(count($pictures) / FILM_PICTURES)->toBeGreaterThan(16)->and(count($samples) / 10)->toBeGreaterThan(16);
    // Before the no, and after the next yes
    $seen = $heard = [0, 0];
    foreach ($pictures as $at => $picture) {
        [$from, $to] = [intdiv($at * 1000, FILM_PICTURES), intdiv(($at + 1) * 1000, FILM_PICTURES)];
        $colors = filmColors($picture);
        expect($colors['red'])->toBe(0, "red in the picture at {$from} ms");
        $there = [filmHas($list, FILM_GREEN, 'camera', $from, $to), filmHas($list, FILM_BLUE, 'camera', $from, $to)];
        // The film keeps a picture for four seconds at least. So a camera that begins a moment after the first one is not in it before that
        $all = $from >= 4500;
        if (! $all && in_array(true, $there, true)) {
            expect(max($colors['green'], $colors['blue']))->toBeGreaterThan(500, "nobody in the picture at {$from} ms");
        }
        if ($to > $no && $to <= $yes) {
            expect([$colors['green'], $colors['card']])->toBe([0, 0], "a person without a yes in the picture at {$from} ms, after the no at {$no} ms");
        } else {
            if ($all && $there[0]) {
                expect($colors['green'])->toBeGreaterThan(500, "no green in the picture at {$from} ms");
            }
            $seen[$to > $no] += $colors['green'] > 500 ? 1 : 0;
        }
        if ($all && $there[1]) {
            expect($colors['blue'])->toBeGreaterThan(500, "no blue in the picture at {$from} ms");
        }
    }
    // Red never said yes. Green said no at a moment, and yes at a later one
    expect(array_values(array_unique(array_column(array_filter($list, static fn (array $line): bool => $line['type'] === 'track'), 'person'))))->toEqualCanonicalizing([FILM_GREEN, FILM_BLUE])
        ->and(filmHears($sound, FILM_TONES['red']))->toBe([], 'red is heard')
        ->and(filmHears($sound, FILM_TONES['green'], intdiv($no, 100) * 100, $yes))->toBe([], "a person without a yes is heard after the no at {$no} ms");
    foreach ($samples as $at => $tenth) {
        [$from, $to] = [$at * 100, ($at + 1) * 100];
        if (count($tenth) < FILM_SAMPLES / 10) {
            break;
        }
        [$green, $blue] = [filmLoudness($tenth, FILM_TONES['green']), filmLoudness($tenth, FILM_TONES['blue'])];
        if (filmHas($list, FILM_BLUE, 'microphone', $from, $to)) {
            expect($blue)->toBeGreaterThan(-45, "blue is not heard at {$from} ms");
        }
        if (! ($to > $no && $to <= $yes) && filmHas($list, FILM_GREEN, 'microphone', $from, $to)) {
            expect($green)->toBeGreaterThan(-45, "green is not heard at {$from} ms");
            $heard[$to > $no]++;
        }
    }
    foreach ([0, 1] as $when) {
        expect($seen[$when])->toBeGreaterThan(FILM_PICTURES)->and($heard[$when])->toBeGreaterThan(20);
    }
})->skip(fn (): bool => getenv('ROOMS_TEST_FILMS_URL') === false, 'No film maker: run bash tools/test/rooms.sh');
