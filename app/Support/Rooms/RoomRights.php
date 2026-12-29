<?php

namespace App\Support\Rooms;

use App\Enums\KnowiiCommunityMemberRole;
use App\Exceptions\RoomRemovedException;
use App\Models\Event;
use App\Models\RoomSessionRemoval;
use App\Models\User;
use App\Policies\EventPolicy;
use App\Support\CommunityRoles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;

/**
 * The refusals of the live rooms (#1931, ADR 0092). The rules are in EventPolicy (joinRoom, runRoom, moderateRoom). A person who may
 * neither be in the room nor run it gets the answer of an event that does not exist (404), also when they see the event: nothing
 * says that a room is open. A person who may be there and not act on it gets a 403. A person whom the team removed from the open
 * session knows the room: the 404 says why, as long as they see the event (#1934).
 */
final class RoomRights
{
    /**
     * @throws ModelNotFoundException<Event>
     */
    public static function assertKnows(User $user, Event $event): void
    {
        self::unlessAllowed(Gate::forUser($user)->any(['joinRoom', 'runRoom'], $event), $user, $event);
    }

    /**
     * @throws ModelNotFoundException<Event>
     */
    public static function assertJoins(User $user, Event $event): void
    {
        self::unlessAllowed(Gate::forUser($user)->allows('joinRoom', $event), $user, $event);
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
     * Whom of these people the reader, who moderates the room, can remove from its session: never oneself, and only a person with a
     * lower role. A host removes every person whose role is member, also when the role of the host is member too. Only the owner and
     * the admins remove the host. One query for the roles, whatever the number of people
     *
     * @param  list<int>  $userIds
     * @return list<int>
     */
    public static function removable(User $reader, Event $event, array $userIds): array
    {
        $ranks = CommunityRoles::ranksOf($event->community, [$reader->id, ...$userIds]);
        $own = $ranks[$reader->id];
        $isTeam = $own >= CommunityRoles::rankOf(KnowiiCommunityMemberRole::Admin);
        $below = EventPolicy::isHost($reader, $event) ? max($own, CommunityRoles::rankOf(KnowiiCommunityMemberRole::Member) + 1) : $own;

        return array_values(array_filter($userIds, static fn (int $id): bool => $id !== $reader->id
            && ($event->host_id !== $id || $isTeam)
            && $ranks[$id] < $below));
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
    private static function unlessAllowed(bool $isAllowed, User $user, Event $event): void
    {
        if ($isAllowed) {
            return;
        }

        throw RoomSessionRemoval::holds($user, $event) && Gate::forUser($user)->allows('view', $event)
            ? RoomRemovedException::from($event)
            : self::notFound($event);
    }
}
