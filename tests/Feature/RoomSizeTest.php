<?php

use App\ApiRoutes;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiEventState;
use App\Models\Event as EventModel;
use App\Models\EventAnswer;
use App\Models\RoomSession;
use App\Models\RoomSessionRemoval;
use App\Models\User;
use App\Support\Rooms\MediaPlace;
use App\Support\Rooms\RoomNote;
use App\Support\Rooms\RoomSize;
use App\Support\Rooms\RoomsSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * The size of a live room (#1932, ADR 0092): the answers never take more places than the room has, a member who said Yes gets in, and
 * one place is for a person who runs it. A room of the instance holds 12 people. The clock and the people are the ones of roomsSetUp().
 */

beforeEach(fn () => roomsSetUp($this));

/**
 * The event is for the members who said Yes
 */
function sizeForYes(array $state = []): void
{
    test()->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going, ...$state]);
}

/**
 * New members who said Yes
 *
 * @return list<User>
 */
function sizeSaidYes(int $count, ?EventModel $event = null): array
{
    $event ??= test()->event;

    return array_map(static function () use ($event): User {
        $member = User::factory()->withUserProfile()->create();
        $event->community->users()->attach($member, ['role' => KnowiiCommunityMemberRole::Member]);
        EventAnswer::factory()->create(['event_id' => $event->id, 'community_id' => $event->community_id, 'user_id' => $member->id, 'answer' => KnowiiEventAnswer::Yes]);

        return $member;
    }, $count === 0 ? [] : range(1, $count));
}

/**
 * A call of the event: `''` or `/answer`
 *
 * @param  array<string, bool|int|string|null>  $input
 */
function sizeCall(string $method, string $path, User|string $reader, array $input = []): TestResponse
{
    app('auth')->forgetGuards();
    test()->actingAs(User::query()->findOrFail($reader instanceof User ? $reader->id : test()->c[$reader]->id), 'web');
    $of = [ApiRoutes::PARAM_COMMUNITY => test()->c['community']->cuid, ApiRoutes::PARAM_SPACE => test()->space->cuid];

    return test()->json($method, ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, $of).($path === 'new' ? '' : '/'.test()->event->cuid.$path), $input);
}

const SIZE_CAPACITY_MESSAGE = 'A live room holds 12 people: the host and 11 more. Choose 11 places or fewer.';

test('the limit of the answers follows the room, in one event and in a list', function (string $audience, ?int $capacity, ?int $limit, ?int $left) {
    $this->event->update(['location_visibility' => $audience, 'capacity' => $capacity]);
    sizeSaidYes(3);

    foreach (['', '?'] as $isList) {
        $read = fn (string $reader): array => $isList === ''
            ? sizeCall('GET', '', $reader)->assertOk()->json('data')
            : collect($this->actingAs($this->c[$reader])->getJson(ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENTS, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid]))->assertOk()->json('data'))->sole('cuid', $this->event->cuid);
        expect([$read('host')['capacity'], $read('host')['places_left'], $read('member')['capacity'], $read('member')['places_left']])->toBe([$limit, $left, null, $left]);
    }
})->with([
    'every member' => ['members', null, null, null],
    'every member, five places' => ['members', 5, 5, 2],
    'every member, more than the room' => ['members', 40, 11, 8],
    'the ones who said Yes' => ['going', null, 11, 8],
    'the ones who said Yes, five places' => ['going', 5, 5, 2],
    'the ones who said Yes, more than the room' => ['going', 40, 11, 8],
]);

test('without a live room the limit is the one of the host', function (Closure $without) {
    sizeForYes(['capacity' => 40]);
    $without($this->event);
    expect(EventModel::query()->findOrFail($this->event->id)->placesLimit())->toBe(40);
})->with([
    'a meeting address' => [fn (EventModel $event) => $event->update(['has_room' => false])],
    'an instance without live rooms' => [fn (EventModel $event) => config()->set('features.off', ['rooms'])],
]);

test('the last Yes is the last place, and the refusal says the way on', function (bool $hasReplay, string $message) {
    sizeForYes(['replay_expected' => $hasReplay]);
    sizeSaidYes(10);

    sizeCall('PUT', '/answer', 'member', ['answer' => 'yes'])->assertOk();
    sizeCall('PUT', '/answer', 'other', ['answer' => 'yes'])->assertUnprocessable()->assertJsonPath('message', $message);
    // The same answer again, and a place that is free again
    sizeCall('PUT', '/answer', 'member', ['answer' => 'yes'])->assertOk();
    sizeCall('DELETE', '/answer', 'member')->assertNoContent();
    sizeCall('PUT', '/answer', 'other', ['answer' => 'yes'])->assertOk();
})->with([
    'no replay' => [false, 'This event is full. A place is free again when somebody takes their Yes back.'],
    'a replay' => [true, 'This event is full. A place is free again when somebody takes their Yes back. You can answer Replay only.'],
]);

test('eleven members who said Yes and one person who runs the room get in, in each order', function (int $before, string $runner) {
    config()->set('rooms.max_people', 4);
    sizeForYes();
    $members = sizeSaidYes(3);
    $session = roomOpen();
    foreach (array_slice($members, 0, $before) as $member) {
        roomEnter($member);
    }
    roomEnter($runner);
    // The next one who runs the room without a Yes finds the places of the others kept
    foreach (array_diff(['host', 'owner', 'admin'], [$runner]) as $second) {
        roomCall('POST', '/place', $second)->assertUnprocessable()->assertJsonPath('message', $before === 3
            ? '4 of 4 people are in the room.'
            : 'The other places are kept for the members who said Yes. Try again when one of them took the Yes back.');
    }
    foreach (array_slice($members, $before) as $member) {
        roomEnter($member);
    }
    expect($this->media->people($session->room_name))->toHaveCount(4);

    // A Yes that is taken back is a place for the next one
    sizeCall('DELETE', '/answer', $members[0])->assertNoContent();
    roomCall('GET', '', $members[1])->assertJsonCount(3, 'data.people');
    $this->travel(MediaPlace::OPENS_SECONDS)->seconds();
    roomEnter($runner === 'owner' ? 'admin' : 'owner');
})->with([[0, 'host'], [2, 'owner'], [3, 'admin'], [1, 'host']]);

test('people who run the room without a Yes come in while places are left', function () {
    sizeForYes();
    sizeSaidYes(9);
    roomOpen();
    foreach (['host', 'owner', 'admin'] as $reader) {
        roomEnter($reader);
    }
    // The one who said Yes themselves needs no other place
    expect(roomPeople())->toBe(['admin', 'host', 'owner']);
});

test('a member who says Yes later gets in, also behind people who run the room without a Yes', function () {
    config()->set('rooms.max_people', 4);
    sizeForYes();
    roomOpen();
    foreach (['host', 'owner', 'admin'] as $reader) {
        roomEnter($reader);
    }
    roomCall('GET', '', 'host')->assertJsonPath('data.max_people', 4);
    foreach (['member', 'other', 'moderator'] as $index => $reader) {
        sizeCall('PUT', '/answer', $reader, ['answer' => 'yes'])->assertOk();
        roomEnter($reader);
        roomCall('GET', '', $reader)->assertJsonCount(4 + $index, 'data.people')->assertJsonPath('data.max_people', 4 + $index);
    }

    // Everybody who said Yes is there, so the place of the admin is for nobody without a Yes
    roomCall('DELETE', '/place', 'admin')->assertNoContent();
    $this->travel(MediaPlace::OPENS_SECONDS)->seconds();
    roomCall('POST', '/place', 'admin')->assertUnprocessable()->assertJsonPath('message', '5 of 5 people are in the room.');
    roomEnter('member');
});

test('the members who said Yes get in after the event became one for them, or the size went up, while the room is open', function (array $change, int $size) {
    config()->set('rooms.max_people', 4);
    $members = sizeSaidYes(3);
    roomOpen();
    foreach (['host', 'owner', 'admin'] as $reader) {
        roomEnter($reader);
    }
    config()->set('rooms.max_people', $size);
    sizeCall('PATCH', '', 'host', $change)->assertOk();
    foreach ($members as $member) {
        roomEnter($member);
    }
})->with([
    'another audience' => [['location_visibility' => 'going'], 4],
    'a larger size' => [['title' => 'Another title'], 6],
]);

test('the members who said Yes get in after the media server started again', function () {
    config()->set('rooms.max_people', 4);
    sizeForYes();
    roomOpen();
    $this->media->restart();
    foreach (['host', 'owner', 'admin'] as $reader) {
        roomEnter($reader);
    }
    foreach (sizeSaidYes(3) as $member) {
        roomEnter($member);
    }
});

test('a member whom the team removed from the session keeps no place with their Yes', function () {
    config()->set('rooms.max_people', 4);
    sizeForYes();
    $members = sizeSaidYes(3);
    roomOpen();
    foreach ([$members[0], $members[1], 'host'] as $person) {
        roomEnter($person);
    }
    roomCall('POST', '/place', 'admin')->assertUnprocessable();

    // The one who is not there yet keeps their place, and the one who was removed does not
    roomCall('DELETE', "/people/{$members[0]->cuid}", 'host')->assertNoContent();
    $this->travel(MediaPlace::OPENS_SECONDS)->seconds();
    roomEnter('admin');
    roomCall('POST', '/place', 'owner')->assertUnprocessable();
    roomEnter($members[2]);
    roomCall('GET', '', 'host')->assertJsonCount(4, 'data.people')->assertJsonPath('data.max_people', 4);
    // The answer stays, and takes a place of the event
    sizeCall('GET', '', 'host')->assertJsonPath('data.places_left', 0);

    // The next session is open for them again
    roomCall('POST', '/end', 'host')->assertNoContent();
    roomOpen();
    foreach ([...$members, 'host'] as $person) {
        roomEnter($person);
    }
    roomCall('POST', '/place', 'admin')->assertUnprocessable();
});

test('a member who said Yes gets in while a person whom the team removed is still there', function () {
    config()->set('rooms.max_people', 4);
    sizeForYes();
    [$removed] = sizeSaidYes(1);
    $session = roomOpen();
    foreach (['host', 'owner', 'admin', $removed] as $person) {
        roomEnter($person);
    }
    // The media server did not close their connection yet
    RoomSessionRemoval::query()->create(['room_session_id' => $session->id, 'user_id' => $removed->id, 'community_id' => $session->community_id]);
    [$later] = sizeSaidYes(1);
    roomEnter($later);
});

test('a member whom the team removed from the session of another event keeps their place in this one', function () {
    config()->set('rooms.max_sessions', 2);
    config()->set('rooms.max_people', 3);
    sizeForYes();
    [$member, $second] = sizeSaidYes(2);
    $other = EventModel::factory()->inSpace($this->space)->hostedBy($this->c['host'])->withRoom()->create();
    $session = RoomSession::factory()->of($other)->create();
    RoomSessionRemoval::query()->create(['room_session_id' => $session->id, 'user_id' => $member->id, 'community_id' => $session->community_id]);
    roomOpen();
    foreach (['host', $second] as $person) {
        roomEnter($person);
    }
    roomCall('POST', '/place', 'owner')->assertUnprocessable();
    roomEnter($member);
});

test('a participant that nobody sees takes no place at the door, and finds one on the media server', function (string $audience) {
    config()->set('rooms.max_people', 3);
    $this->event->update(['location_visibility' => $audience]);
    $members = sizeSaidYes(2);
    $session = roomOpen();
    expect($this->media->join($this->media->signRecorder($session->room_name, 'a-recorder')))->toBe(101);
    foreach (['host', ...$members] as $person) {
        roomEnter($person);
    }
    roomCall('GET', '', 'host')->assertJsonCount(3, 'data.people')->assertJsonPath('data.max_people', 3);
    roomCall('POST', '/place', 'owner')->assertUnprocessable()->assertJsonPath('message', '3 of 3 people are in the room.');
})->with(['members', 'going']);

test('each room is made with more places than our door ever gives, also when it is made again', function () {
    $session = roomOpen();
    expect($this->media->sizeOf($session->room_name))->toBe(110)->toBeGreaterThan(RoomsSettings::MOST_PEOPLE);
    $this->media->restart();
    roomEnter('host');
    expect($this->media->sizeOf($session->refresh()->room_name))->toBe(110);
});

test('a member without a Yes learns nothing at the door', function () {
    sizeForYes();
    roomOpen();
    roomCall('POST', '/place', 'member')->assertNotFound();
});

test('everybody who said Yes gets in after the operator lowered the size', function () {
    sizeForYes();
    $members = sizeSaidYes(6);
    config()->set('rooms.max_people', 4);
    $session = roomOpen();
    roomCall('GET', '', 'host')->assertJsonPath('data.max_people', 7);
    foreach ([...$members, 'host'] as $person) {
        roomEnter($person);
    }
    expect($this->media->people($session->room_name))->toHaveCount(7);
    sizeCall('GET', '', 'host')->assertJsonPath('data.capacity', 3)->assertJsonPath('data.places_left', 0);
    sizeCall('PUT', '/answer', 'other', ['answer' => 'yes'])->assertUnprocessable();
    sizeCall('PATCH', '', 'host', ['title' => 'Another title'])->assertOk();
});

test('no room is larger than a hundred people, also with more answers', function () {
    sizeForYes();
    config()->set('rooms.max_people', 2);
    sizeSaidYes(101);
    expect(RoomSize::peopleOf($this->event))->toBe(100);
    EventAnswer::query()->orderBy('id')->limit(3)->delete();
    expect(RoomSize::peopleOf($this->event))->toBe(99);
    $this->event->update(['location_visibility' => 'members']);
    expect(RoomSize::peopleOf($this->event))->toBe(2);
});

test('the Yes of a member who lost the access takes no place, and takes it again with the access', function () {
    sizeForYes();
    [$member] = sizeSaidYes(11);
    sizeCall('GET', '', 'host')->assertJsonPath('data.places_left', 0);
    $this->c['community']->users()->detach($member);
    sizeCall('GET', '', 'host')->assertJsonPath('data.places_left', 1);
    sizeCall('PUT', '/answer', 'other', ['answer' => 'yes'])->assertOk();
    $this->c['community']->users()->attach($member, ['role' => KnowiiCommunityMemberRole::Member]);

    roomOpen();
    roomCall('GET', '', 'host')->assertJsonPath('data.max_people', 13);
});

test('a place that was given counts as a person until it opens nothing', function () {
    config()->set('rooms.max_people', 3);
    $session = roomOpen();
    roomEnter('host');
    roomEnter('member');
    // The last place, not used yet
    roomCall('POST', '/place', 'other')->assertCreated();
    roomCall('POST', '/place', 'moderator')->assertUnprocessable()->assertJsonPath('message', '3 of 3 people are in the room.');
    // The same person again
    roomCall('POST', '/place', 'other')->assertCreated();

    $this->travel(MediaPlace::OPENS_SECONDS - 1)->seconds();
    roomCall('POST', '/place', 'moderator')->assertUnprocessable();
    $this->travel(1)->seconds();
    roomEnter('moderator');
    expect(RoomNote::read($session))->toHaveCount(4);
});

test('a place that a person gives back is free at once', function () {
    config()->set('rooms.max_people', 3);
    roomOpen();
    roomEnter('host');
    roomEnter('member');
    roomCall('POST', '/place', 'other')->assertCreated();
    roomCall('DELETE', '/place', 'other')->assertNoContent();
    roomEnter('moderator');
    roomCall('DELETE', '/place', 'member')->assertNoContent();
    // The same person: the media server takes a place of the next second
    $this->travel(2)->seconds();
    roomEnter('other');
});

test('a place of before a sign-out keeps nobody out', function () {
    config()->set('rooms.max_people', 3);
    $session = roomOpen();
    roomEnter('host');
    roomEnter('member');
    roomCall('POST', '/place', 'other')->assertCreated();
    RoomNote::signedOut($session, $this->c['other']->cuid, now()->getTimestamp() + 1.0);
    roomEnter('moderator');
});

test('more places than the room is a field error, for both audiences', function (string $audience) {
    $new = ['title' => 'Office hour', 'has_room' => true, 'starts_at' => '2026-11-17T17:00:00+01:00', 'ends_at' => '2026-11-17T18:00:00+01:00', 'time_zone' => 'Europe/Brussels', 'location_visibility' => $audience];
    sizeCall('POST', 'new', 'host', [...$new, 'capacity' => 12])->assertStatus(400)->assertJsonPath('errors.capacity.0', SIZE_CAPACITY_MESSAGE);
    sizeCall('POST', 'new', 'host', [...$new, 'capacity' => 11])->assertCreated()->assertJsonPath('data.capacity', 11);

    $this->event->update(['location_visibility' => $audience]);
    sizeCall('PATCH', '', 'host', ['capacity' => 12])->assertStatus(400)->assertJsonPath('errors.capacity.0', SIZE_CAPACITY_MESSAGE);
    sizeCall('PATCH', '', 'host', ['capacity' => 11])->assertOk();
    sizeCall('PATCH', '', 'host', ['capacity' => null])->assertOk()->assertJsonPath('data.capacity', $audience === 'going' ? 11 : null);
    expect($this->event->refresh()->capacity)->toBeNull();
})->with(['members', 'going']);

test('a room on an event with more places is a field error, and a meeting address takes any number', function () {
    $this->event->update(['has_room' => false, 'meeting_url' => 'https://meet.example.com/a', 'capacity' => 40]);
    sizeCall('PATCH', '', 'host', ['has_room' => true])->assertStatus(400)->assertJsonPath('errors.capacity.0', SIZE_CAPACITY_MESSAGE);
    sizeCall('PATCH', '', 'host', ['capacity' => 50])->assertOk()->assertJsonPath('data.capacity', 50);
    sizeCall('PATCH', '', 'host', ['has_room' => true, 'capacity' => 8])->assertOk()->assertJsonPath('data.capacity', 8);
});

test('a limit from before a lower size stands in the way of no other change', function () {
    $this->event->update(['capacity' => 11]);
    config()->set('rooms.max_people', 2);
    sizeCall('PATCH', '', 'host', ['title' => 'Another title', 'location_visibility' => 'going', 'capacity' => 11])->assertOk()->assertJsonPath('data.capacity', 1);
    sizeCall('PATCH', '', 'host', ['capacity' => 2])->assertStatus(400)->assertJsonPath('errors.capacity.0', 'A live room holds 2 people: the host and 1 more. Choose 1 place.');
});

test('an event with more answers than the room does not become one for the ones who said Yes', function (array $before, array $change) {
    $this->event->update($before);
    $members = sizeSaidYes(12);
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (str_contains($query->sql, 'from "events"') && str_ends_with($query->sql, 'for update')) {
            $locks[] = $query->sql;
        }
    });

    sizeCall('PATCH', '', 'host', $change)->assertUnprocessable()
        ->assertJsonPath('message', '12 members said Yes. A live room holds 12 people: the host and 11 more. Let every member in, or choose another address.');
    // The answers wait for the change, and the change for them
    expect($locks)->toHaveCount(1)
        ->and($this->event->refresh()->only(array_keys($before)))->toBe($this->event->only(array_keys($before)));
    sizeCall('DELETE', '/answer', $members[0])->assertNoContent();
    sizeCall('PATCH', '', 'host', $change)->assertOk()->assertJsonPath('data.places_left', 0);
})->with([
    'another audience' => [['location_visibility' => 'members'], ['location_visibility' => 'going']],
    'a room' => [['location_visibility' => 'going', 'has_room' => false], ['has_room' => true]],
]);

test('an event that is over takes any audience', function () {
    $this->event->update(['starts_at' => now()->subHours(3), 'ends_at' => now()->subHours(2)]);
    sizeSaidYes(12);
    sizeCall('PATCH', '', 'host', ['location_visibility' => 'going'])->assertOk();
    expect($this->event->refresh()->state)->toBe(KnowiiEventState::Published);
});
