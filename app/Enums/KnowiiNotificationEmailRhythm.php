<?php

namespace App\Enums;

/**
 * "Email me when I am away" (#1393, ADR 0084, design 6.2): the rhythm of the email about replies, mentions and direct
 * messages. `soon`: the first item of the day after 10 minutes, the later ones together at 17:00 or 08:00. `twice_a_day`:
 * at 08:00 and 17:00. `never`: no email of these two groups. WARNING: aligned with NOTIFICATION_EMAIL_RHYTHMS
 * (constants.ts).
 */
enum KnowiiNotificationEmailRhythm: string
{
    case Soon = 'soon';
    case TwiceADay = 'twice_a_day';
    case Never = 'never';

    /**
     * @return list<string>
     */
    public static function toStringArray(): array
    {
        return array_column(self::cases(), 'value');
    }
}
