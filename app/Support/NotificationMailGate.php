<?php

namespace App\Support;

use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Whether a notification email may go to an account at this moment (#1393, ADR 0084, design 6.2 point 5, 6.5 and 6.7): the
 * one place that asks what the member chose and what the account got before. `NotificationMail` asks it just before the send,
 * under the lock of the account, and SkipSuppressedNotificationMail asks it before the mail takes a place of the rate limit.
 *
 * The answer is null when the email may go, else the code of the first reason against it. The code goes to the log, with no
 * personal data.
 */
final class NotificationMailGate
{
    public const string ADDRESS_NOT_VERIFIED = 'address_not_verified';

    public const string ADDRESS_SUPPRESSED = 'address_suppressed';

    public const string PAUSED = 'paused';

    public const string GROUP_OFF = 'group_off';

    public const string COMMUNITY_STOPPED = 'community_stopped';

    public const string QUIET_HOURS = 'quiet_hours';

    public const string DAY_FULL = 'day_full';

    public const string WEEK_FULL = 'week_full';

    /**
     * The states of an email that the account got, or can have got: they count in the budget and in the two emails a day
     *
     * @var list<KnowiiMailDeliveryStatus>
     */
    public const array COUNTED = [KnowiiMailDeliveryStatus::Sending, KnowiiMailDeliveryStatus::Sent, KnowiiMailDeliveryStatus::Unsure];

    /**
     * The mail that chooses its content at the send found nothing to send
     */
    public const string NOTHING_WAITS = 'nothing_waits';

    /**
     * What is left in it is too young for the rhythm
     */
    public const string NOT_YET = 'not_yet';

    /**
     * An email about new reports came a moment ago, or the week has all of them (#1480)
     */
    public const string REPORT_LIMIT = 'report_limit';

    /**
     * The reasons that end by themselves: the email can go later
     *
     * @var list<string>
     */
    public const array MOMENTS = [self::PAUSED, self::QUIET_HOURS, self::DAY_FULL, self::WEEK_FULL];

    /**
     * Both parts, for a mail whose groups are fixed when it is queued
     *
     * @param  list<KnowiiNotificationEmailGroup>  $groups  the groups of the email: each one must be on
     * @param  int|null  $communityId  the community that the email is about, or null when it holds items of several ones: the
     *                                 code that chooses these items leaves out the ones of a stopped community
     * @param  string|null  $deliveryCuid  the row of the email itself, which never counts against it
     */
    public static function refusal(User $user, array $groups, ?int $communityId, ?string $deliveryCuid): ?string
    {
        $choices = NotificationMailChoices::of($user);

        return self::refusalOfAccount($user, $choices, $groups, NotificationMailHistory::of($user->id, CarbonImmutable::now(), $deliveryCuid))
            ?? self::refusalOfGroups($choices, $groups, $communityId);
    }

    /**
     * The part of the account: its address, the pause, the quiet hours, a place in the day and in the week
     *
     * @param  list<KnowiiNotificationEmailGroup>  $groups  only for the limits that the email follows; none for an email without
     *                                                      a group (#1480)
     */
    public static function refusalOfAccount(User $user, NotificationMailChoices $choices, array $groups, NotificationMailHistory $history): ?string
    {
        $now = CarbonImmutable::now();

        return match (true) {
            ! $user->hasVerifiedEmail() => self::ADDRESS_NOT_VERIFIED,
            EmailSuppression::appliesTo($user) => self::ADDRESS_SUPPRESSED,
            $choices->isPausedAt($now) => self::PAUSED,
            ! NotificationMailRhythm::afterQuietHours($now, $choices)->equalTo($now) => self::QUIET_HOURS,
            self::followsTheRhythm($groups) && ! NotificationMailRhythm::allowedFrom($now, $choices, $history->rhythm)->equalTo($now) => self::DAY_FULL,
            ! $history->budgetFrom($now, in_array(KnowiiNotificationEmailGroup::WeeklySummary, $groups, true))->equalTo($now) => self::WEEK_FULL,
            default => null,
        };
    }

    /**
     * The part of the groups: each one is on, and the community of the email is not stopped
     *
     * @param  list<KnowiiNotificationEmailGroup>  $groups
     */
    public static function refusalOfGroups(NotificationMailChoices $choices, array $groups, ?int $communityId): ?string
    {
        foreach ($groups as $group) {
            if (! $choices->allows($group)) {
                return self::GROUP_OFF;
            }
        }

        return $communityId !== null && ! $choices->allowsCommunity($communityId) ? self::COMMUNITY_STOPPED : null;
    }

    /**
     * The part of the groups for a mail that leaves out the items of a group that is off: refused when no group is on
     *
     * @param  non-empty-list<KnowiiNotificationEmailGroup>  $groups
     */
    public static function refusalOfEveryGroup(NotificationMailChoices $choices, array $groups): ?string
    {
        return array_filter($groups, $choices->allows(...)) === [] ? self::GROUP_OFF : null;
    }

    /**
     * @param  list<KnowiiNotificationEmailGroup>  $groups
     */
    private static function followsTheRhythm(array $groups): bool
    {
        return array_filter($groups, static fn (KnowiiNotificationEmailGroup $group): bool => in_array($group, NotificationMailChoices::RHYTHM_GROUPS, true)) !== [];
    }
}
