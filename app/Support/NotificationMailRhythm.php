<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiNotificationEmailRhythm;
use Carbon\CarbonImmutable;
use DateTimeZone;

/**
 * When the email about replies, mentions and direct messages goes (#1393, ADR 0084, design 6.2 and 6.7). Pure: no database,
 * and the caller gives the clock. The planner asks it for the next moment, and the check at the send asks it again.
 *
 * - "Soon, then together": 10 minutes after the oldest waiting item when that local day has no email yet, else the next slot.
 * - "Twice a day": the next slot. "Never": no moment.
 * - The slots are 08:00 and 17:00. A slot or a moment inside the quiet hours moves to their end.
 * - 2 emails in one local day at most: the next one is the 08:00 of the day after.
 *
 * The minutes are real time. The slots, the quiet hours and the local day are wall time in the zone of the account: a wall
 * time that the day does not have moves forward, and one that the day has twice is the first one.
 *
 * The slot is searched from what happened before (the oldest item, the last email, the end of the pause), never from now: a
 * planner that runs some seconds after 08:00, or a job that waited for some minutes, still finds the slot of 08:00.
 */
final class NotificationMailRhythm
{
    public const string MORNING = '08:00';

    public const string EVENING = '17:00';

    /**
     * The moment of the next email: now when it can go now, later when it must wait, null for never
     *
     * @param  CarbonImmutable  $waitingSince  the oldest waiting item
     * @param  list<CarbonImmutable>  $sent  the emails by the rhythm of the last two days at least
     */
    public static function next(CarbonImmutable $waitingSince, CarbonImmutable $now, NotificationMailChoices $choices, array $sent): ?CarbonImmutable
    {
        if ($choices->rhythm === KnowiiNotificationEmailRhythm::Never) {
            return null;
        }

        // The limit of the day counts for the moment of the rhythm first: a wake-up after midnight then gives the same moment as
        // the one before it
        $moment = self::allowedFrom(self::momentOf($waitingSince, $choices, $sent), $choices, $sent);

        return self::allowedFrom($moment->greaterThan($now) ? $moment : $now, $choices, $sent);
    }

    /**
     * The first moment from this one that is outside the quiet hours, on a local day with a place for one more email
     *
     * @param  list<CarbonImmutable>  $sent
     */
    public static function allowedFrom(CarbonImmutable $moment, NotificationMailChoices $choices, array $sent): CarbonImmutable
    {
        $moment = self::afterQuietHours($moment, $choices);
        $day = self::localDay($moment, $choices);
        if (self::countOn($day, $choices, $sent) < Constants::NOTIFICATION_MAILS_PER_LOCAL_DAY) {
            return $moment;
        }

        return self::afterQuietHours(self::wallTime(self::dayAfter($day), self::MORNING, $choices), $choices);
    }

    /**
     * The first slot after this moment, whatever the rhythm
     */
    public static function slotAfter(CarbonImmutable $moment, NotificationMailChoices $choices): CarbonImmutable
    {
        return self::slotFrom($moment->addSecond(), $choices);
    }

    /**
     * The moment itself outside the quiet hours, else their end
     */
    public static function afterQuietHours(CarbonImmutable $moment, NotificationMailChoices $choices): CarbonImmutable
    {
        $from = $choices->quietFrom;
        $until = $choices->quietUntil;
        $time = $moment->setTimezone($choices->zone)->format('H:i');
        // The same time twice: no quiet hours. The hours can go over midnight
        $isQuiet = $from < $until ? $time >= $from && $time < $until : $from !== $until && ($time >= $from || $time < $until);
        if (! $isQuiet) {
            return $moment;
        }

        $day = self::localDay($moment, $choices);
        $end = self::wallTime($time < $until ? $day : self::dayAfter($day), $until, $choices);
        if ($end->setTimezone($choices->zone)->format('H:i') !== $until) {
            // The day does not have this time: the quiet hours end when the clock changes, or go on when the next ones start then
            $changes = new DateTimeZone($choices->zone)->getTransitions($end->subDay()->getTimestamp(), $end->getTimestamp() + 1);

            return self::afterQuietHours(CarbonImmutable::createFromTimestampUTC($changes[count($changes) - 1]['ts']), $choices);
        }
        if ($end->greaterThan($moment)) {
            return $end;
        }

        // The clock went back and the day has this hour twice: the end that wallTime() gives is over, the second one is not
        return $moment->startOfMinute()->addMinutes(self::minutes($until) - self::minutes($time));
    }

    /**
     * The moment that the rhythm gives, which can be over: then the email can go now
     *
     * @param  list<CarbonImmutable>  $sent
     */
    private static function momentOf(CarbonImmutable $waitingSince, NotificationMailChoices $choices, array $sent): CarbonImmutable
    {
        if ($choices->rhythm === KnowiiNotificationEmailRhythm::Soon) {
            $soon = $waitingSince->addMinutes(Constants::NOTIFICATION_MAIL_SOON_MINUTES);
            if ($choices->pausedUntil !== null && $choices->pausedUntil->greaterThan($soon)) {
                $soon = $choices->pausedUntil;
            }
            $soon = self::afterQuietHours($soon, $choices);
            // An email that went after that moment without the item (its group was off): the item waits for the next slot
            $later = array_filter($sent, static fn (CarbonImmutable $moment): bool => $moment->greaterThanOrEqualTo($soon));
            if ($later === [] && self::countOn(self::localDay($soon, $choices), $choices, $sent) === 0) {
                return $soon;
            }
        }

        $reference = $waitingSince;
        if ($choices->pausedUntil !== null && $choices->pausedUntil->greaterThan($reference)) {
            $reference = $choices->pausedUntil;
        }
        foreach ($sent as $moment) {
            // The slot of an email is used: the next one is after it
            $after = $moment->addSecond();
            if ($after->greaterThan($reference)) {
                $reference = $after;
            }
        }

        return self::slotFrom($reference, $choices);
    }

    /**
     * The first slot at this moment or after it
     */
    private static function slotFrom(CarbonImmutable $reference, NotificationMailChoices $choices): CarbonImmutable
    {
        // From the day before: the quiet hours can move its evening slot into this day
        $day = CarbonImmutable::parse(self::localDay($reference, $choices), 'UTC')->subDay()->format('Y-m-d');
        do {
            foreach ([self::MORNING, self::EVENING] as $time) {
                $slot = self::afterQuietHours(self::wallTime($day, $time, $choices), $choices);
                if ($slot->greaterThanOrEqualTo($reference)) {
                    return $slot;
                }
            }
            $day = self::dayAfter($day);
        } while (true);
    }

    /**
     * @param  list<CarbonImmutable>  $sent
     */
    private static function countOn(string $day, NotificationMailChoices $choices, array $sent): int
    {
        return count(array_filter($sent, static fn (CarbonImmutable $moment): bool => self::localDay($moment, $choices) === $day));
    }

    private static function localDay(CarbonImmutable $moment, NotificationMailChoices $choices): string
    {
        return $moment->setTimezone($choices->zone)->format('Y-m-d');
    }

    /**
     * On the calendar, not 24 hours later: a local day can have 23 or 25 hours, and no midnight
     */
    private static function dayAfter(string $day): string
    {
        return CarbonImmutable::parse($day, 'UTC')->addDay()->format('Y-m-d');
    }

    /**
     * The moment of a wall time in the zone. Written out, because PHP does not choose the same one of two equal wall times in
     * every zone: with the offset of the day before it is the first one, and a wall time that does not exist moves forward
     */
    private static function wallTime(string $day, string $time, NotificationMailChoices $choices): CarbonImmutable
    {
        $wall = CarbonImmutable::parse($day.' '.$time, 'UTC');
        $before = $wall->subSeconds($wall->subDay()->setTimezone($choices->zone)->getOffset());
        $after = $wall->subSeconds($wall->addDay()->setTimezone($choices->zone)->getOffset());
        $isWallTime = static fn (CarbonImmutable $moment): bool => $moment->setTimezone($choices->zone)->format('Y-m-d H:i') === $day.' '.$time;

        return ! $isWallTime($before) && $isWallTime($after) ? $after : $before;
    }

    private static function minutes(string $time): int
    {
        return 60 * (int) substr($time, 0, 2) + (int) substr($time, 3, 2);
    }
}
