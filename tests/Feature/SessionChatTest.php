<?php

use App\Contracts\Chat\CreatesChatMessages;
use App\Contracts\Chat\DeletesChatMessages;
use App\Contracts\Chat\UpdatesChatMessages;
use App\Contracts\Reactions\TogglesReactions;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiRoomEndReason;
use App\Events\Events\SessionChatChanged;
use App\Events\Spaces\SpaceContentChanged;
use App\Exceptions\BusinessException;
use App\Models\ChatMessage;
use App\Models\Event;
use App\Models\ModerationCase;
use App\Models\NotificationFollow;
use App\Models\RoomSession;
use App\Models\Space;
use App\Support\ChatWrites;
use App\Support\ItemDeleteRights;
use App\Support\SessionChat;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Validation\ValidationException;

/*
 * Writing, answering, editing, reacting and deleting in the chat of a session (#1935, ADR 0103), with the actions of the chat of a
 * space. Who may do it: SessionChatRightsTest.
 */

beforeEach(function () {
    roomsSetUp($this);
    roomOpen();
    foreach (['host', 'member', 'other'] as $reader) {
        roomEnter($reader);
    }
    $this->write = fn (string $reader, string $body, ?ChatMessage $parent = null): ChatMessage => app(CreatesChatMessages::class)->create($this->c[$reader], $this->event->fresh(), ['body' => $body, 'parent_cuid' => $parent?->cuid]);
});

test('a message, a reply, an edit, a reaction and a delete, as in a chat space', function () {
    $first = ($this->write)('member', '**Hello** @'.$this->c['other']->profile->username);
    expect($first->only(['space_id', 'conversation_id', 'event_id', 'community_id']))->toBe(['space_id' => null, 'conversation_id' => null, 'event_id' => $this->event->id, 'community_id' => $this->event->community_id])
        ->and($first->body_html)->toContain('<strong>Hello</strong>')
        ->and($first->mentions()->count())->toBe(1);

    $reply = ($this->write)('other', 'Hi', $first);
    expect($reply->parent_id)->toBe($first->id)->and($first->fresh()->reply_count)->toBe(1);
    expect(fn () => ($this->write)('member', 'Deeper', $reply))->toThrow(BusinessException::class, 'Threads have one level');

    $edited = app(UpdatesChatMessages::class)->update($this->c['member'], $first->fresh(), ['body' => 'Hello all']);
    expect($edited->body)->toBe('Hello all')->and($edited->edited_at)->not->toBeNull()->and($edited->mentions()->count())->toBe(0);
    expect(app(TogglesReactions::class)->toggle($this->c['other'], $first->fresh(), ['emoji' => '👍']))->toHaveCount(1);

    app(DeletesChatMessages::class)->delete($this->c['other'], $reply->fresh());
    expect($reply->fresh()->body)->toBe('')->and($first->fresh()->reply_count)->toBe(0);
    // Nobody follows a thread of a session
    expect(NotificationFollow::query()->count())->toBe(0);
    expect(fn () => ($this->write)('member', str_repeat('a', 10001)))->toThrow(ValidationException::class);
});

test('each change goes to the channel of the open session, with identifiers only, and to no channel after its end', function () {
    EventFacade::fake([SessionChatChanged::class, SpaceContentChanged::class]);
    $first = ($this->write)('member', 'Hello');
    $reply = ($this->write)('other', 'Hi', $first);
    app(UpdatesChatMessages::class)->update($this->c['member'], $first->fresh(), ['body' => 'Hello all']);
    app(TogglesReactions::class)->toggle($this->c['other'], $first->fresh(), ['emoji' => '👍']);
    app(DeletesChatMessages::class)->delete($this->c['other'], $reply->fresh());
    $channel = 'private-community.'.$this->c['community']->cuid.'.event.'.$this->event->cuid.'.session.'.SessionChat::openSessionOf($this->event)->cuid;

    roomCall('POST', '/end', 'host')->assertSuccessful();
    app(DeletesChatMessages::class)->delete($this->c['member'], $first->fresh());

    $sent = EventFacade::dispatched(SessionChatChanged::class)->map(fn (array $call): array => [$call[0]->name, $call[0]->broadcastOn()[0]->name, $call[0]->broadcastWith()])->all();
    $payload = fn (ChatMessage $message, ?ChatMessage $parent = null): array => ['event_cuid' => $this->event->cuid, 'message_cuid' => $message->cuid, 'parent_cuid' => $parent?->cuid];
    expect($sent)->toBe([
        ['session.message.created', $channel, $payload($first)],
        ['session.message.created', $channel, $payload($reply, $first)],
        ['session.message.updated', $channel, $payload($first)],
        ['session.reactions.changed', $channel, $payload($first)],
        ['session.message.deleted', $channel, $payload($reply, $first)],
    ]);
    // Nothing of a session goes to the channel of the space
    EventFacade::assertNotDispatched(SpaceContentChanged::class);
});

test('a message, an edit and a reaction are not saved when the session ends, or its event goes back to a draft, just before', function (Closure $change, string $act) {
    $first = ($this->write)('member', 'First');
    $isDone = false;
    EventFacade::listen(TransactionBeginning::class, function () use ($change, &$isDone): void {
        if (! $isDone) {
            $isDone = true;
            $change();
        }
    });

    expect(fn () => match ($act) {
        'message' => ($this->write)('member', 'Hello'),
        'edit' => app(UpdatesChatMessages::class)->update($this->c['member'], $first, ['body' => 'Changed']),
        'reaction' => app(TogglesReactions::class)->toggle($this->c['member'], $first, ['emoji' => '👍']),
    })->toThrow(BusinessException::class, SessionChat::OVER_MESSAGE)
        ->and($isDone)->toBeTrue()
        ->and(ChatMessage::query()->pluck('body')->all())->toBe(['First'])
        ->and($first->reactions()->count())->toBe(0);
})->with([
    'the session ends' => fn () => RoomSession::query()->open()->update(['ended_at' => now(), 'end_reason' => KnowiiRoomEndReason::Host]),
    'the event is a draft again' => fn () => Event::query()->whereKey(test()->event->id)->update(['state' => KnowiiEventState::Draft]),
])->with(['message', 'edit', 'reaction']);

test('a person who is not in the room changes nothing', function (string $reader, string $exception) {
    $message = ($this->write)('member', 'Hello');
    $own = ChatMessage::factory()->inSessionOf($this->event)->create(['author_id' => $this->c[$reader]->id]);

    expect(fn () => ($this->write)($reader, 'Hello'))->toThrow($exception)
        ->and(fn () => app(UpdatesChatMessages::class)->update($this->c[$reader], $own, ['body' => 'Changed']))->toThrow($exception)
        ->and(fn () => app(TogglesReactions::class)->toggle($this->c[$reader], $message, ['emoji' => '👍']))->toThrow($exception)
        ->and(ChatMessage::query()->count())->toBe(2)
        ->and($own->fresh()->body)->toBe($own->body)
        ->and($message->reactions()->count())->toBe(0);
})->with([
    'an admin at the door' => ['admin', BusinessException::class],
    'a person who is not a member' => ['outsider', ModelNotFoundException::class],
]);

test('a message of an earlier session takes no reply, no edit and no reaction, and its author deletes it', function () {
    $before = ($this->write)('member', 'Hello');
    roomCall('POST', '/end', 'host')->assertSuccessful();
    $this->travel(2)->minutes();
    roomOpen();
    foreach (['member', 'other'] as $reader) {
        roomEnter($reader);
    }

    expect(fn () => ($this->write)('other', 'Late', $before))->toThrow(BusinessException::class, SessionChat::NOT_OF_THIS_SESSION_MESSAGE)
        ->and(fn () => app(UpdatesChatMessages::class)->update($this->c['member'], $before->fresh(), ['body' => 'Changed']))->toThrow(AuthorizationException::class)
        ->and(fn () => app(TogglesReactions::class)->toggle($this->c['other'], $before->fresh(), ['emoji' => '👍']))->toThrow(AuthorizationException::class);
    app(DeletesChatMessages::class)->delete($this->c['member'], $before->fresh());
    expect($before->fresh()->isDeleted())->toBeTrue();
});

test('a reply is for a message of this chat only', function (Closure $other) {
    expect(fn () => ($this->write)('member', 'Hello', $other()))->toThrow(BusinessException::class, SessionChat::NOT_OF_THIS_SESSION_MESSAGE);
})->with([
    'of a chat space' => [fn () => ChatMessage::factory()->create()],
    'of another event' => [fn () => ChatMessage::factory()->inSessionOf(Event::factory()->inSpace(test()->space)->create())->create()],
]);

test('a session that ends while the text is on its way takes no message', function () {
    $session = SessionChat::assertWrites($this->c['member'], $this->event->fresh());
    roomCall('POST', '/end', 'host')->assertSuccessful();

    expect(fn () => DB::transaction(fn () => SessionChat::assertStillOpen($session)))->toThrow(BusinessException::class, SessionChat::OVER_MESSAGE)
        ->and(fn () => ($this->write)('member', 'Too late'))->toThrow(BusinessException::class, SessionChat::OVER_MESSAGE)
        ->and(ChatMessage::query()->count())->toBe(0);
});

test('the team deletes the words of a person with a lower role, with a rule and a statement; the host deletes none', function () {
    $message = ($this->write)('member', 'Buy this');

    expect(fn () => app(DeletesChatMessages::class)->delete($this->c['host'], $message, ['ground' => 'policy_spam']))->toThrow(AuthorizationException::class);
    // The list says it for each message: the space of the event decides, and its team ranks above the author
    foreach (['moderator' => true, 'member' => true, 'host' => false, 'other' => false] as $reader => $may) {
        ItemDeleteRights::attach($this->c[$reader], [$message]);
        expect($message->canDelete)->toBe($may, $reader);
    }
    app(DeletesChatMessages::class)->delete($this->c['moderator'], $message->fresh(), ['ground' => 'policy_spam']);

    expect($message->fresh()->isDeleted())->toBeTrue()
        ->and(ModerationCase::query()->where('author_id', $this->c['member']->id)->count())->toBe(1);
});

test('a duplicated event has no message', function () {
    ($this->write)('member', 'Hello');
    $copy = $this->actingAs($this->c['host'])->postJson('/api/v1/communities/'.$this->c['community']->cuid.'/spaces/'.$this->space->cuid.'/events/'.$this->event->cuid.'/duplicate')->assertSuccessful()->json('data.cuid');

    expect(Event::query()->where('cuid', $copy)->sole()->messages()->count())->toBe(0);
});

test('a message that is deleted while the media server answers takes no edit and no reaction', function () {
    $message = ($this->write)('member', 'Buy this');
    // What the request loaded before the wait
    $loaded = $message->fresh();
    app(DeletesChatMessages::class)->delete($this->c['moderator'], $message->fresh(), ['ground' => 'policy_spam']);

    expect(fn () => app(UpdatesChatMessages::class)->update($this->c['member'], $loaded, ['body' => 'Buy this now']))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(TogglesReactions::class)->toggle($this->c['other'], $loaded, ['emoji' => '👍']))->toThrow(ModelNotFoundException::class)
        ->and($message->fresh()->body)->toBe('')
        ->and($message->reactions()->count())->toBe(0);
});

test('the page that writes does not get its own message back, and a message holds the event with a shared lock', function () {
    EventFacade::fake([SessionChatChanged::class]);
    $locks = [];
    DB::listen(static function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/from "events".* for share$/', $query->sql) === 1) {
            $locks[] = DB::transactionLevel();
        }
    });
    request()->headers->set('X-Socket-ID', '1234.5678');
    ($this->write)('member', 'Hello');

    EventFacade::assertDispatched(SessionChatChanged::class, static fn (SessionChatChanged $change): bool => $change->socket === '1234.5678');
    // In the transaction of the message: "back to a draft" waits for it
    expect($locks)->toBe([DB::transactionLevel() + 1]);
});

test('a change of a message whose event went meanwhile says that the chat is gone', function (string $act) {
    $message = ($this->write)('member', 'Hello')->fresh();
    DB::table('events')->where('id', $this->event->id)->delete();

    expect(fn () => match ($act) {
        'edit' => app(UpdatesChatMessages::class)->update($this->c['member'], $message, ['body' => 'Other words']),
        'reaction' => app(TogglesReactions::class)->toggle($this->c['other'], $message, ['emoji' => '👍']),
        'delete' => app(DeletesChatMessages::class)->delete($this->c['member'], $message),
    })->toThrow(BusinessException::class, ChatWrites::GONE_MESSAGE);
})->with(['edit', 'reaction', 'delete']);
