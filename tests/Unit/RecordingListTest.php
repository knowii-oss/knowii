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

test('only the name of a recording leads to a list', function () {
    foreach (['../recording1', 'recording0001/..', ''] as $wrong) {
        expect(static fn () => RecordingList::read($wrong))->toThrow(InvalidArgumentException::class);
    }
});
