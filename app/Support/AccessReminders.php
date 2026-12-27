<?php

namespace App\Support;

use App\Constants;
use App\Models\AccessGroupGrant;
use App\Models\AccessGroupMember;
use App\Models\Community;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The reminder before the end of an access (#1452, ADR 0088, design 4.4): a line in the application and an email.
 *
 * It goes 7 days before the end, or 2 days for a short access, at 08:00 for the person (AccessLength::remindAt()). When that
 * moment passed already, because the end moved or the scheduler did not run, it goes at the next run. A new end waits for some
 * minutes first, so a mistake that a manager repairs tells nobody. An end that passed gets no reminder.
 *
 * Each reminder goes once for each end: AccessGroupMemberships::claimReminder() writes it on the reason under its locks, in the
 * transaction of the line. Another reason that keeps the person for longer, or without an end, stops it.
 */
final class AccessReminders
{
    private const int CHUNK = 500;

    /**
     * @return int How many people got a reminder
     */
    public static function send(): int
    {
        $now = CarbonImmutable::now();
        $due = [];
        // No moment is earlier than this many days before the end, counted from 08:00
        foreach (self::waiting()->where('ends_at', '<=', $now->addDays(Constants::ACCESS_REMINDER_DAYS + 1))->with('user')->lazyById(self::CHUNK) as $grant) {
            // Not there when the account was deleted after the read of the reasons
            $user = $grant->getRelation('user');
            if ($user instanceof User && self::isDue($grant, $user, $now)) {
                $due[$grant->user_id][] = $grant->id;
            }
        }

        $told = 0;
        foreach ($due as $userId => $grantIds) {
            $told += self::remind($userId, $grantIds) ? 1 : 0;
        }
        if ($told > 0) {
            Log::info('Reminders of the end of an access sent', ['people' => $told]);
        }

        return $told;
    }

    /**
     * One person: a line for each group, and one email for all of them
     *
     * @param  non-empty-list<int>  $grantIds
     */
    private static function remind(int $userId, array $grantIds): bool
    {
        return DB::transaction(static function () use ($userId, $grantIds): bool {
            // The order of the locks of AccessGroupMemberships: the communities, the account, then the row of each group
            Community::query()->whereIn('id', AccessGroupGrant::query()->whereKey($grantIds)->select('community_id'))->orderBy('id')->lock('for key share')->get(['id']);
            $user = User::query()->whereKey($userId)->lock('for no key update')->first();
            if ($user === null) {
                return false;
            }

            $claimed = [];
            foreach (self::waiting()->whereKey($grantIds)->orderBy('access_group_id')->get() as $grant) {
                if (self::isDue($grant, $user, CarbonImmutable::now()) && AccessGroupMemberships::claimReminder($grant)) {
                    $claimed[] = $grant->id;
                }
            }
            if ($claimed === []) {
                return false;
            }
            AccessNotices::endsSoon($claimed);
            AccessEndMails::queue($user);

            return true;
        }, 3);
    }

    /**
     * The reasons whose end is the end of an access, without a reminder for that end, with the moment when the person came in
     *
     * @return Builder<AccessGroupGrant>
     */
    private static function waiting(): Builder
    {
        return AccessNotices::ofMembersWhoNeedTheirGroups(AccessNotices::thatEndTheAccess(AccessGroupGrant::query()->whereNull('reminded_at')))
            ->addSelect(['access_group_grants.*', 'in_since' => AccessGroupMember::query()->select('created_at')
                ->whereColumn('access_group_members.access_group_id', 'access_group_grants.access_group_id')
                ->whereColumn('access_group_members.user_id', 'access_group_grants.user_id')])
            ->withCasts(['in_since' => 'immutable_datetime']);
    }

    private static function isDue(AccessGroupGrant $grant, User $user, CarbonImmutable $now): bool
    {
        if ($grant->ends_at === null) {
            return false;
        }
        $since = $grant->getAttribute('in_since');
        $moment = AccessLength::remindAt($since instanceof CarbonImmutable ? $since : $grant->starts_at, $grant->ends_at, NotificationMailChoices::zoneOf($user));

        return $moment !== null && $moment->lessThanOrEqualTo($now)
            && ($grant->ends_set_at === null || $grant->ends_set_at->lessThanOrEqualTo($now->subMinutes(Constants::ACCESS_REMINDER_WAIT_MINUTES)));
    }
}
