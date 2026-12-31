<?php

use App\Actions\Events\SetEventState;
use App\Contracts\Events\SetsEventStates;
use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiEventLocationVisibility;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiSpaceVisibility;
use App\Exceptions\BusinessException;
use App\Exceptions\RoomRemovedException;
use App\Models\ChatMessage;
use App\Models\EventAnswer;
use App\Models\User;
use App\Support\Rooms\RoomPlaces;
use App\Support\SessionChat;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;

/*
 * Who writes, who reads and who deletes in the chat of a session, at each moment (#1935, ADR 0103). The session before is over, with
 * one message of the member "other"; the member "member" said Yes to an event whose room is for the ones who said Yes.
 */

beforeEach(function () {
    roomsSetUp($this);
    $this->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);
    foreach (['member', 'other'] as $reader) {
        EventAnswer::factory()->to($this->event)->of($this->c[$reader])->yes()->create();
    }
    roomOpen();
    $this->before = ChatMessage::factory()->inSessionOf($this->event)->create(['author_id' => $this->c['other']->id]);
    roomCall('POST', '/end', 'host')->assertSuccessful();
    $this->travel(5)->minutes();
});

/**
 * The session that is open now, with the member and the other one in the room, and a message of the other one
 */
function sessionWithTwo(): ChatMessage
{
    roomOpen();
    foreach (['member', 'other', 'host'] as $reader) {
        roomEnter($reader);
    }

    return ChatMessage::factory()->inSessionOf(test()->event)->create(['author_id' => test()->c['other']->id]);
}

/**
 * What stops a write of this reader now. Null: nothing
 */
function writeRefusal(User $reader): ?string
{
    try {
        SessionChat::assertWrites($reader, test()->event->fresh());
    } catch (ModelNotFoundException|BusinessException $exception) {
        return $exception instanceof BusinessException ? $exception->getMessage() : $exception::class;
    }

    return null;
}

/**
 * The names of the messages that this reader gets
 *
 * @return list<string>
 */
function sessionMessagesOf(User $reader, ChatMessage $before): array
{
    $event = test()->event->fresh();
    if (Gate::forUser($reader)->denies('readChat', $event)) {
        return [];
    }

    return SessionChat::messagesFor($reader, $event)->orderBy('id')->pluck('id')->map(static fn (int $id): string => $id === $before->id ? 'before' : 'now')->all();
}

test('who writes, reads and deletes while the session is open', function (string $reader, ?string $refusal, array $reads, array $deletes) {
    $now = sessionWithTwo();
    $user = $this->c[$reader];

    expect(writeRefusal($user))->toBe($refusal)
        ->and(sessionMessagesOf($user, $this->before))->toBe($reads)
        ->and(array_keys(array_filter(['before' => $this->before, 'now' => $now], static fn (ChatMessage $message): bool => Gate::forUser($user)->allows('delete', $message))))->toBe($deletes);
})->with([
    'in the room' => ['member', null, ['before', 'now'], []],
    'the author, in the room' => ['other', null, ['before', 'now'], ['before', 'now']],
    'the host deletes no words of others' => ['host', null, ['before', 'now'], []],
    'an admin at the door' => ['admin', SessionChat::NOT_IN_THE_ROOM_MESSAGE, ['before', 'now'], ['before', 'now']],
    'a moderator without a Yes does not learn that the room is open' => ['moderator', ModelNotFoundException::class, ['before'], ['before']],
    'a person who is not a member' => ['outsider', ModelNotFoundException::class, [], []],
]);

test('who writes and reads when no session is open', function (Closure $change, string $refusal) {
    $now = sessionWithTwo();
    $change();
    $event = $this->event->fresh();

    foreach (['member', 'other', 'host', 'admin'] as $reader) {
        expect(writeRefusal($this->c[$reader]))->toBe($refusal, $reader);
    }
    // Everybody who can open the event reads all of it, and the author and the team delete
    foreach (['member', 'moderator', 'host'] as $reader) {
        expect(SessionChat::messagesFor($this->c[$reader], $event)->count())->toBe(2, $reader);
    }
    expect(Gate::forUser($this->c['moderator'])->allows('delete', $now->fresh()))->toBeTrue()
        ->and(Gate::forUser($this->c['other'])->allows('delete', $now->fresh()))->toBeTrue()
        ->and(Gate::forUser($this->c['other'])->allows('update', $now->fresh()))->toBeFalse()
        ->and(Gate::forUser($this->c['other'])->allows('react', $now->fresh()))->toBeFalse()
        ->and(Gate::forUser($this->c['outsider'])->allows('readChat', $event))->toBeFalse();
})->with([
    'closed by the host' => [fn () => roomCall('POST', '/end', 'host')->assertSuccessful(), SessionChat::OVER_MESSAGE],
    'the event is cancelled' => [fn () => app(SetsEventStates::class)->setState(test()->c['host'], test()->event->fresh(), ['state' => 'cancelled']), ModelNotFoundException::class],
    'the event has no room any more' => [function () {
        roomCall('POST', '/end', 'host')->assertSuccessful();
        test()->event->fresh()->update(['has_room' => false]);
    }, ModelNotFoundException::class],
    'the live rooms are switched off' => [fn () => config()->set('features.off', ['rooms']), SessionChat::OVER_MESSAGE],
]);

test('nobody writes before the first session, and nothing is there', function () {
    $this->before->delete();
    $this->event->roomSessions()->delete();

    expect(writeRefusal($this->c['member']))->toBe(RoomPlaces::NOT_OPEN_MESSAGE)
        ->and(sessionMessagesOf($this->c['member'], $this->before))->toBe([]);
});

test('a person who loses the access writes no more and reads what they still may', function (Closure $loss, string $refusal, array $reads) {
    sessionWithTwo();
    expect(writeRefusal($this->c['member']))->toBeNull();
    $loss();

    expect(writeRefusal($this->c['member']->fresh()))->toBe($refusal)
        ->and(sessionMessagesOf($this->c['member']->fresh(), $this->before))->toBe($reads);
})->with([
    'the Yes becomes a No' => [fn () => test()->event->answers()->where('user_id', test()->c['member']->id)->update(['answer' => KnowiiEventAnswer::No]), ModelNotFoundException::class, ['before']],
    'the team removes them from the room' => [fn () => roomCall('DELETE', '/people/'.test()->c['member']->cuid, 'host')->assertSuccessful(), RoomRemovedException::class, ['before']],
    'they leave the community' => [fn () => test()->c['community']->users()->detach(test()->c['member']), ModelNotFoundException::class, []],
    'they leave the room' => [fn () => test()->media->leave(SessionChat::openSessionOf(test()->event->fresh())->room_name, test()->c['member']->cuid), SessionChat::NOT_IN_THE_ROOM_MESSAGE, ['before', 'now']],
]);

test('a public space gives the chat to the members only', function () {
    $this->space->update(['visibility' => KnowiiSpaceVisibility::Public]);
    $event = $this->event->fresh();

    expect(Gate::forUser($this->c['outsider'])->allows('view', $event))->toBeTrue()
        ->and(Gate::forUser($this->c['outsider'])->allows('readChat', $event))->toBeFalse()
        ->and(Gate::forUser(null)->allows('readChat', $event))->toBeFalse()
        ->and(Gate::forUser($this->c['member'])->allows('readChat', $event))->toBeTrue();
});

test('a place that nobody uses does not write, and the note answers only when the media server does not', function () {
    roomOpen();
    roomCall('POST', '/place', 'member')->assertCreated();
    expect(writeRefusal($this->c['member']))->toBe(SessionChat::NOT_IN_THE_ROOM_MESSAGE);

    $this->media->fail();
    expect(writeRefusal($this->c['member']))->toBeNull();
    $this->media->fail();
    expect(writeRefusal($this->c['other']))->toBe(SessionChat::NOT_IN_THE_ROOM_MESSAGE);
});

test('only a message of the open session takes a reaction and an edit', function () {
    $now = sessionWithTwo();
    $marker = ChatMessage::factory()->inSessionOf($this->event)->create(['author_id' => $this->c['other']->id, 'deleted_at' => now()]);
    $may = fn (string $reader, string $ability): array => array_map(fn (ChatMessage $message): bool => Gate::forUser($this->c[$reader])->allows($ability, $message->fresh()), [$this->before, $now, $marker]);

    expect($may('member', 'react'))->toBe([false, true, false])
        ->and($may('other', 'update'))->toBe([false, true, false])
        ->and($may('member', 'update'))->toBe([false, false, false])
        ->and($may('moderator', 'react'))->toBe([false, false, false]);
});

test('an event with a message of a session does not go back to a draft', function () {
    $states = app(SetsEventStates::class);
    $this->event->answers()->delete();

    expect(fn () => $states->setState($this->c['host'], $this->event->fresh(), ['state' => 'draft']))->toThrow(BusinessException::class, SetEventState::CHATTED_MESSAGE);
    // A marker counts too: its thread can hold words
    $this->before->update(['deleted_at' => now(), 'body' => '']);
    expect(fn () => $states->setState($this->c['host'], $this->event->fresh(), ['state' => 'draft']))->toThrow(BusinessException::class, SetEventState::CHATTED_MESSAGE);
    $this->before->delete();
    expect($states->setState($this->c['host'], $this->event->fresh(), ['state' => 'draft'])->state)->toBe(KnowiiEventState::Draft);
});

test('without an answer of the media server, one write in some seconds waits for it, and the note answers the others', function () {
    roomOpen();
    foreach (['member', 'other'] as $reader) {
        roomEnter($reader);
    }
    $asked = function (int $writes): int {
        $this->media->calls = [];
        for ($write = 0; $write < $writes; $write++) {
            expect(writeRefusal($this->c['member']))->toBeNull();
        }

        return count(array_keys($this->media->calls, 'people', true));
    };
    expect($asked(3))->toBe(3);
    $this->media->fail(2);
    expect($asked(3))->toBe(1);
    $this->travel(SessionChat::ASKS_AGAIN_SECONDS + 1)->seconds();
    expect($asked(3))->toBe(1);
    // It answers again: each write asks
    $this->travel(SessionChat::ASKS_AGAIN_SECONDS + 1)->seconds();
    expect($asked(3))->toBe(3);
});
