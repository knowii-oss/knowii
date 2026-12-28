<?php

namespace App\Support\Rooms;

use App\Constants;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiRoomEndReason;
use App\Exceptions\BusinessException;
use App\Models\Event;
use App\Models\RoomSession;
use App\Models\User;
use App\Support\AdvisoryLocks;
use App\Support\EventTimes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The booking of the live rooms (#1932, ADR 0092, point 8): the one answer to "are the rooms free from this time to that time?".
 *
 * A published event with a room that is not over keeps a slot, with ten minutes before and after. It is worked out from the event and
 * stored nowhere. At most ROOMS_MAX_SESSIONS slots overlap, and an event that has its slot always opens in it.
 *
 * Every question that ends in "yes, it is yours" is asked under one lock of the instance, the last lock of its transaction: the rows
 * are saved first, and a refusal takes the save back. So a request that holds it waits for no row of an event, of a community or of
 * an account. An event without a room asks nothing.
 *
 * A session outside of the slot of its event has the rooms while nobody booked them. It closes for the slot of another event, and the
 * people in it read this 15 minutes before: so a new booking starts after these minutes.
 *
 * A refusal says when the rooms are free, and never which event or community has them.
 */
final class RoomSlots
{
    /**
     * How far a refusal looks for free times
     */
    private const int DAYS_SHOWN = 14;

    /**
     * The slot that this event keeps now, or null: no room, not published, or over
     */
    public static function of(Event $event): ?RoomSlot
    {
        if (! RoomSessions::isInRoom($event) || $event->state !== KnowiiEventState::Published) {
            return null;
        }
        $slot = RoomSlot::ofEvent($event);

        return $slot->end->isPast() ? null : $slot;
    }

    /**
     * Book the slot of an event that was just saved, at the end of the transaction of the save: a publication, a restore after a
     * cancel, a move, another length, "Room" on a published event
     *
     * @param  RoomSlot|null  $before  The slot that the event had. A part of it needs no question: a shorter event always passes
     *
     * @throws BusinessException
     */
    public static function book(Event $event, ?RoomSlot $before): void
    {
        $slot = self::of($event);
        if ($slot === null || ($before !== null && $slot->isWithin($before))) {
            return;
        }
        if ($slot->minutes() > RoomsSettings::maxMinutes()) {
            throw new BusinessException('An event in a live room lasts '.self::length(RoomsSettings::maxMinutes() - 2 * RoomSlot::MARGIN_MINUTES).' at most. Choose an earlier end, or make two events.');
        }

        self::lock();
        if ($before === null) {
            self::assertFewAhead($event);
        }
        $now = CarbonImmutable::now();
        $needed = $slot->from($now);
        $holds = self::holds($event, $now);
        if (! self::calendar($event, $needed, $holds)->isFree($needed)) {
            throw self::taken($event, $holds, $now);
        }
    }

    /**
     * Whether the room of this event opens now. In its slot, always. Before its slot the rooms must be free until then, and after it
     * for some minutes. The caller holds the lock, and ended the sessions that are over
     *
     * @param  Collection<int, RoomSession>  $open  The open sessions of now (openSessions)
     *
     * @throws BusinessException
     */
    public static function assertOpens(User $user, Event $event, Collection $open): void
    {
        $now = CarbonImmutable::now();
        $slot = self::of($event);
        if ($slot?->holds($now) === true) {
            return;
        }

        // A late session of another event closes for a slot only, so it has the rooms until then. One in the last minutes of its slot
        // has the time of its warning
        $holds = [];
        foreach (self::withoutOf($open, $event) as $session) {
            $its = self::of($session->event);
            $holds[] = $its?->holds($now) === true
                ? new RoomSlot($its->end, $now->addMinutes(RoomClosing::BOOKED_WARNING_MINUTES))
                : new RoomSlot($now, self::closing($session, $session->event, $open)->at);
        }
        if ($slot !== null) {
            $free = self::calendar($event, new RoomSlot($now, $slot->start), $holds)->freeUntil($slot->start, $now);
        } else {
            $last = $event->ends_at->toImmutable()->addHours(RoomSessions::CLOSES_HOURS_AFTER);
            $free = self::calendar($event, new RoomSlot($now, $last->addMinutes(RoomClosing::BOOKED_WARNING_MINUTES)), $holds)->freeFor(RoomClosing::BOOKED_WARNING_MINUTES, $now, $last);
        }
        if ($free === null) {
            throw new BusinessException('The rooms are booked until this event can no longer open. Create a new event to meet again.');
        }
        if ($free->gt($now)) {
            $zone = $user->timeZone() ?? config()->string('app.timezone');
            $words = $free->setTimezone($zone)->isSameDay($now->setTimezone($zone)) ? 'at '.$free->setTimezone($zone)->format('H:i') : 'on '.self::words($free, $zone, $now);

            throw new BusinessException("The rooms are free {$words}. You can open this one then.", metadata: ['free_from' => $free->utc()->toIso8601ZuluString()]);
        }
    }

    /**
     * When this open session closes by itself. It has the slot of its event, and goes on after it while the rooms are not needed for
     * the slots of others, until its longest time. When only some of the late sessions have to close, the one that is over for the
     * longest time closes first
     *
     * @param  Collection<int, RoomSession>|null  $open  The open sessions of now, when the caller asks for several of them
     */
    public static function closing(RoomSession $session, Event $event, ?Collection $open = null): RoomClosing
    {
        $now = CarbonImmutable::now();
        $slot = RoomSlot::ofEvent($event);
        $isOwn = self::isOwn($session, $slot);
        $limit = $session->opened_at->toImmutable()->addMinutes(RoomsSettings::maxMinutes());
        // A room that opened early, an event that moved, or a setting that was lowered: no session ends in its slot
        $limit = $isOwn || $slot->holds($limit) ? $limit->max($slot->end) : $limit;
        $from = $slot->end->gt($now) && ($isOwn || $slot->holds($now)) ? $slot->end : $now;

        $over = static fn (RoomSession $of, RoomSlot $its): array => [self::isOwn($of, $its) ? $its->end->getTimestamp() : $of->opened_at->getTimestamp(), $of->id];
        $holds = [];
        foreach (self::withoutOf($open ?? self::openSessions(), $event) as $other) {
            $its = RoomSlot::ofEvent($other->event);
            $closesLater = $over($other, $its) > $over($session, $slot);
            // A room that opened early has its place until its slot, which counts then. So has one whose event moved, when it closes later
            if ($its->start->gt($now) && ($closesLater || self::isOwn($other, $its))) {
                $holds[] = new RoomSlot($now, $its->start);
            }
            if ($closesLater) {
                $holds[] = new RoomSlot($its->end->max($now), $limit->max($now)->addDay());
            }
        }
        $full = self::calendar($event, new RoomSlot($from, $limit), $holds)->fullFrom($from);

        return $full !== null && $full->lt($limit)
            ? new RoomClosing($full, KnowiiRoomEndReason::Booked)
            : new RoomClosing($limit, KnowiiRoomEndReason::TooLong);
    }

    /**
     * One booking and one opening at a time on the instance, until the end of the transaction. After it, the transaction waits for
     * rows of sessions only
     */
    public static function lock(): void
    {
        DB::select('select pg_advisory_xact_lock(?, ?)', [AdvisoryLocks::ROOM_BOOKING, 0]);
    }

    /**
     * @throws BusinessException
     */
    private static function assertFewAhead(Event $event): void
    {
        $ahead = self::booked($event, CarbonImmutable::now())->where('community_id', $event->community_id)->count();
        $most = RoomsSettings::maxBooked();
        if ($ahead >= $most) {
            throw new BusinessException("This community has {$ahead} ".Str::plural('event', $ahead)." in a live room ahead, and {$most} is the most. Cancel one, or publish this one later, when fewer are ahead.");
        }
    }

    /**
     * Whether the session is the one of this slot: it opened from an hour before the event on. When the event moved to another day
     * meanwhile, it is not
     */
    private static function isOwn(RoomSession $session, RoomSlot $slot): bool
    {
        return $session->opened_at->gte(self::opensBefore($slot));
    }

    private static function opensBefore(RoomSlot $slot): CarbonImmutable
    {
        return $slot->start->subMinutes(RoomSessions::OPENS_MINUTES_BEFORE - RoomSlot::MARGIN_MINUTES);
    }

    /**
     * What the open sessions of the other events need outside of their slots: until its slot when the room opened before it, else the
     * minutes of the warning. In the last minutes of its slot, a session needs what is left of the warning after it
     *
     * @return list<RoomSlot>
     */
    private static function holds(Event $event, CarbonImmutable $now): array
    {
        $holds = [];
        foreach (self::withoutOf(self::openSessions(), $event) as $session) {
            $slot = self::of($session->event);
            $warned = $now->addMinutes(RoomClosing::BOOKED_WARNING_MINUTES);
            $holds[] = match (true) {
                $slot?->holds($now) === true => new RoomSlot($slot->end, $warned),
                $slot !== null && self::opensBefore($slot)->lte($now) => new RoomSlot($now, $slot->start),
                default => new RoomSlot($now, $warned),
            };
        }

        return $holds;
    }

    /**
     * The open sessions of the instance, with their events. The events are read in a second statement: one that is deleted in between has no session
     * any more
     *
     * @return Collection<int, RoomSession>
     */
    public static function openSessions(): Collection
    {
        return RoomSession::query()->open()->with('event')->orderBy('id')->get()
            ->filter(static fn (RoomSession $session): bool => $session->getRelation('event') !== null);
    }

    /**
     * @param  Collection<int, RoomSession>  $open
     * @return Collection<int, RoomSession>
     */
    private static function withoutOf(Collection $open, Event $event): Collection
    {
        return $open->where('event_id', '!=', $event->id);
    }

    /**
     * What the other events keep during this time, and what their open sessions need
     *
     * @param  list<RoomSlot>  $holds
     */
    private static function calendar(Event $event, RoomSlot $during, array $holds): RoomCalendar
    {
        $slots = self::booked($event, $during->start)
            ->where('starts_at', '<', $during->end->addMinutes(RoomSlot::MARGIN_MINUTES))
            ->get(['starts_at', 'ends_at'])
            ->map(RoomSlot::ofEvent(...));

        return new RoomCalendar([...array_values($slots->all()), ...$holds], RoomsSettings::maxSessions());
    }

    /**
     * The other events whose slot is not over at this moment. An event lasts a day at most, so the start alone finds them, on the
     * index of the published events
     *
     * @return Builder<Event>
     */
    private static function booked(Event $event, CarbonImmutable $from): Builder
    {
        $end = $from->subMinutes(RoomSlot::MARGIN_MINUTES);

        return Event::query()
            ->where('state', KnowiiEventState::Published->value)
            ->where('has_room', true)
            ->where('starts_at', '>', $end->subHours(Constants::MAX_EVENT_DURATION_HOURS))
            ->where('ends_at', '>', $end)
            ->whereKeyNot($event->id);
    }

    /**
     * The refusal of a slot, with the next start that fits and the same time of the clock on the next free day, in the zone of the
     * event: the times of its form are in this zone
     *
     * @param  list<RoomSlot>  $holds
     */
    private static function taken(Event $event, array $holds, CarbonImmutable $now): BusinessException
    {
        $wished = $event->starts_at->toImmutable();
        $from = $wished->max($now);
        $last = $from->addDays(self::DAYS_SHOWN);
        $seconds = (int) $event->starts_at->diffInSeconds($event->ends_at);
        // One day more: an event can start on the last day, and a week can have 169 hours
        $calendar = self::calendar($event, new RoomSlot($from->subMinutes(RoomSlot::MARGIN_MINUTES)->max($now), $last->addSeconds($seconds)->addDay()), $holds);

        $starts = array_filter([
            $calendar->nextStart($seconds, $from, $last, $now),
            self::sameTimeOnAnotherDay($event, $calendar, $wished, $seconds, $now),
        ]);
        if ($starts === []) {
            return new BusinessException('The rooms are not free at this time, nor in the '.self::DAYS_SHOWN.' days after it. Choose a later date.');
        }
        usort($starts, static fn (CarbonImmutable $a, CarbonImmutable $b): int => $a <=> $b);
        $starts = array_values(array_unique(array_map(static fn (CarbonImmutable $start): string => $start->utc()->toIso8601ZuluString(), $starts)));
        $words = array_map(static fn (string $start): string => self::words(CarbonImmutable::parse($start), $event->time_zone, $now), $starts);

        return new BusinessException(
            'The rooms are not free at this time. The next free '.Str::plural('time', count($starts)).': '.implode(', ', $words)." ({$event->time_zone}).",
            metadata: ['free_starts' => $starts],
        );
    }

    private static function sameTimeOnAnotherDay(Event $event, RoomCalendar $calendar, CarbonImmutable $wished, int $seconds, CarbonImmutable $now): ?CarbonImmutable
    {
        foreach (range(1, self::DAYS_SHOWN) as $days) {
            try {
                $start = EventTimes::daysLaterInZone('starts_at', $wished, $event->time_zone, $days);
            } catch (ValidationException) {
                // The clocks skip this time on that day
                continue;
            }
            if ($start->gt($now) && $calendar->isFree(RoomSlot::around($start, $start->addSeconds($seconds))->from($now))) {
                return $start;
            }
        }

        return null;
    }

    /**
     * "Tuesday 10 November at 18:30", with the year when it is another one
     */
    private static function words(CarbonImmutable $moment, string $zone, CarbonImmutable $now): string
    {
        $local = $moment->setTimezone($zone);

        return $local->format($local->year === $now->setTimezone($zone)->year ? 'l j F \a\t H:i' : 'l j F Y \a\t H:i');
    }

    /**
     * "3 hours and 40 minutes"
     */
    private static function length(int $minutes): string
    {
        $parts = array_filter([
            'hour' => intdiv($minutes, 60),
            'minute' => $minutes % 60,
        ]);

        return implode(' and ', array_map(static fn (string $unit, int $count): string => $count.' '.Str::plural($unit, $count), array_keys($parts), $parts));
    }
}
