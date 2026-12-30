<?php

namespace App\Support;

use App\Models\MemberAlert;
use App\Models\Notification;

/**
 * The words of the messages about the number of members of a plan (#1910), in one place: the bell, the list, the API and the email read
 * them here. They are for the owner and the admins, who read the number.
 */
final class MemberAlertMessages
{
    /**
     * The button of the email. WARNING: the same words as `seePlans` of plan-refusal-words.ts
     */
    public const string SEE_THE_PLANS = 'See the plans';

    /**
     * The words of a line, or null for a line of another kind
     */
    public static function ofLine(Notification $notification): ?string
    {
        $alert = $notification->memberAlert;

        return $alert === null ? null : self::title($alert, $notification->community->name).'. '.self::whatChanges($alert);
    }

    /**
     * The first sentence, without its point: the subject of the email too. A plan that got a smaller number has more people than places
     */
    public static function title(MemberAlert $alert, string $communityName): string
    {
        // The same form as on the page "Plan": "1,500"
        [$used, $most] = [number_format($alert->used), number_format($alert->most)];

        return match (true) {
            $alert->percent < MemberAlert::FULL => "{$communityName} has {$used} of {$most} members",
            $alert->used > $alert->most => "{$communityName} is full: it has {$used} members, and the most is {$most} now",
            default => "{$communityName} is full: all {$most} places are in use",
        };
    }

    public static function whatChanges(MemberAlert $alert): string
    {
        return $alert->percent < MemberAlert::FULL
            ? 'Nothing changes until the last place is taken.'
            : 'Nobody new can join, and everybody who is in stays.';
    }
}
