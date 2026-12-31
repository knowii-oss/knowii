<?php

use App\Contracts\Films\FilmMaker;
use App\Enums\KnowiiFilmPhase;
use App\Enums\KnowiiFilmRefusal;
use App\Exceptions\FilmMakerRejectedException;
use App\Exceptions\FilmMakerUnavailableException;
use App\Support\Films\FilmMakerCheck;
use App\Support\Films\FilmOrder;
use App\Support\Films\FilmWork;
use App\Support\Films\HttpFilmMaker;
use App\Support\Rooms\RecordingList;
use App\Support\Rooms\RecordingPart;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeFilmMaker;
use Tests\TestCase;

/*
 * The contract of the film maker (#1939): the same cases against the one in memory and against a real one. The real one runs with
 * tools/test/rooms.sh, which makes a recording of guests with a color and a height of tone of their own before (RecordingOfAFilmTest), and
 * looks at each picture of the film after it. Without it, these cases are skipped
 */

uses(TestCase::class);

const CONTRACT_FILM = 'contractfilm0001';

/**
 * The film maker, and a function that makes the film ready: the real one needs time
 *
 * @return array{FilmMaker, Closure(): void}
 */
function realFilmMaker(?string $secret = null): array
{
    [$url, $own, $files] = array_map(static fn (string $name): string => (string) getenv($name), ['ROOMS_TEST_FILMS_URL', 'ROOMS_TEST_FILMS_SECRET', 'ROOMS_TEST_FILES']);
    if ($url === '') {
        test()->markTestSkipped('No film maker: run bash tools/test/rooms.sh');
    }
    config()->set('filesystems.disks.'.RecordingList::DISK.'.root', base_path($files));
    Storage::forgetDisk(RecordingList::DISK);
    $maker = new HttpFilmMaker(new Factory, $url, $secret ?? $own);

    return [$maker, static function () use ($maker): void {
        for ($end = time() + 90; $maker->state(CONTRACT_FILM)?->phase === KnowiiFilmPhase::Making; usleep(200_000)) {
            expect(time())->toBeLessThan($end);
        }
    }];
}

/**
 * @return array{FilmMaker, Closure(): void}
 */
function filmMakerInMemory(): array
{
    Storage::fake(FilmWork::DISK);
    Storage::fake(RecordingList::DISK)->put('recordings/film0000000001/list.jsonl', implode("\n", array_map(json_encode(...), [
        ['type' => 'start', 'version' => 1, 'started_at' => '2027-01-01T10:00:00.000Z'],
        ['type' => 'track', 'track' => 't1', 'person' => 'red', 'kind' => 'microphone', 'list' => 1, 'at' => 0],
        ['type' => 'file', 'file' => 't1-1.mkv', 'track' => 't1', 'codec' => 'opus', 'from' => 0],
        ['type' => 'file_end', 'file' => 't1-1.mkv', 'from' => 0, 'to' => 16_000, 'bytes' => 1],
        ['type' => 'stop', 'at' => 16_000, 'why' => 'asked'],
    ])));
    $maker = new FakeFilmMaker;

    return [$maker, static fn () => $maker->done(CONTRACT_FILM)];
}

/**
 * The order for the recording of the guests: the film is made from the real list, by the real class
 */
function contractOrder(string $lastName = ''): FilmOrder
{
    $list = RecordingList::read('film0000000001');
    $people = array_values(array_unique(array_column($list->parts, 'person')));

    return FilmOrder::from([['recording' => 'film0000000001', 'list' => $list, 'unconfirmedAt' => null, 'may' => static fn (RecordingPart $part): bool => $part->list > 0]], array_combine($people, array_map(static fn (string $person): string => ucfirst(str_replace('rooms-test-', '', $person)).$lastName, $people)), 1_000_000);
}

dataset('film makers', ['in memory' => [fn (): array => filmMakerInMemory()], 'real' => [fn (): array => realFilmMaker()]]);

test('a film goes from its order to its end, and the same order makes nothing twice', function (array $both) {
    [$maker, $wait] = $both;
    expect($maker->state(CONTRACT_FILM))->toBeNull();
    $order = contractOrder();

    $begun = $maker->make(CONTRACT_FILM, $order);
    expect($begun->phase)->toBe(KnowiiFilmPhase::Making)->and($begun->order)->toMatch('/\A[0-9a-f]{40}\z/')
        ->and($maker->health())->busy->toBe(CONTRACT_FILM)->orderVersion->toBe(FilmOrder::VERSION)
        ->and($maker->make(CONTRACT_FILM, $order)->order)->toBe($begun->order);
    try {
        $maker->make('contractfilm0002', $order);
        $this->fail('Two films at once');
    } catch (FilmMakerRejectedException $refusal) {
        expect([$refusal->reason, $refusal->film])->toBe([KnowiiFilmRefusal::Busy, CONTRACT_FILM]);
    }
    // A stop, and a film with another name of today
    $maker->stop(CONTRACT_FILM);
    expect($maker->state(CONTRACT_FILM))->toBeNull()->and($maker->health()->busy)->toBe('')
        ->and($maker->make(CONTRACT_FILM, contractOrder(' of Today'))->order)->not->toBe($begun->order);
    $maker->make(CONTRACT_FILM, $order);
    $wait();

    $done = $maker->state(CONTRACT_FILM);
    expect($done)->phase->toBe(KnowiiFilmPhase::Done)->order->toBe($begun->order)->missingMs->toBe(0)->recordings->toBe(['film0000000001' => 0])
        ->and(abs((int) $done?->lengthMs - $order->lengthMs))->toBeLessThan(100)->and($done?->bytes)->toBeGreaterThan(0)
        ->and($maker->make(CONTRACT_FILM, $order))->toEqual($done);
    // A film that is done stays after a stop
    $maker->stop(CONTRACT_FILM);
    expect($maker->state(CONTRACT_FILM))->toEqual($done);
})->with('film makers');

test('a stop of a film that nobody knows is no error', function (array $both) {
    [$maker] = $both;
    $maker->stop('contractfilm0003');

    expect($maker->state('contractfilm0003'))->toBeNull();
})->with('film makers');

test('the real one refuses a file that is not there, and another secret', function () {
    [$maker] = realFilmMaker();
    $order = contractOrder();
    $gone = FilmOrder::from([['recording' => 'gone0000000001', 'list' => RecordingList::read('film0000000001'), 'unconfirmedAt' => null, 'may' => static fn (): bool => true]], [$order->content['people'][0]['key'] => 'Red']);
    expect(static fn () => $maker->make('contractfilm0004', $gone))->toThrow(FilmMakerRejectedException::class, KnowiiFilmRefusal::File->value)
        ->and(version_compare($maker->health()->version, FilmMakerCheck::LEAST_VERSION, '>='))->toBeTrue()
        ->and(static fn () => realFilmMaker(str_repeat('x', 40))[0]->health())->toThrow(FilmMakerUnavailableException::class, 'FILMS_SECRET must be the same');
});
