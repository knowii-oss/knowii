<?php

use App\Constants;
use App\Contracts\Events\AnswersEvents;
use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiRoomEndReason;
use App\Http\Controllers\API\EventRoomApiController;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\Rooms\RoomNote;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomSessions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/*
 * The raised hands of a live room (#1935). The media server shows them to everybody, and the note of our server says whose hand may be up:
 * it goes with the person, whatever way they come in or go out.
 */

beforeEach(function () {
    roomsSetUp($this);
});

/**
 * This person raises the hand, or lowers it
 */
function handCall(User|string $reader, bool $isUp = true): int
{
    return roomCall('PATCH', '/place', $reader, ['hand' => $isUp])->status();
}

/**
 * The hands that everybody in the room sees, in their order
 *
 * @return list<string>
 */
function handsUp(): array
{
    $hands = [];
    foreach (roomCall('GET', '', 'host')->assertOk()->json('data.people') as $person) {
        if ($person['hand_raised_at'] !== null) {
            $hands[(string) array_find_key(test()->c, static fn ($account): bool => $account->cuid === $person['author']['cuid'])] = $person['hand_raised_at'];
        }
    }
    asort($hands);
    expect(array_unique($hands))->toHaveCount(count($hands));

    return array_keys($hands);
}

/**
 * The room is open, these people are in it, and each of them raises the hand
 */
function handRoom(string ...$people): RoomSession
{
    $session = roomOpen();
    roomEnter('host');
    foreach ($people as $person) {
        handReturns($person, false);
        expect(handCall($person))->toBe(204);
    }

    return $session;
}

/**
 * This person asks for a place and goes in with it
 */
function handReturns(string $person, bool $isAgain, string $device = 'laptop'): void
{
    $place = roomCall('POST', '/place', $person, ['device' => $device, 'again' => $isAgain])->assertCreated()->json('data.token');
    expect(test()->media->join($place))->toBe(101);
}

function handNote(RoomSession $session): ?array
{
    return Cache::get('rooms:hands:'.$session->cuid);
}

test('everybody in the room sees who raised a hand, in the order of our server', function () {
    // All of it in one millisecond, and then with a clock that went back
    handRoom('other', 'member');
    $this->travel(-5)->minutes();
    roomEnter('moderator');
    expect(handCall('moderator'))->toBe(204)->and(handsUp())->toBe(['other', 'member', 'moderator']);

    // A second time keeps the place in the line
    $this->travel(1)->minutes();
    expect(handCall('other'))->toBe(204)->and(handsUp())->toBe(['other', 'member', 'moderator'])
        ->and(roomCall('GET', '', 'member')->json('data.people.1.hand_raised_at'))->toBe('2026-11-10T09:00:00.000000Z');

    // Down, and up again behind the others
    expect(handCall('other', false))->toBe(204)->and(handCall('other', false))->toBe(204)->and(handsUp())->toBe(['member', 'moderator'])
        ->and(handCall('other'))->toBe(204)->and(handsUp())->toBe(['member', 'moderator', 'other']);
});

test('only a person who is in the open room raises a hand', function () {
    expect(handCall('member'))->toBe(404)->and(handCall('member', false))->toBe(204);
    $session = handRoom();
    expect(handCall('member'))->toBe(404)->and(handCall('member', false))->toBe(204)->and(handNote($session))->toBe([]);
    // The answer of an event that does not exist, before the fields
    $stranger = User::factory()->withUserProfile()->create();
    expect(handCall($stranger))->toBe(404)->and(handCall($stranger, false))->toBe(404);
    roomCall('PATCH', '/place', $stranger, ['hand' => 'yes'])->assertNotFound();

    roomEnter('member');
    foreach ([['hand' => 'yes'], ['hand' => true, 'camera' => true], ['hand' => true, 'screen' => false], []] as $wrong) {
        expect(roomCall('PATCH', '/place', 'member', $wrong)->assertBadRequest()->json('errors'))->toHaveKey('hand');
    }
    expect(handsUp())->toBe([]);
});

test('the people who moderate the room lower one hand, and nobody raises the hand of another person', function (string $reader) {
    handRoom('member', 'other');
    $path = '/people/'.$this->c['member']->cuid;
    if ($reader !== 'host') {
        roomEnter($reader);
    }

    roomCall('PATCH', $path, $reader, ['hand' => true])->assertBadRequest();
    roomCall('PATCH', $path, 'other', ['hand' => false])->assertForbidden();
    expect(handsUp())->toBe(['member', 'other']);
    roomCall('PATCH', $path, $reader, ['hand' => false])->assertOk()->assertJsonPath('data.people.1.hand_raised_at', null);
    expect(handsUp())->toBe(['other']);
})->with(['host', 'owner', 'admin', 'moderator']);

test('all hands go down at once, and one that came after the look at them stays up', function () {
    $session = handRoom('member', 'other');
    $seen = collect(roomCall('GET', '', 'host')->json('data.people'))->max('hand_raised_at');
    roomEnter('moderator');
    expect(handCall('moderator'))->toBe(204);

    roomCall('DELETE', '/hands', 'member', ['until' => $seen])->assertForbidden();
    roomCall('DELETE', '/hands', 'outsider')->assertNotFound();
    roomCall('DELETE', '/hands', 'host', ['until' => 'now or never'])->assertBadRequest();
    expect(handsUp())->toBe(['member', 'other', 'moderator']);
    roomCall('DELETE', '/hands', 'host', ['until' => $seen])->assertNoContent();
    expect(handsUp())->toBe(['moderator'])->and(array_keys(handNote($session)))->toBe([$this->c['moderator']->cuid]);

    // Without a moment: every hand, also the one of somebody who can still come back
    $this->media->leave($session->room_name, $this->c['moderator']->cuid);
    roomCall('DELETE', '/hands', 'moderator')->assertNoContent();
    roomCall('DELETE', '/hands', 'moderator')->assertNoContent();
    expect(handNote($session))->toBe([]);
    expect(roomCall('DELETE', '/hands', 'host')->headers->get('X-RateLimit-Limit'))->toBe((string) Constants::ROOM_PEOPLE_PER_MINUTE);
    roomCall('POST', '/end', 'host')->assertNoContent();
    roomCall('DELETE', '/hands', 'host')->assertNotFound();
});

test('a hand comes back with its person, at its place in the line', function (Closure $return) {
    $session = handRoom('member', 'other');
    $return->call($this, $session);
    expect(handsUp())->toBe(['member', 'other']);
    RoomPlaces::check(RoomSession::query()->open()->sole());
    expect(handsUp())->toBe(['member', 'other']);
})->with([
    'after a lost connection' => [function (RoomSession $session) {
        $this->media->leave($session->room_name, $this->c['member']->cuid);
        $this->travel(1)->minutes();
        RoomPlaces::check($session);
        handReturns('member', true);
    }],
    'on another device, while they are there' => [fn () => handReturns('member', false, 'phone')],
    'in the next room of the session' => [function (RoomSession $session) {
        $this->media->endRoom($session->room_name);
        roomEnter('host');
        foreach (['other', 'member'] as $person) {
            handReturns($person, true);
        }
    }],
]);

test('a hand stays down for a person who comes in anew, and one that went down meanwhile does too', function () {
    $session = handRoom('member', 'other');
    foreach (['member', 'other'] as $person) {
        $this->media->leave($session->room_name, $this->c[$person]->cuid);
    }
    // A tab that closed, and then the door
    handReturns('member', false);
    expect(handsUp())->toBe([])->and(array_keys(handNote($session)))->toBe([$this->c['other']->cuid]);

    // The place was signed with the hand, and the team lowers all hands before it opens the room
    $place = roomCall('POST', '/place', 'other', ['device' => 'laptop', 'again' => true])->json('data.token');
    roomCall('DELETE', '/hands', 'host')->assertNoContent();
    expect($this->media->join($place))->toBe(101)->and(handsUp())->toBe(['other']);
    RoomPlaces::check($session);
    expect(handsUp())->toBe([]);

    // The other way: a place of before the hand
    $before = roomEnter('other');
    expect(handCall('other'))->toBe(204)->and($this->media->join($before))->toBe(101)->and(handsUp())->toBe([]);
    RoomPlaces::check($session);
    expect(handsUp())->toBe(['other']);
});

test('a hand goes with its person', function (Closure $go) {
    $session = handRoom('other', 'member');
    $go->call($this, $session);
    expect(array_keys(handNote($session)))->toBe([$this->c['other']->cuid]);
})->with([
    'they leave' => [fn () => roomCall('DELETE', '/place', 'member')->assertNoContent()],
    'the team removes them' => [fn () => roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertNoContent()],
    'they take their Yes back' => [function () {
        foreach (['member', 'other'] as $person) {
            app(AnswersEvents::class)->answer(User::query()->findOrFail($this->c[$person]->id), $this->event, ['answer' => 'yes']);
        }
        DB::table('events')->update(['location_visibility' => 'going']);
        app(AnswersEvents::class)->answer(User::query()->findOrFail($this->c['member']->id), $this->event->refresh(), ['answer' => 'no']);
    }],
    'they leave the community' => [function () {
        $this->c['community']->users()->detach($this->c['member']);
        RoomPlaces::checkAll();
    }],
    'they do not come back' => [function (RoomSession $session) {
        $this->media->leave($session->room_name, $this->c['member']->cuid);
        foreach (range(1, RoomNote::MINUTES) as $minute) {
            expect(handNote($session))->toHaveCount(2);
            RoomPlaces::check($session);
            $this->travel(1)->minutes();
        }
    }],
]);

test('the hands go with the session, also the one that is raised while it ends', function () {
    $session = handRoom('member');
    roomCall('POST', '/end', 'host')->assertNoContent();
    expect(handNote($session))->toBeNull();

    $this->travel(1)->minutes();
    $next = roomOpen();
    roomEnter('host');
    roomEnter('member');
    roomEnter('other');
    expect(handsUp())->toBe([])->and(handCall('other'))->toBe(204);
    whenAHandIsShown(function (Closure $show) use ($next): bool {
        RoomSessions::end($next, KnowiiRoomEndReason::Host);

        return $show();
    });
    expect(handCall('member'))->toBe(404)->and(handNote($next))->toBeNull();
});

/**
 * Each hand that goes to the media server from now on goes through this function first
 *
 * @param  Closure(Closure(): bool): bool  $do
 */
function whenAHandIsShown(Closure $do): void
{
    $media = test()->media;
    $mock = Mockery::mock(MediaServer::class);
    foreach (['people', 'rooms', 'signPlace', 'removePerson', 'endRoom', 'allow'] as $method) {
        $mock->allows($method)->andReturnUsing(static fn (...$given) => $media->{$method}(...$given));
    }
    $isDone = false;
    $mock->allows('showHand')->andReturnUsing(function (string $room, string $identity, ?int $raisedAt) use ($media, $do, &$isDone): bool {
        $show = static fn (): bool => $media->showHand($room, $identity, $raisedAt);
        if ($isDone) {
            return $show();
        }
        $isDone = true;

        return $do($show);
    });
    app()->instance(MediaServer::class, $mock);
}

test('two people who raise the hand at the same moment never have one place in the line', function () {
    Sleep::fake(syncWithCarbon: true);
    $session = handRoom();
    roomEnter('member');
    roomEnter('other');
    // The first one has a time, and nobody sees it yet: here comes the second one, who waits and asks again
    $second = null;
    whenAHandIsShown(function (Closure $show) use (&$second): bool {
        $second = handCall('other');

        return $show();
    });
    expect(handCall('member'))->toBe(204)->and($second)->toBe(503)->and(handCall('other'))->toBe(204)
        ->and(handsUp())->toBe(['member', 'other'])->and(handNote($session))->toHaveCount(2);
});

test('the first one who asked is the first one in the line, also when somebody else is faster at the lock', function () {
    $session = handRoom();
    roomEnter('member');
    roomEnter('other');
    $lock = Cache::lock('rooms:hands:'.$session->cuid.':lock', 60);
    $lock->get();
    $second = null;
    Sleep::fake(syncWithCarbon: true);
    // The first one waits, and the second one asks at the moment when the lock is free
    Sleep::whenFakingSleep(function () use ($lock, &$second): void {
        if ($second === null) {
            $second = 0;
            $lock->release();
            $second = handCall('other');
        }
    });
    expect(handCall('member'))->toBe(204)->and($second)->toBe(204)->and(handsUp())->toBe(['member', 'other']);
});

test('a cache that is emptied takes no hand away, and a hand that went down stays down', function (Closure $next, array $line) {
    $session = handRoom('member', 'other');
    roomEnter('moderator');
    Cache::flush();
    $next->call($this, $session);
    expect(handsUp())->toBe($line);
    RoomPlaces::check($session);
    expect(handsUp())->toBe($line)->and(collect(handNote($session))->sort()->keys()->all())->toBe(array_map(fn (string $one): string => $this->c[$one]->cuid, $line));
})->with([
    'the check of each minute' => [fn (RoomSession $session) => RoomPlaces::check($session), ['member', 'other']],
    'the next hand' => [fn () => expect(handCall('moderator'))->toBe(204), ['member', 'other', 'moderator']],
    'one that goes down' => [fn () => expect(handCall('member', false))->toBe(204), ['other']],
    'all of them' => [fn () => roomCall('DELETE', '/hands', 'host')->assertNoContent(), []],
    'another device' => [fn () => handReturns('member', false, 'phone'), ['member', 'other']],
]);

test('a person who leaves while they raise the hand has none', function () {
    $session = handRoom();
    roomEnter('member');
    whenAHandIsShown(function (Closure $show) use ($session): bool {
        $this->media->leave($session->room_name, $this->c['member']->cuid);

        return $show();
    });
    expect(handCall('member'))->toBe(404)->and(handNote($session))->toBe([]);
});

test('without an answer of the media server a hand stays as it was, and one that goes down follows', function () {
    $session = handRoom('member');
    roomEnter('other');
    $this->media->fail();
    roomCall('PATCH', '/place', 'other', ['hand' => true])->assertServiceUnavailable()->assertJsonPath('message', EventRoomApiController::NO_ANSWER_MESSAGE);
    RoomPlaces::check($session);
    expect(handsUp())->toBe(['member']);

    $this->media->fail();
    expect(handCall('member', false))->toBe(503)->and(handsUp())->toBe(['member']);
    RoomPlaces::check($session);
    expect(handsUp())->toBe([]);
});

test('no log line says who raised a hand, and the note holds no more than who and since when', function () {
    $lines = [];
    Log::listen(static function ($line) use (&$lines): void {
        $lines[] = $line->message;
    });
    $session = handRoom('member', 'other');
    $lines = [];
    roomCall('PATCH', '/people/'.$this->c['other']->cuid, 'host', ['hand' => false])->assertOk();
    expect(handNote($session))->toBe([$this->c['member']->cuid => now()->getTimestampMs()]);
    roomCall('DELETE', '/hands', 'host')->assertNoContent();
    expect($lines)->toBe([]);
});
