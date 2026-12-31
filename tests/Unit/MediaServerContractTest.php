<?php

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiMediaServerRefusal;
use App\Enums\KnowiiMediaSource;
use App\Exceptions\MediaServerRefusedException;
use App\Exceptions\MediaServerUnavailableException;
use App\Models\RoomSession;
use App\Support\Rooms\LiveKitMediaServer;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\MediaPlace;
use App\Support\Rooms\MediaRoom;
use App\Support\Rooms\MediaServerCheck;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomSources;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Tests\Fakes\FakeMediaServer;
use Tests\TestCase;

/*
 * The contract of the media server (#1930, ADR 0092): the same cases against the one in memory and against a real one. The real one
 * runs with tools/test/rooms.sh, which sets the three values ROOMS_TEST_*. Without them its cases are skipped.
 */

uses(TestCase::class);

/**
 * The guest that tools/test/rooms.sh keeps sending a picture into this room, as soon as the room exists
 */
const GUEST_ROOM = 'contract-guest';
const GUEST = 'rooms-test-guest';

function liveMediaServer(?string $key = null, ?string $secret = null): LiveKitMediaServer
{
    [$apiUrl, $apiKey, $apiSecret] = array_map(static fn (string $name): string => (string) getenv($name), ['ROOMS_TEST_API_URL', 'ROOMS_TEST_API_KEY', 'ROOMS_TEST_API_SECRET']);
    if ($apiUrl === '') {
        test()->markTestSkipped('No media server: run bash tools/test/rooms.sh');
    }

    return new LiveKitMediaServer(new Factory, $apiUrl, $key ?? $apiKey, $secret ?? $apiSecret);
}

function newRoomName(): string
{
    return 'contract-'.bin2hex(random_bytes(8));
}

/**
 * Open a room with a place, as a browser does, and stay there. The first answer of the media server: see FakeMediaServer::join()
 */
function enterRoom(MediaServer $server, string $place): int
{
    if ($server instanceof FakeMediaServer) {
        return $server->join($place);
    }

    static $connections = [];
    $url = parse_url((string) getenv('ROOMS_TEST_API_URL'));
    $connection = stream_socket_client("tcp://{$url['host']}:{$url['port']}", $number, $text, 5);
    stream_set_timeout($connection, 10);
    fwrite($connection, "GET /rtc?access_token={$place}&protocol=15 HTTP/1.1\r\nHost: {$url['host']}\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: ".base64_encode(random_bytes(16))."\r\n\r\n");
    $status = (int) substr((string) fgets($connection), 9, 3);
    $connections[] = $connection;

    return $status;
}

/**
 * @param  callable(): bool  $isTrue
 */
function waitUntil(callable $isTrue, int $seconds = 10): bool
{
    $end = microtime(true) + $seconds;
    while (! $isTrue()) {
        if (microtime(true) > $end) {
            return false;
        }
        usleep(200_000);
    }

    return true;
}

/**
 * @return list<string>
 */
function identitiesIn(MediaServer $server, string $room): array
{
    $identities = array_map(static fn (MediaPerson $person): string => $person->identity, $server->people($room));
    sort($identities);

    return $identities;
}

function enterAs(MediaServer $server, string $room, string $identity): int
{
    return enterRoom($server, $server->signPlace(new MediaPlace($room, $identity, [KnowiiMediaSource::Microphone])));
}

/**
 * Somebody whose connection broke off on the way in: the name stays in the room
 *
 * @return array{string, string} The name, and the place that it came with
 */
function breakOffIn(MediaServer $server, string $room): array
{
    if ($server instanceof FakeMediaServer) {
        $place = $server->signPlace(new MediaPlace($room, 'broken', [KnowiiMediaSource::Microphone]));
        $server->join($place);
        $server->breakOff($room, 'broken');

        return ['broken', $place];
    }
    // Not every connection that breaks off leaves its name
    $url = parse_url((string) getenv('ROOMS_TEST_API_URL'));
    foreach (range(1, 200) as $try) {
        $place = $server->signPlace(new MediaPlace($room, "broken-{$try}", [KnowiiMediaSource::Microphone]));
        $connection = stream_socket_client("tcp://{$url['host']}:{$url['port']}", $number, $text, 5);
        fwrite($connection, "GET /rtc?access_token={$place}&protocol=15 HTTP/1.1\r\nHost: {$url['host']}\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: ".base64_encode(random_bytes(16))."\r\n\r\n");
        usleep(500);
        fclose($connection);
        usleep(100_000);
        if (in_array("broken-{$try}", identitiesIn($server, $room), true)) {
            return ["broken-{$try}", $place];
        }
    }
    throw new RuntimeException('No connection broke off on the way in');
}

dataset('media servers', [
    'in memory' => [fn (): MediaServer => new FakeMediaServer],
    'real' => [fn (): MediaServer => liveMediaServer()],
]);

test('a room is made once, and it keeps its size', function (MediaServer $server) {
    $room = newRoomName();
    $server->makeRoom($room, 1);
    $server->makeRoom($room, 9);

    $found = array_values(array_filter($server->rooms(), static fn (MediaRoom $one): bool => $one->name === $room));
    expect($found)->toHaveCount(1)
        ->and(abs($found[0]->madeAt->getTimestamp() - now()->getTimestamp()))->toBeLessThan(10)
        ->and($server->people($room))->toBe([])
        ->and(enterAs($server, $room, 'first'))->toBe(101)
        ->and(enterAs($server, $room, 'second'))->toBe(500);

    $server->endRoom($room);
})->with('media servers');

test('a room ends for everybody, and again without an error', function (MediaServer $server) {
    $room = newRoomName();
    $server->makeRoom($room, 5);
    expect(enterAs($server, $room, 'first'))->toBe(101);

    $server->endRoom($room);
    $server->endRoom($room);

    expect(waitUntil(static fn (): bool => ! in_array($room, array_column($server->rooms(), 'name'), true)))->toBeTrue()
        ->and($server->people($room))->toBe([])
        ->and(enterAs($server, $room, 'first'))->toBe(404);
})->with('media servers');

test('nobody makes a room with a place', function (MediaServer $server) {
    $room = newRoomName();

    expect(enterAs($server, $room, 'first'))->toBe(404)
        ->and(array_column($server->rooms(), 'name'))->not->toContain($room)
        ->and($server->people($room))->toBe([]);
})->with('media servers');

test('the people of a room are the ones who came in, each one once', function (MediaServer $server) {
    $room = newRoomName();
    $server->makeRoom($room, 5);
    foreach (['first', 'second', 'first'] as $identity) {
        expect(enterAs($server, $room, $identity))->toBe(101);
    }

    expect(waitUntil(static fn (): bool => identitiesIn($server, $room) === ['first', 'second']))->toBeTrue();
    $person = $server->people($room)[0];
    expect($person->tracks)->toBe([])
        ->and($person->session)->not->toBe('')
        ->and(abs($person->joinedAt->getTimestamp() - now()->getTimestamp()))->toBeLessThan(10);

    $server->endRoom($room);
})->with('media servers');

test('a removed person comes back only with a new place', function (MediaServer $server) {
    $room = newRoomName();
    $server->makeRoom($room, 5);
    $place = $server->signPlace(new MediaPlace($room, 'first', []));
    expect(enterRoom($server, $place))->toBe(101)
        ->and(enterAs($server, $room, 'second'))->toBe(101);

    $server->removePerson($room, 'first');

    expect(waitUntil(static fn (): bool => identitiesIn($server, $room) === ['second']))->toBeTrue()
        ->and(enterRoom($server, $place))->toBe(401);
    // A second removal is fine, and so is a room that was made again: the earlier place stays worthless
    $server->removePerson($room, 'first');
    $server->endRoom($room);
    $server->makeRoom($room, 5);
    expect(enterRoom($server, $place))->toBe(401);

    $server instanceof FakeMediaServer ? $this->travel(3)->seconds() : sleep(3);
    expect(enterAs($server, $room, 'first'))->toBe(101);

    $server->endRoom($room);
})->with('media servers');

test('a person whose connection broke off on the way in is not there any more after a moment (#1976)', function (MediaServer $server) {
    $room = newRoomName();
    $server->makeRoom($room, 5);
    expect(enterAs($server, $room, 'first'))->toBe(101);
    [$broken] = breakOffIn($server, $room);

    expect(identitiesIn($server, $room))->toBe([$broken, 'first']);
    $this->travel(MediaPerson::COMES_IN_SECONDS + 1)->seconds();
    expect(identitiesIn($server, $room))->toBe(['first']);
    // They come in again, and the media server answers about them
    expect(enterAs($server, $room, $broken))->toBe(101)
        ->and(waitUntil(static fn (): bool => identitiesIn($server, $room) === [$broken, 'first']))->toBeTrue();
    $server->removePerson($room, $broken);
    expect(waitUntil(static fn (): bool => identitiesIn($server, $room) === ['first']))->toBeTrue();

    $server->endRoom($room);
})->with('media servers');

test('a place ends with each removal, on the way in too (#1976)', function (MediaServer $server) {
    $room = newRoomName();
    $server->makeRoom($room, 5);
    $first = $server->signPlace(new MediaPlace($room, 'first', []));
    expect(enterRoom($server, $first))->toBe(101);
    [$broken, $place] = breakOffIn($server, $room);

    $server->removePerson($room, $broken);

    expect(enterRoom($server, $place))->toBe(401)
        ->and(waitUntil(static fn (): bool => identitiesIn($server, $room) === ['first']))->toBeTrue();
    // Nobody else went out for it, and the person comes back with a new place
    $server instanceof FakeMediaServer ? $this->travel(3)->seconds() : sleep(3);
    expect(enterRoom($server, $first))->toBe(101)
        ->and(enterAs($server, $room, $broken))->toBe(101);

    $server->endRoom($room);
})->with('media servers');

test('the removal holds for a person who is not in the room yet, and for a room that is not there', function (MediaServer $server) {
    $room = newRoomName();
    $place = $server->signPlace(new MediaPlace($room, 'first', []));
    $server->removePerson($room, 'first');
    $server->makeRoom($room, 5);

    expect(enterRoom($server, $place))->toBe(401)
        ->and(enterAs($server, $room, 'second'))->toBe(101);

    $server->endRoom($room);
})->with('media servers');

test('a person who is there and tries again with an earlier place stays out (#1931)', function (MediaServer $server) {
    $room = newRoomName();
    $server->makeRoom($room, 5);
    $places = array_map(static fn (): string => $server->signPlace(new MediaPlace($room, 'first', [])), range(1, 3));
    expect(enterRoom($server, $places[0]))->toBe(101)
        ->and(waitUntil(static fn (): bool => identitiesIn($server, $room) === ['first']))->toBeTrue();

    $server->removePerson($room, 'first');
    // As a browser that tries again at once, with each place that it holds
    foreach (range(1, 5) as $time) {
        foreach ($places as $place) {
            expect(enterRoom($server, $place))->toBe(401);
        }
    }
    expect(waitUntil(static fn (): bool => $server->people($room) === []))->toBeTrue();

    $server->endRoom($room);
})->with('media servers');

test('the recorder comes in with a place of its own, and takes the place of nobody (#1938)', function (MediaServer $server) {
    $room = newRoomName();
    $server->makeRoom($room, 1);

    expect(enterRoom($server, $server->signRecorder($room, 'recorder')))->toBe(101)
        ->and(enterAs($server, $room, 'first'))->toBe(101)
        ->and(enterAs($server, $room, 'second'))->toBe(500)
        // The application sees it in the list of the people, so it has to know the name that it gave
        ->and(waitUntil(static fn (): bool => identitiesIn($server, $room) === ['first', 'recorder']))->toBeTrue()
        ->and(enterRoom($server, $server->signRecorder(newRoomName(), 'recorder')))->toBe(404);

    $server->endRoom($room);
})->with('media servers');

test('an old place opens nothing, and one of before that still does', function (MediaServer $server) {
    $room = newRoomName();
    $server->makeRoom($room, 5);
    $placeOf = function (int $seconds) use ($server, $room): string {
        $this->travel(-$seconds)->seconds();
        $place = $server->signPlace(new MediaPlace($room, 'first', []));
        $this->travelBack();

        return $place;
    };

    expect(enterRoom($server, $placeOf(MediaPlace::OPENS_SECONDS + 30)))->toBe(401)
        ->and(enterRoom($server, $placeOf(MediaPlace::OPENS_SECONDS - 10)))->toBe(101);

    $server->endRoom($room);
})->with('media servers');

test('a person may send what their place says, until our server says something else (#1933)', function (MediaServer $server) {
    $room = newRoomName();
    $server->makeRoom($room, 5);
    $all = KnowiiMediaSource::cases();
    $sources = static fn (): array => $server->people($room)[0]->sources;
    expect($server->allow(new MediaPlace($room, 'first', $all)))->toBeFalse()
        ->and($server->allow(new MediaPlace(newRoomName(), 'first', $all)))->toBeFalse()
        ->and(enterAs($server, $room, 'first'))->toBe(101)
        ->and(waitUntil(static fn (): bool => identitiesIn($server, $room) === ['first']))->toBeTrue()
        ->and($sources())->toBe([KnowiiMediaSource::Microphone]);

    // At once: the next question about the people counts it
    foreach ([$all, [KnowiiMediaSource::Microphone, KnowiiMediaSource::Camera], []] as $new) {
        expect($server->allow(new MediaPlace($room, 'first', $new)))->toBeTrue()
            ->and($sources())->toBe($new);
    }
    // A new place starts again
    expect(enterAs($server, $room, 'first'))->toBe(101)
        ->and(waitUntil(static fn (): bool => $sources() === [KnowiiMediaSource::Microphone]))->toBeTrue();

    $server->endRoom($room);
})->with('media servers');

test('a shared screen that our server ended stays ended, also for a person who comes in with an earlier place (#1934)', function (MediaServer $server) {
    app()->instance(MediaServer::class, $server);
    $session = (new RoomSession)->forceFill(['cuid' => 'contract-session', 'room_name' => newRoomName()]);
    $room = $session->room_name;
    $server->makeRoom($room, 5);
    $all = [KnowiiMediaSource::Microphone, KnowiiMediaSource::Screen, KnowiiMediaSource::ScreenSound];
    $earlier = $server->signPlace(new MediaPlace($room, 'first', $all));
    $sources = static fn (): array => ($server->people($room)[0] ?? null)->sources ?? [];
    expect(enterRoom($server, $earlier))->toBe(101)->and(waitUntil(static fn (): bool => $sources() === $all))->toBeTrue();
    RoomSources::endScreen($session, 'first');
    expect($sources())->toBe(RoomPlaces::SOURCES);

    // The place still opens the room: the person was not removed
    expect(enterRoom($server, $earlier))->toBe(101)->and(waitUntil(static fn (): bool => $sources() === $all))->toBeTrue();
    RoomSources::trim($session, $server->people($room));
    expect($sources())->toBe(RoomPlaces::SOURCES);

    $server->endRoom($room);
})->with('media servers');

test('a participant that nobody sees is in the list, and is no person who counts', function (MediaServer $server) {
    $room = newRoomName();
    $server->makeRoom($room, 5);
    expect(enterAs($server, $room, 'first'))->toBe(101)
        ->and(enterRoom($server, $server->signRecorder($room, 'recorder')))->toBe(101)
        ->and(waitUntil(static fn (): bool => identitiesIn($server, $room) === ['first', 'recorder']))->toBeTrue()
        ->and(MediaPerson::counted($server->people($room)))->toBe(['first'])
        // It has the right to send nothing, so it never takes a camera (RoomSources)
        ->and(array_find($server->people($room), static fn (MediaPerson $person): bool => $person->isHidden)?->sources)->toBe([]);

    $server->endRoom($room);
})->with('media servers');

test('a person has the name of their place, whatever changes about them, and the next place has another (#1939)', function (MediaServer $server) {
    $server->makeRoom($room = newRoomName(), 5);
    $placeOf = static fn (): ?string => array_find($server->people($room), static fn (MediaPerson $person): bool => $person->identity === 'first')?->place;

    enterRoom($server, $server->signPlace(new MediaPlace($room, 'first', [KnowiiMediaSource::Microphone], 'place-one')));
    enterAs($server, $room, 'second');
    expect($placeOf())->toBe('place-one')
        ->and(array_find($server->people($room), static fn (MediaPerson $person): bool => $person->identity === 'second')?->place)->toBe('');
    // A new right names no place
    $server->allow(new MediaPlace($room, 'first', [KnowiiMediaSource::Microphone, KnowiiMediaSource::Camera]));
    expect($placeOf())->toBe('place-one');

    enterRoom($server, $server->signPlace(new MediaPlace($room, 'first', [KnowiiMediaSource::Microphone], 'place-two')));
    expect(waitUntil(static fn (): bool => $placeOf() === 'place-two'))->toBeTrue();
    $server->endRoom($room);
})->with('media servers');

test('a hand is up until our server takes it down, whatever else changes, and the next place says it for itself (#1935)', function (MediaServer $server) {
    $room = newRoomName();
    $server->makeRoom($room, 5);
    $first = static fn (): ?MediaPerson => $server->people($room)[0] ?? null;
    $entersWith = static function (?int $hand, string $id) use ($server, $room, $first): void {
        expect(enterRoom($server, $server->signPlace(new MediaPlace($room, 'first', [KnowiiMediaSource::Microphone], $id, $hand))))->toBe(101)
            ->and(waitUntil(static fn (): bool => $first()?->place === $id))->toBeTrue()
            ->and($first()?->hand)->toBe($hand);
    };
    expect($server->showHand($room, 'first', 1_767_000_000_001))->toBeFalse()
        ->and($server->showHand(newRoomName(), 'first', null))->toBeFalse();

    // At once, and it leaves the rights and the name of the place as they are. A change of the rights leaves the hand
    $entersWith(null, 'one');
    expect($server->showHand($room, 'first', 1_767_000_000_001))->toBeTrue()
        ->and([$first()?->hand, $first()?->sources, $first()?->place])->toBe([1_767_000_000_001, [KnowiiMediaSource::Microphone], 'one'])
        ->and($server->allow(new MediaPlace($room, 'first', [KnowiiMediaSource::Microphone, KnowiiMediaSource::Camera])))->toBeTrue()
        ->and($first()?->hand)->toBe(1_767_000_000_001)
        ->and($server->showHand($room, 'first', null))->toBeTrue()
        ->and($first()?->hand)->toBeNull();

    // A place brings its own hand, also in the place of a connection that had one
    $entersWith(1_767_000_000_002, 'two');
    $entersWith(null, 'three');

    $server->endRoom($room);
})->with('media servers');

test('a room has a mark until our server takes it away, and a room that is gone takes none (#1939)', function (MediaServer $server) {
    $server->makeRoom($room = newRoomName(), 5);
    $mark = static fn (): ?string => array_find($server->rooms(), static fn (MediaRoom $one): bool => $one->name === $room)?->mark;
    expect($mark())->toBe('');

    foreach (['{"recording":"on"}', '{"recording":"on"}', ''] as $text) {
        expect($server->markRoom($room, $text))->toBeTrue()
            ->and(waitUntil(static fn (): bool => $mark() === $text))->toBeTrue();
    }
    $server->markRoom($room, 'before');
    $server->endRoom($room);
    expect($server->markRoom($room, 'after'))->toBeFalse();
    $server->makeRoom($room, 5);
    expect($mark())->toBe('');
    $server->endRoom($room);
})->with('media servers');

test('a track goes off, and stays off', function (MediaServer $server) {
    $server->makeRoom(GUEST_ROOM, 5);
    if ($server instanceof FakeMediaServer) {
        enterRoom($server, $server->signPlace(new MediaPlace(GUEST_ROOM, GUEST, KnowiiMediaSource::cases())));
        $server->publish(GUEST_ROOM, GUEST, KnowiiMediaSource::Camera);
    }
    $camera = static function () use ($server) {
        $guest = array_find($server->people(GUEST_ROOM), static fn (MediaPerson $person): bool => $person->identity === GUEST);

        return $guest?->track(KnowiiMediaSource::Camera);
    };

    expect(waitUntil(static fn (): bool => $camera()?->isMuted === false, 40))->toBeTrue()
        ->and($server->mute(GUEST_ROOM, 'nobody', KnowiiMediaSource::Camera))->toBeFalse()
        ->and($server->mute(newRoomName(), GUEST, KnowiiMediaSource::Camera))->toBeFalse()
        ->and($server->mute(GUEST_ROOM, GUEST, KnowiiMediaSource::Screen))->toBeFalse()
        ->and($server->mute(GUEST_ROOM, GUEST, KnowiiMediaSource::Camera))->toBeTrue()
        ->and(waitUntil(static fn (): bool => $camera()?->isMuted === true))->toBeTrue()
        ->and($server->mute(GUEST_ROOM, GUEST, KnowiiMediaSource::Camera))->toBeTrue()
        ->and($camera()?->isMuted)->toBeTrue()
        // What a person may not send any more ends (#1933)
        ->and($server->allow(new MediaPlace(GUEST_ROOM, GUEST, [KnowiiMediaSource::Microphone])))->toBeTrue()
        ->and(waitUntil(static fn (): bool => $camera() === null))->toBeTrue();

    $server->removePerson(GUEST_ROOM, GUEST);
    $server->endRoom(GUEST_ROOM);
})->with('media servers');

test('the media server tells its time', function (MediaServer $server) {
    expect($server->clock())->toBeInstanceOf(CarbonImmutable::class)
        ->and(abs($server->clock()->getTimestamp() - now()->getTimestamp()))->toBeLessThan(5);
})->with('media servers');

test('a wrong room or a wrong person never leaves the application', function (MediaServer $server) {
    foreach (['', str_repeat('x', 257), (string) hex2bin('ff')] as $wrong) {
        foreach ([
            static fn () => $server->makeRoom($wrong, 5),
            static fn () => $server->endRoom($wrong),
            static fn () => $server->people($wrong),
            static fn () => $server->removePerson($wrong, 'first'),
            static fn () => $server->removePerson('room', $wrong),
            static fn () => $server->mute($wrong, 'first', KnowiiMediaSource::Camera),
            static fn () => $server->mute('room', $wrong, KnowiiMediaSource::Camera),
            static fn () => $server->markRoom($wrong, 'mark'),
            static fn () => new MediaPlace($wrong, 'first', []),
            static fn () => new MediaPlace('room', $wrong, []),
            static fn () => $server->signRecorder($wrong, 'recorder'),
            static fn () => $server->signRecorder('room', $wrong),
        ] as $call) {
            expect($call)->toThrow(InvalidArgumentException::class);
        }
    }
    foreach ([0, -1] as $maxPeople) {
        expect(static fn () => $server->makeRoom('room', $maxPeople))->toThrow(InvalidArgumentException::class);
    }
})->with('media servers');

test('the longest name is fine', function (MediaServer $server) {
    $room = str_pad(newRoomName(), MediaRoom::NAME_MAX_LENGTH, 'x');
    $identity = str_repeat('y', MediaPerson::IDENTITY_MAX_LENGTH);
    $server->makeRoom($room, 5);

    expect(enterAs($server, $room, $identity))->toBe(101);

    $server->endRoom($room);
})->with('media servers');

test('the health check of an instance passes with the real server (#1930)', function () {
    $server = liveMediaServer();
    // The test asks the media server itself where the browsers ask the proxy
    config()->set('rooms.url', str_replace('http://', 'ws://', (string) getenv('ROOMS_TEST_API_URL')));

    expect(new MediaServerCheck($server, new Factory)->problem())->toBeNull()
        ->and(new MediaServerCheck(liveMediaServer(secret: str_repeat('another', 6)), new Factory)->problem())->toContain('ROOMS_API_SECRET');
});

test('the real server says why it refuses the application', function () {
    $refusal = static function (LiveKitMediaServer $server): ?KnowiiMediaServerRefusal {
        try {
            $server->rooms();
        } catch (MediaServerRefusedException $exception) {
            return $exception->reason;
        }

        return null;
    };

    expect($refusal(liveMediaServer(key: 'another')))->toBe(KnowiiMediaServerRefusal::Key)
        ->and($refusal(liveMediaServer(secret: str_repeat('another', 6))))->toBe(KnowiiMediaServerRefusal::Secret);
    foreach ([-200, 200] as $seconds) {
        $this->travel($seconds)->seconds();
        expect($refusal(liveMediaServer()))->toBe(KnowiiMediaServerRefusal::Clock);
        $this->travelBack();
    }
});

test('an address where nothing answers is an error, not an empty list', function () {
    expect(static fn () => new LiveKitMediaServer(new Factory, 'http://127.0.0.1:9', 'key', str_repeat('s', 40))->rooms())->toThrow(MediaServerUnavailableException::class);
});
