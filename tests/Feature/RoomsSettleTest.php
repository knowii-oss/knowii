<?php

use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiRoomEndReason;
use App\Exceptions\MediaServerRejectedException;
use App\Jobs\CheckRoomPlaces;
use App\Jobs\EndRooms;
use App\Models\Event as EventModel;
use App\Models\RoomSession;
use App\Support\LiveConnections;
use App\Support\Rooms\MediaPlace;
use App\Support\Rooms\MediaServerPause;
use App\Support\Rooms\RoomNote;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomSessions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/*
 * `rooms:settle` and its job (#1931, ADR 0092 and 0093): the end of a session, a media server that does not answer, refuses or lost
 * its rooms, and a job or a message that never came.
 */

beforeEach(fn () => roomsSetUp($this));

function roomSettle(): string
{
    expect(Artisan::call('rooms:settle'))->toBe(0);

    return trim(Artisan::output());
}

test('an empty session ends after five minutes, and one where somebody is stays open', function () {
    $session = roomOpen();
    $this->travel(4)->minutes();
    expect(roomSettle())->toBe('Live rooms open: 1, ended: 0, rooms without a session: 0');
    roomEnter('host');
    roomSettle();
    expect($session->refresh()->empty_since)->toBeNull()->and($session->without_host_since)->toBeNull();

    $this->travel(100)->minutes();
    roomSettle();
    expect($session->refresh()->ended_at)->toBeNull();

    $this->media->leave($session->room_name, $this->c['host']->cuid);
    roomSettle();
    $this->travel(299)->seconds();
    roomSettle();
    expect($session->refresh()->ended_at)->toBeNull();
    $this->travel(1)->seconds();
    expect(roomSettle())->toBe('Live rooms open: 0, ended: 1, rooms without a session: 0')
        ->and($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::Empty)
        ->and($this->media->rooms())->toBe([]);
});

test('a session without a person who can run it ends after ten minutes, unless one comes back', function () {
    $session = roomOpen();
    roomEnter('host');
    roomEnter('member');
    roomSettle();
    $this->media->leave($session->room_name, $this->c['host']->cuid);
    roomSettle();
    $this->travel(9)->minutes();
    roomSettle();
    // An admin runs it too
    roomEnter('admin');
    roomSettle();
    expect($session->refresh()->without_host_since)->toBeNull();

    $this->media->leave($session->room_name, $this->c['admin']->cuid);
    roomSettle();
    $this->travel(599)->seconds();
    roomSettle();
    expect($session->refresh()->ended_at)->toBeNull();
    $this->travel(1)->seconds();
    roomSettle();
    expect($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::NoHost);
});

test('a session ends after the longest time, also while the media server does not answer', function () {
    // Longer than the slot of its event, which ends 100 minutes later
    config()->set('rooms.max_minutes', 120);
    $session = roomOpen();
    roomEnter('host');
    $this->travel(119)->minutes();
    roomSettle();
    expect($session->refresh()->ended_at)->toBeNull();

    $this->travel(1)->minutes();
    $this->media->fail(100);
    expect(roomSettle())->toStartWith('Live rooms: 0 not checked. The media server did not answer');
    expect($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::TooLong);
    // The room ends when the media server answers again
    $this->media->fail(0);
    expect(roomSettle())->toBe('Live rooms open: 0, ended: 0, rooms without a session: 1')->and($this->media->rooms())->toBe([]);
});

test('an access that ended without a word is found within a minute', function () {
    roomOpen();
    roomEnter('host');
    $place = roomEnter('member');
    $this->travel(5)->seconds();
    // By hand in the database: no code of the application runs
    DB::table('community_members')->where('user_id', $this->c['member']->id)->delete();
    expect(roomPeople())->toBe(['host', 'member']);

    roomSettle();
    expect(roomPeople())->toBe(['host'])->and($this->media->join($place))->toBe(401);
});

test('a media server that does not answer for a while: nobody is forgotten, and the person goes out when it does', function () {
    $session = roomOpen();
    roomEnter('host');
    $place = roomCall('POST', '/place', 'member')->assertCreated()->json('data.token');
    $this->media->fail(1000);
    app(RemovesCommunityMembers::class)->remove($this->c['owner'], $this->c['community'], $this->c['member']->cuid);
    // Longer than the note keeps an account
    foreach (range(1, 20) as $minute) {
        $this->travel(1)->minutes();
        expect(roomSettle())->toContain('1 not checked');
    }
    expect(RoomNote::read($session))->toHaveKeys([$this->c['member']->cuid]);

    $this->media->fail(0);
    roomSettle();
    // The place itself is long over too: the media server refuses it for both reasons
    expect($this->media->calls)->toContain('removePerson')->and($this->media->join($place))->toBe(401);
});

test('the job tries again after 1, 5 and 15 seconds, stops at the first call without an answer, and never fails', function () {
    $session = roomOpen();
    roomEnter('member');
    $errors = [];
    Log::listen(static function ($line) use (&$errors): void {
        if ($line->level === 'error') {
            $errors[] = [$line->message, $line->context];
        }
    });
    foreach ([1 => 1, 2 => 5, 3 => 15, 4 => null] as $attempt => $pause) {
        $this->travel(MediaServerPause::SECONDS + 1)->seconds();
        $this->media->fail(1);
        $this->media->calls = [];
        $job = (new CheckRoomPlaces($session->cuid))->withFakeQueueInteractions();
        $job->job->attempts = $attempt;
        $job->handle();

        expect($this->media->calls)->toBe(['people']);
        $pause === null ? $job->assertNotReleased() : $job->assertReleased($pause);
        $job->assertNotFailed();
    }
    // One line for the operator, with the session and nobody
    expect($errors)->toHaveCount(1)->and($errors[0][1])->toBe(['session' => $session->cuid]);
});

test('the end of a room is tried again too, and the next minute ends it', function () {
    $session = roomOpen();
    $this->media->fail(1);
    $job = (new EndRooms([$session->room_name]))->withFakeQueueInteractions();
    $job->handle();
    $job->assertReleased(1);

    RoomSession::query()->delete();
    // A room of the last minute can be of a session that opens now
    roomSettle();
    expect($this->media->rooms())->toHaveCount(1);
    $this->travel(61)->seconds();
    roomSettle();
    expect($this->media->rooms())->toBe([]);
});

test('a media server that started again: the people come back with a new place, and an earlier one opens nothing', function () {
    $session = roomOpen();
    roomEnter('host');
    $removed = roomEnter('member');
    roomSettle();
    $this->travel(5)->seconds();
    app(RemovesCommunityMembers::class)->remove($this->c['owner'], $this->c['community'], $this->c['member']->cuid);
    $before = $session->refresh()->room_name;

    // It forgets its rooms, and which places are worthless
    $this->media->restart();
    roomSettle();
    $after = $session->refresh()->room_name;
    expect($after)->not->toBe($before)
        ->and(array_column($this->media->rooms(), 'name'))->toBe([$after])
        ->and($session->empty_since)->not->toBeNull()
        ->and($this->media->join($removed))->toBe(404);

    roomEnter('host');
    roomSettle();
    expect(roomPeople())->toBe(['host'])->and($session->refresh()->empty_since)->toBeNull();
    // A second look makes no other room
    expect($session->room_name)->toBe($after);
});

test('a removal that the media server refuses for good: another room, for which nobody holds a place', function () {
    $session = roomOpen();
    roomEnter('host');
    $place = roomEnter('member');
    $before = $session->room_name;
    $this->media->reject('removePerson');
    $this->travel(5)->seconds();
    app(RemovesCommunityMembers::class)->remove($this->c['owner'], $this->c['community'], $this->c['member']->cuid);

    $after = $session->refresh()->room_name;
    expect($after)->not->toBe($before)
        ->and(array_column($this->media->rooms(), 'name'))->toBe([$after])
        ->and($this->media->join($place))->toBe(404);
    // The others come back, and the next minutes change nothing more
    roomEnter('host');
    roomSettle();
    roomSettle();
    expect($session->refresh()->room_name)->toBe($after)->and(roomPeople())->toBe(['host']);
});

test('a room that the media server refuses to end is one line of the log, and is left alone for a day', function () {
    $this->media->makeRoom('nobody-knows-it', 12);
    $this->travel(2)->minutes();
    $this->media->reject('endRoom');
    Log::spy();
    roomSettle();
    roomSettle();
    Log::shouldHaveReceived('error')->once();
    expect(array_count_values($this->media->calls)['endRoom'])->toBe(1);

    $this->media->reject();
    $this->travel(25)->hours();
    roomSettle();
    expect($this->media->rooms())->toBe([]);
});

test('the operator switches the rooms off: the open sessions end, also without a media server', function (Closure $off, bool $isAsked) {
    $session = roomOpen();
    roomEnter('member');
    $off();
    $this->media->calls = [];
    roomSettle();

    expect($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::Off)
        ->and($this->media->calls !== [])->toBe($isAsked);
    if ($isAsked) {
        expect($this->media->rooms())->toBe([]);
    }
})->with([
    'the switch' => [fn () => config()->set('features.off', ['rooms']), true],
    'no settings any more' => [fn () => config()->set('rooms.url'), false],
]);

test('an instance without live rooms pays three short queries a minute, and calls nobody', function () {
    config()->set('rooms.url');
    DB::enableQueryLog();
    roomSettle();
    // The open sessions, whether a recording is there, and whether somebody waits for an answer about a replay
    expect(DB::getQueryLog())->toHaveCount(3)->and($this->media->calls)->toBe([]);
});

test('a second run, a job and a run at the same moment give the rows of one', function () {
    $session = roomOpen();
    roomEnter('host');
    roomEnter('member');
    roomSettle();
    $row = $session->refresh()->getAttributes();
    foreach (range(1, 3) as $time) {
        roomSettle();
        CheckRoomPlaces::dispatch($session->cuid);
    }
    expect($session->refresh()->getAttributes())->toBe($row);

    // Two ends with two reasons: the first one stays
    RoomSessions::end($session, KnowiiRoomEndReason::Host);
    RoomSessions::end($session, KnowiiRoomEndReason::Empty);
    RoomSessions::settle($session);
    expect($session->refresh()->end_reason)->toBe(KnowiiRoomEndReason::Host);

    // Two runs make a lost room again: one name wins, and both use it
    $second = roomOpen();
    $stale = RoomSession::query()->findOrFail($second->id);
    $this->media->restart();
    $names = [RoomSessions::renew($second)->room_name, RoomSessions::renew($stale)->room_name];
    expect($names[0])->toBe($names[1])->and(array_column($this->media->rooms(), 'name'))->toBe([$names[0]]);
});

test('five changes of access that wait are one job for each open session, whatever the size of the community', function () {
    config()->set('rooms.max_sessions', 2);
    roomOpen();
    $other = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->withRoom()->create(['starts_at' => now(), 'ends_at' => now()->addHour()]);
    roomOpen($other);
    Queue::fake();
    foreach (range(1, 5) as $time) {
        RoomPlaces::checkAll();
    }
    Queue::assertPushed(CheckRoomPlaces::class, 2);
    Queue::assertPushedOn('broadcasts', CheckRoomPlaces::class);

    // The lock of a job that never ran ends by itself
    $this->travel(61)->seconds();
    RoomPlaces::checkAll();
    Queue::assertPushed(CheckRoomPlaces::class, 4);
});

test('a recorder that no recording knows is taken out, as everybody without an account', function () {
    $session = roomOpen();
    roomEnter('host');
    expect($this->media->join($this->media->signRecorder($session->room_name, 'a-recorder')))->toBe(101)
        ->and($this->media->people($session->room_name))->toHaveCount(2);

    roomSettle();
    expect(roomPeople())->toBe(['host']);
});

test('nobody is taken out twice for one loss, and a second look comes once', function () {
    $session = roomOpen();
    roomEnter('host');
    roomEnter('member');
    $this->travel(5)->seconds();
    $this->media->calls = [];
    app(RemovesCommunityMembers::class)->remove($this->c['owner'], $this->c['community'], $this->c['member']->cuid);
    // The check, and one more look
    expect($this->media->calls)->toBe(['people', 'removePerson', 'people', 'people', 'people', 'people']);

    foreach (range(1, 5) as $minute) {
        $this->travel(1)->minutes();
        roomSettle();
    }
    expect(array_count_values($this->media->calls)['removePerson'])->toBe(1);
    expect(Cache::get('rooms:note:'.$session->cuid))->toHaveKey($this->c['host']->cuid);
});

test('a person who had a place and was not there yet is looked for once more after the removal', function () {
    roomOpen();
    roomCall('POST', '/place', 'member')->assertCreated();
    $this->travel(5)->seconds();
    $this->media->calls = [];
    app(RemovesCommunityMembers::class)->remove($this->c['owner'], $this->c['community'], $this->c['member']->cuid);
    expect($this->media->calls)->toBe(['people', 'removePerson', 'people', 'people', 'people', 'people']);
});

test('an identity that is no account is taken out', function () {
    $session = roomOpen();
    $place = $this->media->signPlace(new MediaPlace($session->room_name, 'nobody', []));
    $this->media->join($place);
    roomSettle();
    expect($this->media->people($session->room_name))->toBe([]);
});

test('the media server refuses to make the room for good: the person reads that the rooms do not answer, and no session stays', function () {
    $this->media->reject('makeRoom');
    roomCall('POST', '/sessions', 'host')->assertServiceUnavailable();
    expect(RoomSession::query()->exists())->toBeFalse()
        ->and(fn () => $this->media->makeRoom('a', 1))->toThrow(MediaServerRejectedException::class);
});

test('after a call without an answer, the jobs ask nobody for some seconds: their worker sends the live updates too', function () {
    $session = roomOpen();
    roomEnter('member');
    $run = function (CheckRoomPlaces|EndRooms $job): CheckRoomPlaces|EndRooms {
        $job->withFakeQueueInteractions()->handle();

        return $job;
    };
    $this->media->fail(1);
    $this->media->calls = [];
    $run(new CheckRoomPlaces($session->cuid))->assertReleased(1);
    $run(new CheckRoomPlaces($session->cuid))->assertReleased(1);
    $run(new EndRooms([$session->room_name]))->assertReleased(1);
    expect($this->media->calls)->toBe(['people']);

    // A person who asks and the command of each minute do not wait for the pause
    roomEnter('host');
    roomSettle();
    expect(roomPeople())->toBe(['host', 'member']);
    $this->travel(MediaServerPause::SECONDS + 1)->seconds();
    $run(new EndRooms([$session->room_name]))->assertNotReleased();
    expect($this->media->rooms())->toBe([]);
});

test('a refusal of the media server for one session does not stop the look at the others', function () {
    config()->set('rooms.max_sessions', 2);
    $refused = roomOpen();
    $event = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->withRoom()->create(['starts_at' => now(), 'ends_at' => now()->addHour()]);
    $next = roomOpen($event);
    $next->update(['empty_since' => null]);
    $mock = Mockery::mock(MediaServer::class);
    $mock->allows('rooms')->andReturn([]);
    $mock->allows('makeRoom');
    $mock->allows('people')->with($refused->room_name)->andThrow(new MediaServerRejectedException);
    $mock->expects('people')->with($next->room_name)->andReturn([]);
    app()->instance(MediaServer::class, $mock);
    roomSettle();

    expect($next->refresh()->empty_since)->not->toBeNull();
});

test('a second look asks for no third one', function () {
    $session = roomOpen();
    foreach ([false, true] as $isSecondLook) {
        roomEnter('member');
        $this->travel(5)->seconds();
        Queue::fake([CheckRoomPlaces::class]);
        LiveConnections::endSignInOf($this->c['member']);
        Queue::fake([CheckRoomPlaces::class]);
        (new CheckRoomPlaces($session->cuid, $isSecondLook))->handle();
        Queue::assertPushed(CheckRoomPlaces::class, $isSecondLook ? 0 : 1);
        $this->travel(65)->seconds();
    }
});
