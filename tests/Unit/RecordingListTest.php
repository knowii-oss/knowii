<?php

use App\Enums\KnowiiMediaSource;
use App\Enums\KnowiiRecorderEnd;
use App\Support\Rooms\RecordingList;
use App\Support\Rooms\RecordingPart;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/*
 * The list of a recording (#1938, ADR 0094). The file of the first tests comes from a real recording of two minutes with three
 * simulated people, without most of its lines about who speaks
 */

uses(TestCase::class);

beforeEach(fn () => Storage::fake(RecordingList::DISK));

function realList(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/recorder/list.jsonl'));
}

function readList(string $content): RecordingList
{
    Storage::disk(RecordingList::DISK)->put('recordings/recording0001/list.jsonl', $content);

    return RecordingList::read('recording0001');
}

/**
 * A short list: one microphone, from 100 to 9000 ms
 *
 * @param  list<string>  $more  Lines before the end
 */
function shortList(array $more = [], string $end = '{"type":"stop","at":10000,"why":"asked"}'): string
{
    return implode("\n", [
        '{"type":"start","version":1,"recording":"recording0001","started_at":"2026-12-28T10:00:00.250Z"}',
        '{"type":"track","track":"t1","person":"p1","kind":"microphone","at":100}',
        '{"type":"file","file":"t1-1.mkv","track":"t1","codec":"opus","from":100}',
        '{"type":"file_end","file":"t1-1.mkv","from":100,"to":9000,"bytes":500}',
        ...$more,
        $end,
    ])."\n";
}

test('the list of a real recording gives every part with its person, its kind and its time', function () {
    $list = readList(realList());

    expect($list->isComplete())->toBeTrue()
        ->and([$list->isMissing, $list->isDamaged, $list->isNewer, $list->hadPeopleLeftOut])->toBe([false, false, false, true])
        ->and($list->startedAt?->format('Y-m-d H:i:s.v e'))->toBe('2026-12-28 18:02:29.813 UTC')
        ->and($list->end)->toBe(KnowiiRecorderEnd::Asked)
        ->and($list->lengthMs)->toBe(135_009)
        ->and($list->storedMs())->toBe(135_009)
        ->and($list->parts)->toHaveCount(substr_count(realList(), '"type":"file",'))
        ->and($list->parts[0])->toEqual(new RecordingPart('t1-1.mkv', 't1', 'p3', KnowiiMediaSource::Microphone, 'opus', null, null, 22, 135_004, 377_454, true))
        ->and(array_find($list->parts, static fn (RecordingPart $part): bool => $part->file === 't3-3.mkv'))
        ->toEqual(new RecordingPart('t3-3.mkv', 't3', 'p1', KnowiiMediaSource::Camera, 'vp8', 360, 640, 35_006, 44_973, 448_874, true))
        ->and(array_find($list->parts, static fn (RecordingPart $part): bool => $part->file === 't4-1.mkv')?->source)->toBe(KnowiiMediaSource::Screen)
        ->and($list->switches)->toBe([
            ['track' => 't6', 'atMs' => 5_012, 'isOn' => false],
            ['track' => 't6', 'atMs' => 20_015, 'isOn' => true],
            ['track' => 't2', 'atMs' => 50_006, 'isOn' => false],
            ['track' => 't2', 'atMs' => 58_003, 'isOn' => true],
        ])
        ->and($list->speaking[0])->toBe(['atMs' => 3_089, 'people' => ['p1', 'p2']])
        ->and($list->speaking[1])->toBe(['atMs' => 3_190, 'people' => []])
        ->and($list->gaps)->toBe([]);
    $starts = array_column($list->parts, 'fromMs');
    expect($starts)->toBe(collect($starts)->sort()->values()->all());
});

test('a recorder that was stopped by force leaves a list that can be read to its last safe moment', function () {
    // The list ends after the second line about what is safe on the disk, and the next line is broken off
    $lines = explode("\n", realList());
    $last = array_keys(array_filter($lines, static fn (string $line): bool => str_contains($line, '"type":"stored"')))[1];

    $whole = readList(implode("\n", array_slice($lines, 0, $last + 1))."\n");
    $broken = readList(implode("\n", array_slice($lines, 0, $last + 1))."\n".'{"type":"track","tra');

    foreach ([$whole, $broken] as $list) {
        $part = array_find($list->parts, static fn (RecordingPart $one): bool => $one->file === 't2-2.mkv');
        expect($list->isComplete())->toBeFalse()
            ->and($list->end)->toBeNull()
            ->and($list->lengthMs)->toBe(10_001)
            ->and([$part?->fromMs, $part?->toMs, $part?->bytes, $part?->isClosed])->toBe([1_058, 9_110, 249_189, false]);
    }
    expect($whole->isDamaged)->toBeFalse()->and($broken->isDamaged)->toBeTrue();
});

test('a list that is not there or is empty is missing', function () {
    expect(RecordingList::read('recording0002'))->isMissing->toBeTrue()->isComplete()->toBeFalse()
        ->and(readList(''))->isMissing->toBeTrue()->parts->toBe([]);
});

test('a time without a connection is a gap, and it does not count as stored', function () {
    $list = readList(shortList(['{"type":"gap","from":2000,"to":4500}', '{"type":"gap","from":6000,"to":6500}']));

    expect($list->gaps)->toBe([['fromMs' => 2_000, 'toMs' => 4_500], ['fromMs' => 6_000, 'toMs' => 6_500]])
        ->and($list->storedMs())->toBe(7_000)
        ->and($list->isDamaged)->toBeFalse();
});

test('gaps that overlap count once', function (array $gaps, int $storedMs) {
    $lines = array_map(static fn (array $gap): string => sprintf('{"type":"gap","from":%d,"to":%d}', ...$gap), $gaps);

    expect(readList(shortList($lines))->storedMs())->toBe($storedMs);
})->with([
    'one after the other' => [[[2_000, 4_000], [4_000, 5_000]], 7_000],
    'a part of both' => [[[2_000, 4_000], [3_000, 5_000]], 7_000],
    'the same twice' => [[[2_000, 4_000], [2_000, 4_000]], 8_000],
    'one inside the other, and one after' => [[[1_000, 6_000], [2_000, 3_000], [5_000, 7_000]], 4_000],
    'in another order' => [[[5_000, 7_000], [1_000, 6_000]], 4_000],
    'the whole time' => [[[0, 10_000], [0, 9_000]], 0],
]);

test('a line or a field that this version does not know changes nothing', function () {
    $list = readList(shortList(['{"type":"weather","at":3000,"is":"fine"}', '{"type":"refused","person":"p2","kind":"camera","cause":"too_many","at":4000}', '{"type":"off","track":"t1","at":5000,"by":"p1"}']));

    expect($list->isDamaged)->toBeFalse()->and($list->isComplete())->toBeTrue()->and($list->switches)->toHaveCount(1);
});

test('a list of a newer version says so, and a new cause of the end is still an end', function () {
    $list = readList(str_replace('"version":1', '"version":2', shortList([], '{"type":"stop","at":10000,"why":"tired"}')));

    expect($list->isNewer)->toBeTrue()->and($list->isDamaged)->toBeFalse()->and($list->end)->toBe(KnowiiRecorderEnd::Other);
});

test('a start without a good time says so, and the rest stays', function (string $startedAt) {
    $list = readList(str_replace('"started_at":"2026-12-28T10:00:00.250Z"', $startedAt, shortList()));

    expect($list->startedAt)->toBeNull()
        ->and($list->isDamaged)->toBeTrue()
        ->and($list->isMissing)->toBeFalse()
        ->and($list->isComplete())->toBeTrue()
        ->and($list->lengthMs)->toBe(10_000)
        ->and($list->parts)->toHaveCount(1);
})->with([
    'no time' => ['"by":"nobody"'],
    'an empty text' => ['"started_at":""'],
    'a word' => ['"started_at":"today"'],
    'a number' => ['"started_at":1798452000'],
    'without its parts of a second' => ['"started_at":"2026-12-28T10:00:00Z"'],
    'another zone' => ['"started_at":"2026-12-28T10:00:00.250+01:00"'],
    'a day that is not there' => ['"started_at":"2026-13-48T10:00:00.250Z"'],
    'a line after it' => ['"started_at":"2026-12-28T10:00:00.250Z\n"'],
]);

test('a line that says something that cannot be is left out, and the rest stays', function (string $line) {
    $list = readList(shortList([$line]));

    expect($list->isDamaged)->toBeTrue()
        ->and($list->lengthMs)->toBe(10_000)
        ->and($list->parts)->toEqual([new RecordingPart('t1-1.mkv', 't1', 'p1', KnowiiMediaSource::Microphone, 'opus', null, null, 100, 9_000, 500, true)])
        ->and($list->switches)->toBe([])
        ->and($list->gaps)->toBe([])
        ->and($list->speaking)->toBe([]);
})->with([
    'no JSON' => ['not json'],
    'an empty line' => [''],
    'a number' => ['4'],
    'no type' => ['{"at":99999}'],
    'a type that is a list' => ['{"type":["stop"],"at":99999}'],
    'a second start' => ['{"type":"start","version":1,"started_at":"2026-12-28T10:00:00.250Z"}'],
    'a track twice' => ['{"type":"track","track":"t1","person":"p2","kind":"camera","at":99999}'],
    'a kind that is not there' => ['{"type":"track","track":"t2","person":"p2","kind":"smell","at":99999}'],
    'a file twice' => ['{"type":"file","file":"t1-1.mkv","track":"t1","codec":"opus","from":99999}'],
    'a file without a track' => ['{"type":"file","file":"t9-1.mkv","track":"t9","codec":"opus","from":99999}'],
    'a file in another folder' => ['{"type":"file","file":"../t1-2.mkv","track":"t1","codec":"opus","from":99999}'],
    'a name with a line after it' => ['{"type":"file","file":"t1-2.mkv\n","track":"t1","codec":"opus","from":99999}'],
    'an end twice' => ['{"type":"file_end","file":"t1-1.mkv","from":100,"to":99999,"bytes":1}'],
    'an end without a file' => ['{"type":"file_end","file":"t1-2.mkv","from":100,"to":99999,"bytes":1}'],
    'safe before it began' => ['{"type":"stored","at":99999,"files":[{"file":"t1-1.mkv","to":50,"bytes":1}]}'],
    'safe without files' => ['{"type":"stored","at":99999,"files":"all"}'],
    'a switch without a track' => ['{"type":"off","track":"t7","at":99999}'],
    'a time below zero' => ['{"type":"off","track":"t1","at":-5}'],
    'a time as text' => ['{"type":"off","track":"t1","at":"99999"}'],
    'a time that is too large' => ['{"type":"off","track":"t1","at":99999999999999999999999}'],
    'speakers that are not text' => ['{"type":"speaking","at":99999,"people":[{"id":"p1"}]}'],
    'a speaker without a track' => ['{"type":"speaking","at":99999,"people":["p1","p2"]}'],
    'a gap that ends before it began' => ['{"type":"gap","from":99999,"to":5}'],
]);

test('a picture without a size is left out', function () {
    $list = readList(shortList(['{"type":"track","track":"t2","person":"p2","kind":"camera","at":200}', '{"type":"file","file":"t2-1.mkv","track":"t2","codec":"vp8","width":0,"height":360,"from":200}']));

    expect($list->isDamaged)->toBeTrue()->and(array_column($list->parts, 'file'))->toBe(['t1-1.mkv']);
});

test('a list without its first line, and a line without an end, are damaged and never fill the memory', function () {
    $list = readList(implode("\n", array_slice(explode("\n", shortList()), 1)));
    expect($list->isDamaged)->toBeTrue()->and($list->startedAt)->toBeNull()->and($list->parts)->toHaveCount(1);

    $before = memory_get_usage();
    memory_reset_peak_usage();
    Storage::disk(RecordingList::DISK)->put('recordings/recording0001/list.jsonl', shortList([str_repeat('x', 20_000_000)]));
    memory_reset_peak_usage();
    $list = RecordingList::read('recording0001');
    expect($list->isDamaged)->toBeTrue()->and($list->end)->toBeNull()->and($list->parts)->toHaveCount(1)
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(5_000_000);
});

/**
 * The list of four hours with twelve people. The one who speaks changes each 0.4 seconds, as often as the media server tells it.
 * Everybody mutes once a minute and turns the camera off each ten minutes, and a shared window gets another size each half minute
 */
function longList(): string
{
    $people = array_map(static fn (int $one): string => 'c'.substr(hash('sha256', "person {$one}"), 0, 24), range(0, 11));
    $lines = ['{"type":"start","version":1,"recording":"recording0001","started_at":"2026-12-28T10:00:00.250Z"}'];
    $open = [];
    $tracks = 0;
    $beginFile = static function (string $key, int $part, int $at) use (&$lines, &$open): void {
        $track = $open[$key][0];
        $open[$key] = [$track, "{$track}-{$part}.mkv", $at, $part];
        $codec = str_ends_with($key, 'microphone') ? '"codec":"opus"' : '"codec":"vp8","width":1280,"height":720';
        $lines[] = "{\"type\":\"file\",\"file\":\"{$track}-{$part}.mkv\",\"track\":\"{$track}\",{$codec},\"from\":{$at}}";
    };
    $begin = static function (string $key, int $at) use (&$lines, &$open, &$tracks, $people, $beginFile): void {
        [$person, $kind] = explode(' ', $key);
        $open[$key] = ['t'.++$tracks];
        $lines[] = "{\"type\":\"track\",\"track\":\"t{$tracks}\",\"person\":\"{$people[(int) $person]}\",\"kind\":\"{$kind}\",\"at\":{$at}}";
        $beginFile($key, 1, $at);
    };
    $endFile = static function (string $key, int $at) use (&$lines, &$open): void {
        [, $file, $from] = $open[$key];
        $lines[] = "{\"type\":\"file_end\",\"file\":\"{$file}\",\"from\":{$from},\"to\":{$at},\"bytes\":".(($at - $from) * 60).'}';
    };
    foreach (array_keys($people) as $one) {
        $begin("{$one} microphone", 0);
        $begin("{$one} camera", 0);
    }
    $begin('0 screen', 0);
    for ($at = 400; $at < 14_400_000; $at += 400) {
        $speakers = array_map(static fn (int $one): string => $people[(intdiv($at, 400) * 5 + $one) % 12], range(0, intdiv($at, 400) % 4));
        $lines[] = "{\"type\":\"speaking\",\"at\":{$at},\"people\":".json_encode($speakers).'}';
        if ($at % 5_000 < 400) {
            $files = array_map(static fn (array $one): string => "{\"file\":\"{$one[1]}\",\"to\":{$at},\"bytes\":".(($at - $one[2]) * 60).'}', array_values($open));
            $lines[] = "{\"type\":\"stored\",\"at\":{$at},\"files\":[".implode(',', $files).']}';
        }
        if ($at % 1_000 >= 400) {
            continue;
        }
        $second = intdiv($at, 1_000);
        foreach (array_keys($people) as $one) {
            if (in_array($second % 60, [$one * 4 + 1, $one * 4 + 10], true)) {
                $lines[] = '{"type":"'.($second % 60 === $one * 4 + 1 ? 'off' : 'on')."\",\"track\":\"{$open["{$one} microphone"][0]}\",\"at\":{$at}}";
            }
            if ($second % 600 === $one * 40 + 30) {
                $endFile("{$one} camera", $at);
                $lines[] = "{\"type\":\"track_end\",\"track\":\"{$open["{$one} camera"][0]}\",\"at\":{$at},\"packets\":720000,\"lost\":1200,\"late\":300,\"asked\":40,\"reports\":4800}";
                $begin("{$one} camera", $at);
            }
        }
        if ($second % 30 === 0) {
            $endFile('0 screen', $at);
            $beginFile('0 screen', $open['0 screen'][3] + 1, $at);
        }
    }
    array_map(static fn (string $key) => $endFile($key, 14_400_000), array_keys($open));

    return implode("\n", [...$lines, '{"type":"stop","at":14400000,"why":"too_long"}'])."\n";
}

/**
 * @return array{RecordingList, int} The list, and how many bytes of memory the reader took at most
 */
function readAndMeasure(string $content): array
{
    Storage::disk(RecordingList::DISK)->put('recordings/recording0001/list.jsonl', $content);
    unset($content);
    $before = memory_get_usage();
    memory_reset_peak_usage();

    return [RecordingList::read('recording0001'), memory_get_peak_usage() - $before];
}

test('the list of four hours with twelve people is read whole, and it is far from the limit', function () {
    $content = longList();
    [$bytes, $lines] = [strlen($content), substr_count($content, "\n")];
    [$list, $memory] = readAndMeasure($content);

    expect($list->isComplete())->toBeTrue()
        ->and($list->isDamaged)->toBeFalse()
        ->and($list->lengthMs)->toBe(14_400_000)
        ->and($list->parts)->toHaveCount(substr_count($content, '"type":"file",'))
        ->and($list->speaking)->toHaveCount(35_999)
        ->and($list->switches)->toHaveCount(5_760)
        ->and($memory)->toBeLessThan(50_000_000);
    // The numbers that the limits of the reader come from
    $limit = static fn (string $name): int => new ReflectionClassConstant(RecordingList::class, $name)->getValue();
    expect($limit('MAX_BYTES') / $bytes)->toBeGreaterThan(2.5)->toBeLessThan(4.5)
        ->and($limit('MAX_LINES') / $lines)->toBeGreaterThan(2.5)->toBeLessThan(4.5);
});

test('a list without an end fits in the memory of PHP, whatever it says', function (string $line) {
    $first = '{"type":"start","version":1,"started_at":"2026-12-28T10:00:00.250Z"}'."\n".'{"type":"track","track":"t1","person":"p","kind":"microphone","at":1}'."\n";
    $lines = intdiv(30_000_000, strlen($line));
    [$list, $memory] = readAndMeasure($first.(str_contains($line, '#') ? implode('', array_map(static fn (int $one): string => str_replace('#', (string) $one, $line), range(1, $lines))) : str_repeat($line, $lines)));

    expect($list->isDamaged)->toBeTrue()->and($list->end)->toBeNull()
        // An application with a limit of 256 MB has 56 MB for the rest
        ->and($memory)->toBeLessThan(200_000_000);
})->with([
    'one speaker' => ['{"type":"speaking","at":1,"people":["p"]}'."\n"],
    'thirty speakers' => ['{"type":"speaking","at":1,"people":['.implode(',', array_fill(0, 30, '"p"')).']}'."\n"],
    'speakers in long lines' => ['{"type":"speaking","at":1,"people":['.implode(',', array_fill(0, 16_000, '"p"')).']}'."\n"],
    'speakers whom nobody knows' => ['{"type":"speaking","at":1,"people":['.implode(',', array_map(static fn (int $one): string => "\"q{$one}\"", range(1, 7_000))).']}'."\n"],
    'switches' => ['{"type":"on","track":"t1","at":1}'."\n"],
    'gaps' => ['{"type":"gap","from":1,"to":1}'."\n"],
    'tracks' => ['{"type":"track","track":"#","person":"p#","kind":"camera","at":1}'."\n"],
    'files' => ['{"type":"file","file":"t1-#.mkv","track":"t1","codec":"o","from":1}'."\n"],
]);

test('only the name of a recording leads to a list', function () {
    foreach (['../recording1', 'recording0001/..', ''] as $wrong) {
        expect(static fn () => RecordingList::read($wrong))->toThrow(InvalidArgumentException::class);
    }
});
