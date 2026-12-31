<?php

use App\Contracts\Films\FilmMaker;
use App\Enums\KnowiiFilmPhase;
use App\Enums\KnowiiFilmProblem;
use App\Enums\KnowiiFilmRefusal;
use App\Exceptions\FilmMakerException;
use App\Exceptions\FilmMakerRejectedException;
use App\Exceptions\FilmMakerUnavailableException;
use App\Support\Films\FilmMakerHealth;
use App\Support\Films\FilmOrder;
use App\Support\Films\FilmState;
use App\Support\Rooms\RecordingList;
use App\Support\Rooms\RecordingPart;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/*
 * The client of the film maker (#1939), and the contract that both sides read (media/internal/film/testdata/contract.json): the order that
 * the application writes, and each answer of the film maker. What HttpRecorderTest says about a silent program is true here too: both
 * clients call through MediaProgram
 */

uses(TestCase::class);

const FILMS_SECRET = 'the-own-secret-of-the-film-maker-for-a-test';
const FILM = 'film000000000000000a';

beforeEach(function () {
    config()->set('films', ['url' => 'http://films:8091', 'secret' => FILMS_SECRET]);
    Http::preventStrayRequests();
});

function filmMaker(): FilmMaker
{
    return app(FilmMaker::class);
}

function filmContract(): array
{
    return json_decode((string) file_get_contents(base_path('media/internal/film/testdata/contract.json')), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The lists of the recorder from which the order of the contract comes, and the order that the application makes of them
 */
function orderOfTheContract(): FilmOrder
{
    [$ben, $ana] = ['ben0000000000000', 'ana0000000000000'];
    $track = static fn (string $track, string $person, string $kind): array => ['type' => 'track', 'track' => $track, 'person' => $person, 'kind' => $kind, 'list' => 7, 'at' => 0];
    $file = static fn (string $file, string $codec, int $from, int $to, ?int $width = null, ?int $height = null): array => [
        ['type' => 'file', 'file' => $file, 'track' => strstr($file, '-', true), 'codec' => $codec, 'from' => $from, ...($width === null ? [] : ['width' => $width, 'height' => $height])],
        ['type' => 'file_end', 'file' => $file, 'from' => $from, 'to' => $to, 'bytes' => 10],
    ];
    $lists = [
        'abcdefghij0123456789' => [
            $track('t1', $ben, 'microphone'), $track('t2', $ben, 'camera'), $track('t3', $ana, 'screen'), $track('t4', $ana, 'screen_sound'), $track('t5', 'eli0000000000000', 'microphone'),
            ...$file('t1-1.mkv', 'opus', 0, 60_000), ...$file('t2-1.mkv', 'vp8', 40, 31_000, 640, 360), ...$file('t2-2.mkv', 'vp8', 31_040, 31_500, 320, 180), ...$file('t2-3.mkv', 'vp8', 31_080, 60_000, 360, 640),
            ...$file('t3-1.mkv', 'h264', 5_000, 40_500, 1920, 1080), ...$file('t4-1.mkv', 'opus', 5_000, 40_500), ...$file('t5-1.mkv', 'opus', 0, 60_000),
            ['type' => 'off', 'track' => 't1', 'at' => 20_000], ['type' => 'on', 'track' => 't1', 'at' => 30_000], ['type' => 'stop', 'at' => 60_000, 'why' => 'asked'],
        ],
        'bbcdefghij0123456789' => [$track('t1', $ana, 'microphone'), ...$file('t1-1.mkv', 'opus', 100, 5_000), ['type' => 'stop', 'at' => 5_000, 'why' => 'asked']],
    ];
    Storage::fake(RecordingList::DISK);
    $sources = [];
    foreach ($lists as $recording => $lines) {
        $text = implode("\n", array_map(json_encode(...), [['type' => 'start', 'version' => 1, 'started_at' => '2027-01-01T10:00:00.000Z'], ...$lines]));
        Storage::disk(RecordingList::DISK)->put("recordings/{$recording}/list.jsonl", $text);
        $sources[] = ['recording' => $recording, 'list' => RecordingList::read($recording), 'unconfirmedAt' => null, 'may' => static fn (RecordingPart $part): bool => $part->list === 7];
    }

    return FilmOrder::from($sources, [$ben => 'Ben Carter', $ana => 'Ana Moreau'], 1_000_000);
}

test('the application writes the order of the contract', function () {
    $order = filmContract()['order'];
    // A file that is empty in the contract is no file here, and the film maker takes both
    $order['recordings'][0]['files'] = array_values(array_filter($order['recordings'][0]['files'], static fn (array $file): bool => $file['from_ms'] < $file['to_ms']));
    $written = orderOfTheContract()->content;
    $written['recordings'][0]['files'] = array_values(array_filter($written['recordings'][0]['files'], static fn (array $file): bool => $file['file'] !== 't2-2.mkv'));
    // The film maker reads each file by its times, so their order says nothing
    foreach ([&$written, &$order] as &$one) {
        usort($one['recordings'][0]['files'], static fn (array $a, array $b): int => $a['file'] <=> $b['file']);
    }

    expect($written)->toEqual($order);
});

test('each call goes to its own address, with the secret of the film maker and a limit of time', function (Closure $call, string $method, string $path, int $seconds, int $status) {
    $limit = null;
    Http::fake(function (Request $request, array $options) use (&$limit, $status) {
        $limit = $options['timeout'];

        return $status === 204 ? Http::response('', 204) : Http::response(filmContract()['answers']['making']);
    });

    $call(filmMaker());

    [$request] = Http::recorded()[0];
    expect($request->method().' '.$request->url())->toBe($method.' http://films:8091'.$path)
        ->and($request->header('Authorization'))->toBe(['Bearer '.FILMS_SECRET])
        ->and($limit)->toBe($seconds)
        ->and($method === 'PUT' ? json_decode($request->body(), true) : null)->toEqual($method === 'PUT' ? orderOfTheContract()->content : null);
    Http::assertSentCount(1);
})->with([
    'make' => [static fn (FilmMaker $maker) => $maker->make(FILM, orderOfTheContract()), 'PUT', '/films/'.FILM, 15, 200],
    'state' => [static fn (FilmMaker $maker) => $maker->state(FILM), 'GET', '/films/'.FILM, 5, 200],
    'stop' => [static fn (FilmMaker $maker) => $maker->stop(FILM), 'DELETE', '/films/'.FILM, 15, 204],
]);

test('each answer of the contract is a state of its order', function () {
    ['making' => $making, 'done' => $done, 'failed' => $failed] = filmContract()['answers'];
    Http::fake(['*' => Http::sequence()->push($making)->push($done)->push($failed)]);
    $sum = $making['order'];

    expect(filmMaker()->state(FILM))->toEqual(new FilmState(KnowiiFilmPhase::Making, $sum, doneMs: 20_000, lengthMs: 66_000))->progress()->toBe(28)
        ->and(filmMaker()->state(FILM))->toEqual(new FilmState(KnowiiFilmPhase::Done, $sum, doneMs: 66_000, lengthMs: 66_000, bytes: 1_234_567, recordings: ['abcdefghij0123456789' => 0, 'bbcdefghij0123456789' => 61_000]))
        ->and(filmMaker()->state(FILM))->toEqual(new FilmState(KnowiiFilmPhase::Failed, $sum, KnowiiFilmProblem::Broken, doneMs: 20_000, lengthMs: 66_000))
        ->and(array_map(KnowiiFilmProblem::ofWord(...), filmContract()['codes']))->toBe([KnowiiFilmProblem::Broken, KnowiiFilmProblem::NoSpace, KnowiiFilmProblem::Empty]);
});

test('each refusal of the contract has its reason', function () {
    $reasons = [409 => [KnowiiFilmRefusal::Busy, 'film000000000000000b'], 507 => [KnowiiFilmRefusal::Space, null]];
    foreach (filmContract()['refusals'] as ['call' => $call, 'status' => $status, 'body' => $body]) {
        Http::swap(new Factory);
        Http::fake(['*' => Http::response($body, $status)]);
        app()->forgetInstance(FilmMaker::class);
        if ($call === 'GET') {
            expect(filmMaker()->state(FILM))->toBeNull();

            continue;
        }
        try {
            filmMaker()->make(FILM, orderOfTheContract());
            $this->fail('The refusal was an answer');
        } catch (FilmMakerRejectedException $refusal) {
            expect([$refusal->reason, $refusal->film])->toBe($reasons[$status]);
        }
    }
});

test('what is no answer of the film maker is none', function (mixed $answer, string $text, string $call) {
    Http::fake(['*' => $answer instanceof Closure ? $answer : Http::response(...$answer)]);
    $calls = ['state' => static fn () => filmMaker()->state(FILM), 'stop' => static fn () => filmMaker()->stop(FILM), 'health' => static fn () => filmMaker()->health()];

    expect($calls[$call])->toThrow(FilmMakerUnavailableException::class, $text);
})->with([
    'nothing' => [static fn () => throw new ConnectionException('cURL error 7'), 'no connection to FILMS_URL', 'health'],
    'another secret' => [['{"error":"secret"}', 401], 'FILMS_SECRET must be the same', 'state'],
    'a state of no order' => [['{"state":"making","done_ms":1}', 200], 'no state of an order', 'state'],
    'something else that knows no film' => [['<html>', 404], 'the status 404', 'state'],
    'a stop without its answer' => [['{}', 200], 'did not confirm the stop', 'stop'],
    'a disk that takes nothing' => [['{"error":"disk"}', 500], 'cannot write in its volume', 'health'],
    'another version of the orders' => [['{"error":"version"}', 422], 'no order of this version', 'state'],
]);

test('no secret, no name and no answer is in an exception', function (Closure $answer) {
    $order = orderOfTheContract();
    Http::fake(['*' => $answer()]);
    // The whole error, with the arguments of each call
    ini_set('zend.exception_ignore_args', '0');
    try {
        filmMaker()->make(FILM, $order);
        $this->fail('The answer was accepted');
    } catch (FilmMakerException $exception) {
        for ($one = $exception, $text = ''; $one !== null; $one = $one->getPrevious()) {
            $text .= $one->getMessage().json_encode(array_map(static fn (array $call): array => array_filter($call['args'] ?? [], static fn ($argument): bool => ! is_object($argument)), $one->getTrace()));
        }
        expect($text)->not->toContain(FILMS_SECRET)->not->toContain($order->content['people'][0]['name'])->not->toContain('what-it-said');
    } finally {
        ini_restore('zend.exception_ignore_args');
    }
})->with([
    'refused' => [static fn () => Http::response('{"error":"secret","text":"what-it-said"}', 401)],
    'rejected' => [static fn () => Http::response('{"error":"what-it-said"}', 422)],
    'strange' => [static fn () => Http::response('what-it-said', 500)],
    'no connection' => [static fn () => static fn (Request $request) => throw new ConnectionException('what-it-said '.$request->body())],
]);

test('the health says the version of the orders and both marks', function () {
    Http::fake(['*' => Http::response('{"version":"0.3.2","order_version":1,"free_bytes":9000000000,"busy":"film000000000000000b","disk_mark":"a","recordings_mark":"b"}')]);

    expect(filmMaker()->health())->toEqual(new FilmMakerHealth('0.3.2', 1, 9_000_000_000, 'film000000000000000b', 'a', 'b'));
});

test('a wrong name never leaves the application', function () {
    foreach (['', 'short', '../recordings', 'With-Signs-01'] as $wrong) {
        foreach ([static fn () => filmMaker()->state($wrong), static fn () => filmMaker()->stop($wrong), static fn () => filmMaker()->make($wrong, orderOfTheContract())] as $call) {
            expect($call)->toThrow(InvalidArgumentException::class);
        }
    }
    Http::assertNothingSent();
});
