<?php

namespace App\Support;

use App\Constants;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * How long an access lasts (#1452, ADR 0088). An access ends at the end of a day, so a person reads one date and has the
 * whole of that day.
 *
 * The end of a day is the last second before the first moment of the next day, in a time zone. So it is right on a day when
 * the clocks change at midnight: that midnight can come twice, or not at all.
 *
 * WARNING: aligned with access-end.fn.ts
 */
final class AccessLength
{
    /**
     * The end of a number of days: the last day is the day of now plus the days, in the time zone of the account. These are
     * days of the calendar, never days of 24 hours
     */
    public static function endOf(int $days, User $person): CarbonImmutable
    {
        $zone = NotificationMailChoices::zoneOf($person);

        return self::endOfDay(CarbonImmutable::now($zone)->addDays($days), $zone);
    }

    /**
     * An end in words, after "until" or "on": "28 January" when it is the end of a day for the reader, else "29 January, 07:59".
     * The year follows when it is not the current one of the reader, and always in a text that stays (an email)
     */
    public static function inWords(CarbonInterface $end, string $zone, bool $withYear = false): string
    {
        $local = CarbonImmutable::instance($end)->setTimezone($zone);
        $words = $local->format($withYear || $local->year !== CarbonImmutable::now($zone)->year ? 'j F Y' : 'j F');

        return self::isEndOfDay($end, $zone) ? $words : $words.', '.$local->format('H:i');
    }

    /**
     * Whether the reader has the whole of the last day
     */
    public static function isEndOfDay(CarbonInterface $end, string $zone): bool
    {
        $local = CarbonImmutable::instance($end)->setTimezone($zone);

        return ! $local->addMinute()->isSameDay($local);
    }

    /**
     * When the person is reminded of the end (design 4.4), or null for an access that is too short: in the morning, some days
     * before the last day. The length of an access is counted in days of the calendar of the person
     */
    public static function remindAt(CarbonInterface $since, CarbonInterface $end, string $zone): ?CarbonImmutable
    {
        $last = CarbonImmutable::instance($end)->setTimezone($zone);
        $first = CarbonImmutable::instance($since)->setTimezone($zone);
        $length = (int) round(CarbonImmutable::parse($first->toDateString(), 'UTC')->diffInDays(CarbonImmutable::parse($last->toDateString(), 'UTC')));
        $lead = match (true) {
            $length >= Constants::ACCESS_REMINDER_FROM_DAYS => Constants::ACCESS_REMINDER_DAYS,
            $length >= Constants::SHORT_ACCESS_REMINDER_FROM_DAYS => Constants::SHORT_ACCESS_REMINDER_DAYS,
            default => null,
        };

        return $lead === null ? null : $last->subDays($lead)->setTime(Constants::ACCESS_REMINDER_HOUR, 0)->utc();
    }

    /**
     * The end of the day that holds this moment in the time zone, in UTC
     */
    public static function endOfDay(CarbonInterface $moment, string $zone): CarbonImmutable
    {
        $next = CarbonImmutable::instance($moment)->setTimezone($zone)->setTime(12, 0)->addDay()->toDateString();

        return CarbonImmutable::parse($next.' 00:00:00', $zone)->utc()->subSecond();
    }
}
