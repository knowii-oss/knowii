<?php

use App\Constants;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Enums\KnowiiRoomEndReason;
use App\Jobs\CheckRoomPlaces;
use App\Models\RoomSession;
use App\Support\Rooms\LiveKitMediaServer;
use App\Support\Rooms\MediaPlace;
use App\Support\Rooms\RoomSessions;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Factory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * The messages of the media server (#1931, ADR 0092): only with its signature, and each one says "look again" and nothing else, so a
 * message that comes twice, late or never gives the same rows.
 */

beforeEach(fn () => roomsSetUp($this));

function hookBody(string $room, string $event = 'participant_joined', array $more = []): string
{
    return (string) json_encode(['event' => $event, 'room' => ['name' => $room, 'turnPassword' => 'hook-turn-password'], 'participant' => ['identity' => 'hook-identity'], 'id' => 'EV_1', ...$more]);
}

/**
 * @param  array<string, mixed>  $claims
 */
function hookSignature(string $body, array $claims = [], ?string $secret = null): string
{
    $all = ['iss' => config('rooms.api_key'), 'nbf' => now()->getTimestamp(), 'exp' => now()->addMinutes(5)->getTimestamp(), 'sha256' => base64_encode(hash('sha256', $body, true)), ...$claims];

    return JWT::encode(array_filter($all, static fn ($value): bool => $value !== null), $secret ?? config('rooms.api_secret'), 'HS256');
}

function hookSend(string $body, ?string $signature = null, string $host = ''): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/webhook+json'];
    if ($signature !== '') {
        $server['HTTP_AUTHORIZATION'] = $signature ?? hookSignature($body);
    }

    return test()->call('POST', $host.'/webhooks/rooms', [], [], [], $server, $body);
}

test('a message of the media server looks at the session of its room again', function (string $event) {
    $session = roomOpen();
    Queue::fake();
    $answer = hookSend(hookBody($session->room_name, $event))->assertOk();

    expect($answer->getContent())->toBe('')->and($answer->headers->getCookies())->toBe([]);
    Queue::assertPushed(CheckRoomPlaces::class, 1);
    Queue::assertPushed(CheckRoomPlaces::class, fn (CheckRoomPlaces $job): bool => $job->session === $session->cuid);
})->with(['participant_joined', 'participant_left', 'participant_connection_aborted', 'room_finished']);

test('a message without a right signature is refused with one answer, and nothing is asked', function (Closure $signature) {
    $session = roomOpen();
    Queue::fake();
    $this->media->calls = [];
    $body = hookBody($session->room_name);
    $answer = hookSend($body, $signature->call($this, $body, $session))->assertUnauthorized();

    expect($answer->getContent())->toBe('')->and($this->media->calls)->toBe([]);
    Queue::assertNothingPushed();
})->with([
    'none' => [fn () => ''],
    'no token' => [fn () => 'hello'],
    'another secret' => [fn ($body) => hookSignature($body, secret: str_repeat('another', 6))],
    'another key' => [fn ($body) => hookSignature($body, ['iss' => 'another'])],
    'another text' => [fn ($body) => hookSignature($body.' ')],
    'no hash' => [fn ($body) => hookSignature($body, ['sha256' => null])],
    'a hash that is no text' => [fn ($body) => hookSignature($body, ['sha256' => ['a']])],
    'an old one' => [fn ($body) => hookSignature($body, ['nbf' => now()->subHour()->getTimestamp(), 'exp' => now()->subSeconds(61)->getTimestamp()])],
    'one of the future' => [fn ($body) => hookSignature($body, ['nbf' => now()->addSeconds(61)->getTimestamp()])],
    'one without an end' => [fn ($body) => hookSignature($body, ['exp' => null])],
    'another algorithm' => [fn ($body) => JWT::encode(['iss' => config('rooms.api_key'), 'exp' => now()->addMinute()->getTimestamp(), 'sha256' => base64_encode(hash('sha256', $body, true))], config('rooms.api_secret'), 'HS384')],
    // A place of a member has the same secret
    'a place' => [fn ($body, $session) => $this->media->signPlace(new MediaPlace($session->room_name, $this->c['member']->cuid, []))],
    'a real place' => [fn ($body, $session) => (new LiveKitMediaServer(new Factory, 'http://media.test', config('rooms.api_key'), config('rooms.api_secret')))->signPlace(new MediaPlace($session->room_name, $this->c['member']->cuid, []))],
]);

test('a message that the application cannot use is answered with 200, and does nothing', function (string $body) {
    roomOpen();
    Queue::fake();
    hookSend($body)->assertOk();
    Queue::assertNothingPushed();
})->with([
    'an unknown room' => [fn () => hookBody('another')],
    'no room' => ['{"event":"room_finished"}'],
    'a room that is no object' => ['{"room":"a"}'],
    'a name that is no text' => ['{"room":{"name":["a"]}}'],
    'a name with a zero' => ['{"room":{"name":"a\u0000b"}}'],
    'no JSON' => ['hello'],
    'nothing' => [''],
    'a list' => ['[1,2]'],
]);

test('a large body is refused before its signature is read', function () {
    $body = hookBody('a', more: ['text' => str_repeat('x', Constants::ROOMS_WEBHOOK_MAX_BODY_BYTES)]);
    hookSend($body)->assertStatus(413);
    hookSend($body, '')->assertStatus(413);
});

test('the same message twice, late, for a session that ended, or never: the same rows', function () {
    $session = roomOpen();
    roomEnter('host');
    roomEnter('member');
    $this->artisan('rooms:settle');
    $row = $session->refresh()->getAttributes();
    $body = hookBody($session->room_name);
    $signature = hookSignature($body);
    // Twice, a "left" of a person who is there, and a "finished" of a room that is there
    foreach ([$body, $body, hookBody($session->room_name, 'participant_left'), hookBody($session->room_name, 'room_finished')] as $message) {
        hookSend($message)->assertOk();
    }
    expect($session->refresh()->getAttributes())->toBe($row)->and(roomPeople())->toBe(['host', 'member']);

    // The access ends without a word, and the message of the next one who comes in finds it at once
    $this->travel(5)->seconds();
    DB::table('community_members')->where('user_id', $this->c['member']->id)->delete();
    hookSend(hookBody($session->room_name))->assertOk();
    expect(roomPeople())->toBe(['host']);

    RoomSessions::end($session, KnowiiRoomEndReason::Host);
    $row = $session->refresh()->getAttributes();
    hookSend($body, $signature)->assertOk();
    expect($session->refresh()->getAttributes())->toBe($row)->and(RoomSession::query()->count())->toBe(1);
});

test('a message about the room of a small group looks at its session, until the session ends', function () {
    $session = roomOpen();
    $room = roomGroups($session, ['member'], ['other'])->groups[0]->room_name;
    Queue::fake();
    hookSend(hookBody($room))->assertOk();
    Queue::assertPushed(CheckRoomPlaces::class, fn (CheckRoomPlaces $job): bool => $job->session === $session->cuid);
    RoomSessions::end($session, KnowiiRoomEndReason::Host);
    Queue::fake();
    hookSend(hookBody($room))->assertOk();
    hookSend(hookBody($session->room_name))->assertOk();
    Queue::assertNothingPushed();
});

test('a person who comes in with a place of before the loss goes out at the message, also when the cache was emptied', function () {
    $session = roomOpen();
    $place = roomCall('POST', '/place', 'member')->assertCreated()->json('data.token');
    $this->travel(5)->seconds();
    cache()->flush();
    app(RemovesCommunityMembers::class)->remove($this->c['owner'], $this->c['community'], $this->c['member']->cuid);
    // Nobody knows the place any more, and it still opens the room
    expect($this->media->join($place))->toBe(101);

    hookSend(hookBody($session->room_name))->assertOk();
    expect(roomPeople())->toBe([])->and($this->media->join($place))->toBe(401);
});

test('nothing of a message goes to the log', function () {
    $session = roomOpen();
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines): void {
        $lines[] = $line->message.json_encode($line->context);
    });
    $this->media->fail(100);
    hookSend(hookBody($session->room_name))->assertOk();
    hookSend(hookBody($session->room_name), 'wrong')->assertUnauthorized();
    hookSend('{"room":')->assertOk();

    foreach (['hook-', $session->room_name] as $text) {
        expect(implode("\n", $lines))->not->toContain($text);
    }
});

test('an instance without live rooms does not have the address', function (Closure $off) {
    $body = hookBody('a');
    $signature = hookSignature($body);
    $off();
    hookSend($body, $signature)->assertNotFound();
})->with([
    'the switch' => [fn () => config()->set('features.off', ['rooms'])],
    'no settings' => [fn () => config()->set('rooms.url')],
]);

test('the media server reaches the application by the name of its service, for this address only', function () {
    config()->set('app.url', 'https://app.example.com');
    $session = roomOpen();
    $body = hookBody($session->room_name);
    hookSend($body, host: 'http://app:8000')->assertOk();

    foreach (['http://app:8000/', 'http://app:8000/up', 'http://app:8000/webhooks/rooms/a', 'http://app:8000/webhooks/oidc/entitlements'] as $other) {
        $this->post($other)->assertStatus(400);
    }
    hookSend($body, host: 'http://other:8000')->assertStatus(400);
    config()->set('features.off', ['rooms']);
    hookSend($body, host: 'http://app:8000')->assertStatus(400);
});

test('the messages of one address have a limit', function () {
    foreach (range(1, Constants::ROOMS_WEBHOOK_EVENTS_PER_MINUTE) as $time) {
        hookSend('', '')->assertUnauthorized();
    }
    hookSend('', '')->assertTooManyRequests();
});
