<?php

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiMediaSource;
use App\Http\Controllers\API\EventRoomApiController;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\RoomSessionRemoval;
use App\Models\User;
use App\Support\Rooms\MediaPlace;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomSources;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;

/*
 * The cameras of a live room (#1933): at most ROOMS_MAX_CAMERAS in one session. The people who are there now are counted, so a camera
 * that goes off, a person who leaves and a connection that ends are free for somebody else, whatever the media server answered before.
 */

beforeEach(function () {
    roomsSetUp($this);
    config()->set('rooms.max_cameras', 2);
});

/**
 * This person asks for the right to send a camera, or gives it back
 */
function cameraCall(User|string $reader, bool $isOn = true): int
{
    return roomCall('PATCH', '/place', $reader, ['camera' => $isOn])->status();
}

/**
 * The camera of this person starts, as the page does it: the right, then the picture. The answer is whether the picture comes
 */
function cameraStarts(string $reader): bool
{
    return cameraCall($reader) === 204 && cameraSends($reader);
}

function cameraSends(string $reader): bool
{
    return test()->media->publish(RoomSession::query()->open()->sole()->room_name, test()->c[$reader]->cuid, KnowiiMediaSource::Camera);
}

function cameraStops(string $reader): void
{
    test()->media->unpublish(RoomSession::query()->open()->sole()->room_name, test()->c[$reader]->cuid, KnowiiMediaSource::Camera);
}

/**
 * Who can send a camera now, whether they do it or not
 *
 * @return list<string>
 */
function cameraRights(): array
{
    $names = [];
    foreach (test()->media->people(RoomSession::query()->open()->sole()->room_name) as $person) {
        if ($person->maySend(KnowiiMediaSource::Camera)) {
            $names[] = (string) array_find_key(test()->c, static fn ($account): bool => $account->cuid === $person->identity);
        }
    }
    sort($names);

    return $names;
}

/**
 * The room is open, and these people are in it
 */
function cameraRoom(string ...$people): RoomSession
{
    $session = roomOpen();
    foreach ($people as $person) {
        roomEnter($person);
    }

    return $session;
}

test('a place gives no camera, and our server gives it to a person who is there', function () {
    cameraRoom('member');
    expect(cameraSends('member'))->toBeFalse()
        ->and(cameraStarts('member'))->toBeTrue()
        ->and(cameraRights())->toBe(['member']);
    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data.people.0.camera', true);

    // What they send already goes on
    expect(cameraCall('member', false))->toBe(204)->and(cameraRights())->toBe([]);
    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data.people.0.camera', false);
    expect(cameraSends('member'))->toBeFalse();
});

test('the most cameras are on, and the next person reads it', function () {
    cameraRoom('host', 'member', 'other');
    expect(cameraStarts('host'))->toBeTrue()->and(cameraStarts('member'))->toBeTrue();

    roomCall('PATCH', '/place', 'other', ['camera' => true])->assertUnprocessable()
        ->assertJsonPath('message', '2 cameras are on, and that is the most. You can still speak and see the others.');
    expect(cameraRights())->toBe(['host', 'member'])
        // Again, for a person who has it: a page that lost the answer asks a second time
        ->and(cameraCall('member'))->toBe(204);

    config()->set('rooms.max_cameras', 1);
    roomCall('PATCH', '/place', 'other', ['camera' => true])->assertUnprocessable()
        ->assertJsonPath('message', '1 camera is on, and that is the most. You can still speak and see the others.');
});

test('a camera is free again for somebody else', function (Closure $end) {
    $session = cameraRoom('host', 'member', 'other');
    expect(cameraStarts('host'))->toBeTrue()->and(cameraStarts('member'))->toBeTrue()->and(cameraCall('other'))->toBe(422);
    // After the time in which a camera starts
    $this->travel(RoomSources::SECONDS_TO_START)->seconds();
    expect(cameraCall('other'))->toBe(422);

    $end->call($this, $session);
    expect(cameraStarts('other'))->toBeTrue()
        ->and(cameraRights())->toBe(['host', 'other']);
})->with([
    'the person turns it off' => [function () {
        cameraStops('member');
        expect(cameraCall('member', false))->toBe(204);
    }],
    'the page stops it, and its message never arrives' => [fn () => cameraStops('member')],
    'the media server does not answer when it goes off' => [function () {
        cameraStops('member');
        $this->media->fail(100);
        expect(cameraCall('member', false))->toBe(503);
        $this->media->fail(0);
    }],
    'the camera is muted' => [fn (RoomSession $session) => $this->media->mute($session->room_name, $this->c['member']->cuid, KnowiiMediaSource::Camera)],
    'the person leaves' => [fn () => roomCall('DELETE', '/place', 'member')->assertNoContent()],
    'the connection ends' => [fn (RoomSession $session) => $this->media->leave($session->room_name, $this->c['member']->cuid)],
    'the person leaves while the media server does not answer, and then the connection ends' => [function (RoomSession $session) {
        $this->media->fail(100);
        roomCall('DELETE', '/place', 'member')->assertServiceUnavailable();
        $this->media->fail(0);
        $this->media->leave($session->room_name, $this->c['member']->cuid);
    }],
    'the team removes the person' => [fn () => roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertNoContent()],
]);

test('a person who turns the camera off and never sent it frees it at once', function () {
    cameraRoom('host', 'member', 'other');
    expect(cameraStarts('host'))->toBeTrue()->and(cameraCall('member'))->toBe(204)
        ->and(cameraCall('other'))->toBe(422)
        ->and(cameraCall('member', false))->toBe(204)
        ->and(cameraCall('other'))->toBe(204);
});

test('a right counts while its camera starts, and a camera that never comes is free after that', function () {
    cameraRoom('host', 'member', 'other');
    expect(cameraStarts('host'))->toBeTrue()->and(cameraCall('member'))->toBe(204);

    $this->travel(RoomSources::SECONDS_TO_START - 1)->seconds();
    expect(cameraCall('other'))->toBe(422);
    $this->travel(1)->seconds();
    expect(cameraCall('other'))->toBe(204)
        // And the one who had it cannot use it later: there are never more rights than cameras
        ->and(cameraRights())->toBe(['host', 'other'])
        ->and(cameraSends('member'))->toBeFalse();
});

test('a call without an answer leaves no camera counted for ever', function (bool $arrived) {
    cameraRoom('host', 'member', 'other');
    expect(cameraStarts('host'))->toBeTrue();
    whenACameraIsAllowed(function (Closure $allow) use ($arrived): bool {
        if ($arrived) {
            $allow();
        }
        $this->media->fail();

        return $allow();
    });
    expect(cameraCall('member'))->toBe(503);
    app()->instance(MediaServer::class, $this->media);

    // It can have arrived: it counts as long as a right whose camera starts
    expect(cameraCall('other'))->toBe(422);
    $this->travel(RoomSources::SECONDS_TO_START)->seconds();
    expect(cameraStarts('other'))->toBeTrue()
        ->and(cameraRights())->toBe(['host', 'other']);
})->with(['the media server did it' => [true], 'the media server did not get it' => [false]]);

/**
 * Something happens in place of the next call that gives a camera
 *
 * @param  Closure(Closure(): bool): bool  $do  Gets the call itself
 */
function whenACameraIsAllowed(Closure $do): void
{
    $media = test()->media;
    $mock = Mockery::mock(MediaServer::class);
    foreach (['rooms', 'people', 'makeRoom', 'endRoom', 'removePerson', 'signPlace'] as $call) {
        $mock->allows($call)->andReturnUsing($media->$call(...));
    }
    $isDone = false;
    $mock->allows('allow')->andReturnUsing(function (MediaPlace $place) use ($media, $do, &$isDone): bool {
        if ($isDone) {
            return $media->allow($place);
        }
        $isDone = true;

        return $do(static fn (): bool => $media->allow($place));
    });
    app()->instance(MediaServer::class, $mock);
}

test('two people who ask for the last camera at the same moment never get it both', function () {
    Sleep::fake(syncWithCarbon: true);
    cameraRoom('host', 'member', 'other');
    expect(cameraStarts('host'))->toBeTrue();

    // The first one was counted, and the media server did not get the change yet: here comes the second one
    $second = null;
    whenACameraIsAllowed(function (Closure $allow) use (&$second): bool {
        $second = cameraCall('other');

        return $allow();
    });
    expect(cameraCall('member'))->toBe(204)
        ->and($second)->toBe(503)
        ->and(cameraRights())->toBe(['host', 'member'])
        ->and(cameraCall('other'))->toBe(422);
});

test('a member asks for thirty changes of the camera a minute at most', function () {
    cameraRoom('member', 'other');
    foreach (range(1, 30) as $time) {
        expect(cameraCall('member', $time % 2 === 1))->toBe(204);
    }
    expect(cameraCall('member'))->toBe(429)->and(cameraCall('other'))->toBe(204);
});

test('a person who leaves while they ask gets the answer of a person who is not there', function () {
    $session = cameraRoom('member', 'other');
    whenACameraIsAllowed(function (Closure $allow) use ($session): bool {
        $this->media->leave($session->room_name, $this->c['member']->cuid);

        return $allow();
    });
    expect(cameraCall('member'))->toBe(404);
});

test('a camera that never came is free at once when its person turns it off, also without an answer', function () {
    cameraRoom('host', 'member', 'other');
    expect(cameraStarts('host'))->toBeTrue()->and(cameraCall('member'))->toBe(204)->and(cameraCall('other'))->toBe(422);
    $this->media->fail(100);
    expect(cameraCall('member', false))->toBe(503);
    $this->media->fail(0);
    expect(cameraCall('other'))->toBe(204)->and(cameraRights())->toBe(['host', 'other']);
});

test('a person who leaves and comes back without a camera does not hold one', function () {
    config()->set('rooms.max_cameras', 1);
    cameraRoom('member', 'other');
    expect(cameraCall('member'))->toBe(204);
    roomCall('DELETE', '/place', 'member')->assertNoContent();
    $this->travel(2)->seconds();
    roomEnter('member');
    expect(cameraCall('other'))->toBe(204)->and(cameraRights())->toBe(['other']);
});

test('a person who leaves takes no right of the others with them', function () {
    cameraRoom('host', 'member', 'other', 'moderator');
    expect(cameraCall('host'))->toBe(204)->and(cameraCall('member'))->toBe(204);
    roomCall('DELETE', '/place', 'member')->assertNoContent();
    expect(cameraCall('other'))->toBe(204)
        ->and(cameraCall('moderator'))->toBe(422)
        ->and(cameraRights())->toBe(['host', 'other']);
});

test('a person leaves also while the cameras of the session are busy', function () {
    Sleep::fake(syncWithCarbon: true);
    $session = cameraRoom('member', 'other');
    expect(cameraCall('member'))->toBe(204);
    Cache::lock('rooms:sources:'.$session->cuid.':lock', 60)->get();
    roomCall('DELETE', '/place', 'member')->assertNoContent();
    expect($this->media->people($session->room_name))->toHaveCount(1);
});

test('a camera that is muted keeps its right while there is a free one', function () {
    config()->set('rooms.max_cameras', 3);
    $session = cameraRoom('host', 'member', 'other');
    expect(cameraStarts('host'))->toBeTrue()->and(cameraStarts('member'))->toBeTrue();
    foreach (['host', 'member'] as $person) {
        $this->media->mute($session->room_name, $this->c[$person]->cuid, KnowiiMediaSource::Camera);
    }
    $this->travel(RoomSources::SECONDS_TO_START)->seconds();
    expect(cameraCall('other'))->toBe(204)->and(cameraRights())->toBe(['host', 'member', 'other']);
});

test('a right that the check takes back does not count any more', function () {
    $session = cameraRoom('host', 'member', 'other');
    expect(cameraCall('host'))->toBe(204);
    $this->travel(1)->seconds();
    expect(cameraCall('member'))->toBe(204);
    config()->set('rooms.max_cameras', 1);
    RoomPlaces::check($session);
    expect(cameraRights())->toHaveCount(1);
    config()->set('rooms.max_cameras', 2);
    expect(cameraCall('other'))->toBe(204);
});

test('a session whose cameras are busy keeps no other session from its check', function () {
    Sleep::fake(syncWithCarbon: true);
    config()->set('rooms.max_sessions', 2);
    $first = cameraRoom('member', 'other', 'moderator');
    foreach (['member', 'other', 'moderator'] as $person) {
        cameraReturns($first, $person);
    }
    $event = Event::factory()->inSpace($this->space)->hostedBy($this->c['host'])->withRoom()->create(['starts_at' => now()->addMinutes(30), 'ends_at' => now()->addMinutes(90)]);
    $second = roomOpen($event);
    $gone = User::factory()->withUserProfile()->create();
    $this->media->join($this->media->signPlace(new MediaPlace($second->room_name, $gone->cuid, RoomPlaces::SOURCES)));

    Cache::lock('rooms:sources:'.$first->cuid.':lock', 60)->get();
    $this->artisan('rooms:settle')->assertSuccessful();
    expect($this->media->people($second->room_name))->toBe([])
        ->and($this->media->people($first->room_name))->toHaveCount(3);
});

test('a hidden participant has no camera of the room, and is nobody whose right is taken', function () {
    $session = cameraRoom('host', 'member');
    expect($this->media->join($this->media->signRecorder($session->room_name, 'recorder')))->toBe(101)
        ->and(cameraStarts('host'))->toBeTrue()
        ->and(cameraStarts('member'))->toBeTrue()
        ->and(cameraRights())->toBe(['host', 'member']);

    RoomSources::trim($session, $this->media->people($session->room_name));
    expect(cameraRights())->toBe(['host', 'member'])
        ->and(array_column($this->media->people($session->room_name), 'identity'))->toContain('recorder');
});

/**
 * This person comes back with a place that the media server renewed while they had a camera
 */
function cameraReturns(RoomSession $session, string $person): void
{
    expect(test()->media->join(test()->media->signPlace(new MediaPlace($session->room_name, test()->c[$person]->cuid, KnowiiMediaSource::cases()))))->toBe(101);
}

test('a person who comes back with the camera that somebody else got meanwhile does not keep it', function (bool $sends) {
    $session = cameraRoom('host', 'member', 'other');
    expect(cameraStarts('member'))->toBeTrue()->and(cameraStarts('host'))->toBeTrue();
    $this->media->leave($session->room_name, $this->c['member']->cuid);
    expect(cameraStarts('other'))->toBeTrue();
    $this->travel(RoomSources::SECONDS_TO_START)->seconds();

    cameraReturns($session, 'member');
    if ($sends) {
        cameraSends('member');
    }
    expect(cameraRights())->toBe(['host', 'member', 'other']);
    // The message of the media server that somebody came in starts this check
    RoomPlaces::check($session);
    expect(cameraRights())->toBe(['host', 'other'])->and(cameraCall('member'))->toBe(422);
})->with(['it sends' => [true], 'it does not send' => [false]]);

test('a person who does not send a camera loses the right before one who does', function () {
    config()->set('rooms.max_cameras', 3);
    $session = roomOpen();
    foreach (['host', 'member', 'other'] as $person) {
        $this->travel(1)->seconds();
        roomEnter($person);
        expect(cameraCall($person))->toBe(204);
    }
    $this->travel(RoomSources::SECONDS_TO_START)->seconds();
    config()->set('rooms.max_cameras', 2);
    cameraSends('member');
    cameraSends('other');
    RoomPlaces::check($session);
    expect(cameraRights())->toBe(['member', 'other']);

    // A right that was just given counts as a camera that sends
    cameraStops('member');
    expect(cameraCall('member', false))->toBe(204)->and(cameraCall('host'))->toBe(204);
    RoomPlaces::check($session);
    expect(cameraRights())->toBe(['host', 'other']);

    // Nothing to take: the check asks who is there one time
    $this->media->calls = [];
    RoomPlaces::check($session);
    expect($this->media->calls)->toBe(['people']);
});

test('only a person who is in the open room asks for a camera', function () {
    expect(cameraCall('member'))->toBe(404)
        // Nothing to turn off is no error
        ->and(cameraCall('member', false))->toBe(204);
    $session = cameraRoom('member');

    // They may join, and are not there
    expect(cameraCall('other'))->toBe(404)->and(cameraCall('other', false))->toBe(204);
    // Also when the most cameras are on, and then nobody loses a right for them
    config()->set('rooms.max_cameras', 1);
    expect(cameraCall('member'))->toBe(204)->and(cameraCall('other'))->toBe(404);
    $this->travel(RoomSources::SECONDS_TO_START)->seconds();
    expect(cameraCall('other'))->toBe(404)->and(cameraRights())->toBe(['member']);
    cameraCall('member', false);
    // They may not join: the answer of an event that does not exist, for both
    $stranger = User::factory()->withUserProfile()->create();
    RoomSessionRemoval::query()->create(['room_session_id' => $session->id, 'user_id' => $this->c['member']->id, 'community_id' => $session->community_id]);
    foreach ([$stranger, 'member'] as $nobody) {
        expect(cameraCall($nobody))->toBe(404)->and(cameraCall($nobody, false))->toBe(404);
        // The right comes before the fields
        roomCall('PATCH', '/place', $nobody)->assertNotFound();
    }
    roomCall('PATCH', '/place', null, ['camera' => true])->assertUnauthorized();
    expect(cameraRights())->toBe([]);
});

test('the camera is true or false', function () {
    cameraRoom('member');
    foreach ([[], ['camera' => 'yes'], ['foot' => true]] as $wrong) {
        expect(roomCall('PATCH', '/place', 'member', $wrong)->assertBadRequest()->json('errors'))->toHaveKey('camera');
    }
});

test('a token turns a camera on with the ability of a place only', function () {
    cameraRoom('member');
    $path = '/api/v1/communities/'.$this->c['community']->cuid.'/spaces/'.$this->space->cuid.'/events/'.$this->event->cuid.'/room/place';
    foreach ([[['rooms:join'], 204], [['rooms:run', 'events:read', 'events:write'], 403]] as [$abilities, $status]) {
        app('auth')->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->c['member']->id), $abilities);
        $this->patchJson($path, ['camera' => true])->assertStatus($status);
    }
});

test('without an answer of the media server, nobody gets a camera', function () {
    cameraRoom('member');
    $this->media->fail(100);
    roomCall('PATCH', '/place', 'member', ['camera' => true])->assertServiceUnavailable()->assertJsonPath('message', EventRoomApiController::NO_ANSWER_MESSAGE);
    $this->media->fail(0);
    expect(cameraRights())->toBe([]);
});

test('only a right that our server gave holds, whatever the place says', function () {
    $session = cameraRoom('host', 'member', 'other');
    expect(cameraStarts('member'))->toBeTrue()->and(cameraCall('member', false))->toBe(204);
    // There is a free camera all the time
    cameraReturns($session, 'member');
    cameraReturns($session, 'host');
    expect(cameraRights())->toBe(['host', 'member']);
    RoomPlaces::check($session);
    expect(cameraRights())->toBe([])
        ->and($this->media->people($session->room_name)[0]->sources)->toBe(RoomPlaces::SOURCES)
        ->and(cameraStarts('member'))->toBeTrue();
    // The right that they asked for stays, long after it was given
    foreach (range(1, 40) as $minute) {
        $this->travel(1)->minutes();
        RoomPlaces::check($session);
    }
    expect(cameraRights())->toBe(['member']);
});

test('no log line says who has a camera, and the memory of it goes with the person', function () {
    $lines = [];
    Log::listen(static function ($line) use (&$lines): void {
        $lines[] = $line->message.json_encode($line->context);
    });
    $session = cameraRoom('host', 'member', 'other');
    $lines = [];
    foreach (['host', 'member', 'other'] as $person) {
        cameraCall($person);
    }
    cameraCall('member', false);
    expect($lines)->toBe([])
        ->and(Cache::get('rooms:sources:'.$session->cuid))->toBe(['camera' => [$this->c['host']->cuid => now()->getTimestamp()]]);

    $this->travel(RoomSources::SECONDS_TO_START + 1)->seconds();
    RoomPlaces::check($session);
    expect(Cache::get('rooms:sources:'.$session->cuid))->not->toBeNull();
    $this->media->leave($session->room_name, $this->c['host']->cuid);
    RoomPlaces::check($session);
    expect(Cache::get('rooms:sources:'.$session->cuid))->toBeNull();

    // And with the session
    expect(cameraCall('other'))->toBe(204)->and(Cache::get('rooms:sources:'.$session->cuid))->not->toBeNull();
    roomCall('POST', '/end', 'host')->assertNoContent();
    expect(Cache::get('rooms:sources:'.$session->cuid))->toBeNull();
});
