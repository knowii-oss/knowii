<?php

namespace App\Support\Rooms;

use App\Models\Event;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;

/**
 * The refusals of the live rooms (#1931, ADR 0092). The rules are in EventPolicy (joinRoom, runRoom, moderateRoom). A person who may
 * neither be in the room nor run it gets the answer of an event that does not exist (404), also when they see the event: nothing
 * says that a room is open. A person who may be there and not act on it gets a 403.
 */
final class RoomRights
{
    /**
     * @throws ModelNotFoundException<Event>
     */
    public static function assertKnows(User $user, Event $event): void
    {
        self::unlessAllowed(Gate::forUser($user)->any(['joinRoom', 'runRoom'], $event), $event);
    }

    /**
     * @throws ModelNotFoundException<Event>
     */
    public static function assertJoins(User $user, Event $event): void
    {
        self::unlessAllowed(Gate::forUser($user)->allows('joinRoom', $event), $event);
    }

    /**
     * @throws ModelNotFoundException<Event>|AuthorizationException
     */
    public static function assertRuns(User $user, Event $event): void
    {
        self::assertKnows($user, $event);
        Gate::forUser($user)->authorize('runRoom', $event);
    }

    /**
     * @throws ModelNotFoundException<Event>|AuthorizationException
     */
    public static function assertModerates(User $user, Event $event): void
    {
        self::assertKnows($user, $event);
        Gate::forUser($user)->authorize('moderateRoom', $event);
    }

    /**
     * @return ModelNotFoundException<Event>
     */
    public static function notFound(Event $event): ModelNotFoundException
    {
        /** @var ModelNotFoundException<Event> $exception */
        $exception = new ModelNotFoundException;

        return $exception->setModel(Event::class, [$event->cuid]);
    }

    /**
     * @throws ModelNotFoundException<Event>
     */
    private static function unlessAllowed(bool $isAllowed, Event $event): void
    {
        if (! $isAllowed) {
            throw self::notFound($event);
        }
    }
}
