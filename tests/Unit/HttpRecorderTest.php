<?php

use App\Contracts\Rooms\Recorder;
use App\Enums\KnowiiRecorderEnd;
use App\Enums\KnowiiRecorderPhase;
use App\Enums\KnowiiRecorderRefusal;
use App\Exceptions\RecorderException;
use App\Exceptions\RecorderRefusedException;
use App\Exceptions\RecorderRejectedException;
use App\Exceptions\RecorderUnavailableException;
use App\Support\Rooms\HttpRecorder;
use App\Support\Rooms\RecordedPerson;
use App\Support\Rooms\RecorderHealth;
use App\Support\Rooms\RecorderStart;
use App\Support\Rooms\RecorderState;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/*
 * The client of the recorder (#1938, ADR 0094): what it sends, and what it does with each answer. RecorderContractTest asks a real one
 */

uses(TestCase::class);

const RECORDER_SECRET = 'a-secret-of-forty-characters-for-a-test-0';
const RECORDING = 'recording0001';
const RECORDER_READY = '{"state":"ready","at_ms":0,"bytes":0,"free_bytes":9000000000,"people":0,"away":false}';

beforeEach(function () {
    config()->set('recorder', ['url' => 'http://recorder:8090', 'secret' => RECORDER_SECRET, 'min_free_gb' => 5]);
    Http::preventStrayRequests();
});

function recorder(): Recorder
{
    return app(Recorder::class);
}

function recorderStart(): RecorderStart
{
    return new RecorderStart(RECORDING, 'the-signed-place', 5_000_000_000, 14_400);
}

test('each call goes to its own address, with the secret and a limit of time', function (Closure $call, string $method, string $path, string $body, int $seconds) {
    $limits = null;
    Http::fake(function (Request $request, array $options) use (&$limits) {
        $limits = [$options['connect_timeout'], $options['timeout'], $options['allow_redirects']];

        return Http::response(['number' => 7, ...(array) json_decode(RECORDER_READY, true)]);
    });

    $call(recorder());

    [$request] = Http::recorded()[0];
    expect($request->method())->toBe($method)
        ->and($request->url())->toBe('http://recorder:8090'.$path)
        ->and($request->header('Authorization'))->toBe(['Bearer '.RECORDER_SECRET])
        ->and($request->body())->toBe($body)
        ->and($limits)->toBe([2, $seconds, false]);
    Http::assertSentCount(1);
})->with([
    'start' => [static fn (Recorder $recorder) => $recorder->start(recorderStart()), 'POST', '/recordings/recording0001/start', '{"token":"the-signed-place","min_free_bytes":5000000000,"max_seconds":14400}', 10],
    'people' => [static fn (Recorder $recorder) => $recorder->people(RECORDING, 7, []), 'PUT', '/recordings/recording0001/people', '{"number":7,"people":[]}', 5],
    'store' => [static fn (Recorder $recorder) => $recorder->store(RECORDING, 7), 'POST', '/recordings/recording0001/store', '{"list":7}', 5],
    'state' => [static fn (Recorder $recorder) => $recorder->state(RECORDING), 'GET', '/recordings/recording0001', '', 5],
    'stop' => [static fn (Recorder $recorder) => $recorder->stop(RECORDING), 'POST', '/recordings/recording0001/stop', '[]', 10],
    'health' => [static fn (Recorder $recorder) => $recorder->health(), 'GET', '/health', '', 5],
]);

test('a state says where the recording is, how much it holds, and why it ended', function () {
    Http::fake(['*' => Http::sequence()
        ->push('{"state":"recording","at_ms":61000,"bytes":7000,"free_bytes":8000000000,"people":0,"away":true}')
        ->push('{"state":"stopped","why":"disk","at_ms":62000,"bytes":7100,"free_bytes":4000000000,"people":0,"away":false}')
        // A word and a field that a later recorder adds
        ->push('{"state":"stopped","why":"a_new_cause","at_ms":1,"bytes":1,"free_bytes":1,"people":0,"new":1}')]);

    expect(recorder()->state(RECORDING))->toEqual(new RecorderState(KnowiiRecorderPhase::Recording, null, 61_000, 7_000, 8_000_000_000, 0, true))
        ->and(recorder()->stop(RECORDING))->toEqual(new RecorderState(KnowiiRecorderPhase::Stopped, KnowiiRecorderEnd::DiskFull, 62_000, 7_100, 4_000_000_000, 0, false))
        ->and(recorder()->state(RECORDING)?->end)->toBe(KnowiiRecorderEnd::Other);
});

test('the health says the version, the list, the disk and the mark', function () {
    Http::fake(['*' => Http::response('{"version":"0.1.0","list_version":1,"free_bytes":9000000000,"running":2,"disk_mark":"a-mark"}')]);

    expect(recorder()->health())->toEqual(new RecorderHealth('0.1.0', 1, 9_000_000_000, 2, 'a-mark'));
});

test('a recording that the recorder does not know has no state, and nothing can be stored in it', function () {
    Http::fake(['*' => Http::response('{"error":"unknown"}', 404)]);

    expect(recorder()->state(RECORDING))->toBeNull()
        ->and(recorder()->stop(RECORDING))->toBeNull()
        ->and(static fn () => recorder()->store(RECORDING, 1))->toThrow(RecorderRejectedException::class);
});

test('each refusal keeps its reason, and says whether the same call can work later', function (int $status, string $word, KnowiiRecorderRefusal $reason, bool $canPass) {
    Http::fake(['*' => Http::response(['error' => $word], $status)]);

    try {
        recorder()->start(recorderStart());
        $this->fail('The refusal was an answer');
    } catch (RecorderRejectedException $exception) {
        expect($exception->reason)->toBe($reason)->and($reason->canPass())->toBe($canPass);
    }
})->with([
    [409, 'ended', KnowiiRecorderRefusal::Ended, false],
    [502, 'refused', KnowiiRecorderRefusal::Refused, false],
    [502, 'unreachable', KnowiiRecorderRefusal::Unreachable, true],
    [503, 'busy', KnowiiRecorderRefusal::Busy, true],
    [507, 'space', KnowiiRecorderRefusal::Space, true],
    [409, 'newer', KnowiiRecorderRefusal::Newer, false],
    [409, 'number', KnowiiRecorderRefusal::Number, false],
    [409, 'list', KnowiiRecorderRefusal::List, true],
    [422, 'field', KnowiiRecorderRefusal::Other, false],
    [418, 'a_new_word', KnowiiRecorderRefusal::Other, false],
]);

test('the list of the people names each connection and what may be stored of it', function () {
    Http::fake(['*' => Http::response('{"number":7}')]);

    recorder()->people(RECORDING, 7, [new RecordedPerson('PA_a', 'ann', microphone: true, screens: ['TR_a']), new RecordedPerson('PA_b', 'bob', camera: true)]);
    recorder()->people(RECORDING, 7, []);

    expect(Http::recorded()->map(static fn (array $pair): array => [$pair[0]->method(), $pair[0]->url(), $pair[0]->body()])->all())->toBe([
        ['PUT', 'http://recorder:8090/recordings/recording0001/people', '{"number":7,"people":[{"session":"PA_a","person":"ann","microphone":true,"camera":false,"screens":["TR_a"]},{"session":"PA_b","person":"bob","microphone":false,"camera":true,"screens":[]}]}'],
        ['PUT', 'http://recorder:8090/recordings/recording0001/people', '{"number":7,"people":[]}'],
    ]);
});

test('only the recorder with this list confirms it', function (string $answer, int $status, string $exception) {
    Http::fake(['*' => Http::response($answer, $status)]);

    expect(static fn () => recorder()->people(RECORDING, 7, []))->toThrow($exception);
})->with([
    'an older recorder' => ['404 page not found', 404, RecorderUnavailableException::class],
    'an older recorder with another word' => ['Method Not Allowed', 405, RecorderUnavailableException::class],
    'another number' => ['{"number":6}', 200, RecorderUnavailableException::class],
    'something else' => [RECORDER_READY, 200, RecorderUnavailableException::class],
    'an empty answer' => ['', 200, RecorderUnavailableException::class],
    'a recording that it does not know' => ['{"error":"unknown"}', 404, RecorderRejectedException::class],
]);

test('a list takes no name that the recorder refuses', function (Closure $person) {
    expect($person)->toThrow(InvalidArgumentException::class);
})->with([
    'no connection' => [static fn () => new RecordedPerson('', 'ann')],
    'no person' => [static fn () => new RecordedPerson('PA_a', '')],
    'a name with a space' => [static fn () => new RecordedPerson('PA_a', 'a b')],
    'a name with a line end' => [static fn () => new RecordedPerson("PA_a\n", 'ann')],
    'a long name' => [static fn () => new RecordedPerson('PA_a', str_repeat('a', 65))],
    'a track without a name' => [static fn () => new RecordedPerson('PA_a', 'ann', screens: [''])],
    'many tracks' => [static fn () => new RecordedPerson('PA_a', 'ann', screens: ['a', 'b', 'c', 'd', 'e'])],
]);

test('another secret, no answer and a strange answer are three different things', function (Closure $answer, string $exception, string $text) {
    Http::fake(['*' => $answer()]);

    foreach ([static fn () => recorder()->state(RECORDING), static fn () => recorder()->stop(RECORDING), static fn () => recorder()->start(recorderStart())] as $call) {
        expect($call)->toThrow($exception, $text);
    }
})->with([
    'another secret' => [static fn () => Http::response('{"error":"secret"}', 401), RecorderRefusedException::class, 'MEDIA_SECRET must be the same'],
    'no connection' => [static fn () => static fn () => throw new ConnectionException('cURL error 7'), RecorderUnavailableException::class, 'no connection to RECORDER_URL'],
    'an answer that breaks off' => [static fn () => static fn () => throw new RequestException(new Response(new Psr7Response(200))), RecorderUnavailableException::class, 'no connection to RECORDER_URL'],
    'a disk that takes nothing' => [static fn () => Http::response('{"error":"disk"}', 500), RecorderUnavailableException::class, 'it cannot write in its volume'],
    'the page of something else' => [static fn () => Http::response('<html>', 404), RecorderUnavailableException::class, 'the status 404'],
    'a way to another place' => [static fn () => Http::response('', 302, ['Location' => 'http://elsewhere']), RecorderUnavailableException::class, 'the status 302'],
    'no state' => [static fn () => Http::response('{"at_ms":4}'), RecorderUnavailableException::class, 'its answer has no state'],
    'a very long answer' => [static fn () => Http::response(RECORDER_READY.str_repeat(' ', 20_000)), RecorderUnavailableException::class, 'its answer is too large'],
    'a list' => [static fn () => Http::response('[]'), RecorderUnavailableException::class, 'the status 200'],
]);

test('an answer that never ends is cut off, also when its length is a lie', function (string $head) {
    // Real sockets: the limit works while the answer comes
    $code = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; $c = stream_socket_accept($s, 20); fread($c, 9999);'
        .'fwrite($c, "HTTP/1.1 200 OK\r\n'.$head.'\r\n"); while (@fwrite($c, str_repeat("x", 8192))) {}';
    $server = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
    $address = trim((string) fgets($pipes[1]));
    $begin = microtime(true);
    try {
        expect(static fn () => new HttpRecorder(new Factory, 'http://'.$address, RECORDER_SECRET)->state(RECORDING))->toThrow(RecorderUnavailableException::class, 'its answer is too large');
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
    expect(microtime(true) - $begin)->toBeLessThan(3);
})->with(['no length' => [''], 'a large length' => ['Content-Length: 900000000\r\n'], 'packed' => ['Content-Encoding: gzip\r\n']]);

test('no secret, no place and no answer is in an exception or in the log', function (Closure $answer) {
    Log::spy();
    Http::fake(['*' => $answer()]);
    // The whole error, with the arguments of each call
    ini_set('zend.exception_ignore_args', '0');
    try {
        recorder()->start(recorderStart());
        $this->fail('The answer was accepted');
    } catch (RecorderException $exception) {
        for ($one = $exception, $text = ''; $one !== null; $one = $one->getPrevious()) {
            $text .= $one->getMessage().json_encode(array_map(static fn (array $call): array => array_filter($call['args'] ?? [], static fn ($argument): bool => ! is_object($argument)), $one->getTrace()));
        }
        expect($text)->not->toContain(RECORDER_SECRET)->not->toContain('the-signed-place')->not->toContain('what-it-said');
    } finally {
        ini_restore('zend.exception_ignore_args');
    }
    foreach (['error', 'warning', 'info', 'debug', 'log'] as $level) {
        Log::shouldNotHaveReceived($level);
    }
})->with([
    'refused' => [static fn () => Http::response('{"error":"secret","text":"what-it-said"}', 401)],
    'rejected' => [static fn () => Http::response('{"error":"what-it-said"}', 422)],
    'strange' => [static fn () => Http::response('what-it-said', 500)],
    'too large' => [static fn () => Http::response(str_repeat('what-it-said', 2_000))],
    'no connection' => [static fn () => static fn (Request $request) => throw new ConnectionException('what-it-said '.$request->body())],
]);

test('a wrong name or a wrong limit never leaves the application', function () {
    foreach (['', 'short', 'ninechars', '9ecording0001', 'With-Signs-01', '../recording1', str_repeat('a', 41), "recording01\n"] as $wrong) {
        foreach ([
            static fn () => new RecorderStart($wrong, 'place', 0, 1),
            static fn () => recorder()->people($wrong, 1, []),
            static fn () => recorder()->store($wrong, 1),
            static fn () => recorder()->state($wrong),
            static fn () => recorder()->stop($wrong),
        ] as $call) {
            expect($call)->toThrow(InvalidArgumentException::class);
        }
    }
    foreach ([['', 0, 1], ['place', -1, 1], ['place', 0, 0], ['place', 0, RecorderStart::MAX_SECONDS + 1]] as [$place, $minFreeBytes, $maxSeconds]) {
        expect(static fn () => new RecorderStart(RECORDING, $place, $minFreeBytes, $maxSeconds))->toThrow(InvalidArgumentException::class);
    }
    Http::assertNothingSent();
});
