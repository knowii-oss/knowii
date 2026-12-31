<?php

use App\Contracts\Events\AnswersEvents;
use App\Contracts\Events\UpdatesEvents;
use App\Contracts\Realtime\EndsLiveConnections;
use App\Enums\KnowiiEventLocationVisibility;
use App\Events\Events\SessionChatChanged;
use App\Models\EventAnswer;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\Rooms\RoomNote;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * The live channel of the chat of a session (#1935, ADR 0103): who hears it, and that a person who may not join any more loses every
 * live connection (ADR 0075), so each of their channels asks its rule again.
 */

beforeEach(function () {
    roomsSetUp($this);
    $this->ended = new ArrayObject;
    app()->instance(EndsLiveConnections::class, new class($this->ended) implements EndsLiveConnections
    {
        public function __construct(private readonly ArrayObject $ended) {}

        public function endFor(string $userCuid): void
        {
            $this->ended[] = $userCuid;
        }
    });
});

/**
 * The status of the authorization of the channel of a session. Each reader has a connection of their own: one belongs to one account
 */
function sessionChannelStatus(string $reader, RoomSession $session, ?string $channel = null): int
{
    $channel ??= SessionChatChanged::channelOf(test()->event, $session);

    return withCheckingBroadcaster(function () use ($reader, $channel): TestResponse {
        newBrowser();

        return test()->actingAs(User::query()->findOrFail(test()->c[$reader]->id))->postJson('/broadcasting/auth', ['socket_id' => '1234.'.test()->c[$reader]->id, 'channel_name' => 'private-'.$channel]);
    })->status();
}

/**
 * Only the ones who said Yes may join
 */
function onlyForYes(string ...$readers): void
{
    test()->event->update(['location_visibility' => KnowiiEventLocationVisibility::Going]);
    foreach ($readers as $reader) {
        EventAnswer::factory()->to(test()->event)->of(test()->c[$reader])->yes()->create();
    }
}

test('the channel is for the people who have a place in the open session', function () {
    $session = roomOpen();
    expect(roomCall('GET', '', 'member')->json('data.session'))->toBe($session->cuid)
        ->and(sessionChannelStatus('member', $session))->toBe(403);
    roomEnter('member');
    expect(sessionChannelStatus('member', $session))->toBe(200)
        ->and(sessionChannelStatus('admin', $session))->toBe(403)
        ->and(sessionChannelStatus('outsider', $session))->toBe(403)
        ->and(sessionChannelStatus('member', $session, str_replace($this->c['community']->cuid, 'nothinghere', SessionChatChanged::channelOf($this->event, $session))))->toBe(403);

    roomCall('DELETE', '/place', 'member')->assertNoContent();
    expect(sessionChannelStatus('member', $session))->toBe(403);

    // The channel of a session that is over never opens the one of the next
    $this->travel(5)->seconds();
    roomEnter('member');
    roomCall('POST', '/end', 'host')->assertSuccessful();
    expect(sessionChannelStatus('member', $session))->toBe(403);
    $this->travel(5)->seconds();
    $next = roomOpen();
    roomEnter('member');
    expect(sessionChannelStatus('member', $session))->toBe(403)->and(sessionChannelStatus('member', $next))->toBe(200);
});

test('a person who may not join any more loses the live connections at once, also when the media server does not answer', function (Closure $before, Closure $change, bool $isLost, string $person = 'member') {
    $before();
    $session = roomOpen();
    roomEnter('owner');
    roomEnter($person);
    expect(sessionChannelStatus($person, $session))->toBe(200);
    $this->media->fail(100);

    DB::transaction(function () use ($change): void {
        $change();
        expect($this->ended->getArrayCopy())->toBe([]);
    });

    expect(array_values(array_unique($this->ended->getArrayCopy())))->toBe($isLost ? [$this->c[$person]->cuid] : [])
        ->and(sessionChannelStatus($person, $session))->toBe($isLost ? 403 : 200)
        ->and(sessionChannelStatus('owner', $session))->toBe(200);
})->with([
    'the Yes becomes a No' => [fn () => onlyForYes('member'), fn () => app(AnswersEvents::class)->answer(test()->c['member'], test()->event->fresh(), ['answer' => 'no']), true],
    'the answer is cleared' => [fn () => onlyForYes('member'), fn () => app(AnswersEvents::class)->clear(test()->c['member'], test()->event->fresh()), true],
    'a No in an event for every member' => [fn () => null, fn () => app(AnswersEvents::class)->answer(test()->c['member'], test()->event->fresh(), ['answer' => 'no']), false],
    'the event is for the ones who said Yes now' => [fn () => null, fn () => app(UpdatesEvents::class)->update(test()->c['owner'], test()->event->fresh(), ['location_visibility' => 'going']), true],
    'another host' => [fn () => onlyForYes(), fn () => app(UpdatesEvents::class)->update(test()->c['owner'], test()->event->fresh(), ['host_cuid' => test()->c['admin']->cuid]), true, 'host'],
]);

test('a person who left the room long ago and says No loses the live connections too', function () {
    onlyForYes('member');
    $session = roomOpen();
    roomEnter('member');
    roomCall('DELETE', '/place', 'member')->assertNoContent();
    $this->travel(RoomNote::MINUTES + 1)->minutes();
    expect(RoomNote::read($session))->not->toHaveKey($this->c['member']->cuid);

    app(AnswersEvents::class)->answer($this->c['member'], $this->event->fresh(), ['answer' => 'no']);

    expect($this->ended->getArrayCopy())->toBe([$this->c['member']->cuid]);
});

test('a person whom the team removes loses the live connections too', function () {
    $session = roomOpen();
    foreach (['host', 'member'] as $reader) {
        roomEnter($reader);
    }
    roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertSuccessful();

    expect(array_values(array_unique($this->ended->getArrayCopy())))->toBe([$this->c['member']->cuid])
        ->and(sessionChannelStatus('member', $session))->toBe(403)
        ->and(sessionChannelStatus('host', $session))->toBe(200);
});

test('an answer that takes no right away ends no connection, whether the room is open or not', function (?string $before, ?string $answer, bool $isOpen) {
    onlyForYes();
    if ($before !== null) {
        app(AnswersEvents::class)->answer($this->c['member'], $this->event->fresh(), ['answer' => $before]);
    }
    if ($isOpen) {
        roomOpen();
    }

    $answer === null
        ? app(AnswersEvents::class)->clear($this->c['member'], $this->event->fresh())
        : app(AnswersEvents::class)->answer($this->c['member'], $this->event->fresh(), ['answer' => $answer]);

    expect($this->ended->getArrayCopy())->toBe([]);
})->with([
    'a first No' => [null, 'no'],
    'the same No again' => ['no', 'no'],
    'nothing to clear' => [null, null],
    'a No is cleared' => ['no', null],
    'a No becomes a Yes' => ['no', 'yes'],
])->with(['open' => [true], 'not open' => [false]]);

test('a person whom the team removes loses the live connections also when the note of the session is gone', function () {
    $session = roomOpen();
    foreach (['host', 'member'] as $reader) {
        roomEnter($reader);
    }
    RoomNote::forget($session);
    roomCall('DELETE', '/people/'.$this->c['member']->cuid, 'host')->assertSuccessful();

    expect(array_values(array_unique($this->ended->getArrayCopy())))->toBe([$this->c['member']->cuid]);
});
