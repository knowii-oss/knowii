<?php

namespace App\Support;

use App\Enums\KnowiiMailDeliveryStatus;
use App\Enums\KnowiiMailKind;
use App\Enums\KnowiiNotificationEmailGroup;
use App\Models\MailDelivery;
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
     * @param  list<KnowiiNotificationEmailGroup>  $groups  the groups of the email: each one must be on
     * @param  int|null  $communityId  the community that the email is about, or null when it holds items of several ones: the
     *                                 code that chooses these items leaves out the ones of a stopped community
     * @param  string|null  $deliveryCuid  the row of the email itself, which never counts against it
     */
    public static function refusal(User $user, array $groups, ?int $communityId, ?string $deliveryCuid): ?string
    {
        $now = CarbonImmutable::now();
        if (! $user->hasVerifiedEmail()) {
            return self::ADDRESS_NOT_VERIFIED;
        }
        if (EmailSuppression::appliesTo($user)) {
            return self::ADDRESS_SUPPRESSED;
        }

        $choices = NotificationMailChoices::of($user);
        if ($choices->isPausedAt($now)) {
            return self::PAUSED;
        }
        foreach ($groups as $group) {
            if (! $choices->allows($group)) {
                return self::GROUP_OFF;
            }
        }
        if ($communityId !== null && ! $choices->allowsCommunity($communityId)) {
            return self::COMMUNITY_STOPPED;
        }
        if (! NotificationMailRhythm::afterQuietHours($now, $choices)->equalTo($now)) {
            return self::QUIET_HOURS;
        }

        $sent = self::sentInTheWeek($user, $now, $deliveryCuid);
        if (self::followsTheRhythm($groups) && ! NotificationMailRhythm::allowedFrom($now, $choices, $sent['rhythm'])->equalTo($now)) {
            return self::DAY_FULL;
        }
        $isSummary = in_array(KnowiiNotificationEmailGroup::WeeklySummary, $groups, true);

        return NotificationMailBudget::next($now, $isSummary, $sent['summaries'], [...$sent['rhythm'], ...$sent['others']])->equalTo($now) ? null : self::WEEK_FULL;
    }

    /**
     * @param  list<KnowiiNotificationEmailGroup>  $groups
     */
    private static function followsTheRhythm(array $groups): bool
    {
        return array_filter($groups, static fn (KnowiiNotificationEmailGroup $group): bool => in_array($group, NotificationMailChoices::RHYTHM_GROUPS, true)) !== [];
    }

    /**
     * The moments of the notification emails of the last 7 days: the ones by the rhythm, the weekly summaries, the others.
     * Account mail has another kind, so it is not in the list
     *
     * @return array{rhythm: list<CarbonImmutable>, summaries: list<CarbonImmutable>, others: list<CarbonImmutable>}
     */
    private static function sentInTheWeek(User $user, CarbonImmutable $now, ?string $deliveryCuid): array
    {
        $rows = MailDelivery::query()
            ->where('user_id', $user->id)
            ->where('claimed_at', '>', NotificationMailBudget::windowStart($now))
            ->whereIn('status', self::COUNTED)
            ->whereIn('kind', array_map(KnowiiMailKind::ofGroup(...), KnowiiNotificationEmailGroup::cases()))
            ->when($deliveryCuid !== null, static fn ($query) => $query->where('cuid', '<>', $deliveryCuid))
            ->get(['kind', 'claimed_at']);

        $rhythmKinds = array_map(KnowiiMailKind::ofGroup(...), NotificationMailChoices::RHYTHM_GROUPS);
        $sent = ['rhythm' => [], 'summaries' => [], 'others' => []];
        foreach ($rows as $row) {
            if ($row->claimed_at === null) {
                continue;
            }
            $list = match (true) {
                in_array($row->kind, $rhythmKinds, true) => 'rhythm',
                $row->kind === KnowiiMailKind::WeeklySummary => 'summaries',
                default => 'others',
            };
            $sent[$list][] = $row->claimed_at->toImmutable();
        }

        return $sent;
    }
}
