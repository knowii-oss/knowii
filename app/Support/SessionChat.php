<?php

namespace App\Support;

use App\Contracts\Rooms\MediaServer;
use App\Enums\KnowiiEventState;
use App\Exceptions\BusinessException;
use App\Exceptions\MediaServerException;
use App\Models\ChatMessage;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\Rooms\MediaPerson;
use App\Support\Rooms\RoomNote;
use App\Support\Rooms\RoomPlaces;
use App\Support\Rooms\RoomRights;
use App\Support\Rooms\RoomSessions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

/**
 * The chat of the sessions of an event (#1935, ADR 0103): which messages a person reads, and who writes at this moment. The rights are
 * EventPolicy::readChat and EventPolicy::writeChat.
 *
 * Two sessions of one event never overlap, so the time says which messages are of the open one. A reader who may not join the room does
 * not learn that it is open: they get the messages of before, and nothing says that there are others.
 */
final class SessionChat
{
    public const string OVER_MESSAGE = 'The session is over.';

    public const string NOT_IN_THE_ROOM_MESSAGE = 'Join the session to write in its chat.';

    public const string NOT_OF_THIS_SESSION_MESSAGE = 'This message is not of the open session.';

    /**
     * After a call without an answer, one write in so many seconds asks the media server, and the others take the note at once
     */
    public const int ASKS_AGAIN_SECONDS = 5;

    private const string NO_ANSWER_KEY = 'rooms:chat:no-answer';

    private const string ASKED_KEY = 'rooms:chat:asked';

    /**
     * The open session of the event. Null also when the live rooms are switched off: nobody is in a room then
     */
    public static function openSessionOf(Event $event): ?RoomSession
    {
        return RoomSessions::isInRoom($event) ? RoomSessions::openOf($event) : null;
    }

    /**
     * The messages of the event that this person reads. The caller asks assertReads() or EventPolicy::readChat first
     *
     * @return Builder<ChatMessage>
     */
    public static function messagesFor(User $reader, Event $event): Builder
    {
        /** @var Builder<ChatMessage> $messages */
        $messages = ChatMessage::query()->where('event_id', $event->id);
        $session = self::openSessionOf($event);

        return $session === null || Gate::forUser($reader)->allows('joinRoom', $event)
            ? $messages
            : $messages->where('created_at', '<', $session->opened_at);
    }

    public static function reads(User $reader, ChatMessage $message): bool
    {
        $event = $message->event;

        return $event !== null
            && Gate::forUser($reader)->allows('readChat', $event)
            && self::messagesFor($reader, $event)->whereKey($message->id)->exists();
    }

    /**
     * A chat, or a message, that the person may not read answers as one that does not exist
     *
     * @throws ModelNotFoundException<Event>
     */
    public static function assertReads(User $reader, Event $event, ?ChatMessage $message = null): void
    {
        $isRead = $message === null ? Gate::forUser($reader)->allows('readChat', $event) : self::reads($reader, $message);
        if (! $isRead) {
            throw RoomRights::notFound($event);
        }
    }

    /**
     * Whether the message is of the open session: only such a message takes a reply, a reaction and an edit
     */
    public static function isOfOpenSession(ChatMessage $message): bool
    {
        $session = $message->event === null ? null : self::openSessionOf($message->event);

        return $session !== null && $message->created_at >= $session->opened_at;
    }

    /**
     * Gives each message its session: the last one that opened before it. Only for messages that the person reads
     *
     * @param  iterable<ChatMessage>  $messages
     */
    public static function nameSessions(Event $event, iterable $messages): void
    {
        $sessions = RoomSession::query()->where('event_id', $event->id)->orderByDesc('opened_at')->get(['cuid', 'opened_at']);
        foreach ($messages as $message) {
            $message->session = $sessions->first(static fn (RoomSession $session): bool => $session->opened_at <= $message->created_at);
        }
    }

    /**
     * How many messages and replies of its sessions this person reads now, without the deleted ones. Null: they do not read the chat
     */
    public static function countFor(User $reader, Event $event): ?int
    {
        return Gate::forUser($reader)->allows('readChat', $event) ? self::messagesFor($reader, $event)->whereNull('deleted_at')->count() : null;
    }

    /**
     * The person writes, answers, edits or reacts now: they may join, the room is open, and they are in it. Each write asks the media
     * server once, so never call this inside a transaction
     *
     * @param  ChatMessage|null  $message  The one that the person edits or reacts to: it can be deleted while the media server answers
     *
     * @throws ModelNotFoundException<Event> The person may not join, whether the room is open or not. Or the message is deleted
     * @throws BusinessException The room is not open, or the person is not in it
     */
    public static function assertWrites(User $user, Event $event, ?ChatMessage $message = null): RoomSession
    {
        RoomRights::assertJoins($user, $event);
        $session = self::openSessionOf($event);
        if ($session === null) {
            throw new BusinessException(RoomSessions::lastEndedOf($event) === null ? RoomPlaces::NOT_OPEN_MESSAGE : self::OVER_MESSAGE);
        }
        if (! in_array($user->cuid, self::peopleIn($session), true)) {
            throw new BusinessException(self::NOT_IN_THE_ROOM_MESSAGE);
        }
        if ($message !== null && ! $message->isDeleted() && ChatMessage::query()->whereKey($message->id)->whereNull('deleted_at')->doesntExist()) {
            throw RoomRights::notFound($event);
        }

        return $session;
    }

    /**
     * The ones among these people who may join now and are not in the room: they do not read what somebody writes to them there. Asks the
     * media server once
     *
     * @param  Collection<int, User>  $people
     * @return Collection<int, User>
     */
    public static function awayFrom(Event $event, Collection $people): Collection
    {
        $session = self::openSessionOf($event);
        $there = $session === null ? [] : self::peopleIn($session);

        return $people->filter(static fn (User $user): bool => ! in_array($user->cuid, $there, true) && Gate::forUser($user)->allows('joinRoom', $event))->values();
    }

    /**
     * Whether the person may hear the live updates of this session: it is the open one, they may join it, and they have a place in it
     */
    public static function hears(User $user, Event $event, string $sessionCuid): bool
    {
        $session = self::openSessionOf($event);

        return $session?->cuid === $sessionCuid
            && Gate::forUser($user)->allows('joinRoom', $event)
            && in_array($user->cuid, self::withPlace($session), true);
    }

    /**
     * In the transaction that writes the message: the event is still published and its session is still open. The shared lock holds
     * the event so until the commit: messages do not wait for each other, and "back to a draft" waits for them
     *
     * @throws BusinessException
     */
    public static function assertStillOpen(RoomSession $session): void
    {
        $event = Event::query()->whereKey($session->event_id)->sharedLock()->first(['id', 'state']);
        if ($event?->state !== KnowiiEventState::Published || ! RoomSession::query()->open()->whereKey($session->id)->exists()) {
            throw new BusinessException(self::OVER_MESSAGE);
        }
    }

    /**
     * The accounts of the people in the room. The note of the session holds also a place that nobody uses, so it answers only when the
     * media server does not
     *
     * @return list<string>
     */
    public static function peopleIn(RoomSession $session): array
    {
        $isSilent = Cache::has(self::NO_ANSWER_KEY);
        if ($isSilent && ! Cache::add(self::ASKED_KEY, true, self::ASKS_AGAIN_SECONDS)) {
            return self::withPlace($session);
        }
        try {
            $people = MediaPerson::counted(app(MediaServer::class)->people($session->room_name));
        } catch (MediaServerException) {
            Cache::put(self::NO_ANSWER_KEY, true, 60);
            Cache::put(self::ASKED_KEY, true, self::ASKS_AGAIN_SECONDS);

            return self::withPlace($session);
        }
        if ($isSilent) {
            Cache::forget(self::NO_ANSWER_KEY);
        }

        return $people;
    }

    /**
     * The messages of the open sessions, among these ones: only these can be hidden from a reader of the event
     *
     * @param  list<int>  $ids
     * @return Collection<int, ChatMessage>
     */
    public static function ofOpenSessions(array $ids): Collection
    {
        return $ids === [] ? new Collection : ChatMessage::query()->whereIntegerInRaw('id', $ids)
            ->whereExists(RoomSession::query()->open()->whereColumn('room_sessions.event_id', 'chat_messages.event_id')->whereColumn('room_sessions.opened_at', '<=', 'chat_messages.created_at'))
            // All that the policy of an event reads, for the events of several spaces at once
            ->with(['event.community', 'event.space.community', 'event.space.accessGroups', 'event.space.spaceGroup.accessGroups'])->get();
    }

    /**
     * The accounts that hold a place in the session, as its note says
     *
     * @return list<string>
     */
    public static function withPlace(RoomSession $session): array
    {
        return array_map(strval(...), array_keys(array_filter(RoomNote::read($session), static fn (array $entry): bool => $entry['given'] !== null)));
    }
}
