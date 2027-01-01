<?php

use App\Models\Replay;
use App\Support\ByteSizes;
use App\Support\Films\FilmMakerCheck;
use App\Support\Films\FilmWork;
use App\Support\Films\MediaDisk;
use App\Support\Rooms\RecorderCheck;
use App\Support\Rooms\RecordingList;
use App\Support\SchedulerActivity;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
 * The check `media` of `app:health` (#1938, ADR 0094): what an operator reads about the recorder and the film maker (#1939)
 */

const RECORDER_HEALTH_SECRET = 'a-secret-of-forty-characters-for-a-test-0';
const FILMS_HEALTH_SECRET = 'another-one-of-forty-characters-for-it-01';

/**
 * An instance whose recorder and film maker share their volumes and answer
 *
 * @param  array<string, string|int>  $changes  What the recorder says differently about itself
 * @param  array<string, string|int>  $filmChanges  What the film maker says differently about itself
 */
function instanceWithRecorder(array $changes = [], mixed $answer = null, array $filmChanges = [], mixed $filmAnswer = null): void
{
    config()->set([
        'rooms' => ['url' => 'wss://rooms.example.com', 'api_url' => 'http://livekit:7880', 'api_key' => 'knowii-key', 'api_secret' => RECORDER_HEALTH_SECRET],
        'recorder' => ['url' => 'http://recorder:8090', 'secret' => RECORDER_HEALTH_SECRET, 'min_free_gb' => 5],
        'films' => ['url' => 'http://films:8091', 'secret' => FILMS_HEALTH_SECRET],
    ]);
    Storage::fake(RecordingList::DISK)->put(RecorderCheck::MARK, "a-mark\n");
    Storage::fake(FilmWork::DISK)->put(RecorderCheck::MARK, "b-mark\n");
    Http::preventStrayRequests();
    Http::fake([
        'recorder:8090/health' => $answer ?? Http::response([...['version' => '0.2.1', 'list_version' => 1, 'free_bytes' => 90_000_000_000, 'running' => 0, 'disk_mark' => 'a-mark'], ...$changes]),
        'films:8091/health' => $filmAnswer ?? Http::response([...['version' => FilmMakerCheck::LEAST_VERSION, 'order_version' => 1, 'free_bytes' => 90_000_000_000, 'busy' => '', 'disk_mark' => 'b-mark', 'recordings_mark' => 'a-mark'], ...$filmChanges]),
        'livekit:7880*' => Http::response('{"rooms":[]}', 200, ['Date' => now()->toRfc7231String()]),
        'rooms.example.com/*' => Http::response('requested room does not exist', 404),
    ]);
}

test('an instance without recordings has no line about them in a full run, and says so when the check is asked by its name (#1938)', function (array $config) {
    instanceWithRecorder();
    config()->set(['rooms.url' => null, 'queue.default' => 'sync', ...$config]);

    foreach ([[], ['--json' => true], ['--only' => 'cache']] as $options) {
        Artisan::call('app:health', $options);
        expect(Artisan::output())->not->toContain('media');
    }
    $this->artisan('app:health', ['--only' => 'media'])->expectsOutput('This instance stores no film and has no recordings. Nothing was checked.')->assertSuccessful();
    Artisan::call('app:health', ['--only' => 'media', '--json' => true]);
    expect(json_decode(Artisan::output(), true))->toBe(['healthy' => true, 'checks' => []]);
    Http::assertNothingSent();
})->with([
    'no recorder' => [['recorder.url' => null]],
    'the recordings are switched off' => [['features.off' => ['recordings']]],
    'the live rooms are switched off' => [['features.off' => ['rooms']]],
]);

/*
 * The two parts of the check: the films (MediaDiskTest has their own cases) and the recorder
 */
test('each part runs on an instance that has it, and the line says the problem of both (#1937, #1938)', function (string $films, string $recorder, ?string $line) {
    $films === 'none' ? Replay::factory()->create() : Replay::factory()->film()->create();
    test()->partialMock(MediaDisk::class, static fn ($disk) => $disk->shouldReceive('freeBytes')->andReturn($films === 'full' ? 14 * ByteSizes::GB : 20 * ByteSizes::GB));
    instanceWithRecorder(answer: $recorder === 'secret' ? Http::response('{"error":"secret"}', 401) : null);
    config()->set(match ($recorder) {
        'none' => ['recorder.url' => null],
        'off' => ['features.off' => ['recordings']],
        default => [],
    });
    config()->set(['queue.default' => 'sync', 'broadcasting.default' => 'log']);
    SchedulerActivity::record();
    $films = 'the disk of the films has 14.0 GB free, and no new film is made or accepted under 15 GB';
    $line = $line === null ? null : str_replace(['FILMS', 'RECORDER'], [$films, 'The recorder refused the call: MEDIA_SECRET must be the same'], $line);

    $exitCode = Artisan::call('app:health', ['--only' => 'media']);
    $said = trim(Artisan::output());
    expect($said)->toStartWith($line ?? 'This instance stores no film and has no recordings. Nothing was checked.')
        ->and($exitCode)->toBe(str_starts_with($said, 'FAIL') ? 1 : 0);

    expect(Artisan::call('app:health'))->toBe(0);
    $all = Artisan::output();
    $line === null
        ? expect($all)->not->toContain('media')
        : expect($all)->toContain(str_replace('FAIL', 'WARN', $line));
})->with([
    'neither' => ['none', 'none', null],
    'no film, and the recordings are off' => ['none', 'off', null],
    'the films' => ['room', 'none', 'OK   media'],
    'the films, and the recordings are off' => ['room', 'off', 'OK   media'],
    'the films on a full disk' => ['full', 'none', 'FAIL media: FILMS'],
    'the recorder' => ['none', 'answers', 'OK   media'],
    'the recorder with another secret' => ['none', 'secret', 'FAIL media: RECORDER'],
    'both' => ['room', 'answers', 'OK   media'],
    'both, and the disk is full' => ['full', 'answers', 'FAIL media: FILMS'],
    'both, and the secret is another one' => ['room', 'secret', 'FAIL media: RECORDER'],
    'both, with a problem each' => ['full', 'secret', 'FAIL media: FILMS. Also: RECORDER'],
]);

test('a part that breaks does not hide the other one (#1938)', function () {
    Replay::factory()->film()->create();
    test()->partialMock(MediaDisk::class, static fn ($disk) => $disk->shouldReceive('freeBytes')->andThrow(new RuntimeException('the disk went away')));
    instanceWithRecorder(answer: static fn () => throw new ConnectionException('cURL error 7'));

    Artisan::call('app:health', ['--only' => 'media']);
    expect(Artisan::output())->toStartWith('FAIL media: the disk went away. Also: ')->toContain('no connection to RECORDER_URL');
});

test('the recorder passes when it answers, shares the volume and has room (#1938)', function () {
    instanceWithRecorder();

    $this->artisan('app:health', ['--only' => 'media'])->expectsOutput('OK   media')->assertSuccessful();
});

test('each cause has a text that names what to look at, and no secret (#1938)', function (Closure $instance, string $text) {
    $instance();

    $exitCode = Artisan::call('app:health', ['--only' => 'media']);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toStartWith('FAIL media: ')
        ->and($output)->toContain($text)
        ->and($output)->not->toContain(RECORDER_HEALTH_SECRET)->not->toContain(FILMS_HEALTH_SECRET)->not->toContain('a-mark')->not->toContain('b-mark');
})->with([
    'nothing answers' => [static fn () => instanceWithRecorder(answer: static fn () => throw new ConnectionException('cURL error 7')), 'no connection to RECORDER_URL. Is RECORDER_URL right, and does the media project run with the profile recordings?'],
    'another secret' => [static fn () => instanceWithRecorder(answer: Http::response('{"error":"secret"}', 401)), 'MEDIA_SECRET must be the same'],
    'the recorder cannot write' => [static fn () => instanceWithRecorder(answer: Http::response('{"error":"disk"}', 500)), 'it cannot write in its volume'],
    'another version of the list' => [static fn () => instanceWithRecorder(['version' => '9.9.9', 'list_version' => 2]), 'The recorder 9.9.9 writes a list of the version 2, and this application reads the version 1.'],
    'a recorder without the list of the people' => [static fn () => instanceWithRecorder(['version' => '0.1.9']), 'The recorder 0.1.9 is too old: this application needs 0.2.1 or newer.'],
    'another volume' => [static fn () => instanceWithRecorder(['disk_mark' => 'another']), 'do not share the volume media-work'],
    'no volume in the application' => [static function () {
        instanceWithRecorder(['disk_mark' => '']);
        Storage::disk(RecordingList::DISK)->delete(RecorderCheck::MARK);
    }, 'do not share the volume media-work'],
    'no film maker answers' => [static fn () => instanceWithRecorder(filmAnswer: static fn () => throw new ConnectionException('cURL error 7')), 'no connection to FILMS_URL. Is FILMS_URL right, and does the media project run with the profile films?'],
    'another secret of the film maker' => [static fn () => instanceWithRecorder(filmAnswer: Http::response('{"error":"secret"}', 401)), 'FILMS_SECRET must be the same'],
    'another version of the order' => [static fn () => instanceWithRecorder(filmChanges: ['version' => '9.9.9', 'order_version' => 2]), 'The film maker 9.9.9 takes orders of the version 2, and this application writes the version 1.'],
    'a film maker that does not say its order' => [static fn () => instanceWithRecorder(filmChanges: ['version' => '0.3.0']), 'The film maker 0.3.0 is too old'],
    'another volume of the films' => [static fn () => instanceWithRecorder(filmChanges: ['disk_mark' => 'a-mark']), 'do not share the volume media-films'],
    'a film maker with another volume of the recordings' => [static fn () => instanceWithRecorder(filmChanges: ['recordings_mark' => 'b-mark']), 'The application and the film maker do not share the volume media-work'],
    'a disk that is almost full' => [static fn () => instanceWithRecorder(['free_bytes' => 15 * ByteSizes::GB - 1]), 'has 15.0 GB free, and 15 GB is the least'],
]);

test('in a full run, the recorder is a warning, and the exit code is the one of the application (#1938)', function () {
    instanceWithRecorder(['free_bytes' => 1]);
    config()->set(['queue.default' => 'sync', 'broadcasting.default' => 'log', 'health.scheduler_wait_seconds' => 0]);
    SchedulerActivity::record();

    expect(Artisan::call('app:health', ['--json' => true]))->toBe(0);
    $answer = json_decode(Artisan::output(), true);
    expect($answer['healthy'])->toBeTrue()
        ->and(array_column($answer['checks'], 'status', 'name'))->toMatchArray(['rooms' => 'ok', 'media' => 'warn', 'database' => 'ok']);
});

test('a film maker 0.3.2 still does the work of this application (#1941)', function () {
    instanceWithRecorder(filmChanges: ['version' => '0.3.2']);

    $this->artisan('app:health', ['--only' => 'media'])->assertSuccessful();
});
