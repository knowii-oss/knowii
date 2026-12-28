<?php

namespace App\Support\Rooms;

use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiEventLocationVisibility;
use App\Exceptions\BusinessException;
use App\Exceptions\RoomRefusedException;
use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * How many people the live room of an event takes (#1932, ADR 0092): ROOMS_MAX_PEOPLE, with one place for a person who runs it.
 *
 * - For every member: the first ones get in. A limit of places counts the Yes answers, and is at most the other places of the room;
 * - for the members who said Yes: a Yes is a place in the room, so there are never more of them than the room has. When the operator
 *   lowers the setting, the members who said Yes before keep their place, and the room of this event is as large as they need.
 */
final class RoomSize
{
    /**
     * The places for others than the person who runs the room
     */
    public static function places(): int
    {
        return RoomsSettings::maxPeople() - 1;
    }

    /**
     * How many Yes answers the event takes. Null: no limit
     */
    public static function limitOf(Event $event): ?int
    {
        return match (true) {
            ! RoomSessions::isInRoom($event) => $event->capacity,
            self::isForYes($event) => min($event->capacity ?? self::places(), self::places()),
            default => $event->capacity === null ? null : min($event->capacity, self::places()),
        };
    }

    /**
     * How many people the room of this event holds
     */
    public static function peopleOf(Event $event): int
    {
        $people = RoomsSettings::maxPeople();

        return self::isForYes($event) ? max($people, min($event->yesCount() + 1, RoomsSettings::MOST_PEOPLE)) : $people;
    }

    /**
     * A new limit of places, or "Room" on an event that has one, is not above the room. A stored one can be, when the operator
     * lowered the setting: then the room is the limit
     *
     * @throws ValidationException
     */
    public static function assertFits(?int $capacity): void
    {
        $places = self::places();
        if ($capacity !== null && $capacity > $places) {
            throw ValidationException::withMessages(['capacity' => self::words().' Choose '.($places === 1 ? '1 place.' : "{$places} places or fewer.")]);
        }
    }

    /**
     * "Room" and "Only the members who said Yes" together, on an event that has answers: each Yes needs a place
     *
     * @throws BusinessException
     */
    public static function assertHoldsAnswers(Event $event): void
    {
        $yes = self::isForYes($event) ? $event->yesCount() : 0;
        if ($yes > self::places()) {
            throw new BusinessException("{$yes} members said Yes. ".self::words().' Let every member in, or choose another address.');
        }
    }

    /**
     * Whether this person gets a place now
     *
     * @param  list<string>  $others  The accounts that are there or hold a place, without this person
     *
     * @throws RoomRefusedException
     */
    public static function assertFree(User $user, Event $event, array $others): void
    {
        $most = self::peopleOf($event);
        $count = count($others);
        $people = "{$count} of {$most} people are in the room.";
        if ($count >= $most) {
            throw new RoomRefusedException($people);
        }
        if (self::isForYes($event)) {
            if ($event->answerOf($user) !== KnowiiEventAnswer::Yes && $count + self::missing($event, $others) >= $most) {
                throw new RoomRefusedException('The other places are kept for the members who said Yes. Try again when one of them took the Yes back.');
            }

            return;
        }
        // Without a person who runs it the session ends after some minutes
        if ($count === $most - 1 && ! Gate::forUser($user)->allows('runRoom', $event) && ! RoomPlaces::holdSomebodyWhoRuns($others, $event)) {
            throw new RoomRefusedException($people.' The last place is for a person who runs it.');
        }
    }

    private static function isForYes(Event $event): bool
    {
        return $event->has_room && $event->location_visibility === KnowiiEventLocationVisibility::Going;
    }

    /**
     * How many members said Yes and are not there
     *
     * @param  list<string>  $there
     */
    private static function missing(Event $event, array $there): int
    {
        return $event->answers()->ofReaders()->where('answer', KnowiiEventAnswer::Yes->value)
            ->whereDoesntHave('user', static fn (Builder $user): Builder => $user->whereIn('cuid', $there))
            ->count();
    }

    /**
     * "A live room holds 12 people: the host and 11 more."
     */
    private static function words(): string
    {
        return 'A live room holds '.RoomsSettings::maxPeople().' people: the host and '.self::places().' more.';
    }
}
