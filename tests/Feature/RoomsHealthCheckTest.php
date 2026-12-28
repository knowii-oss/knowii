<?php

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiMediaServerRefusal;
use App\Exceptions\MediaServerRefusedException;
use App\Support\SchedulerActivity;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeMediaServer;

/*
 * The check `rooms` of `app:health` and the command `rooms:idle` (#1930, ADR 0092): what an operator reads about the media server,
 * which writes no log of its own
 */

const ROOMS_HEALTH_SECRET = 'a-secret-of-forty-characters-for-a-test-0';

/**
 * An instance with live rooms, whose media server answers as LiveKit does
 *
 * @param  array<string, mixed>  $answers  The answers that differ, for each address
 */
function instanceWithRooms(array $answers = []): void
{
    config()->set('rooms', ['url' => 'wss://rooms.example.com', 'api_url' => 'http://livekit:7880', 'api_key' => 'knowii-key', 'api_secret' => ROOMS_HEALTH_SECRET]);
    Http::preventStrayRequests();
    Http::fake($answers + [
        'livekit:7880/twirp/*' => Http::response('{"rooms":[]}'),
        'livekit:7880' => Http::response('OK', 200, ['Date' => now()->toRfc7231String()]),
        'livekit:7880/' => Http::response('OK', 200, ['Date' => now()->toRfc7231String()]),
        'rooms.example.com/rtc/validate*' => Http::response('requested room does not exist', 404),
    ]);
}

test('an instance without live rooms has no line about them in a full run, and says why when the check is asked by its name (#1930)', function (array $config, string $words) {
    instanceWithRooms();
    config()->set($config);

    foreach ([[], ['--json' => true], ['--only' => 'cache']] as $options) {
        Artisan::call('app:health', $options);
        expect(Artisan::output())->not->toContain('rooms');
    }
    $this->artisan('app:health', ['--only' => 'rooms'])->expectsOutput($words)->assertSuccessful();
    $this->artisan('app:health', ['--only' => 'cache,rooms'])->expectsOutput($words)->expectsOutput('OK   cache')->assertSuccessful();
    // One JSON object, and nothing beside it
    Artisan::call('app:health', ['--only' => 'rooms', '--json' => true]);
    expect(json_decode(Artisan::output(), true))->toBe(['healthy' => true, 'checks' => []]);
    Http::assertNothingSent();
})->with([
    'no media server' => [['rooms.url' => null, 'queue.default' => 'sync'], 'The live rooms are not set on this instance (ROOMS_URL). Nothing was checked.'],
    'the live rooms are switched off' => [['features.off' => ['rooms'], 'queue.default' => 'sync'], 'The live rooms are switched off on this instance (FEATURES_OFF). Nothing was checked.'],
]);

test('the media server passes when it answers inside and at its public address (#1930)', function () {
    instanceWithRooms();

    $this->artisan('app:health', ['--only' => 'rooms'])->expectsOutput('OK   rooms')->assertSuccessful();

    Http::assertSent(static fn ($request): bool => str_starts_with($request->url(), 'https://rooms.example.com/rtc/validate?access_token='));
});

test('each cause has a text that names what to look at, and no secret (#1930)', function (array|Closure $answers, string $text) {
    instanceWithRooms($answers instanceof Closure ? $answers() : $answers);

    $exitCode = Artisan::call('app:health', ['--only' => 'rooms']);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toStartWith('FAIL rooms: ')
        ->and($output)->toContain($text)
        ->and($output)->not->toContain(ROOMS_HEALTH_SECRET)->not->toContain('knowii-key')->not->toContain('eyJ');
})->with([
    'nothing answers inside' => [fn (): array => ['livekit:7880*' => static fn () => throw new ConnectionException('cURL error 7')], 'no connection to ROOMS_API_URL. Is ROOMS_API_URL right, and does the media project run?'],
    'something else answers inside' => [fn (): array => ['livekit:7880*' => Http::response('<html>', 404)], 'status 404 and no time of the media server. Is ROOMS_API_URL right'],
    'another key' => [fn (): array => ['livekit:7880/twirp/*' => Http::response('invalid API key: knowii-key', 401)], 'ROOMS_API_KEY must be the same in the .env of the application and in the .env of the media project.'],
    'another secret' => [fn (): array => ['livekit:7880/twirp/*' => Http::response('invalid token: eyJ, error: token signature is invalid', 401)], 'ROOMS_API_SECRET must be the same'],
    'the clocks differ' => [fn (): array => ['livekit:7880/' => Http::response('OK', 200, ['Date' => now()->subSeconds(45)->toRfc7231String()]), 'livekit:7880' => Http::response('OK', 200, ['Date' => now()->subSeconds(45)->toRfc7231String()])], 'and 10 is the most. Set the time of both servers (timedatectl).'],
    'the public name has no record' => [fn (): array => ['rooms.example.com/*' => static fn ($request) => throw new ConnectionException('cURL error 6: Could not resolve host for '.$request->url())], 'ROOMS_URL does not lead to the media server: the name is not in the DNS.'],
    'the proxy does not answer' => [fn (): array => ['rooms.example.com/*' => static fn ($request) => throw new ConnectionException('cURL error 7: refused for '.$request->url())], 'nothing answers on its port. Look at the proxy and at the firewall.'],
    'no certificate' => [fn (): array => ['rooms.example.com/*' => static fn ($request) => throw new ConnectionException('cURL error 60: for '.$request->url())], 'the certificate of the name is not valid.'],
    'the proxy has another port' => [fn (): array => ['rooms.example.com/*' => Http::response('', 502)], 'ROOMS_URL leads to a proxy that does not reach the media server (status 502). Is the port of its site KNOWII_ROOMS_PORT'],
    'the site of another name' => [fn (): array => ['rooms.example.com/*' => Http::response('Not found', 404)], 'ROOMS_URL leads to something else than the media server (status 404).'],
    'the media server of another instance' => [fn (): array => ['rooms.example.com/*' => Http::response('invalid API key', 401)], 'ROOMS_URL leads to another media server'],
]);

test('the public address is asked once, for a short time, and its answer can break off (#1930)', function () {
    $seen = [];
    instanceWithRooms(['rooms.example.com/*' => function ($request, array $options) use (&$seen) {
        $seen[] = [$options['allow_redirects'], $options['connect_timeout'], $options['timeout']];

        throw new RequestException(new Response(new Psr7Response(404, [], 'You asked for '.$request->url())));
    }]);

    expect(Artisan::call('app:health', ['--only' => 'rooms']))->toBe(1)
        ->and(Artisan::output())->toBe("FAIL rooms: ROOMS_URL does not lead to the media server: its answer breaks off.\n")
        ->and($seen)->toBe([[false, 2, 5]]);
});

test('in a full run, the media server is a warning that everybody sees, and the exit code is the one of the application (#1930)', function () {
    instanceWithRooms(['livekit:7880*' => static fn () => throw new ConnectionException('cURL error 7')]);
    config()->set(['queue.default' => 'sync', 'broadcasting.default' => 'log', 'health.scheduler_wait_seconds' => 0]);
    $warning = 'The media server did not answer: no connection to ROOMS_API_URL. Is ROOMS_API_URL right, and does the media project run?';
    SchedulerActivity::record();

    expect(Artisan::call('app:health'))->toBe(0)
        ->and(Artisan::output())->toContain('WARN rooms: '.$warning)
        ->and(Artisan::call('app:health', ['--json' => true]))->toBe(0);
    $answer = json_decode(Artisan::output(), true);
    expect($answer['healthy'])->toBeTrue()
        ->and($answer['checks'])->toContain(['name' => 'rooms', 'status' => 'warn', 'problem' => $warning], ['name' => 'database', 'status' => 'ok', 'problem' => null]);

    // The application itself fails: the warning is still there
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('the queue is down'));
    expect(Artisan::call('app:health', ['--json' => true]))->toBe(1);
    $answer = json_decode(Artisan::output(), true);
    expect($answer['healthy'])->toBeFalse()
        ->and(array_column($answer['checks'], 'status', 'name'))->toMatchArray(['queue' => 'fail', 'rooms' => 'warn']);
});

test('asked by its name, the media server fails in the JSON too (#1930)', function () {
    instanceWithRooms(['livekit:7880*' => static fn () => throw new ConnectionException('cURL error 7')]);

    expect(Artisan::call('app:health', ['--only' => 'rooms', '--json' => true]))->toBe(1);
    $answer = json_decode(Artisan::output(), true);
    expect($answer['healthy'])->toBeFalse()->and($answer['checks'][0]['status'])->toBe('fail');
});

test('rooms:idle says whether the media server can stop, with an exit code for the update script (#1930)', function () {
    $server = new FakeMediaServer;
    $this->app->instance(MediaServer::class, $server);
    $this->artisan('rooms:idle')->expectsOutput('This instance has no live rooms.')->assertExitCode(0);

    instanceWithRooms();
    $this->artisan('rooms:idle')->expectsOutput('No live room is open.')->assertExitCode(0);

    $server->makeRoom('a-room', 5);
    $this->artisan('rooms:idle')->expectsOutput('Live rooms that are open: 1')->doesntExpectOutputToContain('a-room')->assertExitCode(3);

    $server->fail();
    $this->artisan('rooms:idle')->expectsOutputToContain('The media server did not answer')->assertExitCode(4);

    // The script goes back to the files of before after a 4, and two clocks that differ are not in these files
    foreach ([[KnowiiMediaServerRefusal::Secret, 4], [KnowiiMediaServerRefusal::Clock, 1]] as [$reason, $exitCode]) {
        $this->mock(MediaServer::class)->shouldReceive('rooms')->andThrow(new MediaServerRefusedException($reason));
        $this->artisan('rooms:idle')->assertExitCode($exitCode);
    }
});
