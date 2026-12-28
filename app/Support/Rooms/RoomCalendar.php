<?php

namespace App\Support\Rooms;

use Carbon\CarbonImmutable;

/**
 * When the live rooms are full (#1932, ADR 0092, point 8): the times that are taken, and how many can overlap. No database and no
 * clock: RoomSlots gives it what it read.
 */
final readonly class RoomCalendar
{
    /**
     * A time that a person reads is on a quarter of an hour
     */
    private const int SHOWN_MINUTES = 15;

    /**
     * The times when as many slots as possible overlap, in order. Two of them never touch
     *
     * @var list<RoomSlot>
     */
    private array $full;

    /**
     * @param  list<RoomSlot>  $taken
     * @param  int  $most  How many of them can overlap
     */
    public function __construct(array $taken, int $most)
    {
        $changes = [];
        foreach ($taken as $slot) {
            if ($slot->start->lt($slot->end)) {
                $changes[] = [$slot->start, 1];
                $changes[] = [$slot->end, -1];
            }
        }
        // At the same moment, the ends first: a slot that starts when another one ends does not overlap it
        usort($changes, static fn (array $a, array $b): int => [$a[0]->getPreciseTimestamp(), $a[1]] <=> [$b[0]->getPreciseTimestamp(), $b[1]]);

        $full = [];
        $count = 0;
        $since = null;
        foreach ($changes as [$moment, $change]) {
            $count += $change;
            if ($count >= $most) {
                $since ??= $moment;
            } elseif ($since !== null) {
                $last = array_key_last($full);
                if ($last !== null && $full[$last]->end->equalTo($since)) {
                    $full[$last] = new RoomSlot($full[$last]->start, $moment);
                } elseif ($since->lt($moment)) {
                    $full[] = new RoomSlot($since, $moment);
                }
                $since = null;
            }
        }
        $this->full = $full;
    }

    public function isFree(RoomSlot $slot): bool
    {
        return $this->firstFullIn($slot) === null;
    }

    /**
     * The first moment, from this one on, when the rooms are full
     */
    public function fullFrom(CarbonImmutable $moment): ?CarbonImmutable
    {
        return array_find($this->full, static fn (RoomSlot $full): bool => $full->end->gt($moment))?->start->max($moment);
    }

    /**
     * The first moment, from this one on, after which the rooms are free until the end
     */
    public function freeUntil(CarbonImmutable $end, CarbonImmutable $from): CarbonImmutable
    {
        $last = array_find(array_reverse($this->full), static fn (RoomSlot $full): bool => $full->overlaps(new RoomSlot($from, $end)));

        return $last === null ? $from : self::shown($last->end)->min($end);
    }

    /**
     * The first moment, from this one on, when the rooms are free for some minutes. Null: not before the last moment
     */
    public function freeFor(int $minutes, CarbonImmutable $from, CarbonImmutable $last): ?CarbonImmutable
    {
        return $this->next(static fn (CarbonImmutable $moment): RoomSlot => new RoomSlot($moment, $moment->addMinutes($minutes)), 0, $from, $last);
    }

    /**
     * The first start for an event of this length, on a quarter of an hour. Null: not before the last moment
     *
     * @param  CarbonImmutable  $now  What is before it needs no room
     */
    public function nextStart(int $seconds, CarbonImmutable $from, CarbonImmutable $last, CarbonImmutable $now): ?CarbonImmutable
    {
        return $this->next(
            static fn (CarbonImmutable $start): RoomSlot => RoomSlot::around($start, $start->addSeconds($seconds))->from($now),
            RoomSlot::MARGIN_MINUTES, self::shown($from), $last,
        );
    }

    /**
     * @param  callable(CarbonImmutable): RoomSlot  $slotAt
     * @param  int  $margin  The minutes of the slot before the moment
     */
    private function next(callable $slotAt, int $margin, CarbonImmutable $moment, CarbonImmutable $last): ?CarbonImmutable
    {
        while ($moment->lte($last)) {
            $full = $this->firstFullIn($slotAt($moment));
            if ($full === null) {
                return $moment;
            }
            $moment = self::shown($full->end->addMinutes($margin));
        }

        return null;
    }

    private function firstFullIn(RoomSlot $slot): ?RoomSlot
    {
        return array_find($this->full, static fn (RoomSlot $full): bool => $full->overlaps($slot));
    }

    private static function shown(CarbonImmutable $moment): CarbonImmutable
    {
        return $moment->ceilMinutes(self::SHOWN_MINUTES);
    }
}
