<?php

use App\ApiRoutes;
use App\Contracts\Events\DeletesEvents;
use App\Contracts\Events\SetsEventStates;
use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiMediaSource;
use App\Enums\KnowiiRoomEndReason;
use App\Events\Events\RoomGroupsChanged;
use App\Exceptions\MediaServerUnavailableException;
use App\Exceptions\PersonWithoutAnswerException;
use App\Jobs\CheckRoomPlaces;
use App\Jobs\EndRooms;
use App\Models\Recording;
use App\Models\RoomGroup;
use App\Models\RoomRound;
use App\Models\RoomSession;
use App\Models\RoomSessionRemoval;
use App\Models\User;
use App\Support\Rooms\MediaPlace;
use App\Support\Rooms\RecordingNotice;
use App\Support\Rooms\Recordings;
use App\Support\Rooms\RoomHands;
use App\Support\Rooms\RoomNote;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomRounds;
use App\Support\Rooms\RoomSessions;
use App\Support\Rooms\SessionRoom;
use App\Support\Rooms\SessionRooms;
use App\Support\SessionChat;
use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;

// The small groups of a live session (#2048, ADR 0106). The host, the moderator and the members `a` to `d` and `member` are in the session;
// `other` and the admin are not.

beforeEach(function () {
    roomsSetUp($this);
    foreach (['a', 'b', 'c', 'd'] as $name) {
        $this->c[$name] = User::factory()->withUserProfile()->create();
        $this->c['community']->users()->attach($this->c[$name], ['role' => 'member']);
    }
    Queue::fake([CheckRoomPlaces::class, EndRooms::class]);
});

function groupsSession(string ...$people): RoomSession
{
    $session = roomOpen();
    groupsAllGo(null, ...$people === [] ? ['host', 'moderator', 'a', 'b', 'c', 'd', 'member'] : $people);

    return $session;
}

function groupsAllGo(?int $group, string ...$people): void
{
    array_map(static fn (string $person): string => roomGoTo($person, $group), $people);
}

/** Each of them goes to their own group, and out of the room of the session */
function groupsApart(string ...$people): void
{
    foreach ($people as $person) {
        roomGoTo($person, RoomGroup::query()->whereRelation('people', 'users.id', test()->c[$person]->id)->latest('id')->firstOrFail()->position);
        test()->media->leave(RoomSession::query()->sole()->room_name, test()->c[$person]->cuid);
    }
}

/** This happens just before the media server does that. An exception is its answer */
function groupsWhile(string $call, Closure $happens): void
{
    $media = test()->media;
    $mock = Mockery::mock($media)->makePartial();
    $mock->shouldReceive($call)->andReturnUsing(static fn (...$input) => [$happens(...$input), $media->{$call}(...$input)][1]);
    app()->instance(MediaServer::class, $mock);
}

/** @param  array<string, mixed>  $input */
function groupsOpen(array $input = ['size' => 3, 'minutes' => 10], string $by = 'host'): TestResponse
{
    return roomCall('POST', '/groups', $by, $input);
}

test('the host opens groups for everybody who is there, each person goes to their own, and everybody comes back', function () {
    groupsSession();
    // Without a round the list is the one of the media server, as before
    expect(roomCall('GET', '', 'host')->json('data.people.*.author.cuid'))->toBe(array_map(fn (string $name): string => $this->c[$name]->cuid, ['host', 'moderator', 'a', 'b', 'c', 'd', 'member']));
    $answer = groupsOpen()->assertCreated()->assertJsonPath('data.groups.yours', null);
    expect(array_map(static fn (array $group): array => [$group['number'], count($group['people'])], $answer->json('data.groups.all')))->toBe([[1, 3], [2, 3]])
        ->and($answer->json('data.groups.all.*.people.*.is_there'))->toBe(array_fill(0, 6, false))
        ->and($answer->json('data.groups.closes_at'))->toBe(now()->addMinutes(10)->toJSON());
    expect(Queue::pushed(CheckRoomPlaces::class)->last())->for->toStartWith('end')->delay->toJSON()->toBe($answer->json('data.groups.closes_at'));
    groupsOpen(['groups' => 3, 'minutes' => 20], 'host')->assertOk()->assertJsonPath('data.groups.id', $answer->json('data.groups.id'))->assertJsonPath('data.groups.closes_at', $answer->json('data.groups.closes_at'));
    groupsApart('moderator', 'a', 'b', 'c', 'd', 'member');
    expect(roomCall('GET', '', 'host')->json('data.groups.all.*.people.*.is_there'))->toBe(array_fill(0, 6, true))->and(roomPeople())->toBe(['host']);
    roomCall('DELETE', '/groups', 'host')->assertNoContent();
    groupsAllGo(null, 'moderator', 'a', 'b', 'c', 'd', 'member');
    $ends = Queue::pushed(EndRooms::class)->sole();
    expect(roomPeople())->toHaveCount(7)->and(roomCall('GET', '', 'host')->json('data'))->not->toHaveKey('groups')
        ->and($ends->rooms)->toBe(RoomGroup::query()->orderBy('id')->pluck('room_name')->all())->and((int) now()->diffInSeconds($ends->delay))->toBe(15);
    // The host goes to a group too, when they want to, and two people stay together who were in one group before
    $pair = array_slice($answer->json('data.groups.all.0.people.*.author.cuid'), 0, 2);
    $groups = groupsOpen(['size' => 2, 'minutes' => 5, 'includes_me' => true, 'together' => $pair])->assertCreated()->json('data.groups');
    expect($groups['yours'])->not->toBeNull()->and(array_filter($groups['all'], static fn (array $group): bool => array_diff($pair, data_get($group, 'people.*.author.cuid')) === []))->toHaveCount(1);
});

test('only the people who run the session and are in it open and close groups, and the words say nothing of a round', function () {
    groupsSession();
    $ask = fn (): array => array_map(fn (array $call): array => [($answer = roomCall($call[0], '/groups', $call[1], ['size' => 3, 'minutes' => 10]))->status(), $answer->json('message')], [
        ['POST', 'member'], ['DELETE', 'member'], ['POST', 'moderator'], ['DELETE', 'moderator'], ['POST', 'outsider'], ['DELETE', 'outsider'], ['POST', 'admin'], ['DELETE', 'admin'], ['POST', 'other'],
    ]);
    $before = $ask();
    groupsOpen()->assertCreated();
    expect($ask())->toBe($before)->and(array_column($before, 0))->toBe([403, 403, 403, 403, 404, 404, 422, 422, 403])->and($before[6][1])->toBe(RoomRounds::JOIN_FIRST_MESSAGE)->and(RoomRound::query()->whereNull('closed_at')->count())->toBe(1);
});

test('what cannot be a round is refused', function (array $input, string $field) {
    groupsSession();
    groupsOpen($input)->assertBadRequest()->assertJsonValidationErrors($field);
    expect(RoomRound::query()->exists())->toBeFalse();
})->with([
    [['minutes' => 10], 'size'], [['size' => 1, 'minutes' => 10], 'size'], [['size' => 9, 'minutes' => 10], 'size'], [['size' => 3, 'groups' => 2, 'minutes' => 10], 'size'], [['groups' => 1, 'minutes' => 10], 'groups'],
    [['groups' => 11, 'minutes' => 10], 'groups'], [['size' => 3], 'minutes'], [['size' => 3, 'minutes' => 0], 'minutes'], [['size' => 3, 'minutes' => 61], 'minutes'],
    'one person together' => [['size' => 3, 'minutes' => 10, 'together' => ['x']], 'together'], 'nobody of them is there' => [['size' => 3, 'minutes' => 10, 'together' => ['x', 'y']], 'together'],
]);

test('groups need four people, and they close five minutes before the session at the latest', function () {
    groupsSession('host', 'a', 'b', 'c', 'd');
    // Who lost the access goes nowhere, also before the check
    DB::table('community_members')->where('user_id', $this->c['d']->id)->delete();
    groupsOpen()->assertUnprocessable()->assertJsonPath('message', RoomRounds::FEW_PEOPLE_MESSAGE);
    roomGoTo('member', null);
    // The session ends 240 minutes after its opening
    $this->travel(200)->minutes();
    groupsOpen(['size' => 2, 'minutes' => 60])->assertCreated()->assertJsonPath('data.groups.closes_at', now()->addMinutes(35)->toJSON());
    roomCall('DELETE', '/groups', 'host')->assertNoContent();
    $this->travel(35)->minutes();
    groupsOpen()->assertUnprocessable()->assertJsonPath('message', RoomRounds::TOO_LATE_MESSAGE);
});

test('who is not in the session reads the same with and without a round', function (string $reader) {
    $session = groupsSession();
    $this->media->publish($session->room_name, $this->c['a']->cuid, KnowiiMediaSource::Microphone);
    $read = static fn (): array => [...($room = roomCall('GET', '', $reader)->assertOk()->json('data')), 'people' => collect($room['people'])->sortBy('author.cuid')->values()->all()];
    $before = $read();
    groupsOpen()->assertCreated();
    groupsApart('a');
    $this->media->publish(RoomGroup::query()->whereRelation('people', 'users.id', $this->c['a']->id)->sole()->room_name, $this->c['a']->cuid, KnowiiMediaSource::Microphone);
    expect($read())->toEqual($before)->and(json_encode($before))->not->toContain('group')->not->toContain('in_other_room');
    roomCall('GET', '', 'outsider')->assertNotFound();
})->with(['other', 'admin']);

test('who is not in the session reads no more cameras and shared screens than one room can have, and the same ones each time', function () {
    config()->set('rooms.max_cameras', 1);
    $session = groupsSession();
    $groups = roomGroups($session, ['a', 'b'], ['c', 'd'])->groups;
    groupsApart('a', 'c');
    foreach (['a', 'c'] as $at => $person) {
        foreach ([KnowiiMediaSource::Camera, KnowiiMediaSource::Screen] as $source) {
            roomCall('PATCH', '/place', $person, [$source === KnowiiMediaSource::Camera ? 'camera' : 'screen' => true])->assertNoContent();
            $this->media->publish($groups[$at]->room_name, $this->c[$person]->cuid, $source);
        }
    }
    $of = static fn (string $reader): array => collect(roomCall('GET', '', $reader)->json('data.people'))->flatMap(static fn (array $one): array => array_keys(array_filter(['camera '.$one['author']['cuid'] => $one['camera'], 'screen '.$one['author']['cuid'] => $one['screen']])))->sort()->values()->all();
    $first = min($this->c['a']->cuid, $this->c['c']->cuid);
    foreach (['other', 'admin', 'other', 'other'] as $reader) {
        expect($of($reader))->toBe(['camera '.$first, 'screen '.$first]);
    }
    // Who is in a group reads the one of their own
    expect($of('a'))->toBe(['camera '.$this->c['a']->cuid, 'screen '.$this->c['a']->cuid])->and($of('c'))->toBe(['camera '.$this->c['c']->cuid, 'screen '.$this->c['c']->cuid]);
    // The round is over, and the people are on their way back
    RoomRound::query()->update(['closed_at' => now()]);
    expect($of('other'))->toBe(['camera '.$first, 'screen '.$first]);
});

test('a host whose place opens nothing any more is not in the session, and learns nothing of a round', function () {
    $session = groupsSession();
    $ask = fn (): array => [($answer = roomCall('POST', '/groups', 'admin', ['size' => 3, 'minutes' => 10, 'together' => ['x', 'y']]))->status(), $answer->json('message')];
    roomCall('POST', '/place', 'admin')->assertCreated();
    // On the way in, they are in the session
    expect($ask()[0])->toBe(400);
    $this->travel(MediaPlace::OPENS_SECONDS)->seconds();
    $before = $ask();
    roomGroups($session, ['a', 'b'], ['c', 'd']);
    expect($ask())->toBe($before)->and($before)->toBe([422, RoomRounds::JOIN_FIRST_MESSAGE])->and(RoomNote::read($session)[$this->c['admin']->cuid]['given'])->not->toBeNull();
    // The host was there a minute ago: their connection broke off, and they close the groups all the same
    RoomSessions::settle($session->refresh());
    $this->media->leave($session->room_name, $this->c['host']->cuid);
    $this->travel(1)->minutes();
    roomCall('DELETE', '/groups', 'host')->assertNoContent();
    expect(RoomRound::query()->whereNull('closed_at')->exists())->toBeFalse();
});

test('a member reads their own group and no other one, and who moderates reads all', function () {
    $session = groupsSession();
    roomGroups($session, ['a', 'b'], ['c', 'd']);
    roomGoTo('a', 1);
    groupsApart('c');
    $this->media->publish(RoomGroup::query()->where('position', 2)->sole()->room_name, $this->c['c']->cuid, KnowiiMediaSource::Microphone);
    $this->media->publish($session->room_name, $this->c['host']->cuid, KnowiiMediaSource::Microphone);
    roomCall('PATCH', '/place', 'c', ['hand' => true])->assertNoContent();
    $of = fn (string $reader): array => roomCall('GET', '', $reader)->assertOk()->json('data');
    $people = static fn (array $room): array => collect($room['people'])->keyBy('author.cuid')->all();
    $read = $of('a');
    expect(array_keys($read['groups']))->toBe(['id', 'opened_at', 'closes_at', 'now', 'yours'])->and($read['groups']['yours']['number'])->toBe(1)
        ->and(collect($read['groups']['yours']['people'])->pluck('is_there', 'author.cuid')->all())->toEqual([$this->c['a']->cuid => true, $this->c['b']->cuid => false])
        ->and(json_encode($read['groups']))->not->toContain($this->c['c']->cuid)->not->toContain($this->c['d']->cuid);
    // Of somebody in another room, nothing is said but that
    foreach (['c', 'host'] as $elsewhere) {
        expect(array_intersect_key($people($read)[$this->c[$elsewhere]->cuid], array_flip(['microphone', 'camera', 'screen', 'hand_raised_at', 'in_other_room'])))->toBe(['microphone' => false, 'camera' => false, 'screen' => false, 'hand_raised_at' => null, 'in_other_room' => true]);
    }
    // And the order tells nothing
    expect(count(array_unique(array_map(static fn (): string => collect($of('a')['people'])->pluck('author.cuid')->implode(','), range(1, 8)))))->toBeGreaterThan(1)->and($people($of('c'))[$this->c['c']->cuid]['hand_raised_at'])->not->toBeNull();
    expect($people($of('member'))[$this->c['host']->cuid]['microphone'])->toBeTrue()->and($of('member')['groups']['yours'])->toBeNull()
        ->and($of('member')['groups'])->not->toHaveKey('all')->and($of('moderator')['groups']['all'])->toHaveCount(2)
        ->and($people($of('other'))[$this->c['c']->cuid]['microphone'])->toBeTrue();
    // Who lost the access is in no answer, also before the check; and a page that is loaded again knows its group
    DB::table('community_members')->where('user_id', $this->c['b']->id)->delete();
    $this->media->leave($session->room_name, $this->c['a']->cuid);
    $this->media->leave(RoomGroup::query()->where('position', 1)->sole()->room_name, $this->c['a']->cuid);
    expect($of('a')['groups']['yours']['people'])->toHaveCount(1);
});

test('a place in a group is for its people while it is open, and each refusal has the same words', function () {
    groupsSession();
    $refused = fn (string $person, string $group): array => [($answer = roomCall('POST', '/place', $person, ['device' => $person, 'group' => $group]))->status(), $answer->json('message')];
    $words = [$refused('a', 'unknown'), $refused('other', 'unknown')];
    [$first, $second] = roomGroups(RoomSession::query()->sole(), ['a', 'b'], ['c', 'd'])->groups->all();
    array_push($words, $refused('a', $second->cuid), $refused('member', $first->cuid), $refused('other', $first->cuid), $refused('admin', $first->cuid));
    groupsAllGo(1, 'moderator', 'a');
    roomGoTo('host', 2);
    // A page that lost the connection comes back to where it was, and nobody learns more than that
    roomCall('POST', '/place', 'a', ['device' => 'a', 'again' => true])->assertCreated()->assertJsonPath('data.group.id', $first->cuid);
    expect(roomCall('POST', '/place', 'b', ['device' => 'b', 'again' => true])->assertCreated()->json('data'))->not->toHaveKey('group')
        ->and(roomCall('POST', '/place', 'b', ['device' => 'b'])->assertCreated()->json('data'))->not->toHaveKey('group');
    roomCall('POST', '/place', 'b', ['device' => 'b', 'again' => true, 'group' => $second->cuid])->assertCreated()->assertJsonPath('data.group', null);
    $this->travel(10)->minutes();
    // The time is over, and no job ran
    $words[] = $refused('a', $first->cuid);
    expect(array_unique($words, SORT_REGULAR))->toBe([[409, RoomRounds::NO_PLACE_MESSAGE]]);
    expect(roomCall('POST', '/place', 'a', ['device' => 'a', 'again' => true])->assertCreated()->json('data'))->not->toHaveKey('group');
    roomCall('POST', '/place', 'a', ['group' => $first->cuid])->assertBadRequest()->assertJsonValidationErrors('device');
});

test('a round that closes while a place is signed gives none', function () {
    groupsSession();
    roomGroups(RoomSession::query()->sole(), ['a', 'b'], ['c', 'd']);
    groupsWhile('signPlace', static fn () => RoomRound::query()->update(['closed_at' => now()]));
    roomCall('POST', '/place', 'a', ['device' => 'a', 'group' => RoomGroup::query()->firstOrFail()->cuid])->assertConflict()->assertJsonPath('message', RoomPlaces::ROOM_CHANGED_MESSAGE);
});

test('a person is in one room: out of the older one after ten seconds, and at once when another device came', function () {
    $session = groupsSession();
    roomGroups($session, ['a', 'b'], ['c', 'd']);
    roomGoTo('a', 1);
    RoomSessions::settle($session->refresh());
    expect(roomsWith('a'))->toBe([0, 1])->and(Queue::pushed(CheckRoomPlaces::class)->last()->for)->toBe('rooms');
    // They count one time
    config()->set('rooms.max_people', 8);
    expect(roomCall('GET', '', 'host')->json('data.people'))->toHaveCount(7);
    roomCall('POST', '/place', 'other')->assertCreated();
    roomCall('POST', '/place', 'admin')->assertUnprocessable();
    // Coming in again and again does not make it longer
    $this->travel(9)->seconds();
    roomGoTo('a', 1);
    $this->travel(2)->seconds();
    RoomSessions::settle($session->refresh());
    expect(roomsWith('a'))->toBe([1]);
    // The next move has ten seconds of its own
    $this->travel(2)->seconds();
    roomGoTo('a', null);
    RoomSessions::settle($session->refresh());
    expect(roomsWith('a'))->toBe([0, 1]);
    $this->travel(1)->minutes();
    RoomSessions::settle($session->refresh());
    roomGoTo('a', 1, ['device' => 'the phone']);
    RoomSessions::settle($session->refresh());
    expect(roomsWith('a'))->toBe([1]);
    // "Leave" is out of every room, and the place in a group that was never used goes without the one in the session
    $expires = roomCall('POST', '/place', 'b', ['device' => 'b', 'group' => RoomGroup::query()->where('position', 1)->sole()->cuid])->json('data.expires_at');
    roomCall('DELETE', '/place/unused', 'b', ['expires_at' => $expires])->assertNoContent();
    expect(roomsWith('b'))->toBe([0]);
    $this->travel(5)->seconds();
    roomGoTo('b', 1);
    roomCall('DELETE', '/place', 'b')->assertNoContent();
    expect(roomsWith('b'))->toBe([]);
    // Who came back, lost the connection and gives the next place back holds none
    roomGoTo('c', 2);
    $this->media->leave(RoomGroup::query()->where('position', 2)->sole()->room_name, $this->c['c']->cuid);
    $this->media->leave($session->room_name, $this->c['c']->cuid);
    $expires = roomCall('POST', '/place', 'c', ['device' => 'c'])->json('data.expires_at');
    roomCall('DELETE', '/place/unused', 'c', ['expires_at' => $expires])->assertNoContent();
    expect(RoomNote::read($session)[$this->c['c']->cuid]['given'])->toBeNull();
});

test('a place for another room ends with the API token that got it, also when the person gave the last place back', function (bool $isBack) {
    $session = groupsSession('host', 'b', 'c', 'd');
    roomGroups($session, ['a', 'b'], ['c', 'd']);
    $group = RoomGroup::query()->where('position', 1)->sole()->cuid;
    $token = User::query()->findOrFail($this->c['a']->id)->createToken('A program', ['rooms:join', 'events:read']);
    $ask = function (?string $group) use ($token): TestResponse {
        app('auth')->forgetGuards();
        $path = '/'.ApiRoutes::path(ApiRoutes::COMMUNITY_SPACE_EVENT_ROOM_PLACE, [ApiRoutes::PARAM_COMMUNITY => $this->c['community']->cuid, ApiRoutes::PARAM_SPACE => $this->space->cuid, ApiRoutes::PARAM_EVENT => $this->event->cuid]);
        $answer = $this->withToken($token->plainTextToken)->postJson($path, ['device' => 'a', 'group' => $group])->assertCreated();
        $this->flushHeaders();

        return $answer;
    };
    if ($isBack) {
        // They are in no room, and the place of before is for the session
        $unused = $ask(null)->json('data.token');
        roomCall('DELETE', '/place/unused', 'a', ['expires_at' => $ask($group)->json('data.expires_at')])->assertNoContent();
        $this->travel(2)->seconds();
        expect($this->media->join($unused))->toBe(401);
        $unused = $ask(null)->json('data.token');
    } else {
        // The room of the session is made again, and the place of before is for a group
        $unused = $ask($group)->json('data.token');
        $ask(null);
        $this->media->endRoom($session->room_name);
        roomGoTo('host', null);
    }
    expect($this->media->join($unused))->toBe(101);
    RoomSessions::settle($session->refresh());
    expect(roomsWith('a'))->toBe([$isBack ? 0 : 1]);
    $token->accessToken->delete();
    RoomSessions::settle($session->refresh());
    expect(roomsWith('a'))->toBe([]);
})->with(['the last place came back' => true, 'the room of the session was lost' => false]);

test('two devices that come in within one second: the person is where they came in last', function (int $first) {
    $session = groupsSession();
    roomGroups($session, ['a', 'b'], ['c', 'd']);
    $this->travel(5)->seconds();
    foreach ([$first, 1 - $first] as $room) {
        $this->travel(20)->milliseconds();
        roomGoTo('a', $room === 0 ? null : 1, ['device' => "device {$room}"]);
    }
    RoomSessions::settle($session->refresh());
    expect(roomsWith('a'))->toBe([1 - $first]);
})->with([0, 1]);

test('a raised hand asks the people of one room: it does not come back from a group', function (bool $isAgain) {
    $session = groupsSession();
    roomGroups($session, ['a', 'b'], ['c', 'd']);
    groupsApart('a', 'b');
    roomCall('PATCH', '/place', 'a', ['hand' => true])->assertNoContent();
    $room = RoomGroup::query()->where('position', 1)->sole()->room_name;
    $hand = fn (string $room): ?int => array_column($this->media->peopleIn($room), 'hand', 'identity')[$this->c['a']->cuid];
    // A lost connection in the group keeps it
    $this->media->leave($room, $this->c['a']->cuid);
    $this->media->join(roomCall('POST', '/place', 'a', ['device' => 'a', 'again' => true])->json('data.token'));
    expect($hand($room))->not->toBeNull();
    RoomRound::query()->update(['closed_at' => now()]);
    $this->media->endRoom($room);
    $this->media->join(roomCall('POST', '/place', 'a', ['device' => 'a', ...$isAgain ? ['again' => true] : ['group' => null]])->json('data.token'));
    RoomSessions::settle($session->refresh());
    expect($hand($session->room_name))->toBeNull();
})->with(['the page comes back by itself' => true, 'the person goes back' => false]);

test('whoever does not moderate the session any more goes out of a group of others, and not out of the session', function () {
    $session = groupsSession();
    roomGroups($session, ['a', 'b'], ['c', 'd']);
    $place = roomGoTo('moderator', 1);
    RoomSessions::settle($session->refresh());
    expect(roomsWith('moderator'))->toBe([0, 1]);
    DB::table('community_members')->where('user_id', $this->c['moderator']->id)->update(['role' => 'member']);
    $this->travel(2)->seconds();
    RoomSessions::settle($session->refresh());
    expect(roomsWith('moderator'))->toBe([0])->and($this->media->join($place))->toBe(401);
});

test('each group has its cameras and its shared screen', function () {
    $session = groupsSession();
    $groups = roomGroups($session, ['a', 'b'], ['c', 'd'])->groups;
    groupsApart('a', 'c');
    foreach (['a', 'c'] as $person) {
        roomCall('PATCH', '/place', $person, ['camera' => true])->assertNoContent();
        roomCall('PATCH', '/place', $person, ['screen' => true])->assertNoContent();
    }
    $this->travel(1)->minutes();
    RoomSessions::settle($session->refresh());
    $mayShow = fn (): array => $groups->map(fn (RoomGroup $group): array => [$this->media->peopleIn($group->room_name)[0]->maySend(KnowiiMediaSource::Camera), $this->media->peopleIn($group->room_name)[0]->maySend(KnowiiMediaSource::Screen)])->all();
    expect($mayShow())->toBe([[true, true], [true, true]]);
    roomCall('PATCH', '/people/'.$this->c['a']->cuid, 'moderator', ['screen' => false])->assertOk();
    expect($mayShow())->toBe([[true, false], [true, true]]);
});

test('a new round avoids the groups of before, and two people stay apart with the same answer as without it', function () {
    groupsSession('host', 'a', 'b', 'c', 'd');
    $open = function (): array {
        $answer = groupsOpen(['size' => 2, 'minutes' => 1])->assertCreated()->json('data');
        // The time is over, and no job ran: the next round closes this one
        $this->travel(1)->minutes();

        return [array_map(static fn (array $group): array => collect($group['people'])->pluck('author.cuid')->sort()->values()->all(), $answer['groups']['all']), collect($answer)->dot()->keys()->all()];
    };
    // Four people in pairs: of each two rounds, the second one is new
    foreach (range(1, 6) as $time) {
        [[$first, $keys], [$second]] = [$open(), $open()];
        expect(array_filter($second, static fn (array $group): bool => in_array($group, $first, true)))->toBe([])->and(RoomRound::query()->whereNull('closed_at')->count())->toBe(1);
    }
    foreach (['b', 'c', 'd'] as $other) {
        DB::table('user_blocks')->delete();
        DB::table('user_blocks')->insert(['blocker_id' => $this->c['a']->id, 'blocked_id' => $this->c[$other]->id, 'created_at' => now()]);
        foreach ([$open(), $open(), $open()] as [$groups, $now]) {
            expect($groups)->not->toContain(collect([$this->c['a']->cuid, $this->c[$other]->cuid])->sort()->values()->all())->and($now)->toBe($keys);
        }
    }
});

test('the team removes somebody from every room, and mutes them where they are', function () {
    $session = groupsSession();
    roomGroups($session, ['a', 'b'], ['c', 'd']);
    groupsApart('a');
    // A person in a group writes in the chat of the session
    expect(SessionChat::peopleIn($session))->toContain($this->c['a']->cuid);
    $room = RoomGroup::query()->where('position', 1)->sole()->room_name;
    $this->media->publish($room, $this->c['a']->cuid, KnowiiMediaSource::Microphone);
    roomCall('PATCH', '/place', 'a', ['hand' => true])->assertNoContent();
    roomCall('PATCH', '/people/'.$this->c['a']->cuid, 'moderator', ['microphone' => false])->assertOk();
    $there = $this->media->peopleIn($room)[0];
    expect($there->track(KnowiiMediaSource::Microphone)?->isMuted)->toBeTrue()->and($there->hand)->not->toBeNull();
    // A hand asks the people of one room
    roomGoTo('a', null);
    RoomHands::trim($session, []);
    expect(array_column($this->media->peopleIn($session->room_name), 'hand'))->each->toBeNull();
    roomGoTo('a', 1);
    // A place that was never used, and no answer about one room: each of them is out of the other one
    $unused = roomCall('POST', '/place', 'b', ['device' => 'b', 'group' => RoomGroup::query()->where('position', 1)->sole()->cuid])->json('data.token');
    groupsWhile('removePerson', static fn (string $room) => throw_if($room === $session->room_name, new MediaServerUnavailableException('no answer')));
    foreach (['a', 'b'] as $person) {
        roomCall('DELETE', '/people/'.$this->c[$person]->cuid, 'moderator')->assertNoContent();
    }
    expect(static fn () => RoomSessions::settle($session->refresh()))->toThrow(PersonWithoutAnswerException::class)
        ->and(roomsWith('a'))->toBe([0])->and($this->media->join($unused))->toBe(401);
    app()->instance(MediaServer::class, $this->media);
    RoomSessions::settle($session->refresh());
    expect(roomsWith('a'))->toBe([])->and(DB::table('room_group_people')->where('user_id', $this->c['a']->id)->exists())->toBeFalse();
});

test('the people in the groups are in the session: it is not empty, and not without a host', function () {
    $session = groupsSession('host', 'a', 'b', 'c', 'd');
    $this->travel(1)->minutes();
    roomGroups($session, ['a', 'b', 'host'], ['c', 'd']);
    groupsApart('a', 'b', 'host', 'c', 'd');
    RoomRound::query()->update(['closes_at' => now()->addHour()]);
    foreach (range(1, 12) as $minute) {
        RoomSessions::settle($session->refresh());
        $this->travel(1)->minutes();
    }
    expect($session->refresh()->ended_at)->toBeNull()->and($session->empty_since)->toBeNull()->and($session->without_host_since)->toBeNull();
    // The media server dropped the empty room of the session: it is there again for the first one who comes back
    $this->media->endRoom($session->room_name);
    roomGoTo('a', null);
    expect(RoomSession::query()->sole()->room_name)->not->toBe($session->room_name)->and(roomsWith('b'))->toBe([1]);
});

test('each end of a session ends the groups, and nothing says any more who was with whom', function (Closure $end) {
    config()->set('broadcasting.default', 'null');
    $lines = [];
    Log::listen(static function ($line) use (&$lines): void {
        $lines[] = json_encode([$line->message, $line->context]);
    });
    $session = groupsSession();
    groupsOpen()->assertCreated();
    roomCall('DELETE', '/groups', 'host');
    groupsOpen()->assertCreated();
    $rooms = RoomGroup::query()->latest('id')->take(2)->pluck('room_name')->all();
    $end->call($this, $session);
    expect(DB::table('room_rounds')->count() + DB::table('room_groups')->count() + DB::table('room_group_people')->count())->toBe(0)
        ->and(array_merge(...Queue::pushed(EndRooms::class)->map(static fn (EndRooms $job): array => $job->rooms)->all()))->toContain($session->room_name, ...$rooms)
        ->and(array_filter($lines, fn (string $line): bool => ! str_contains($line, 'Event deleted') && array_filter($this->c, static fn ($one): bool => $one instanceof User && str_contains($line, $one->cuid)) !== []))->toBe([]);
})->with([
    'for everyone' => [fn () => roomCall('POST', '/end', 'host')->assertNoContent()],
    'the event is cancelled' => [fn () => app(SetsEventStates::class)->setState($this->c['host'], $this->event, ['state' => 'cancelled'])],
    'the event is deleted' => [fn () => app(DeletesEvents::class)->delete($this->c['host'], $this->event)],
    'nobody is there' => [fn (RoomSession $session) => [$this->media->restart(), RoomSessions::settle($session->refresh()), $this->travel(5)->minutes(), RoomSessions::settle($session->refresh())]],
    'the longest time' => [fn () => [$this->travel(241)->minutes(), Artisan::call('rooms:settle')]],
    'the operator switches the rooms off' => [fn () => [config()->set('features.off', ['rooms']), Artisan::call('rooms:settle')]],
]);

test('what stops in the middle comes to one state', function () {
    $session = groupsSession();
    // No answer for the second room: no round, and the first room ends
    groupsWhile('makeRoom', fn () => throw_if(count($this->media->rooms()) === 2, new MediaServerUnavailableException('no answer')));
    groupsOpen()->assertServiceUnavailable();
    app()->instance(MediaServer::class, $this->media);
    expect(RoomRound::query()->exists())->toBeFalse()->and(Queue::pushed(EndRooms::class)->sole()->rooms)->toHaveCount(2);
    // Our server stopped after the rooms and before the rows, and no job came: the next minutes end what has no reason
    $orphan = array_diff(array_column($this->media->rooms(), 'name'), [$session->room_name]);
    groupsOpen()->assertCreated();
    groupsApart('a');
    $this->travel(2)->minutes();
    Artisan::call('rooms:settle');
    expect($orphan)->toHaveCount(1)->and($this->media->rooms())->toHaveCount(3)->and(array_intersect(array_column($this->media->rooms(), 'name'), $orphan))->toBe([]);
    $this->travel(8)->minutes();
    Artisan::call('rooms:settle');
    expect(RoomRound::query()->whereColumn('closed_at', 'closes_at')->count())->toBe(1)->and($this->media->rooms())->toHaveCount(3);
    $this->travel(1)->minutes();
    Artisan::call('rooms:settle');
    expect(array_column($this->media->rooms(), 'name'))->toBe([$session->room_name]);
});

test('what changes while the rooms are made stops the opening, and no room of it stays', function (Closure $change, int $status) {
    Event::fake([RoomGroupsChanged::class]);
    $session = groupsSession();
    groupsWhile('makeRoom', fn () => $change->call($this, $session));
    groupsOpen()->assertStatus($status);
    expect(Queue::pushed(EndRooms::class)->sole()->rooms)->toHaveCount(2)->and(RoomRound::query()->count())->toBe($status === 200 ? 1 : 0);
    Event::assertNotDispatched(RoomGroupsChanged::class);
})->with([
    'the host does not run it any more' => [fn () => $this->event->update(['host_id' => $this->c['other']->id]), 403],
    'an account is gone' => [fn () => DB::table('users')->where('id', $this->c['d']->id)->delete(), 409],
    'the team removes somebody' => [fn () => RoomSessionRemoval::query()->exists() || roomCall('DELETE', '/people/'.$this->c['d']->cuid, 'moderator')->assertNoContent(), 409],
    'somebody is no member any more' => [fn () => DB::table('community_members')->where('user_id', $this->c['d']->id)->delete(), 409],
    'another host was faster' => [fn (RoomSession $session) => RoomRound::query()->exists() || roomGroups($session, ['a', 'b'], ['c', 'd']), 200],
]);

test('a media server that started again: a lost room of a group is made again, and no place of before opens it', function () {
    $session = groupsSession();
    roomGroups($session, ['a', 'c'], ['b', 'd']);
    [$before] = [roomGoTo('a', 1), roomGoTo('c', 1), roomGoTo('b', 2), roomGoTo('b', null, ['device' => 'the phone'])];
    $this->media->restart();
    $this->travel(5)->seconds();
    roomCall('POST', '/place', 'a', ['device' => 'a', 'again' => true])->assertCreated();
    expect($this->media->join($before))->toBe(404)->and($this->media->rooms())->toHaveCount(1);
    roomCall('POST', '/place', 'c', ['device' => 'c', 'again' => true])->assertCreated()->assertJsonPath('data.group.number', 1);
    // Who went back to the session, with another device, comes back to the session
    expect(roomCall('POST', '/place', 'b', ['device' => 'the phone', 'again' => true])->assertCreated()->json('data'))->not->toHaveKey('group');
});

test('a lost room of a group gets its new name in the same moment as the others come back: they go to their group all the same', function () {
    $session = groupsSession();
    roomGroups($session, ['a', 'b'], ['c', 'd']);
    groupsApart('a', 'b');
    $this->media->restart();
    $isOn = true;
    // Our server stops between the row and the note
    DB::listen(static function (QueryExecuted $query) use (&$isOn): void {
        throw_if($isOn && str_starts_with($query->sql, 'update "room_groups" set "room_name"'), new RuntimeException('a stop'));
    });
    roomCall('POST', '/place', 'a', ['device' => 'a', 'again' => true])->assertServerError();
    $isOn = false;
    foreach (['b', 'a'] as $person) {
        roomCall('POST', '/place', $person, ['device' => $person, 'again' => true])->assertCreated()->assertJsonPath('data.group.number', 1);
    }
});

test('the room of the session is made again while a place in a group is signed: the place is good', function () {
    $session = groupsSession();
    roomGroups($session, ['a', 'b'], ['c', 'd']);
    groupsWhile('signPlace', function () use ($session): void {
        $this->media->endRoom($session->room_name);
        SessionRooms::withRoom(new SessionRoom($session->refresh()));
    });
    $place = roomCall('POST', '/place', 'a', ['device' => 'a', 'group' => RoomGroup::query()->where('position', 1)->sole()->cuid])->assertCreated()->json('data.token');
    expect($this->media->join($place))->toBe(101)->and(roomsWith('a'))->toContain(1);
});

test('the recording stops for the groups, nothing starts in a round, and each yes and no stays on the way there and back', function () {
    $this->recorder = recorderConfigured($this->media);
    $this->places = $this->numbers = new ArrayObject;
    $session = roomOpen();
    foreach (['host' => true, 'a' => true, 'b' => false, 'c' => true, 'd' => true] as $person => $isYes) {
        roomGoTo($person, null, ['recorded' => $isYes, 'notice_version' => RecordingNotice::version()]);
    }
    recordingRuns();
    expect(recordedPeople())->toBe(['a', 'c', 'd', 'host']);
    groupsOpen(['size' => 2, 'minutes' => 10])->assertCreated()->assertJsonPath('data.recording.state', null)->assertJsonPath('data.recording.last_ended_because', 'groups');
    // Who is not in the session reads an end by the team
    expect(roomCall('GET', '', 'admin')->json('data.recording.last_ended_because'))->toBe('asked');
    // Without an answer in the request: a move asks nothing again, also when the event announces the recording
    $this->event->update(['replay_expected' => true]);
    groupsApart('a', 'b');
    expect(Recording::query()->sole()->room_name)->toBe($session->room_name)->and(roomCall('GET', '', 'a')->json('data.recording.your_answer'))->toBeTrue()->and(roomCall('GET', '', 'b')->json('data.recording.your_answer'))->toBeFalse();
    roomCall('POST', '/recording', 'host')->assertConflict()->assertJsonPath('message', Recordings::NOT_NOW_MESSAGE);
    roomCall('DELETE', '/groups', 'host')->assertNoContent();
    groupsAllGo(null, 'a', 'b');
    recordingRuns();
    expect(recordedPeople())->toBe(['a', 'c', 'd', 'host'])->and(Recording::query()->count())->toBe(2);
    // Our server stops after the rows: the next look stops the recorder
    Event::listen(RoomGroupsChanged::class, static fn () => throw new RuntimeException('a stop'));
    groupsOpen()->assertServerError();
    expect(Recording::query()->latest('id')->firstOrFail()->stop_reason->value)->toBe('groups');
});

test('a yes on one device goes with that device to a group and back, and with no other one', function (?bool $atTheDoor, ?bool $expected) {
    recorderConfigured($this->media);
    $session = roomOpen();
    $notice = ['notice_version' => RecordingNotice::version()];
    groupsAllGo(null, 'host', 'b', 'c', 'd');
    $ask = fn (string $device, array $more): array => roomCall('POST', '/place', 'a', ['device' => $device, ...$more])->assertCreated()->json('data');
    $first = $ask('the laptop', ['recorded' => false, ...$notice]);
    $this->media->join($first['token']);
    // At the door of the second device they say this, and then yes on the first one
    $second = $ask('the phone', $atTheDoor === null ? [] : ['recorded' => $atTheDoor, ...$notice]);
    roomCall('PUT', '/answer', 'a', ['recorded' => true, 'place' => $first['id'], 'number' => 1, ...$notice])->assertSuccessful();
    $this->media->leave($session->room_name, $this->c['a']->cuid);
    $this->media->join($second['token']);
    roomGroups($session, ['a', 'b'], ['c', 'd']);
    foreach ([RoomGroup::query()->where('position', 1)->sole()->cuid, null] as $group) {
        $place = $ask('the phone', ['group' => $group])['id'];
        expect(roomCall('GET', "?place={$place}", 'a')->json('data.recording.your_answer'))->toBe($expected);
    }
    // What they say on this one goes with it
    roomCall('PUT', '/answer', 'a', ['recorded' => true, 'place' => $place, 'number' => 1, ...$notice])->assertSuccessful();
    $place = $ask('the phone', ['group' => null])['id'];
    expect(roomCall('GET', "?place={$place}", 'a')->json('data.recording.your_answer'))->toBeTrue();
})->with(['no' => [false, null], 'nothing' => [null, null]]);

test('an error right after the opening ends no room of the open round', function () {
    groupsSession();
    Event::listen('eloquent.created: '.RoomRound::class, static fn () => DB::afterCommit(static fn () => throw new RuntimeException('no queue')));
    groupsOpen()->assertServerError();
    expect(RoomRound::query()->whereNull('closed_at')->count())->toBe(1)->and(Queue::pushed(EndRooms::class)->all())->toBe([]);
});

test('the end of a session takes the event first, as the opening of groups does', function () {
    $session = groupsSession();
    $order = [];
    DB::listen(static function (QueryExecuted $query) use (&$order): void {
        if (preg_match('/^(?:select .* from "events" .* (for (?:key share|update))|update "room_sessions" set "ended_at"|select .* from "room_sessions" .* (for update))/', $query->sql, $found) === 1) {
            $order[] = str_contains($query->sql, '"events"') ? 'event' : 'session';
        }
    });
    groupsOpen()->assertCreated();
    expect($order)->toBe(['event', 'session']);
    $order = [];
    RoomSessions::end($session, KnowiiRoomEndReason::Empty);
    expect(array_slice($order, 0, 2))->toBe(['event', 'session']);
});

test('a live message that fails keeps nobody in the failed jobs, and the round opens all the same', function () {
    Broadcast::extend('broken', static fn () => new class extends NullBroadcaster
    {
        public function broadcast(array $channels, $event, array $payload = []): void
        {
            throw_if($event === RoomGroupsChanged::NAME, new BroadcastException('no answer'));
        }
    });
    config()->set('broadcasting.connections.broken', ['driver' => 'broken']);
    groupsSession();
    config()->set('broadcasting.default', 'broken');
    groupsOpen()->assertCreated();
    expect(DB::table('failed_jobs')->count())->toBe(0);
});

test('only the pages of the people in the session hear of a round, and the message names nobody', function () {
    Event::fake([RoomGroupsChanged::class]);
    groupsSession('host', 'a', 'b', 'c', 'd');
    groupsOpen()->assertCreated();
    groupsOpen()->assertOk();
    $this->media->leave(RoomSession::query()->sole()->room_name, $this->c['a']->cuid);
    DB::table('community_members')->where('user_id', $this->c['d']->id)->delete();
    roomCall('DELETE', '/groups', 'host')->assertNoContent();
    roomCall('DELETE', '/groups', 'host')->assertNoContent();
    $channels = Event::dispatched(RoomGroupsChanged::class)->flatten(1)->map(static fn (RoomGroupsChanged $event): array => array_map(strval(...), $event->broadcastOn()))->all();
    $expected = array_map(fn (string $name): string => 'private-user.'.$this->c[$name]->cuid, ['host', 'a', 'b', 'c', 'd']);
    sort($expected);
    expect($channels)->toBe([$expected, array_values(array_diff($expected, ['private-user.'.$this->c['d']->cuid]))])
        ->and(Event::dispatched(RoomGroupsChanged::class)->flatten(1)[0]->broadcastWith())->toBe(['community_cuid' => $this->c['community']->cuid, 'event_cuid' => $this->event->cuid]);
});

test('two hosts who open at the same moment get one round, and a close at that moment leaves one clear state', function () {
    withoutTestTransaction(function (): void {
        $start = now()->setTimestamp(time());
        $this->travelBack();
        roomsSetUp($this);
        $this->travelTo($start);
        $this->event->update(['starts_at' => now(), 'ends_at' => now()->addHour()]);
        $session = roomOpen();
        $people = User::factory()->count(6)->create()->each(fn (User $user) => $this->c['community']->users()->attach($user, ['role' => 'member']));
        $moment = microtime(true) + 6;
        $there = implode(',', [...$people->pluck('cuid'), $this->c['host']->cuid, $this->c['admin']->cuid]);
        $run = fn (string $person): Process => tap(new Process([PHP_BINARY, base_path('tests/Fixtures/rooms/publish-at.php'), DB::connection()->getDatabaseName(), (string) $this->c[$person]->id, (string) $this->event->id, (string) $moment, $there], base_path()))->start();
        $answers = array_merge(...array_map(static fn (Process $process): array => [$process->wait(), explode(' ', trim($process->getOutput() ?: $process->getErrorOutput()))][1], [$run('host'), $run('admin')]));
        // 20 times, half a second apart: one of the two opens, and the one who came second closes. A busy machine can make one of them late
        $rounds = RoomRound::query()->where('room_session_id', $session->id)->count();
        expect($answers)->toHaveCount(40)->and(array_diff($answers, ['new', 'there']))->toBe([])->and(array_count_values($answers)['new'])->toBe($rounds)
            ->and(RoomRound::query()->whereNull('closed_at')->count())->toBeLessThan(2)->and(DB::table('room_group_people')->count())->toBe($rounds * 7);
    });
});
