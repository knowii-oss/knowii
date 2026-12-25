<?php

namespace App\Enums;

use Carbon\CarbonImmutable;

/**
 * "Pause all email" (#1393, ADR 0084, design 6.2): how long the notification email of an account stops. The pause ends by
 * itself. WARNING: aligned with NOTIFICATION_EMAIL_PAUSES (constants.ts).
 */
enum KnowiiNotificationEmailPause: string
{
    case TwoWeeks = 'two_weeks';
    case OneMonth = 'one_month';

    /**
     * The end of a pause that starts now: the same local time, two weeks or one month later. A month without that day ends
     * on its last day
     */
    public function until(CarbonImmutable $localNow): CarbonImmutable
    {
        return match ($this) {
            self::TwoWeeks => $localNow->addWeeks(2),
            self::OneMonth => $localNow->addMonthNoOverflow(),
        };
    }

    /**
     * @return list<string>
     */
    public static function toStringArray(): array
    {
        return array_column(self::cases(), 'value');
    }
}
