<?php

namespace App\Support\Rooms;

use App\Models\Event;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * A part of the time of the live rooms (#1932, ADR 0092, point 8): from a moment to another one. The end is not in it, so a slot can
 * start when another one ends.
 */
final readonly class RoomSlot
{
    /**
     * An event keeps the rooms this long before its start and after its end
     */
    public const int MARGIN_MINUTES = 10;

    public function __construct(public CarbonImmutable $start, public CarbonImmutable $end) {}

    public static function ofEvent(Event $event): self
    {
        return self::around($event->starts_at, $event->ends_at);
    }

    public static function around(CarbonInterface $startsAt, CarbonInterface $endsAt): self
    {
        return new self($startsAt->toImmutable()->subMinutes(self::MARGIN_MINUTES), $endsAt->toImmutable()->addMinutes(self::MARGIN_MINUTES));
    }

    /**
     * What is left of the slot from this moment on
     */
    public function from(CarbonImmutable $moment): self
    {
        return new self($this->start->max($moment), $this->end);
    }

    public function overlaps(self $other): bool
    {
        return $this->start->lt($other->end) && $other->start->lt($this->end);
    }

    public function isWithin(self $other): bool
    {
        return $this->start->gte($other->start) && $this->end->lte($other->end);
    }

    public function holds(CarbonInterface $moment): bool
    {
        return $this->start->lte($moment) && $this->end->gt($moment);
    }

    public function minutes(): int
    {
        return (int) ceil($this->start->diffInSeconds($this->end) / 60);
    }
}
