<?php

use App\ApiRoutes;
use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiRoomEndReason;
use App\Exceptions\MediaServerException;
use App\Http\Controllers\API\EventRoomApiController;
use App\Jobs\CheckRoomPlaces;
use App\Models\RoomSession;
use App\Models\RoomSessionRemoval;
use App\Models\User;
use App\Support\LiveConnections;
use App\Support\Rooms\MediaPlace;
use App\Support\Rooms\RoomNote;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomSessions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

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
                    'canPublishSources' => ['microphone', 'camera', 'screen_share', 'screen_share_audio'],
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

    roomCall('POST', '/place', 'moderator')->assertUnprocessable()->assertJsonPath('message', '2 of 3 people are in the room. The last place is for a person who runs it.');
    // A second device of a person who is there takes no other place
    roomCall('POST', '/place', 'member')->assertCreated();
    roomEnter('host');
    roomCall('POST', '/place', 'moderator')->assertUnprocessable()->assertJsonPath('message', '3 of 3 people are in the room.');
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
    roomCall('POST', '/place', 'moderator')->assertUnprocessable()->assertJsonPath('message', '3 of 3 people are in the room.');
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

test('without an answer of the media server there is no place', function () {
    roomOpen();
    $this->media->fail(100);
    foreach (['POST', 'DELETE'] as $method) {
        roomCall($method, '/place', 'member')->assertServiceUnavailable()->assertJsonPath('message', EventRoomApiController::NO_ANSWER_MESSAGE);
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
