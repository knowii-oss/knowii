<?php

namespace App\Contracts\Events;

/**
 * Queues the reminders of the events whose time came (#1482, ADR 0080, events design 8.3): 24 hours and 1 hour before the
 * start, for the members who said Yes. The command `events:remind` calls it every minute.
 */
interface RemindsEvents
{
    /**
     * Claim the guard of each reminder whose time came, once, and queue its lines. A reminder that is late (the 24-hour
     * reminder once the 1-hour one is due) is skipped: its guard is set and nothing is queued.
     *
     * @return array{queued: int, skipped: int}
     */
    public function remind(): array;
}
