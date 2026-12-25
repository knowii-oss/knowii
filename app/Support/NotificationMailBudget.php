<?php

namespace App\Support;

use App\Constants;
use Carbon\CarbonImmutable;

/**
 * The weekly budget of the notification email of one account (#1393, ADR 0084, design 6.5): 7 emails in any 7 x 24 hours,
 * for all communities and all groups together, with one place kept for the weekly summary. Account mail is not counted.
 * Pure: no database, and the caller gives the clock.
 */
final class NotificationMailBudget
{
    /**
     * The first moment with a place for one more email: now, or the moment when an older email leaves the 7 days
     *
     * @param  list<CarbonImmutable>  $summaries  the weekly summaries of the last 7 days
     * @param  list<CarbonImmutable>  $others  the other notification emails of the last 7 days
     */
    public static function next(CarbonImmutable $now, bool $isSummary, array $summaries, array $others): CarbonImmutable
    {
        $moments = [$now];
        foreach ([...$summaries, ...$others] as $sent) {
            $leaves = self::leavesAt($sent);
            if ($leaves->greaterThan($now)) {
                $moments[] = $leaves;
            }
        }
        usort($moments, static fn (CarbonImmutable $a, CarbonImmutable $b): int => $a <=> $b);

        foreach ($moments as $moment) {
            if (self::hasPlace($moment, $isSummary, $summaries, $others)) {
                return $moment;
            }
        }

        // Not reached: every email left the 7 days at the last moment of the list
        return $moments[count($moments) - 1];
    }

    /**
     * The start of the 7 days that end at this moment: an email of this very moment is out
     */
    public static function windowStart(CarbonImmutable $now): CarbonImmutable
    {
        return $now->subHours(Constants::NOTIFICATION_MAIL_BUDGET_HOURS);
    }

    /**
     * @param  list<CarbonImmutable>  $summaries
     * @param  list<CarbonImmutable>  $others
     */
    private static function hasPlace(CarbonImmutable $moment, bool $isSummary, array $summaries, array $others): bool
    {
        $countOthers = self::countAt($moment, $others);
        if ($countOthers + self::countAt($moment, $summaries) >= Constants::NOTIFICATION_MAILS_PER_WEEK) {
            return false;
        }

        return $isSummary || $countOthers < Constants::NOTIFICATION_MAILS_PER_WEEK - 1;
    }

    /**
     * @param  list<CarbonImmutable>  $sent
     */
    private static function countAt(CarbonImmutable $moment, array $sent): int
    {
        return count(array_filter($sent, static fn (CarbonImmutable $at): bool => self::leavesAt($at)->greaterThan($moment)));
    }

    private static function leavesAt(CarbonImmutable $sent): CarbonImmutable
    {
        return $sent->addHours(Constants::NOTIFICATION_MAIL_BUDGET_HOURS);
    }
}
