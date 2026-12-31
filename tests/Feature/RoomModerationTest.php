<?php

use App\Actions\Rooms\ModerateRoom;
use App\Constants;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiMediaSource;
use App\Enums\KnowiiRoomEndReason;
use App\Exceptions\RoomRemovedException;
use App\Models\RoomSession;
use App\Models\RoomSessionRemoval;
use App\Models\User;
use App\Support\Rooms\RoomRights;
use App\Support\Rooms\RoomSessions;
use Illuminate\Support\Facades\Gate;

/*
 * What the people who run or moderate a live room do to another person (#1931, ADR 0092): microphone and shared screen off, and the
 * removal until the session ends.
 */

beforeEach(fn () => roomsSetUp($this));

/**
 * What the person sends now, by the media server
 *
 * @return array<string, bool>
 */
function roomSends(string $person): array
{
    $entry = array_find(test()->media->people(RoomSession::query()->open()->sole()->room_name), static fn ($there): bool => $there->identity === test()->c[$person]->cuid);
    $sends = [];
    foreach ($entry->tracks as $track) {
        $sends[$track->source->value] = ! $track->isMuted;
    }

    return $sends;
}

test('the people who run the room and the moderators turn a microphone or a shared screen off, and nobody turns one on', function (string $reader) {
    $session = roomOpen();
    roomEnter('member');
    foreach (['camera', 'screen'] as $what) {
        roomCall('PATCH', '/place', 'member', [$what => true])->assertNoContent();
    }
    foreach (KnowiiMediaSource::cases() as $source) {
        $this->media->publish($session->room_name, $this->c['member']->cuid, $source);
    }
    $path = '/people/'.$this->c['member']->cuid;

    $answer = roomCall('PATCH', $path, $reader, ['microphone' => false])->assertOk();
    expect($answer->json('data.people.0'))->toMatchArray(['microphone' => false, 'camera' => true, 'screen' => true]);
    roomCall('PATCH', $path, $reader, ['screen' => false])->assertOk();
    expect(roomSends('member'))->toBe(['microphone' => false, 'camera' => true]);

    // A second time changes nothing, and asks nothing of the media server but who is there
    $this->media->calls = [];
    roomCall('PATCH', $path, $reader, ['microphone' => false, 'screen' => false])->assertOk();
    expect($this->media->calls)->not->toContain('mute')->not->toContain('allow');

    foreach ([['microphone' => true], ['screen' => true], ['microphone' => 'yes'], ['microphone' => false, 'screen' => true]] as $on) {
        roomCall('PATCH', $path, $reader, $on)->assertBadRequest()->assertJsonPath('errors.'.array_key_last($on), [ModerateRoom::ONLY_OFF_MESSAGE]);
    }
    roomCall('PATCH', $path, $reader)->assertBadRequest();
    roomCall('PATCH', $path, $reader, ['camera' => false])->assertBadRequest();
    expect(roomSends('member'))->toBe(['microphone' => false, 'camera' => true]);
})->with(['host', 'owner', 'admin', 'moderator']);

test('a person reads for a minute what the team turned off, and nobody else reads it (#1934)', function () {
    roomOpen();
    foreach (['member', 'other'] as $person) {
        roomEnter($person);
    }
    $reads = static fn (string $reader): array => roomCall('GET', '', $reader)->assertOk()->json('data.turned_off.*.what');
    $path = '/people/'.$this->c['member']->cuid;
    expect($reads('member'))->toBe([]);

    // Also when nothing comes from them at this moment: their connection can have broken off
    roomCall('PATCH', $path, 'host', ['microphone' => false])->assertOk()->assertJsonPath('data.turned_off', []);
    expect($reads('member'))->toBe(['microphone'])->and($reads('other'))->toBe([])->and($reads('host'))->toBe([]);
    // With the moment, and the last one counts
    $at = static fn (): string => roomCall('GET', '', 'member')->assertOk()->json('data.turned_off.0.at');
    $first = $at();
    expect($first)->toBe(now()->toJSON());
    $this->travel(10)->seconds();
    expect($at())->toBe($first);
    roomCall('PATCH', $path, 'host', ['microphone' => false])->assertOk();
    expect($at())->toBe(now()->toJSON())->not->toBe($first);
    $this->travel(30)->seconds();
    roomCall('PATCH', $path, 'host', ['screen' => false])->assertOk();
    expect($reads('member'))->toBe(['microphone', 'screen']);

    $this->travel(30)->seconds();
    expect($reads('member'))->toBe(['screen']);
    // The person asked again
    roomCall('PATCH', '/place', 'member', ['screen' => true])->assertNoContent();
    expect($reads('member'))->toBe([]);

    // Not from a person who may not do it, and not in the next session
    roomCall('PATCH', $path, 'other', ['microphone' => false])->assertForbidden();
    expect($reads('member'))->toBe([]);
    roomCall('PATCH', $path, 'host', ['microphone' => false])->assertOk();
    roomCall('POST', '/end', 'host')->assertNoContent();
    expect($reads('member'))->toBe([]);
    roomOpen();
    expect($reads('member'))->toBe([]);
});

test('a member turns nothing of another person off, and removes nobody', function () {
    roomOpen();
    roomEnter('other');
    foreach (['PATCH', 'DELETE'] as $method) {
        roomCall($method, '/people/'.$this->c['other']->cuid, 'member', ['microphone' => false])->assertForbidden();
        roomCall($method, '/people/'.$this->c['other']->cuid, 'outsider', ['microphone' => false])->assertNotFound();
    }
    expect(roomPeople())->toBe(['other']);
});

test('a moderator who may not be in the room does not act on it', function () {
    $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);
    roomOpen();
    roomEnter('owner');
    roomCall('PATCH', '/people/'.$this->c['owner']->cuid, 'moderator', ['microphone' => false])->assertNotFound();
});

test('a person who is not there gets the same answer whoever they are', function () {
    roomOpen();
    foreach ([$this->c['member']->cuid, $this->c['outsider']->cuid, $this->c['host']->cuid, 'nobody'] as $cuid) {
        roomCall('PATCH', '/people/'.$cuid, 'host', ['microphone' => false])->assertNotFound();
        roomCall('DELETE', '/people/'.$cuid, 'host')->assertNotFound();
    }
    expect(RoomSessionRemoval::query()->exists())->toBeFalse();
    roomCall('POST', '/end', 'host')->assertNoContent();
    roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertNotFound();
});

test('who removes whom', function (string $reader, string $person, int $status) {
    roomOpen();
    roomEnter($person);
    // The list says the same as the answer to the removal (#1934)
    roomCall('GET', '', $reader)->assertOk()->assertJsonPath('data.people.0.can_remove', $status === 204);
    roomCall('DELETE', '/people/'.$this->c[$person]->cuid, $reader)->assertStatus($status);

    expect(roomPeople())->toBe($status === 204 ? [] : [$person])->and(RoomSessionRemoval::query()->count())->toBe($status === 204 ? 1 : 0);
})->with([
    // A role below
    ['owner', 'admin', 204], ['owner', 'moderator', 204], ['admin', 'moderator', 204], ['admin', 'member', 204], ['moderator', 'member', 204],
    // The host is a member, and removes members
    ['host', 'member', 204], ['host', 'moderator', 403], ['host', 'admin', 403], ['host', 'owner', 403],
    // Only the owner and the admins remove the host of the event
    ['owner', 'host', 204], ['admin', 'host', 204], ['moderator', 'host', 403],
    // The same role, a role above, and oneself
    ['admin', 'owner', 403], ['moderator', 'admin', 403], ['host', 'host', 403], ['owner', 'owner', 403], ['moderator', 'moderator', 403],
]);

test('only a person who can moderate reads whom they can remove (#1934)', function () {
    roomOpen();
    roomEnter('member');
    roomEnter('admin');
    expect(roomCall('GET', '', 'moderator')->assertOk()->json('data.people.*.can_remove'))->toBe([true, false])
        ->and(roomCall('GET', '', 'other')->assertOk()->json('data.people.0'))->not->toHaveKey('can_remove');
});

test('a second moderator is nobody that a moderator removes', function () {
    $second = User::factory()->withUserProfile()->create();
    $this->c['community']->users()->attach($second, ['role' => KnowiiCommunityMemberRole::Moderator]);
    $this->c['second'] = $second;
    roomOpen();
    roomEnter('second');
    roomCall('DELETE', '/people/'.$second->cuid, 'moderator')->assertForbidden();
});

test('a removed person does not come back to this session, with an earlier place or a new one, on any device', function () {
    roomOpen();
    roomEnter('host');
    $first = roomEnter('member');
    $second = roomCall('POST', '/place', 'member')->assertCreated()->json('data.token');
    $this->travel(5)->seconds();

    roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertNoContent();
    expect(roomPeople())->toBe(['host'])
        ->and($this->media->join($first))->toBe(401)
        ->and($this->media->join($second))->toBe(401);
    foreach ([['GET', ''], ['POST', '/place'], ['PATCH', '/place'], ['DELETE', '/place']] as [$method, $path]) {
        roomCall($method, $path, 'member', ['camera' => false])->assertNotFound();
    }
    // A second removal of the same person: they are not there any more
    $this->travel(13)->minutes();
    roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertNotFound();
    // The page of the event itself stays as it is for them
    $url = '/api/v1/communities/'.$this->c['community']->cuid.'/spaces/'.$this->space->cuid.'/events/'.$this->event->cuid;
    app('auth')->forgetGuards();
    $this->actingAs(User::query()->findOrFail($this->c['member']->id))->getJson($url)->assertOk()->assertJsonPath('data.has_room', true);
});

test('a person who got a place and is not in the room yet is removed too, while the media server does not answer', function () {
    roomOpen();
    roomCall('POST', '/place', 'member')->assertCreated();
    $this->media->fail(1000);
    roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertNoContent();
    expect(RoomSessionRemoval::query()->count())->toBe(1);
    // The others are asked for at the media server
    roomCall('DELETE', '/people/'.$this->c['other']->cuid, 'host')->assertServiceUnavailable();
    roomCall('PATCH', '/people/'.$this->c['member']->cuid, 'host', ['microphone' => false])->assertServiceUnavailable();
});

test('a host is removed by the owner and the admins only, whatever the role of the host is', function (KnowiiCommunityMemberRole $role, array $answers) {
    $this->c['community']->users()->updateExistingPivot($this->c['host']->id, ['role' => $role]);
    roomOpen();
    roomEnter('host');
    foreach ($answers as $reader => $status) {
        roomCall('DELETE', '/people/'.$this->c['host']->cuid, $reader)->assertStatus($status);
    }
    expect(roomPeople())->toBe([]);
})->with([
    [KnowiiCommunityMemberRole::Member, ['moderator' => 403, 'admin' => 204]],
    [KnowiiCommunityMemberRole::Moderator, ['moderator' => 403, 'admin' => 204]],
    [KnowiiCommunityMemberRole::Admin, ['moderator' => 403, 'admin' => 403, 'owner' => 204]],
]);

test('a removed person who runs the room or moderates it gets a 404 on every address of it until the session ends', function (string $person, string $reader) {
    $session = roomOpen();
    roomEnter('member');
    roomEnter($person);
    roomCall('DELETE', '/people/'.$this->c[$person]->cuid, $reader)->assertNoContent();

    $member = '/people/'.$this->c['member']->cuid;
    foreach ([['GET', ''], ['POST', '/sessions'], ['POST', '/end'], ['POST', '/place'], ['PATCH', '/place'], ['DELETE', '/place'], ['PATCH', $member], ['DELETE', $member], ['DELETE', '/hands']] as [$method, $path]) {
        roomCall($method, $path, $person, ['microphone' => false, 'camera' => false])->assertNotFound()->assertJsonPath('message', RoomRemovedException::WORDS);
    }
    expect(roomPeople())->toBe(['member'])->and(RoomSession::query()->open()->sole()->id)->toBe($session->id);

    // The next session is open to them again
    roomCall('POST', '/end', 'owner')->assertNoContent();
    roomCall('GET', '', $person)->assertOk()->assertJsonPath('data.can_join', true)->assertJsonPath('data.can_run', $person !== 'moderator')->assertJsonPath('data.can_moderate', true);
    roomOpen();
    roomEnter($person);
})->with([['host', 'owner'], ['host', 'admin'], ['admin', 'owner'], ['moderator', 'admin']]);

test('a session whose host was removed ends like one without a person who runs it', function () {
    roomOpen();
    roomEnter('member');
    roomEnter('host');
    roomCall('DELETE', '/people/'.$this->c['host']->cuid, 'owner')->assertNoContent();
    foreach (range(1, 12) as $minute) {
        $this->travel(1)->minutes();
        $this->artisan('rooms:settle')->assertSuccessful();
    }
    expect(RoomSession::query()->sole()->end_reason)->toBe(KnowiiRoomEndReason::NoHost);
});

test('nobody is in the list of the people whom they can remove', function (string $person) {
    expect(RoomRights::removable($this->c[$person], $this->event, [$this->c[$person]->id]))->toBe([]);
})->with(['owner', 'admin', 'host', 'moderator', 'member']);

test('the policy itself gives a moderator no act on a room that they may not be in', function () {
    $may = function (): bool {
        $gate = Gate::forUser(User::query()->findOrFail($this->c['moderator']->id));
        $removes = $gate->allows('removeFromRoom', [$this->event->refresh(), $this->c['member']]);
        expect($gate->allows('moderateRoom', $this->event))->toBe($removes);

        return $removes;
    };
    expect($may())->toBeTrue();
    $session = roomOpen();
    RoomSessionRemoval::query()->create(['room_session_id' => $session->id, 'user_id' => $this->c['moderator']->id, 'community_id' => $session->community_id]);
    expect($may())->toBeFalse();

    RoomSessionRemoval::query()->delete();
    $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);
    expect($may())->toBeFalse();
});

test('a session that ends at the same moment keeps no removed person', function () {
    $session = roomOpen();
    roomEnter('member');
    Gate::before(function (User $user, string $ability) use ($session): null {
        if ($ability === 'removeFromRoom') {
            RoomSessions::end($session, KnowiiRoomEndReason::Host);
        }

        return null;
    });
    roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertNotFound();

    expect(RoomSessionRemoval::query()->count())->toBe(0);
});

test('a person who runs a room acts on the others a limited number of times a minute', function () {
    roomOpen();
    foreach (['PATCH', 'DELETE'] as $method) {
        $limit = roomCall($method, '/people/'.$this->c['other']->cuid, 'host', ['microphone' => false])->headers->get('X-RateLimit-Limit');
        expect($limit)->toBe((string) Constants::ROOM_PEOPLE_PER_MINUTE);
    }
});
