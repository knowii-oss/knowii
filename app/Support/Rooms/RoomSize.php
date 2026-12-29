<?php

namespace App\Support\Rooms;

use App\Enums\KnowiiEventAnswer;
use App\Enums\KnowiiEventLocationVisibility;
use App\Exceptions\BusinessException;
use App\Exceptions\RoomRefusedException;
use App\Models\Event;
use App\Models\EventAnswer;
use App\Models\RoomSessionRemoval;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * How many people the live room of an event takes (#1932, ADR 0092): ROOMS_MAX_PEOPLE, with one place for a person who runs it.
 *
 * - For every member: the first ones get in. A limit of places counts the Yes answers, and is at most the other places of the room;
 * - for the members who said Yes: a Yes is a place in the room, so there are never more of them than the room has, and a member who
 *   said Yes is never refused at the door. The room of this event is as large as they need, also when the operator lowers the setting. A
 *   member whom the team removed from the session keeps no place: they cannot come back to it.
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
     * How many people the room of this event holds now. For the members who said Yes, it is as large as their answers and the people
     * without a Yes who are in it: so a member who says Yes later finds a place too
     *
     * @param  list<string>  $there  The accounts that are there or hold a place
     */
    public static function peopleOf(Event $event, array $there = []): int
    {
        $people = RoomsSettings::maxPeople();
        if (! self::isForYes($event)) {
            return $people;
        }
        // One place at least is for a person who runs it
        $others = max(1, count($there) - self::withYes($event, $there));

        return max($people, min(self::yesOf($event)->count() + $others, RoomsSettings::MOST_PEOPLE));
    }

    /**
     * How many people the room of this event holds, for the form of the event: only when it has a size of its own, for the members who
     * said Yes. Null: the one of every room
     */
    public static function ownPeopleOf(Event $event): ?int
    {
        return RoomSessions::isInRoom($event) && self::isForYes($event) ? self::peopleOf($event) : null;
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
        $most = self::peopleOf($event, $others);
        $count = count($others);
        $taken = "{$count} of {$most} places are taken.";
        if ($count >= $most) {
            throw new RoomRefusedException($taken);
        }
        if (self::isForYes($event)) {
            // The members who said Yes and are not there yet keep their places
            if ($event->answerOf($user) !== KnowiiEventAnswer::Yes && $count + self::yesOf($event)->count() - self::withYes($event, $others) >= $most) {
                throw new RoomRefusedException('The other places are kept for the members who said Yes. Try again when one of them took the Yes back.');
            }

            return;
        }
        // Without a person who runs it the session ends after some minutes
        if ($count === $most - 1 && ! Gate::forUser($user)->allows('runRoom', $event) && ! RoomPlaces::holdSomebodyWhoRuns($others, $event)) {
            throw new RoomRefusedException($taken.' The last place is for a person who runs the room.');
        }
    }

    private static function isForYes(Event $event): bool
    {
        return $event->has_room && $event->location_visibility === KnowiiEventLocationVisibility::Going;
    }

    /**
     * The Yes answers with a place in the session of now: not the ones of the members whom the team removed from it
     *
     * @return Builder<EventAnswer>
     */
    private static function yesOf(Event $event): Builder
    {
        return EventAnswer::query()->ofReaders()->where('event_id', $event->id)->where('answer', KnowiiEventAnswer::Yes->value)
            ->whereNotIn('user_id', RoomSessionRemoval::ofOpenSession($event)->select('user_id'));
    }

    /**
     * How many of these accounts said Yes
     *
     * @param  list<string>  $accounts
     */
    private static function withYes(Event $event, array $accounts): int
    {
        return $accounts === [] ? 0 : self::yesOf($event)->whereHas('user', static fn (Builder $user): Builder => $user->whereIn('cuid', $accounts))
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
