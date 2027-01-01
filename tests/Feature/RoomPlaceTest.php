<?php

use App\ApiRoutes;
use App\Constants;
use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiRoomEndReason;
use App\Exceptions\MediaServerException;
use App\Exceptions\MediaServerUnavailableException;
use App\Exceptions\PersonWithoutAnswerException;
use App\Http\Controllers\API\EventRoomApiController;
use App\Jobs\CheckRoomPlaces;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\RoomSessionRemoval;
use App\Models\User;
use App\Support\LiveConnections;
use App\Support\Rooms\MediaPlace;
use App\Support\Rooms\MediaServerPause;
use App\Support\Rooms\RoomNote;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomSessions;
use Carbon\CarbonInterval;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

/*
 * A place in a live room (#1931, ADR 0092 and 0093): what it holds, who gets one, and what happens when the access changes while it
 * is given.
 */

beforeEach(fn () => roomsSetUp($this));

/**
 * @return array<string, mixed>
 */
function roomClaims(string $place): array
{
    return json_decode((string) base64_decode(strtr(explode('.', $place)[1], '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Something happens after the right was asked for and before the place is noted
 */
function whenTheRoomIsRead(Closure $do): void
{
    $media = test()->media;
    $mock = Mockery::mock(MediaServer::class);
    foreach (['rooms', 'makeRoom', 'endRoom', 'removePerson', 'signPlace'] as $call) {
        $mock->allows($call)->andReturnUsing($media->$call(...));
    }
    $isDone = false;
    $mock->allows('people')->andReturnUsing(function (string $room) use ($media, $do, &$isDone): array {
        if (! $isDone) {
            $isDone = true;
            $do();
        }

        return $media->people($room);
    });
    app()->instance(MediaServer::class, $mock);
}

/**
 * Does something at the moment when the media server client signs a place: after the first question about the right
 */
function whenAPlaceIsSigned(Closure $do): void
{
    $media = test()->media;
    $mock = Mockery::mock(MediaServer::class);
    foreach (['rooms', 'people', 'makeRoom', 'endRoom', 'removePerson'] as $call) {
        $mock->allows($call)->andReturnUsing($media->$call(...));
    }
    $mock->allows('signPlace')->andReturnUsing(function (MediaPlace $place) use ($media, $do): string {
        test()->signed = $media->signPlace($place);
        $do();

        return test()->signed;
    });
    app()->instance(MediaServer::class, $mock);
}

test('a place holds these claims and nothing else, the same for the owner and for a member', function () {
    $session = roomOpen();
    foreach (['owner', 'admin', 'moderator', 'host', 'member'] as $reader) {
        $answer = roomCall('POST', '/place', $reader)->assertCreated()->json('data');
        expect($answer)->toHaveKeys(['url', 'token', 'expires_at'])->toHaveCount(3)
            ->and($answer['url'])->toBe('wss://rooms.example.com')
            ->and($answer['expires_at'])->toBe('2026-11-10T09:02:00.000000Z')
            ->and(roomClaims($answer['token']))->toBe([
                'iss' => 'fake',
                'sub' => $this->c[$reader]->cuid,
                'nbf' => now()->getTimestamp(),
                'exp' => now()->getTimestamp() + 120,
                'video' => [
                    'roomJoin' => true,
                    'room' => $session->room_name,
                    'canPublish' => true,
                    'canPublishSources' => ['microphone'],
                    'canSubscribe' => true,
                    'canPublishData' => false,
                    'canUpdateOwnMetadata' => false,
                ],
            ]);
    }
});

test('two classes sign a place, and nobody else', function () {
    $callers = [];
    foreach (applicationPhpFiles(app_path()) as $file) {
        if (preg_match('/->signPlace\(/', (string) file_get_contents($file)) === 1) {
            $callers[] = basename($file);
        }
    }
    // The health check signs one for a room that does not exist
    expect($callers)->toEqualCanonicalizing(['RoomPlaces.php', 'MediaServerCheck.php']);
});

test('there is no place before the room opens, and none after it ended', function () {
    roomCall('POST', '/place', 'member')->assertUnprocessable()->assertJsonPath('message', RoomPlaces::NOT_OPEN_MESSAGE);
    roomOpen();
    $place = roomEnter('member');
    roomCall('POST', '/end', 'host')->assertNoContent();

    roomCall('POST', '/place', 'member')->assertUnprocessable();
    expect($this->media->join($place))->toBe(404);
});

test('a room holds as many people as the setting says, and keeps the last place for a person who runs it', function () {
    config()->set('rooms.max_people', 3);
    roomOpen();
    roomEnter('member');
    roomEnter('other');

    roomCall('POST', '/place', 'moderator')->assertUnprocessable()->assertJsonPath('message', '2 of 3 places are taken. The last place is for a person who runs the room.');
    // A second device of a person who is there takes no other place
    roomCall('POST', '/place', 'member')->assertCreated();
    roomEnter('host');
    roomCall('POST', '/place', 'moderator')->assertUnprocessable()->assertJsonPath('message', '3 of 3 places are taken.');
    roomCall('POST', '/place', 'owner')->assertUnprocessable();

    roomCall('DELETE', '/place', 'other')->assertNoContent();
    roomEnter('moderator');
    expect(roomPeople())->toBe(['host', 'member', 'moderator']);
});

test('a second person who asks at the same moment finds the place taken', function () {
    config()->set('rooms.max_people', 3);
    roomOpen();
    roomEnter('host');
    roomEnter('member');
    // Between the look at the room and the note of the first one, the other one gets the last place
    $second = null;
    whenTheRoomIsRead(function () use (&$second): void {
        $second = roomCall('POST', '/place', 'other')->status();
        $this->actingAs(User::query()->findOrFail($this->c['moderator']->id), 'web');
    });
    roomCall('POST', '/place', 'moderator')->assertUnprocessable()->assertJsonPath('message', '3 of 3 places are taken.');
    expect($second)->toBe(201);
});

test('a person leaves, and comes back with a new place', function () {
    roomCall('DELETE', '/place', 'member')->assertNoContent();
    roomOpen();
    roomCall('DELETE', '/place', 'member')->assertNoContent();
    $this->travel(2)->seconds();
    $place = roomEnter('member');

    roomCall('DELETE', '/place', 'member')->assertNoContent();
    expect(roomPeople())->toBe([])->and($this->media->join($place))->toBe(401);
    $this->travel(2)->seconds();
    roomEnter('member');
});

test('a person who loses the right while the place is signed gets none', function (Closure $lose) {
    $session = roomOpen();
    $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Members]);
    whenAPlaceIsSigned(fn () => $lose->call($this, $session));

    roomCall('POST', '/place', 'member')->assertNotFound();
})->with([
    'the membership' => [fn () => DB::table('community_members')->where('user_id', $this->c['member']->id)->delete()],
    'the event for the ones who said Yes' => [fn () => DB::table('events')->update(['location_visibility' => 'going'])],
    'the removal by the team' => [fn (RoomSession $session) => RoomSessionRemoval::query()->create(['room_session_id' => $session->id, 'user_id' => $this->c['member']->id, 'community_id' => $session->community_id])],
    'the event' => [fn () => DB::table('events')->delete()],
]);

test('a change of the session while the place is signed gives none, and the person asks again', function () {
    $session = roomOpen();
    whenAPlaceIsSigned(fn () => RoomSessions::renew($session));
    roomCall('POST', '/place', 'member')->assertConflict();

    whenAPlaceIsSigned(fn () => RoomSessions::end($session, KnowiiRoomEndReason::Host));
    roomCall('POST', '/place', 'member')->assertUnprocessable()->assertJsonPath('message', RoomPlaces::NOT_OPEN_MESSAGE);
    expect(Cache::get('rooms:note:'.$session->cuid))->toBeNull();
});

test('a sign-in that ends while the place is signed gives none, and the signed one opens nothing', function () {
    roomOpen();
    whenAPlaceIsSigned(fn () => LiveConnections::endSignInOf($this->c['member']));
    roomCall('POST', '/place', 'member')->assertConflict()->assertJsonPath('message', RoomPlaces::TRY_AGAIN_MESSAGE);
    expect($this->media->join($this->signed))->toBe(401);
});

test('a media server that lost the room gets a new one under another name, and no earlier place opens it', function () {
    $session = roomOpen();
    $before = roomEnter('member');
    $this->media->restart();

    $place = roomEnter('other');
    expect($session->refresh()->room_name)->not->toBe(roomClaims($before)['video']['room'])
        ->and(roomClaims($place)['video']['room'])->toBe($session->room_name)
        ->and($this->media->join($before))->toBe(404)
        ->and(roomPeople())->toBe(['other']);
    roomEnter('member');
    expect(roomPeople())->toBe(['member', 'other']);
});

test('two people who come back at the same moment after a restart are in one room (#1934)', function () {
    $session = roomOpen();
    foreach (['member', 'other'] as $person) {
        $this->media->join(roomCall('POST', '/place', $person, ['device' => 'phone'])->assertCreated()->json('data.token'));
    }
    $before = $session->refresh()->room_name;
    $this->media->restart();
    $this->travel(1)->seconds();

    // The first one read that the room is gone, and the second one is faster
    $media = $this->media;
    $second = null;
    $mock = Mockery::mock(MediaServer::class);
    foreach (['people', 'makeRoom', 'endRoom', 'removePerson', 'signPlace'] as $call) {
        $mock->allows($call)->andReturnUsing($media->$call(...));
    }
    $mock->allows('rooms')->andReturnUsing(function () use ($media, &$second): array {
        $rooms = $media->rooms();
        if ($second === null) {
            $second = '';
            $second = roomCall('POST', '/place', 'other', ['device' => 'phone', 'again' => true])->assertCreated()->json('data.token');
            $this->actingAs(User::query()->findOrFail($this->c['member']->id), 'web');
        }

        return $rooms;
    });
    app()->instance(MediaServer::class, $mock);
    $first = roomCall('POST', '/place', 'member', ['device' => 'phone', 'again' => true])->assertCreated()->json('data.token');

    expect($session->refresh()->room_name)->not->toBe($before)
        ->and($media->rooms())->toHaveCount(1)
        ->and($media->join($first))->toBe(101)
        ->and($media->join($second))->toBe(101);
    app()->instance(MediaServer::class, $media);
    expect(roomPeople())->toEqualCanonicalizing(['member', 'other']);
});

test('without an answer of the media server there is no place', function () {
    roomOpen();
    $this->media->fail(100);
    foreach (['POST', 'PATCH', 'DELETE'] as $method) {
        roomCall($method, '/place', 'member', ['camera' => true])->assertServiceUnavailable()->assertJsonPath('message', EventRoomApiController::NO_ANSWER_MESSAGE);
    }
});

test('no log line holds a place, or who came', function () {
    $lines = [];
    Log::listen(static function ($line) use (&$lines): void {
        $lines[] = $line->message.json_encode($line->context);
    });
    roomOpen();
    $place = roomEnter('member');
    roomCall('DELETE', '/place', 'member')->assertNoContent();
    roomEnter('other');
    roomCall('DELETE', '/people/'.$this->c['other']->cuid, 'host')->assertNoContent();

    $log = implode("\n", $lines);
    expect($log)->toContain('Room session opened')
        ->and(str_contains($log, $place))->toBeFalse()
        ->and(str_contains($log, $this->c['member']->cuid))->toBeFalse()
        ->and(str_contains($log, $this->c['other']->cuid))->toBeFalse();
});

test('a member asks for ten places a minute at most', function () {
    roomOpen();
    foreach (range(1, 10) as $time) {
        roomCall('POST', '/place', 'member')->assertCreated();
    }
    roomCall('POST', '/place', 'member')->assertTooManyRequests();
    roomCall('POST', '/place', 'other')->assertCreated();
});

test('the note keeps an account for twelve minutes after it was there', function () {
    $session = roomOpen();
    roomEnter('member');
    $this->travel(11)->minutes();
    RoomPlaces::check($session);
    $this->travel(11)->minutes();
    expect(RoomNote::read($session))->toHaveKey($this->c['member']->cuid);

    $this->media->leave($session->room_name, $this->c['member']->cuid);
    $this->travel(2)->minutes();
    expect(RoomNote::read($session))->toBe([])
        ->and(User::query()->whereKey($this->c['member']->id)->exists())->toBeTrue();
});

test('a place of before a sign-out ends, also when the person asks for a new one before the check runs', function () {
    $session = roomOpen();
    $used = roomEnter('member');
    $unused = roomCall('POST', '/place', 'other')->assertCreated()->json('data.token');
    $this->travel(5)->seconds();
    Queue::fake([CheckRoomPlaces::class]);
    LiveConnections::endSignInOf($this->c['member']);
    LiveConnections::endSignInOf($this->c['other']);
    $this->travel(1)->seconds();
    foreach (['member', 'other'] as $reader) {
        roomCall('POST', '/place', $reader)->assertConflict()->assertJsonPath('message', RoomPlaces::TRY_AGAIN_MESSAGE);
    }

    (new CheckRoomPlaces($session->cuid))->handle();
    expect(roomPeople())->toBe([])
        ->and($this->media->join($used))->toBe(401)
        ->and($this->media->join($unused))->toBe(401);
    // From here on, the person comes in where they are signed in
    $this->travel(2)->seconds();
    roomEnter('member');
    (new CheckRoomPlaces($session->cuid))->handle();
    expect(roomPeople())->toBe(['member']);
});

test('a place that was taken back opens no room: a connection that was on its way goes at once', function (int $wait) {
    $session = roomOpen();
    roomEnter('member');
    roomEnter('other');
    Queue::fake([CheckRoomPlaces::class]);
    Sleep::fake();
    $waits = [];
    Sleep::whenFakingSleep(function (CarbonInterval $pause) use (&$waits, $wait, $session): void {
        $waits[] = (int) $pause->totalMilliseconds;
        if (count($waits) === $wait) {
            $this->media->arrive($session->room_name, $this->c['member']->cuid);
            expect(roomPeople())->toContain('member');
        }
    });
    roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertSuccessful();
    expect($waits)->toBe([]);
    (new CheckRoomPlaces($session->cuid))->handle();

    expect($waits)->toBe([0, 50, 150])->and(roomPeople())->toBe(['other']);
    Queue::assertPushed(CheckRoomPlaces::class, static fn (CheckRoomPlaces $job): bool => $job->isSecondLook);
})->with(['before the first look' => 1, 'before the second look' => 2, 'before the last look' => 3]);

test('a person who may join again at the moment of the looks after a removal stays in the room', function () {
    $session = roomOpen();
    roomEnter('member');
    Queue::fake([CheckRoomPlaces::class]);
    Sleep::fake();
    $members = $this->c['community']->users();
    $members->detach($this->c['member']);
    $waits = 0;
    Sleep::whenFakingSleep(function () use (&$waits, $members): void {
        if (++$waits === 1) {
            expect(roomPeople())->toBe([]);
            $members->attach($this->c['member'], ['role' => 'member']);
            // A place of the second of the removal opens nothing
            $this->travel(2)->seconds();
            roomEnter('member');
        }
    });
    (new CheckRoomPlaces($session->cuid))->handle();

    expect($waits)->toBe(3)->and(roomPeople())->toBe(['member']);
});

test('a media server that gives no answer after a removal leaves the rest to the second look', function () {
    $session = roomOpen();
    roomEnter('member');
    Queue::fake([CheckRoomPlaces::class]);
    Sleep::fake();
    Sleep::whenFakingSleep(fn () => $this->media->fail());
    roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertSuccessful();
    (new CheckRoomPlaces($session->cuid))->withFakeQueueInteractions()->handle();

    Sleep::assertSleptTimes(1);
    Queue::assertPushed(CheckRoomPlaces::class, static fn (CheckRoomPlaces $job): bool => $job->isSecondLook);
});

test('a place that a program got ends with its token, also when the person took another place after it', function () {
    $session = roomOpen();
    $member = User::query()->findOrFail($this->c['member']->id);
    $token = $member->createToken('A program', ['rooms:join']);
    app('auth')->forgetGuards();
    $path = '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_PLACE, [ApiRoutes::PARAM_COMMUNITY => $this->event->community->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid]);
    $ofTheProgram = $this->withToken($token->plainTextToken)->postJson($path)->assertCreated()->json('data.token');
    $this->flushHeaders();
    roomCall('POST', '/place', 'member')->assertCreated();
    $this->travel(5)->seconds();

    $token->accessToken->delete();
    RoomPlaces::checkAll();
    expect($this->media->join($ofTheProgram))->toBe(401);
    // The browser takes a new one, and the token that is gone counts no more
    $this->travel(2)->seconds();
    roomEnter('member');
    RoomPlaces::check($session);
    expect(roomPeople())->toBe(['member']);
});

test('the end of a sign-in is noted also while the note is busy', function () {
    $session = roomOpen();
    roomEnter('member');
    $this->travel(5)->seconds();
    Sleep::fake(syncWithCarbon: true);
    Queue::fake([CheckRoomPlaces::class]);
    $lock = Cache::lock('rooms:note:'.$session->cuid.':lock', 60);
    expect($lock->get())->toBeTrue();
    LiveConnections::endSignInOf($this->c['member']);
    $lock->release();

    (new CheckRoomPlaces($session->cuid))->handle();
    expect(roomPeople())->toBe([]);
});

test('a refused place is no line of the log', function () {
    $lines = [];
    Log::listen(static function ($line) use (&$lines): void {
        $lines[] = $line->message;
    });
    roomCall('POST', '/place', 'member')->assertUnprocessable();
    config()->set('rooms.max_people', 2);
    $session = roomOpen();
    roomEnter('member');
    roomCall('POST', '/place', 'other')->assertUnprocessable();
    whenAPlaceIsSigned(fn () => RoomSessions::renew($session));
    roomCall('POST', '/place', 'host')->assertConflict();

    expect($lines)->toBe(['Room session opened', 'The room of a session was made again']);
});

test('a token that goes while its place is signed gives none', function () {
    roomOpen();
    $member = User::query()->findOrFail($this->c['member']->id);
    $token = $member->createToken('A program', ['rooms:join']);
    whenAPlaceIsSigned(fn () => $token->accessToken->delete());
    app('auth')->forgetGuards();
    $path = '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_PLACE, [ApiRoutes::PARAM_COMMUNITY => $this->event->community->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid]);

    $this->withToken($token->plainTextToken)->postJson($path)->assertNotFound();
});

test('a place ends when its token is older than the instance allows', function () {
    $session = roomOpen();
    $member = User::query()->findOrFail($this->c['member']->id);
    $token = $member->createToken('A program', ['rooms:join']);
    app('auth')->forgetGuards();
    $path = '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_PLACE, [ApiRoutes::PARAM_COMMUNITY => $this->event->community->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid]);
    $place = $this->withToken($token->plainTextToken)->postJson($path)->assertCreated()->json('data.token');
    expect($this->media->join($place))->toBe(101);

    config()->set('sanctum.expiration', 10);
    $this->travel(9)->minutes();
    RoomPlaces::check($session);
    expect(roomPeople())->toBe(['member']);
    $this->travel(2)->minutes();
    RoomPlaces::check($session);
    expect(roomPeople())->toBe([]);
});

test('no note stays of a session that ended while a place was asked for', function () {
    $session = roomOpen();
    whenTheRoomIsRead(fn () => RoomSessions::end($session, KnowiiRoomEndReason::Host));
    roomCall('POST', '/place', 'member')->assertUnprocessable();

    expect(RoomNote::read($session))->toBe([]);
});

test('a sign-in that ends just before the place is noted gives none', function () {
    roomOpen();
    whenTheRoomIsRead(fn () => LiveConnections::endSignInOf($this->c['member']));
    roomCall('POST', '/place', 'member')->assertConflict();
});

test('a new place of a person stays in the note when an earlier one is taken away', function () {
    $session = roomOpen();
    $cuid = $this->c['member']->cuid;
    roomCall('POST', '/place', 'member')->assertCreated();
    $before = RoomNote::read($session)[$cuid]['given'];
    $this->travel(5)->seconds();
    roomCall('POST', '/place', 'member')->assertCreated();
    $new = RoomNote::read($session)[$cuid]['given'];
    RoomNote::taken($session, [$cuid => $before]);

    expect($new)->toBeGreaterThan($before)
        ->and(RoomNote::read($session)[$cuid]['given'])->toBe($new);
});

test('a check without an answer keeps the note of the places for the next one', function () {
    $session = roomOpen();
    $place = roomCall('POST', '/place', 'member')->assertCreated()->json('data.token');
    $seen = RoomNote::read($session)[$this->c['member']->cuid]['seen'];
    $this->travel(11)->minutes();
    $this->media->fail(1);
    expect(fn () => RoomPlaces::check($session))->toThrow(MediaServerException::class);
    $this->travel(2)->minutes();

    expect(RoomNote::read($session))->toHaveKey($this->c['member']->cuid)
        ->and($seen)->toBeLessThan(RoomNote::read($session)[$this->c['member']->cuid]['seen'])
        ->and($place)->toBeString();
});

/**
 * A person got a place, and their connection broke off on the way in: the media server gives no answer about them
 */
function roomBreaksOff(RoomSession $session, string $reader): void
{
    roomEnter($reader);
    test()->media->breakOff($session->room_name, test()->c[$reader]->cuid);
    test()->media->giveNoAnswerAbout($session->room_name, test()->c[$reader]->cuid);
}

/**
 * Give the place back that this person got a moment ago
 */
function roomGivesBack(User|string|null $reader): TestResponse
{
    return roomCall('DELETE', '/place/unused', $reader, ['expires_at' => now()->addSeconds(MediaPlace::SECONDS)->toJSON()]);
}

test('one action gives a place back, and nobody else', function () {
    $callers = [];
    foreach (applicationPhpFiles(app_path()) as $file) {
        if (preg_match('/RoomPlaces::giveBack\(/', (string) file_get_contents($file)) === 1) {
            $callers[] = basename($file);
        }
    }

    expect($callers)->toEqualCanonicalizing(['JoinRoom.php']);
});

test('a place that is given back is free for others at once, and opens nothing any more (#1976)', function () {
    config()->set('rooms.max_people', 3);
    $session = roomOpen();
    roomEnter('host');
    roomEnter('other');
    $place = roomCall('POST', '/place', 'member')->assertCreated()->json('data.token');
    roomCall('POST', '/place', 'moderator')->assertUnprocessable()->assertJsonPath('message', '3 of 3 places are taken.');

    roomGivesBack('member')->assertNoContent();

    expect($this->media->join($place))->toBe(401)
        ->and(RoomNote::read($session)[$this->c['member']->cuid]['given'])->toBeNull();
    roomCall('POST', '/place', 'moderator')->assertCreated();
    // The person of before can come back when there is a place
    roomCall('DELETE', '/place', 'other')->assertNoContent();
    $this->travel(2)->seconds();
    roomEnter('member');
    expect(roomPeople())->toBe(['host', 'member']);
});

test('to give a place back takes nobody out of the room, on any device (#1976)', function () {
    $session = roomOpen();
    $first = roomEnter('member');
    // A second device at the door
    roomCall('POST', '/place', 'member')->assertCreated();
    $given = RoomNote::read($session)[$this->c['member']->cuid]['given'];

    roomGivesBack('member')->assertNoContent();

    expect(roomPeople())->toBe(['member'])
        ->and($this->media->calls)->not->toContain('removePerson')
        ->and(RoomNote::read($session)[$this->c['member']->cuid]['given'])->toBe($given)
        ->and($this->media->join($first))->toBe(101);
});

test('a newer place stays when the one of before is given back (#1976)', function () {
    $session = roomOpen();
    $before = roomCall('POST', '/place', 'member')->assertCreated()->json('data');
    $this->travel(1)->seconds();
    // Another device of the same person asks, and is on its way in
    $newer = roomCall('POST', '/place', 'member')->assertCreated()->json('data');
    $given = RoomNote::read($session)[$this->c['member']->cuid]['given'];
    $this->media->calls = [];

    roomCall('DELETE', '/place/unused', 'member', ['expires_at' => $before['expires_at']])->assertNoContent();

    expect($this->media->calls)->toBe([])
        ->and(RoomNote::read($session)[$this->c['member']->cuid]['given'])->toBe($given)
        ->and($this->media->join($newer['token']))->toBe(101);

    // The newer one goes back by its own name, and the one of before with it
    $this->media->leave($session->room_name, $this->c['member']->cuid);
    roomCall('DELETE', '/place/unused', 'member', ['expires_at' => $newer['expires_at']])->assertNoContent();
    expect($this->media->join($newer['token']))->toBe(401)
        ->and($this->media->join($before['token']))->toBe(401);
});

test('a place that goes back says which one it is (#1976)', function (array $input) {
    $session = roomOpen();
    roomCall('POST', '/place', 'member')->assertCreated();

    roomCall('DELETE', '/place/unused', 'member', $input)->assertBadRequest()->assertJsonValidationErrorFor('expires_at');

    expect(RoomNote::read($session)[$this->c['member']->cuid]['given'])->not->toBeNull();
})->with(['nothing' => [[]], 'no time' => [['expires_at' => 'soon enough']], 'a list' => [['expires_at' => ['x']]]]);

test('nothing is given back without a place, and the media server is not asked (#1976)', function () {
    roomGivesBack('member')->assertNoContent();
    roomOpen();
    $this->media->calls = [];
    roomGivesBack('member')->assertNoContent();
    roomCall('POST', '/place', 'member')->assertCreated();
    $this->travel(MediaPlace::OPENS_SECONDS)->seconds();
    $this->media->calls = [];
    roomGivesBack('member')->assertNoContent();
    expect($this->media->calls)->toBe([]);

    roomCall('POST', '/place', 'member')->assertCreated();
    roomGivesBack(User::factory()->withUserProfile()->create())->assertNotFound();
    $this->media->fail(1);
    roomGivesBack('member')->assertServiceUnavailable();
});

test('a person whose connection broke off on the way in holds a place for its time, and no longer (#1976)', function () {
    config()->set('rooms.max_people', 3);
    $session = roomOpen();
    roomEnter('host');
    roomEnter('other');
    roomBreaksOff($session, 'member');
    roomCall('POST', '/place', 'moderator')->assertUnprocessable();
    $this->travel(MediaPlace::OPENS_SECONDS)->seconds();
    RoomPlaces::check($session);

    expect(roomPeople())->toBe(['host', 'other']);
    roomCall('POST', '/place', 'moderator')->assertCreated();
});

test('a session ends when nobody is there but a person whose connection broke off (#1976)', function () {
    $session = roomOpen();
    roomBreaksOff($session, 'host');
    foreach (range(1, RoomSessions::EMPTY_MINUTES + 2) as $minute) {
        $this->travel(1)->minutes();
        $this->artisan('rooms:settle')->assertSuccessful();
    }

    expect($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::Empty);
});

test('no answer about one person keeps nobody else in the room, and nobody who may be there goes out (#1976)', function () {
    $session = roomOpen();
    foreach (['host', 'owner', 'other'] as $reader) {
        roomEnter($reader);
    }
    roomBreaksOff($session, 'member');
    $name = $session->room_name;
    foreach (['member', 'other'] as $reader) {
        RoomSessionRemoval::query()->create(['room_session_id' => $session->id, 'user_id' => $this->c[$reader]->id, 'community_id' => $this->event->community_id]);
    }

    expect(fn () => RoomPlaces::check($session))->toThrow(PersonWithoutAnswerException::class)
        ->and(roomPeople())->toBe(['host', 'member', 'owner'])
        ->and(RoomNote::read($session)[$this->c['member']->cuid]['given'])->not->toBeNull();

    // Not there any more, and asked for again as long as the place can open the room
    $this->travel(MediaPlace::OPENS_SECONDS - 10)->seconds();
    expect(roomPeople())->toBe(['host', 'owner'])
        ->and(fn () => RoomPlaces::check($session))->toThrow(PersonWithoutAnswerException::class)
        ->and(RoomNote::read($session)[$this->c['member']->cuid]['given'])->not->toBeNull();

    $this->travel(10)->seconds();
    $stay = RoomPlaces::check($session);
    expect($stay)->toHaveCount(2)
        ->and(roomPeople())->toBe(['host', 'owner'])
        ->and(RoomNote::read($session)[$this->c['member']->cuid]['given'])->toBeNull()
        ->and($session->refresh()->room_name)->toBe($name);
});

test('a person who is there and may not be is asked for again, however long the media server gives no answer (#1976)', function () {
    $session = roomOpen();
    roomEnter('host');
    roomEnter('member');
    RoomSessionRemoval::query()->create(['room_session_id' => $session->id, 'user_id' => $this->c['member']->id, 'community_id' => $this->event->community_id]);
    $media = $this->media;
    $mock = Mockery::mock(MediaServer::class);
    $mock->allows('people')->andReturnUsing($media->people(...));
    $mock->allows('removePerson')->andThrow(new MediaServerUnavailableException('no connection to ROOMS_API_URL'));
    app()->instance(MediaServer::class, $mock);
    foreach (range(1, 6) as $minute) {
        $this->travel(1)->minutes();
        expect(fn () => RoomPlaces::check($session))->toThrow(PersonWithoutAnswerException::class);
    }
    app()->instance(MediaServer::class, $media);
    RoomPlaces::check($session);

    expect(roomPeople())->toBe(['host']);
});

test('one run waits for three answers at most, and the people who are there come first (#1976)', function () {
    $session = roomOpen();
    foreach (['owner', 'admin', 'moderator', 'host'] as $reader) {
        roomBreaksOff($session, $reader);
    }
    // The four are on the way in for too long, and their places still open the room
    $this->travel(60)->seconds();
    roomEnter('member');
    foreach (['owner', 'admin', 'moderator', 'host', 'member'] as $reader) {
        RoomSessionRemoval::query()->create(['room_session_id' => $session->id, 'user_id' => $this->c[$reader]->id, 'community_id' => $this->event->community_id]);
    }
    $this->media->calls = [];

    expect(fn () => RoomPlaces::check($session))->toThrow(PersonWithoutAnswerException::class)
        ->and(roomPeople())->toBe([])
        ->and($this->media->calls)->toBe(['people', 'removePerson', 'removePerson', 'removePerson', 'removePerson', 'people']);
});

test('the people who are there the longest come first (#1976)', function () {
    $session = roomOpen();
    $late = ['owner', 'admin', 'moderator'];
    foreach ($late as $reader) {
        roomCall('POST', '/place', $reader)->assertCreated();
    }
    roomEnter('member');
    $this->travel(60)->seconds();
    foreach ($late as $reader) {
        roomBreaksOff($session, $reader);
    }
    foreach ([...$late, 'member'] as $reader) {
        RoomSessionRemoval::query()->create(['room_session_id' => $session->id, 'user_id' => $this->c[$reader]->id, 'community_id' => $this->event->community_id]);
    }

    expect(fn () => RoomPlaces::check($session))->toThrow(PersonWithoutAnswerException::class)
        ->and(roomPeople())->toBe(['admin', 'moderator', 'owner']);
});

test('the ones that a run left out are asked for in the next one (#1976)', function () {
    $session = roomOpen();
    $gone = ['owner', 'admin', 'moderator', 'other'];
    foreach ($gone as $reader) {
        roomBreaksOff($session, $reader);
        RoomSessionRemoval::query()->create(['room_session_id' => $session->id, 'user_id' => $this->c[$reader]->id, 'community_id' => $this->event->community_id]);
    }
    $this->travel(MediaPlace::OPENS_SECONDS)->seconds();
    $held = fn (): int => count(array_filter(array_column(RoomNote::read($session), 'given')));

    expect(fn () => RoomPlaces::check($session))->toThrow(PersonWithoutAnswerException::class)
        ->and($held())->toBe(1)
        ->and(RoomPlaces::check($session))->toBe([])
        ->and($held())->toBe(0);
});

test('the jobs ask nobody for some seconds after a run without an answer about a person (#1976)', function () {
    $session = roomOpen();
    roomBreaksOff($session, 'member');
    RoomSessionRemoval::query()->create(['room_session_id' => $session->id, 'user_id' => $this->c['member']->id, 'community_id' => $this->event->community_id]);
    new CheckRoomPlaces($session->cuid)->handle();

    expect(MediaServerPause::isOn())->toBeTrue();
});

test('only a person who may join gives a place back (#1976)', function () {
    $session = roomOpen();
    roomCall('POST', '/place', 'member')->assertCreated();
    RoomSessionRemoval::query()->create(['room_session_id' => $session->id, 'user_id' => $this->c['member']->id, 'community_id' => $this->event->community_id]);
    $this->media->calls = [];

    roomGivesBack('member')->assertNotFound();
    roomGivesBack(null)->assertUnauthorized();

    expect($this->media->calls)->toBe([])
        ->and(RoomNote::read($session)[$this->c['member']->cuid]['given'])->not->toBeNull();
});

test('no answer about a person in one session leaves the check of the other sessions as it is (#1976)', function () {
    config()->set('rooms.max_sessions', 2);
    $second = Event::factory()->inSpace($this->space)->hostedBy($this->c['owner'])->withRoom()->create(['starts_at' => now()->addMinutes(30), 'ends_at' => now()->addMinutes(90)]);
    $sessions = [roomOpen(), roomOpen($second)];
    roomBreaksOff($sessions[0], 'member');
    roomEnter('other', $second);
    foreach (['member', 'other'] as $index => $reader) {
        RoomSessionRemoval::query()->create(['room_session_id' => $sessions[$index]->id, 'user_id' => $this->c[$reader]->id, 'community_id' => $this->event->community_id]);
    }

    $this->artisan('rooms:settle')->assertSuccessful()->expectsOutputToContain('Live rooms open: 2');
    expect(roomPeople($second))->toBe([]);
});

/**
 * This device of the member asks for a place: by a press, or by itself after a lost connection
 */
function roomAsks(string $device, bool $isAgain = false, string $reader = 'member'): TestResponse
{
    return roomCall('POST', '/place', $reader, ['device' => $device, ...($isAgain ? ['again' => true] : [])]);
}

test('a device comes back by itself, and never in place of another one (#1934)', function () {
    $session = roomOpen();
    $this->media->join(roomAsks('phone')->assertCreated()->json('data.token'));
    // Its answers can get lost on the way: it asks again, as often as it needs to
    foreach (range(1, 3) as $time) {
        $this->travel(1)->seconds();
        $place = roomAsks('phone', true)->assertCreated()->json('data.token');
    }
    expect($this->media->join($place))->toBe(101);

    // A press on the laptop moves the person there
    $this->media->join(roomAsks('laptop')->assertCreated()->json('data.token'));
    $given = RoomNote::read($session)[$this->c['member']->cuid]['given'];
    $this->travel(1)->seconds();
    roomAsks('phone', true)->assertConflict()
        ->assertJsonPath('message', 'You went on with another device.')
        ->assertJsonPath('metadata', ['elsewhere' => true]);
    expect(RoomNote::read($session)[$this->c['member']->cuid]['given'])->toBe($given);
    roomAsks('laptop', true)->assertCreated();

    // Also when the person left there, and when the room was made again
    roomCall('DELETE', '/place', 'member')->assertNoContent();
    roomAsks('phone', true)->assertConflict();
    $this->media->restart();
    $this->travel(2)->seconds();
    roomAsks('phone', true)->assertConflict();
    roomAsks('laptop', true)->assertCreated();

    // A press always moves it. (Ten places a minute at most)
    $this->travel(1)->minutes();
    roomAsks('phone')->assertCreated();
    roomAsks('laptop', true)->assertConflict();
    // A device of another person says nothing about this one
    roomAsks('laptop', true, 'other')->assertCreated();
});

test('a device that asked and did not go in keeps no other one from coming back (#1934)', function (int $seconds) {
    roomOpen();
    $this->media->join(roomAsks('phone')->assertCreated()->json('data.token'));
    $this->travel(1)->seconds();
    $unused = roomAsks('laptop')->assertCreated()->json('data');
    $this->travel($seconds)->seconds();
    roomCall('DELETE', '/place/unused', 'member', ['expires_at' => $unused['expires_at']])->assertNoContent();
    roomAsks('phone', true)->assertCreated();
})->with(['at once' => [1], 'at the end of its time' => [MediaPlace::OPENS_SECONDS]]);

test('a device of before does not come back by itself after the sign-in ended there (#1934)', function () {
    $session = roomOpen();
    $this->media->join(roomAsks('phone')->assertCreated()->json('data.token'));
    $this->travel(1)->seconds();
    $this->media->join(roomAsks('laptop')->assertCreated()->json('data.token'));
    $this->travel(1)->seconds();
    RoomPlaces::endSignInOf($this->c['member']);
    RoomPlaces::check($session);
    $this->travel(2)->seconds();
    roomAsks('phone', true)->assertConflict()->assertJsonPath('metadata', ['elsewhere' => true]);
    roomAsks('laptop', true)->assertCreated();
});

test('a place of a program without a word counts as another device (#1934)', function () {
    roomOpen();
    roomAsks('phone')->assertCreated();
    roomCall('POST', '/place', 'member')->assertCreated();
    roomAsks('phone', true)->assertConflict();
});

test('a device that leaves takes nobody out on another one (#1934)', function () {
    $session = roomOpen();
    $this->media->join(roomAsks('phone')->assertCreated()->json('data.token'));
    $this->media->join(roomAsks('laptop')->assertCreated()->json('data.token'));
    $this->media->calls = [];
    roomCall('DELETE', '/place', 'member', ['device' => 'phone'])->assertNoContent();
    expect(roomPeople())->toBe(['member'])->and($this->media->calls)->not->toContain('removePerson');
    roomCall('DELETE', '/place', 'member', ['device' => 'laptop'])->assertNoContent();
    expect(roomPeople())->toBe([])->and(RoomNote::read($session)[$this->c['member']->cuid]['given'])->toBeNull();
});

test('a device has a short word, and needs it to come back (#1934)', function (string $method, array $input, string $field) {
    roomOpen();
    roomCall($method, '/place', 'member', $input)->assertBadRequest()->assertJsonValidationErrorFor($field);
    // Nobody without the right learns what is wrong, also a member who reads the event and may not join it
    roomCall($method, '/place', User::factory()->withUserProfile()->create(), $input)->assertNotFound();
    $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);
    roomCall($method, '/place', 'other', $input)->assertNotFound();
})->with([
    'no word' => ['POST', ['again' => true], 'device'],
    'too long' => ['POST', ['device' => str_repeat('x', Constants::ROOM_DEVICE_MAX_LENGTH + 1)], 'device'],
    'a list' => ['POST', ['device' => ['x']], 'device'],
    'no answer' => ['POST', ['device' => 'x', 'again' => 'maybe'], 'again'],
    'leave with a list' => ['DELETE', ['device' => ['x']], 'device'],
]);
