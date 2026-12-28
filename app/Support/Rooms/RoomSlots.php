<?php

namespace App\Support\Rooms;

use App\Constants;
use App\Enums\KnowiiEventState;
use App\Exceptions\BusinessException;
use App\Models\Event;
use App\Support\AdvisoryLocks;
use App\Support\EventTimes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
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
        if (! self::calendar($event, $needed)->isFree($needed)) {
            throw self::taken($event, $now);
        }
    }

    /**
     * One booking at a time on the instance, until the end of the transaction
     */
    private static function lock(): void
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
     * What the other events keep during this time
     */
    private static function calendar(Event $event, RoomSlot $during): RoomCalendar
    {
        $slots = self::booked($event, $during->start)
            ->where('starts_at', '<', $during->end->addMinutes(RoomSlot::MARGIN_MINUTES))
            ->get(['starts_at', 'ends_at'])
            ->map(RoomSlot::ofEvent(...));

        return new RoomCalendar(array_values($slots->all()), RoomsSettings::maxSessions());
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
     */
    private static function taken(Event $event, CarbonImmutable $now): BusinessException
    {
        $wished = $event->starts_at->toImmutable();
        $from = $wished->max($now);
        $last = $from->addDays(self::DAYS_SHOWN);
        $seconds = (int) $event->starts_at->diffInSeconds($event->ends_at);
        // One day more: an event can start on the last day, and a week can have 169 hours
        $calendar = self::calendar($event, new RoomSlot($from->subMinutes(RoomSlot::MARGIN_MINUTES)->max($now), $last->addSeconds($seconds)->addDay()));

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
