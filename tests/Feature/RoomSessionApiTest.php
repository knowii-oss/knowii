<?php

use App\Constants;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Contracts\Events\SetsEventStates;
use App\Enums\KnowiiAccessReasonKind;
use App\Enums\KnowiiApiResponseCategory;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiMediaSource;
use App\Enums\KnowiiRoomEndReason;
use App\Enums\KnowiiSpaceVisibility;
use App\Events\Events\RoomEnded;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\RoomRemovedException;
use App\Http\Controllers\API\EventRoomApiController;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\AccessGroupMember;
use App\Models\Event as EventModel;
use App\Models\EventAnswer;
use App\Models\RoomSession;
use App\Models\RoomSessionRemoval;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\AccessReason;
use App\Support\Rooms\MediaPlace;
use App\Support\Rooms\RoomSessions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

/*
 * The session of a live room (#1931, ADR 0092): who opens it, who ends it, what the others read, and what a person who may not be
 * there never learns.
 */

beforeEach(fn () => roomsSetUp($this));

test('the host, the owner and the admins open the room, and a second one finds the open session', function (string $reader) {
    $room = roomCall('POST', '/sessions', $reader)->assertCreated()->json('data');
    $session = RoomSession::query()->sole();

    expect($room)->toMatchArray(['open' => true, 'opened_at' => '2026-11-10T09:00:00.000000Z', 'max_people' => 12, 'can_run' => true, 'can_moderate' => true, 'people' => []])
        ->and($session->opened_by_id)->toBe($this->c[$reader]->id)
        ->and($session->community_id)->toBe($this->event->community_id)
        ->and($session->room_name)->toMatch('/^[a-z0-9]{32}$/')
        ->and(array_column($this->media->rooms(), 'name'))->toBe([$session->room_name]);

    foreach (['host', 'owner', 'admin'] as $second) {
        roomCall('POST', '/sessions', $second)->assertOk()->assertJsonPath('data.opened_at', '2026-11-10T09:00:00.000000Z');
    }
    expect(RoomSession::query()->count())->toBe(1)->and($this->media->rooms())->toHaveCount(1);
})->with(['host', 'owner', 'admin']);

test('a person who can join the room does not run it, and everybody else gets the answer of an event that does not exist', function () {
    foreach (['member', 'moderator', 'other'] as $reader) {
        roomCall('POST', '/sessions', $reader)->assertForbidden();
        roomCall('POST', '/end', $reader)->assertForbidden();
    }
    roomCall('POST', '/sessions', 'outsider')->assertNotFound();
    roomCall('POST', '/sessions', null)->assertUnauthorized();

    expect(RoomSession::query()->exists())->toBeFalse()->and($this->media->calls)->toBe([]);
});

test('nobody without the right to join or to run learns that there is a room, open or not', function (Closure $without) {
    $routes = [['GET', ''], ['POST', '/sessions'], ['POST', '/end'], ['POST', '/place'], ['PATCH', '/place'], ['DELETE', '/place'], ['PATCH', '/people/'.$this->c['other']->cuid], ['DELETE', '/people/'.$this->c['other']->cuid], ['DELETE', '/hands']];
    $answers = [];
    foreach ([false, true] as $isOpen) {
        if ($isOpen) {
            $session = RoomSession::factory()->of($this->event)->create();
            $this->media->makeRoom($session->room_name, 12);
        }
        $reader = $without->call($this);
        $missing = clone $this->event;
        $missing->cuid = 'an-event-that-does-not-exist';
        foreach ($routes as [$method, $path]) {
            $answer = roomCall($method, $path, $reader, ['microphone' => false]);
            $expected = roomCall($method, $path, $reader, ['microphone' => false], $missing);
            expect($answer->status())->toBe(404, "{$method} {$path}")->and($answer->json())->toBe($expected->json());
            $answers[$method.$path][] = $answer->getContent();
        }
    }
    foreach ($answers as $route => $both) {
        expect($both[0])->toBe($both[1], $route);
    }
    expect(array_diff($this->media->calls, ['makeRoom']))->toBe([]);
})->with([
    'a member without the Yes that the event asks for' => [function () {
        $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);

        return 'member';
    }],
    'a cancelled event' => [function () {
        $this->event->update(['state' => KnowiiEventState::Cancelled]);

        return 'member';
    }],
    'the owner of a cancelled event' => [function () {
        $this->event->update(['state' => KnowiiEventState::Cancelled]);

        return 'owner';
    }],
    'a draft of another host' => [function () {
        $this->event->update(['state' => KnowiiEventState::Draft]);

        return 'member';
    }],
    'an event without a room' => [function () {
        $this->event->update(['has_room' => false]);

        return 'member';
    }],
]);

test('a person whom the team removed gets a 404 that says so, until the session ends, and nobody else reads it (#1934)', function () {
    $session = roomOpen();
    RoomSessionRemoval::query()->create(['room_session_id' => $session->id, 'user_id' => $this->c['member']->id, 'community_id' => $this->event->community_id]);
    foreach ([['GET', ''], ['POST', '/place'], ['DELETE', '/place']] as [$method, $path]) {
        roomCall($method, $path, 'member')->assertNotFound()->assertJsonPath('message', RoomRemovedException::WORDS)
            ->assertJsonPath('category', KnowiiApiResponseCategory::Business->value);
        roomCall($method, $path, 'other')->assertSuccessful();
        roomCall($method, $path, 'outsider')->assertNotFound()->assertJsonPath('message', 'Not found');
    }
    // A person who does not see the event any more reads what an outsider reads
    $answer = roomCall('GET', '', 'outsider')->json();
    $this->event->update(['state' => KnowiiEventState::Draft]);
    expect(roomCall('GET', '', 'member')->assertNotFound()->json())->toBe($answer);
    $this->event->update(['state' => KnowiiEventState::Published]);
    $this->c['community']->users()->detach($this->c['member']);
    expect(roomCall('GET', '', 'member')->assertNotFound()->json())->toBe($answer);
    $this->c['community']->users()->attach($this->c['member'], ['role' => KnowiiCommunityMemberRole::Member]);

    roomCall('POST', '/end', 'host')->assertNoContent();
    expect(RoomSessionRemoval::query()->exists())->toBeFalse();
    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data.open', false);
    roomOpen();
    roomCall('POST', '/place', 'member')->assertCreated();
});

test('the end of a room is heard once, by the people who may know of it, with the event alone', function () {
    roomOpen();
    Event::fake([RoomEnded::class]);
    roomCall('POST', '/end', 'host')->assertNoContent();
    roomCall('POST', '/end', 'host');

    $channel = "community.{$this->c['community']->cuid}.event.{$this->event->cuid}.room";
    $heard = Event::dispatched(RoomEnded::class)->flatten(1)->map(fn (RoomEnded $event): array => [$event->broadcastAs(), $event->broadcastWith(), array_map(strval(...), $event->broadcastOn()), $event->broadcastQueue()])->all();
    expect($heard)->toBe([['room.ended', ['event_cuid' => $this->event->cuid], ["private-{$channel}"], Constants::QUEUE_BROADCASTS]]);

    // Who may not join reads nothing about a room, here either: the place is for the people who said yes
    $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);
    $may = function (string $who) use (&$channel): int {
        return withCheckingBroadcaster(fn () => $this->actingAs($this->c[$who]->fresh())
            ->postJson('/broadcasting/auth', ['channel_name' => "private-{$channel}", 'socket_id' => '1234.'.$this->c[$who]->id]))->getStatusCode();
    };
    expect(array_map($may, ['host', 'owner', 'member', 'outsider']))->toBe([200, 200, 403, 403]);
    EventAnswer::factory()->to($this->event)->of($this->c['member'])->yes()->create();
    expect($may('member'))->toBe(200);

    // The address names the community of the event, and an access that ended ends here too
    $channel = 'community.'.communityWithMembers()['community']->cuid.".event.{$this->event->cuid}.room";
    expect($may('member'))->toBe(403);
    $channel = "community.{$this->c['community']->cuid}.event.{$this->event->cuid}.room";
    app(RemovesCommunityMembers::class)->remove($this->c['owner'], $this->c['community'], $this->c['member']->cuid);
    expect($may('member'))->toBe(403);
});

test('an end that did not happen is heard by nobody, and an instance without live rooms says nothing', function () {
    roomOpen();
    $heard = 0;
    Event::listen(RoomEnded::class, static function () use (&$heard): void {
        $heard++;
    });
    $ends = fn () => RoomSessions::end(RoomSession::query()->open()->sole(), KnowiiRoomEndReason::Host);
    try {
        DB::transaction(static function () use ($ends): void {
            $ends();
            throw new RuntimeException('The change after it failed');
        });
    } catch (RuntimeException) {
        // As an action whose last write fails
    }
    expect($heard)->toBe(0);
    $ends();
    expect($heard)->toBe(1)->and(RoomEnded::of($this->event)->broadcastWhen())->toBeTrue();

    config()->set('features.off', [KnowiiFeature::Rooms->value]);
    expect(RoomEnded::of($this->event)->broadcastWhen())->toBeFalse();
});

test('the room opens from an hour before the start until two hours after the end', function (string $now, int $status) {
    $this->travelTo(CarbonImmutable::parse($now));
    $answer = roomCall('POST', '/sessions', 'host');

    expect($answer->status())->toBe($status);
    if ($status === 422) {
        $answer->assertJsonPath('message', RoomSessions::OUTSIDE_THE_TIME_MESSAGE);
        expect(RoomSession::query()->exists())->toBeFalse()->and($this->media->calls)->toBe([]);
    }
    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data.opens_at', '2026-11-10T08:30:00.000000Z')->assertJsonPath('data.can_run', false);
    // It starts at 09:30 and ends at 10:30
})->with([['2026-11-10T08:29:59Z', 422], ['2026-11-10T08:30:00Z', 201], ['2026-11-10T12:30:00Z', 201], ['2026-11-10T12:30:01Z', 422]]);

test('the end is for everyone, says who ended it, and comes once', function (string $reader, KnowiiRoomEndReason $reason) {
    $session = roomOpen();
    roomEnter('member');

    roomCall('POST', '/end', $reader)->assertNoContent();
    expect($session->refresh()->end_reason)->toBe($reason)
        ->and($session->ended_at?->toIso8601String())->toBe('2026-11-10T09:00:00+00:00')
        ->and($this->media->rooms())->toBe([]);

    $this->travel(1)->minutes();
    roomCall('POST', '/end', 'owner')->assertNoContent();
    expect($session->refresh()->end_reason)->toBe($reason)->and($session->ended_at?->toIso8601String())->toBe('2026-11-10T09:00:00+00:00');
    // And the room opens again: another session
    expect(roomOpen()->room_name)->not->toBe($session->room_name);
})->with([['host', KnowiiRoomEndReason::Host], ['owner', KnowiiRoomEndReason::Team], ['admin', KnowiiRoomEndReason::Team]]);

test('the members who can join read who is there and what is on', function () {
    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data', [
        'open' => false, 'session' => null, 'opened_at' => null, 'opens_at' => '2026-11-10T08:30:00.000000Z', 'closes_at' => null, 'closes_because' => null, 'ended_at' => null, 'ended_because' => null, 'max_people' => 12,
        'can_join' => true, 'can_run' => false, 'can_moderate' => false, 'turned_off' => [], 'access_ends_at' => null, 'people' => [],
    ]);
    expect($this->media->calls)->toBe([]);

    $session = roomOpen();
    roomEnter('host');
    roomEnter('member');
    $this->media->publish($session->room_name, $this->c['member']->cuid, KnowiiMediaSource::Microphone);
    $this->media->allow(new MediaPlace($session->room_name, $this->c['member']->cuid, [KnowiiMediaSource::Microphone, KnowiiMediaSource::Screen]));
    $this->media->publish($session->room_name, $this->c['member']->cuid, KnowiiMediaSource::Screen);

    $room = roomCall('GET', '', 'moderator')->assertOk()->assertJsonPath('data.can_moderate', true)->json('data');
    expect($room['people'])->toHaveCount(2)
        ->and($room['people'][0])->toMatchArray(['runs_room' => true, 'microphone' => false, 'camera' => false, 'screen' => false])
        ->and($room['people'][0]['author']['cuid'])->toBe($this->c['host']->cuid)
        ->and($room['people'][1])->toMatchArray(['runs_room' => false, 'microphone' => true, 'camera' => false, 'screen' => true])
        ->and($room['people'][1]['author'])->toMatchArray(['name' => $this->c['member']->name, 'username' => $this->c['member']->username])
        // The name of the room at the media server is for nobody
        ->and(json_encode($room))->not->toContain($session->room_name);
});

test('a person reads when the last of their ways to the space ends, and nobody else reads it (#1934)', function (array $ways, ?string $end) {
    $groups = [];
    foreach (['first', 'second'] as $name) {
        $groups[$name] = AccessGroup::query()->create(['community_id' => $this->event->community_id, 'name' => $name]);
    }
    // One opens the space, and the other one the whole space group
    $this->space->update(['visibility' => KnowiiSpaceVisibility::Groups]);
    $this->space->accessGroups()->attach($groups['first']);
    $this->group->accessGroups()->attach($groups['second']);
    $groups['another space'] = AccessGroup::query()->create(['community_id' => $this->event->community_id, 'name' => 'third']);
    AccessGroupMemberships::give($groups['another space'], $this->c['member'], AccessReason::manual($this->c['owner']->id));
    // One reason of each kind in one group
    foreach ($ways as $at => [$group, $from, $until]) {
        AccessGroupGrant::query()->create([
            'community_id' => $this->event->community_id, 'access_group_id' => $groups[$group]->id, 'user_id' => $this->c['member']->id, 'kind' => [KnowiiAccessReasonKind::Manual, KnowiiAccessReasonKind::NewMember][$at],
            'starts_at' => CarbonImmutable::parse("2026-11-10T{$from}:00Z"), 'ends_at' => $until === null ? null : CarbonImmutable::parse("2026-11-10T{$until}:00Z"),
        ]);
        AccessGroupMember::query()->firstOrCreate(['access_group_id' => $groups[$group]->id, 'user_id' => $this->c['member']->id]);
    }

    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data.access_ends_at', $end === null ? null : "2026-11-10T{$end}:00.000000Z");
    // They read every space, also with a group that ends
    AccessGroupMemberships::give($groups['first'], $this->c['admin'], AccessReason::manual($this->c['owner']->id)->until(CarbonImmutable::parse('2026-11-10T10:00:00Z')));
    foreach (['owner', 'admin'] as $reader) {
        roomCall('GET', '', $reader)->assertOk()->assertJsonPath('data.access_ends_at', null);
    }
    $this->space->update(['visibility' => KnowiiSpaceVisibility::Members]);
    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data.access_ends_at', null);
})->with([
    'one way' => [[['first', '08:00', '10:00']], '10:00'],
    'without an end' => [[['first', '08:00', null]], null],
    'the later one of two groups' => [[['first', '08:00', '10:00'], ['second', '08:00', '11:00']], '11:00'],
    'the later one of two reasons' => [[['first', '08:00', '11:00'], ['first', '08:30', '10:00']], '11:00'],
    'one of two groups has no end' => [[['first', '08:00', '10:00'], ['second', '08:00', null]], null],
    'one goes on where the other one ends' => [[['first', '08:00', '10:00'], ['second', '10:00', '12:00']], '12:00'],
    'one that has no end goes on' => [[['first', '08:00', '10:00'], ['second', '09:30', null]], null],
    'one starts too late' => [[['first', '08:00', '10:00'], ['second', '10:01', '12:00']], '10:00'],
]);

test('a reason that ended, or one of somebody else, changes nothing about when the access of a person ends (#1934)', function () {
    $group = AccessGroup::query()->create(['community_id' => $this->event->community_id, 'name' => 'first']);
    $this->space->update(['visibility' => KnowiiSpaceVisibility::Groups]);
    $this->space->accessGroups()->attach($group);
    $from = CarbonImmutable::parse('2026-11-10T08:00:00Z');
    foreach ([['member', KnowiiAccessReasonKind::Manual, '10:00', null], ['member', KnowiiAccessReasonKind::NewMember, null, '08:30'], ['other', KnowiiAccessReasonKind::Manual, '11:00', null]] as [$who, $kind, $until, $ended]) {
        AccessGroupGrant::query()->create([
            'community_id' => $this->event->community_id, 'access_group_id' => $group->id, 'user_id' => $this->c[$who]->id, 'kind' => $kind, 'starts_at' => $from,
            'ends_at' => $until === null ? null : CarbonImmutable::parse("2026-11-10T{$until}:00Z"), 'ended_at' => $ended === null ? null : CarbonImmutable::parse("2026-11-10T{$ended}:00Z"),
        ]);
        AccessGroupMember::query()->firstOrCreate(['access_group_id' => $group->id, 'user_id' => $this->c[$who]->id]);
    }

    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data.access_ends_at', '2026-11-10T10:00:00.000000Z');
    roomCall('GET', '', 'other')->assertOk()->assertJsonPath('data.access_ends_at', '2026-11-10T11:00:00.000000Z');
});

test('while people are there and none of them can run the room, they read when it closes (#1933)', function () {
    $closes = static function (): array {
        $room = roomCall('GET', '', 'member')->assertOk()->json('data');

        return [$room['closes_at'], $room['closes_because']];
    };
    $session = roomOpen();
    // Nobody is there: an empty room ends sooner, and nobody waits in it
    expect($closes())->toBe([null, null]);
    roomEnter('member');
    expect($closes())->toBe(['2026-11-10T09:10:00.000000Z', 'no_host']);

    // The host is there: also before the row follows
    roomEnter('host');
    expect($session->refresh()->without_host_since)->not->toBeNull()->and($closes())->toBe([null, null]);
    $this->travel(2)->minutes();
    $this->artisan('rooms:settle')->assertSuccessful();

    $this->media->leave($session->room_name, $this->c['host']->cuid);
    $this->travel(1)->minutes();
    $this->artisan('rooms:settle')->assertSuccessful();
    expect($closes())->toBe(['2026-11-10T09:13:00.000000Z', 'no_host']);

    // The rooms are booked before that: this is what they read
    $this->travel(5)->minutes();
    config()->set('rooms.max_minutes', 30);
    DB::table('events')->update(['starts_at' => '2026-11-11 09:00:00', 'ends_at' => '2026-11-11 10:00:00']);
    DB::table('room_sessions')->update(['opened_at' => '2026-11-10 08:40:00']);
    expect($closes())->toBe(['2026-11-10T09:10:00.000000Z', 'too_long']);

    // Without an answer of the media server, nobody knows who is there
    $this->media->fail();
    expect($closes()[1])->toBe('too_long');
});

test('the time without a host asks nothing twice about the people who are there (#1933)', function () {
    $session = roomOpen();
    roomEnter('member');
    $queries = static function (): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        roomCall('GET', '', 'member')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $queries();
    $without = $queries();
    DB::table('room_sessions')->where('id', $session->id)->update(['without_host_since' => null]);
    expect($without)->toBe($queries());
});

test('the room says when and why its last session ended (#1933)', function () {
    $end = static fn (): array => array_values(Arr::only(roomCall('GET', '', 'member')->assertOk()->json('data'), ['ended_at', 'ended_because']));
    expect($end())->toBe([null, null]);
    foreach ([['host', 'host', '2026-11-10T09:01:00.000000Z'], ['owner', 'team', '2026-11-10T09:02:00.000000Z']] as [$person, $reason, $at]) {
        roomOpen();
        expect($end())->toBe([null, null]);
        $this->travel(1)->minutes();
        roomCall('POST', '/end', $person)->assertNoContent();
        expect($end())->toBe([$at, $reason]);
    }
});

test('people behind one address each read the room at their own pace (#1933)', function () {
    roomOpen();
    $left = static fn (string $person): string => (string) roomCall('GET', '', $person)->assertOk()->headers->get('X-RateLimit-Remaining');
    $first = $left('member');
    // A page that waits for the room asks each 10 seconds: many times under the limit
    expect($left('other'))->toBe($first)->and($left('host'))->toBe($first)
        ->and((int) $first)->toBeGreaterThan(5 * 60 / 10);
});

test('without an answer of the media server, the room reads without its people, and nothing opens', function () {
    $this->media->fail();
    roomCall('POST', '/sessions', 'host')->assertServiceUnavailable()->assertJsonPath('message', EventRoomApiController::NO_ANSWER_MESSAGE);
    expect(RoomSession::query()->exists())->toBeFalse();

    roomOpen();
    $this->media->fail();
    roomCall('GET', '', 'member')->assertOk()->assertJsonPath('data.open', true)->assertJsonPath('data.people', null);
    // Nobody waits for the media server to end a session: the row ends now, the room as soon as it answers
    $this->media->fail(100);
    roomCall('POST', '/end', 'host')->assertNoContent();
    expect(RoomSession::query()->open()->exists())->toBeFalse();
    $this->media->fail(0);
    $this->travel(2)->minutes();
    $this->artisan('rooms:settle')->assertSuccessful();
    expect($this->media->rooms())->toBe([]);
});

test('a token opens the room with its own ability only, and the reads need the one of the events', function () {
    $this->actingAs($this->c['host']);
    $try = function (array $abilities, string $method, string $path): int {
        app('auth')->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->c['host']->id), $abilities);
        $url = '/api/v1/communities/'.$this->c['community']->cuid.'/spaces/'.$this->space->cuid.'/events/'.$this->event->cuid.'/room';

        return $this->json($method, $url.$path)->status();
    };

    expect($try(['rooms:join', 'events:read', 'events:write'], 'POST', '/sessions'))->toBe(403)
        ->and($try(['rooms:run'], 'POST', '/sessions'))->toBe(201)
        ->and($try(['rooms:run', 'rooms:join'], 'GET', ''))->toBe(403)
        ->and($try(['events:read'], 'GET', ''))->toBe(200)
        // To run a room gives no place in it, and a place runs nothing
        ->and($try(['rooms:run', 'events:read'], 'POST', '/place'))->toBe(403)
        ->and($try(['rooms:join'], 'POST', '/place'))->toBe(201)
        ->and($try(['rooms:join'], 'POST', '/end'))->toBe(403);
});

test('the application tells nobody live about a room before its end, and then not the whole space: the channel of a space also reaches members who may not join', function () {
    $told = [];
    Event::listen('App\\Events\\*', static function (string $name) use (&$told): void {
        $told[] = $name;
    });
    $session = roomOpen();
    roomEnter('member');
    $this->media->publish($session->room_name, $this->c['member']->cuid, KnowiiMediaSource::Microphone);
    roomCall('PATCH', '/people/'.$this->c['member']->cuid, 'host', ['microphone' => false])->assertOk();
    roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertNoContent();
    roomCall('POST', '/end', 'host')->assertNoContent();

    expect($told)->toBe([RoomEnded::class])->and(DB::table('notifications')->count())->toBe(0);
    // The same ear hears a change of the event
    app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled']);
    expect($told)->toContain(SpaceContentChanged::class);
});

test('the note of a session goes with its end', function () {
    $session = roomOpen();
    roomEnter('member');
    expect(Cache::get('rooms:note:'.$session->cuid))->toHaveKey($this->c['member']->cuid);

    roomCall('POST', '/end', 'host')->assertNoContent();
    expect(Cache::get('rooms:note:'.$session->cuid))->toBeNull();
});

test('no answer about a room is stored by a browser', function () {
    roomOpen();
    foreach ([['GET', ''], ['POST', '/place']] as [$method, $path]) {
        expect(roomCall($method, $path, 'member')->assertSuccessful()->headers->get('Cache-Control'))->toContain('no-store');
    }
    expect(EventModel::query()->sole()->roomSessions()->count())->toBe(1);
});

test('each act on a room needs its own ability of a token', function (string $method, string $path, string $ability) {
    roomOpen();
    $url = '/api/v1/communities/'.$this->c['community']->cuid.'/spaces/'.$this->space->cuid.'/events/'.$this->event->cuid.'/room'.$path.($path === '/people/' ? $this->c['member']->cuid : '');
    $all = ['events:read', 'events:write', 'rooms:join', 'rooms:run'];
    $try = function (array $abilities) use ($method, $url): int {
        app('auth')->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->c['host']->id), $abilities);

        return $this->json($method, $url, ['microphone' => false])->status();
    };

    expect($try(array_values(array_diff($all, [$ability]))))->toBe(403)
        ->and($try([$ability]))->not->toBe(403);
})->with([
    'read' => ['GET', '', 'events:read'],
    'open' => ['POST', '/sessions', 'rooms:run'],
    'end' => ['POST', '/end', 'rooms:run'],
    'join' => ['POST', '/place', 'rooms:join'],
    'leave' => ['DELETE', '/place', 'rooms:join'],
    'give a place back' => ['DELETE', '/place/unused', 'rooms:join'],
    'turn off' => ['PATCH', '/people/', 'rooms:run'],
    'remove' => ['DELETE', '/people/', 'rooms:run'],
    'lower all hands' => ['DELETE', '/hands', 'rooms:run'],
    'open small groups' => ['POST', '/groups', 'rooms:run'],
    'close small groups' => ['DELETE', '/groups', 'rooms:run'],
]);
