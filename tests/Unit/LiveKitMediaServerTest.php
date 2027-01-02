<?php

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiMediaServerRefusal;
use App\Enums\KnowiiMediaSource;
use App\Exceptions\MediaServerException;
use App\Exceptions\MediaServerRefusedException;
use App\Exceptions\MediaServerRejectedException;
use App\Exceptions\MediaServerUnavailableException;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\MediaPlace;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/*
 * The client of the media server (#1930, ADR 0092): what it sends, what it signs, and what it does with each answer. The answers
 * are the ones of LiveKit 1.14.1. MediaServerContractTest asks a real one
 */

uses(TestCase::class);

const MEDIA_SECRET = 'a-secret-of-forty-characters-for-a-test-0';

beforeEach(function () {
    config()->set('rooms', ['url' => 'wss://rooms.example.com', 'api_url' => 'http://livekit:7880', 'api_key' => 'knowii-key', 'api_secret' => MEDIA_SECRET]);
    Http::preventStrayRequests();
});

function mediaServer(): MediaServer
{
    return app(MediaServer::class);
}

/**
 * @return array<string, mixed>
 */
function mediaClaims(string $token): array
{
    return json_decode((string) json_encode(JWT::decode($token, new Key(MEDIA_SECRET, 'HS256'))), true);
}

/**
 * The one request that was sent: its method of the room service, its body as text, and the right of its token
 *
 * @return array{string, string, array<string, mixed>}
 */
function sentToMediaServer(int $index = 0): array
{
    [$request] = Http::recorded()[$index];
    assert($request instanceof Request);
    $claims = mediaClaims(substr($request->header('Authorization')[0], 7));
    expect(array_keys($claims))->toBe(['iss', 'nbf', 'exp', 'video'])
        ->and($claims['iss'])->toBe('knowii-key')
        ->and($claims['exp'] - $claims['nbf'])->toBe(30);

    return [substr($request->url(), strlen('http://livekit:7880/twirp/livekit.RoomService/')), $request->body(), $claims['video']];
}

test('each call asks for one thing, with the one right that it needs', function (Closure $call, string $answer, array $sent) {
    $this->freezeSecond();
    Http::fake(['livekit:7880/*' => Http::response($answer)]);

    $call(mediaServer());

    expect(sentToMediaServer())->toBe([$sent[0], str_replace('SOON', (string) (now()->getTimestamp() + 1), $sent[1]), $sent[2]]);
    Http::assertSentCount(1);
})->with([
    'make' => [static fn (MediaServer $server) => $server->makeRoom('a', 5), '{"name":"a"}', ['CreateRoom', '{"name":"a","max_participants":5}', ['roomCreate' => true]]],
    'end' => [static fn (MediaServer $server) => $server->endRoom('a'), '{}', ['DeleteRoom', '{"room":"a"}', ['roomCreate' => true]]],
    'rooms' => [static fn (MediaServer $server) => $server->rooms(), '{"rooms":[]}', ['ListRooms', '{}', ['roomList' => true]]],
    'people' => [static fn (MediaServer $server) => $server->people('a'), '{"participants":[]}', ['ListParticipants', '{"room":"a"}', ['roomAdmin' => true, 'room' => 'a']]],
    'remove' => [static fn (MediaServer $server) => $server->removePerson('a', 'p'), '{}', ['RemoveParticipant', '{"room":"a","identity":"p","revoke_token_ts":SOON}', ['roomAdmin' => true, 'room' => 'a']]],
    'what a person may send' => [static fn (MediaServer $server) => $server->allow(new MediaPlace('a', 'p', [KnowiiMediaSource::Microphone, KnowiiMediaSource::ScreenSound])), '{"identity":"p"}', ['UpdateParticipant', '{"room":"a","identity":"p","permission":{"can_subscribe":true,"can_publish":true,"can_publish_sources":["MICROPHONE","SCREEN_SHARE_AUDIO"],"can_publish_data":false,"can_update_metadata":false}}', ['roomAdmin' => true, 'room' => 'a']]],
    'a hand that is up' => [static fn (MediaServer $server) => $server->showHand('a', 'p', 1_767_000_000_001), '{"identity":"p"}', ['UpdateParticipant', '{"room":"a","identity":"p","attributes":{"hand":"1767000000001"}}', ['roomAdmin' => true, 'room' => 'a']]],
    'a hand that is down' => [static fn (MediaServer $server) => $server->showHand('a', 'p', null), '{"identity":"p"}', ['UpdateParticipant', '{"room":"a","identity":"p","attributes":{"hand":""}}', ['roomAdmin' => true, 'room' => 'a']]],
    'a person who only looks' => [static fn (MediaServer $server) => $server->allow(new MediaPlace('a', 'p', [])), '{"identity":"p"}', ['UpdateParticipant', '{"room":"a","identity":"p","permission":{"can_subscribe":true,"can_publish":false,"can_publish_sources":[],"can_publish_data":false,"can_update_metadata":false}}', ['roomAdmin' => true, 'room' => 'a']]],
]);

test('a place with a name carries it, and the person cannot change it (#1939)', function () {
    $claims = mediaClaims(mediaServer()->signPlace(new MediaPlace('a-room', 'a-person', [], 'a-place', 1_767_000_000_001)));
    expect($claims['metadata'])->toBe('a-place')
        ->and((array) $claims['attributes'])->toBe(['hand' => '1767000000001'])
        ->and($claims['video']['canUpdateOwnMetadata'])->toBeFalse();
});

test('a place says who, where, what and until when, and nothing else', function (array $sources, bool $canPublish) {
    $this->freezeSecond();

    $claims = mediaClaims(mediaServer()->signPlace(new MediaPlace('a-room', 'a-person', $sources)));

    expect($claims)->toBe([
        'iss' => 'knowii-key',
        'sub' => 'a-person',
        'nbf' => now()->getTimestamp(),
        'exp' => now()->getTimestamp() + 120,
        'video' => [
            'roomJoin' => true,
            'room' => 'a-room',
            'canPublish' => $canPublish,
            'canPublishSources' => array_column($sources, 'value'),
            'canSubscribe' => true,
            'canPublishData' => false,
            'canUpdateOwnMetadata' => false,
        ],
    ]);
    Http::assertNothingSent();
})->with([
    'a person who speaks and shows' => [KnowiiMediaSource::cases(), true],
    'a person who only looks' => [[], false],
]);

test('a person whose permission names no source may send everything', function () {
    Http::fake(['*/ListParticipants' => Http::response('{"participants":[{"identity":"p","permission":{"can_publish":true,"can_publish_sources":[]}}]}')]);

    expect(mediaServer()->people('a')[0]->sources)->toBe(KnowiiMediaSource::cases());
});

test('the recorder gets a place for one room: it sees and hears, nobody sees it, and it sends nothing (#1938)', function () {
    $this->freezeSecond();

    expect(mediaClaims(mediaServer()->signRecorder('a-room', 'a-recorder')))->toBe([
        'iss' => 'knowii-key',
        'sub' => 'a-recorder',
        'nbf' => now()->getTimestamp(),
        'exp' => now()->getTimestamp() + 120,
        'video' => [
            'roomJoin' => true,
            'room' => 'a-room',
            'hidden' => true,
            'recorder' => true,
            'canPublish' => false,
            'canSubscribe' => true,
            'canPublishData' => false,
            'canUpdateOwnMetadata' => true,
        ],
    ]);
    Http::assertNothingSent();
});

test('only the named fields of an answer leave the client', function () {
    Http::fake([
        '*/ListRooms' => Http::response('{"rooms":[{"sid":"RM_1","name":"a","creation_time":"1798459200","turn_password":"a-password"}]}'),
        '*/ListParticipants' => Http::response('{"participants":[
            {"sid":"PA_1","identity":"p","state":"ACTIVE","joined_at":"1798459200","attributes":{"hand":"up","lk.rtc.joinRequestTime":"1798459200000"},"name":"a name","tracks":[
                {"sid":"TR_1","source":"CAMERA","muted":true},{"sid":"TR_2","source":"SCREEN_SHARE","muted":false},{"sid":"TR_3","source":"UNKNOWN"}]},
            {"sid":"PA_2","identity":"gone","state":"DISCONNECTED"},
            {"sid":"PA_3","identity":"seen","joined_at":"1798459200","joined_at_ms":"1798459200250","permission":{"can_publish":true,"can_publish_sources":["MICROPHONE","SCREEN_SHARE"]}},{"sid":"PA_4","identity":"unseen","permission":{"hidden":true}}]}'),
    ]);

    $rooms = mediaServer()->rooms();
    $people = mediaServer()->people('a');

    expect(json_encode([$rooms, $people]))->not->toContain('a-password')->not->toContain('a name')->not->toContain('joinRequestTime')
        ->and($rooms[0]->name)->toBe('a')
        ->and($rooms[0]->madeAt->getTimestamp())->toBe(1798459200)
        ->and($people)->toHaveCount(3)
        ->and(array_column($people, 'isHidden', 'identity'))->toBe(['p' => false, 'seen' => false, 'unseen' => true])
        ->and(MediaPerson::counted($people))->toBe(['p', 'seen'])
        ->and(array_column($people, 'sources'))->toBe([[], [KnowiiMediaSource::Microphone, KnowiiMediaSource::Screen], []])
        ->and(array_map(static fn (MediaPerson $person): int => $person->joinedAt->getTimestampMs(), $people))->toBe([1798459200000, 1798459200250, 0])
        ->and($people[1]->maySend(KnowiiMediaSource::Camera))->toBeFalse()
        ->and($people[0]->tracks)->toHaveCount(2)
        ->and($people[0]->track(KnowiiMediaSource::Camera)?->isMuted)->toBeTrue()
        ->and($people[0]->track(KnowiiMediaSource::Screen)?->id)->toBe('TR_2')
        ->and($people[0]->session)->toBe('PA_1');
});

test('a mute never waits for a person who is not there', function () {
    Http::fake(['*/ListParticipants' => Http::response('{"participants":[]}')]);

    expect(mediaServer()->mute('a', 'p', KnowiiMediaSource::Microphone))->toBeFalse();

    Http::assertSentCount(1);
});

test('what is gone already is not an error', function () {
    Http::fake(['*' => Http::response('{"code":"not_found","msg":"it does not exist"}', 404)]);

    mediaServer()->endRoom('a');
    mediaServer()->removePerson('a', 'p');

    expect(mediaServer()->people('a'))->toBe([])
        ->and(mediaServer()->allow(new MediaPlace('a', 'p', [])))->toBeFalse()
        ->and(mediaServer()->showHand('a', 'p', 1))->toBeFalse();
});

test('an answer that is no answer is an error', function (int $status, string $body) {
    Http::fake(['*' => Http::response($body, $status)]);

    expect(static fn () => mediaServer()->rooms())->toThrow(MediaServerUnavailableException::class, 'The media server did not answer: '.($status === 200 && $body[0] === '{' ? 'its answer has no list' : 'it answered with the status '.$status));
})->with([
    'a server error' => [503, '{"code":"unavailable"}'],
    'a proxy that takes no such call' => [400, '<html>The plain HTTP request was sent to HTTPS port</html>'],
    'another service' => [400, '{"error":"no"}'],
    'a page' => [200, '<html></html>'],
    'a page that is not there' => [404, 'not found'],
    'an address elsewhere' => [302, ''],
    'an object without the list' => [200, '{}'],
    'a list that is no list' => [200, '{"rooms":"none"}'],
]);

test('a call that the media server refuses for good has its own error (#1931)', function () {
    Http::fake(['*' => Http::response('{"code":"invalid_argument","msg":"words-of-the-answer"}', 400)]);

    expect(static fn () => mediaServer()->removePerson('a', 'p'))->toThrow(MediaServerRejectedException::class, 'it answered with the status 400')
        ->and(new MediaServerRejectedException)->toBeInstanceOf(MediaServerException::class);
});

test('a list of the rooms that does not exist is an error, not a list without rooms', function () {
    Http::fake(['*' => Http::response('{"code":"not_found","msg":"it does not exist"}', 404)]);

    expect(static fn () => mediaServer()->rooms())->toThrow(MediaServerUnavailableException::class, 'its answer has no list of the rooms');
});

test('a removal without an answer is asked again some short times, whatever the person does at that moment', function (int $silent, bool $isThere, int $status) {
    $sent = [];
    Http::fake(function (Request $request, array $options) use (&$sent, &$silent, $isThere, $status) {
        $method = basename((string) parse_url($request->url(), PHP_URL_PATH));
        $sent[] = $method === 'RemoveParticipant' ? $options['timeout'] : $method;

        return match ($method) {
            'ListParticipants' => Http::response($isThere ? '{"participants":[{"identity":"p"}]}' : '{"participants":[]}'),
            'rtc' => Http::response('', $status),
            default => $silent-- > 0 ? throw new ConnectionException('no answer') : Http::response('{}'),
        };
    });
    $between = $isThere ? ['ListParticipants', 'rtc'] : ['ListParticipants'];
    $waits = array_slice([0.5, 0.5, 0.5, 0.5, 2], 0, $silent + 1);
    $expected = [array_shift($waits)];
    foreach ($waits as $wait) {
        array_push($expected, ...$between, ...[$wait]);
    }

    if ($silent < 5) {
        mediaServer()->removePerson('a', 'p');
    } else {
        expect(static fn () => mediaServer()->removePerson('a', 'p'))->toThrow(MediaServerUnavailableException::class);
    }

    expect($sent)->toBe($expected);
})->with([
    'an answer at once' => [0, true, 101],
    'the name is held' => [1, true, 101],
    'the person closes the connection of our server' => [3, true, 500],
    'the person is away for a moment' => [2, false, 101],
    'no answer at all' => [5, true, 101],
]);

test('a slow media server gets its long try early: a removal waits no longer than before for it', function () {
    $this->freezeTime();
    $waits = [];
    Http::fake(function (Request $request, array $options) use (&$waits) {
        $method = basename((string) parse_url($request->url(), PHP_URL_PATH));
        if ($method === 'RemoveParticipant') {
            $waits[] = $options['timeout'];
            $this->travel((int) ($options['timeout'] * 1000))->milliseconds();

            return $options['timeout'] < 1 ? throw new ConnectionException('no answer') : Http::response('{}');
        }
        $this->travel(1900)->milliseconds();

        return $method === 'rtc' ? Http::response('', 101) : Http::response('{"participants":[{"identity":"p"}]}');
    });
    $start = now();

    mediaServer()->removePerson('a', 'p');

    expect($waits)->toBe([0.5, 2])->and($start->diffInSeconds(now()))->toBeLessThan(8);
});

test('no call follows an address elsewhere or waits long', function () {
    $seen = [];
    Http::fake(function (Request $request, array $options) use (&$seen) {
        $seen[] = [$options['allow_redirects'], $options['connect_timeout'], $options['timeout']];

        return Http::response('{"rooms":[]}', 200, ['Date' => 'Mon, 28 Dec 2026 10:00:05 GMT']);
    });

    mediaServer()->rooms();
    mediaServer()->clock();

    expect($seen)->toBe([[false, 2, 2], [false, 2, 2]]);
});

test('a mute turns a track off, never on', function () {
    Http::fake([
        '*/ListParticipants' => Http::response('{"participants":[{"identity":"p","tracks":[{"sid":"TR_1","source":"MICROPHONE","muted":true}]}]}'),
        '*/MutePublishedTrack' => Http::response('{"track":{"sid":"TR_1","muted":true}}'),
    ]);

    expect(mediaServer()->mute('a', 'p', KnowiiMediaSource::Microphone))->toBeTrue()
        ->and(sentToMediaServer(1))->toBe(['MutePublishedTrack', '{"room":"a","identity":"p","track_sid":"TR_1","muted":true}', ['roomAdmin' => true, 'room' => 'a']]);
});

test('a refusal says what to correct', function (string $body, KnowiiMediaServerRefusal $reason, string $text) {
    Http::fake(['*' => Http::response($body, 401)]);

    try {
        mediaServer()->rooms();
        $this->fail('No error');
    } catch (MediaServerRefusedException $exception) {
        expect($exception->reason)->toBe($reason)->and($exception->getMessage())->toContain($text);
    }
})->with([
    ['invalid API key: knowii-key', KnowiiMediaServerRefusal::Key, 'ROOMS_API_KEY must be the same'],
    ['invalid token: x.y.z, error: token signature is invalid', KnowiiMediaServerRefusal::Secret, 'ROOMS_API_SECRET must be the same'],
    ['invalid token: x.y.z, error: token is expired', KnowiiMediaServerRefusal::Clock, 'timedatectl'],
    ['{"code":"unauthenticated","msg":"permissions denied"}', KnowiiMediaServerRefusal::Other, 'ROOMS_API_URL'],
]);

test('no error and no log holds the secret, a place, the key or the text of an answer', function (Closure $answer) {
    Log::spy();
    Http::fake($answer);

    try {
        mediaServer()->people('a-room-name');
        $this->fail('No error');
    } catch (MediaServerException $exception) {
        // The whole error, with its trace, as a log would write it
        $text = $exception."\n".json_encode($exception->getTrace());
        expect($exception->getPrevious())->toBeNull()
            ->and($text)->not->toContain(MEDIA_SECRET)->not->toContain('knowii-key')->not->toContain('eyJ')->not->toContain('words-of-the-answer');
    }
    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
})->with([
    'no connection' => [static fn () => static fn (Request $request) => throw new ConnectionException('cURL error 7 for '.$request->url().' '.$request->header('Authorization')[0])],
    'a refusal' => [static fn () => static fn (Request $request) => Http::response('invalid API key: words-of-the-answer '.$request->header('Authorization')[0], 401)],
    'a server error' => [static fn () => static fn () => Http::response('words-of-the-answer', 500)],
    'an answer that breaks off' => [static fn () => static fn (Request $request) => throw new RequestException(new Response(new Psr7Response(404, [], 'words-of-the-answer '.$request->header('Authorization')[0])))],
]);

test('the clock is the date of the answer, and an address without one is not the media server', function () {
    Http::fakeSequence()->push('OK', 200, ['Date' => 'Mon, 28 Dec 2026 10:00:05 GMT'])->push('OK')->push('', 502, ['Date' => 'Mon, 28 Dec 2026 10:00:05 GMT']);

    expect(mediaServer()->clock()->equalTo(CarbonImmutable::parse('2026-12-28T10:00:05Z')))->toBeTrue()
        ->and(static fn () => mediaServer()->clock())->toThrow(MediaServerUnavailableException::class)
        ->and(static fn () => mediaServer()->clock())->toThrow(MediaServerUnavailableException::class);
});
