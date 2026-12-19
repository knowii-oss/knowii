<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiEventNotice;
use App\Enums\KnowiiEventState;
use App\Models\Event;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The times of the two reminders of an event (#1482, ADR 0080, events design 8.3): 24 hours and 1 hour before the start,
 * as instants (24 real hours, also over a change of summer time). Each reminder has a guard on the event,
 * `reminded_24h_at` and `reminded_1h_at`: set means sent or skipped.
 *
 * - A publication closes the guard of a reminder whose time already passed: an event published less than 24 hours before
 *   its start has no 24-hour reminder, and a cancelled event published again sends no late reminder.
 * - A move of the start opens both guards again, then closes the ones whose new time passed: the members have the line of
 *   the move.
 * - A reminder is due from its time until the next moment: the 24-hour reminder until the 1-hour reminder is due (a late
 *   run sends only the 1-hour one), the 1-hour reminder until the start. Nothing is sent for an event that started.
 */
final class EventReminders
{
    /**
     * The guard column of a reminder
     *
     * @return 'reminded_24h_at'|'reminded_1h_at'
     */
    public static function guard(KnowiiEventNotice $notice): string
    {
        return $notice === KnowiiEventNotice::Reminder24h ? 'reminded_24h_at' : 'reminded_1h_at';
    }

    /**
     * How long before the start a reminder is due
     */
    public static function minutesBefore(KnowiiEventNotice $notice): int
    {
        return $notice === KnowiiEventNotice::Reminder24h ? Constants::EVENT_REMINDER_LONG_MINUTES : Constants::EVENT_REMINDER_SHORT_MINUTES;
    }

    /**
     * The two reminders, the earlier first
     *
     * @return list<KnowiiEventNotice>
     */
    public static function notices(): array
    {
        return [KnowiiEventNotice::Reminder24h, KnowiiEventNotice::Reminder1h];
    }

    /**
     * Set the guards of the event (not saved): with `$reset` (the start moved) both open first; then each open guard whose
     * time passed closes
     */
    public static function arm(Event $event, bool $reset): void
    {
        $now = now();
        foreach (self::notices() as $notice) {
            $guard = self::guard($notice);
            if ($reset) {
                $event->setAttribute($guard, null);
            }
            if ($event->getAttribute($guard) === null && ! self::timeOf($event->starts_at, $notice)->isAfter($now)) {
                $event->setAttribute($guard, $now);
            }
        }
    }

    /**
     * Whether the reminder of the event is to be sent now: a published event, the start in the future, the time of the
     * reminder passed, and the next moment not reached yet (for the 24-hour reminder: the time of the 1-hour reminder)
     */
    public static function isDue(Event $event, KnowiiEventNotice $notice, ?CarbonInterface $now = null): bool
    {
        $now ??= now();
        if ($event->state !== KnowiiEventState::Published || ! $event->starts_at->isAfter($now)) {
            return false;
        }
        if (self::timeOf($event->starts_at, $notice)->isAfter($now)) {
            return false;
        }

        return $notice !== KnowiiEventNotice::Reminder24h || self::timeOf($event->starts_at, KnowiiEventNotice::Reminder1h)->isAfter($now);
    }

    /**
     * The moment of the reminder for a start
     */
    public static function timeOf(CarbonInterface $startsAt, KnowiiEventNotice $notice): CarbonImmutable
    {
        return CarbonImmutable::instance($startsAt)->subMinutes(self::minutesBefore($notice));
    }
}
