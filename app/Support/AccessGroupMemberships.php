<?php

namespace App\Support;

use App\Enums\KnowiiAccessReasonKind;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\AccessGroupMember;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of `access_group_members` and of `access_group_grants` (#1452, ADR 0088). A person has one row for each
 * reason why they are in a group (a grant), and one row of `access_group_members` exactly while one of their grants is active.
 * Everything that reads access reads that one row, and never a grant.
 *
 * Each change is one transaction with one order of the locks: the community, the account, the row of the member, the group,
 * then the row of the person in the group, inserted or locked before the grants are read or written. So two changes for one person and
 * group wait for each other, also when no row was there. A reason exists only for a member of the community.
 *
 * The daily prune deletes the reasons that ended long ago (ADR 0030): that changes no access.
 *
 * The caller sends the events, and only when the person came in or went out (ADDED, REMOVED). A change that keeps the row
 * (KEPT) makes no difference for anybody.
 */
final class AccessGroupMemberships
{
    public const string ADDED = 'added';

    public const string REMOVED = 'removed';

    public const string KEPT = 'kept';

    /** A deadlock or a serialization failure runs the change again, when no caller holds a transaction */
    private const int ATTEMPTS = 3;

    /**
     * Give a person one more reason to be in a group. The same kind of reason twice changes nothing: the first one stays, with
     * its giver and its date. Null when the person is not a member of the community at this moment, or the group is gone.
     *
     * @return self::ADDED|self::KEPT|null
     */
    public static function give(AccessGroup $group, User $member, AccessReason $reason): ?string
    {
        return DB::transaction(static function () use ($group, $member, $reason): ?string {
            if (! self::lockMember($group->community_id, $member->id) || self::lockGroups($group->community_id, [$group->id]) === []) {
                return null;
            }

            return self::write($group->community_id, $group->id, $member->id, $reason);
        }, self::ATTEMPTS);
    }

    /**
     * "Remove from the group": end the reasons that people of the community gave. A reason with an end of its own (an
     * entitlement rule) stays, and the person with it (KEPT). Null when the person is not in the group.
     *
     * @return self::REMOVED|self::KEPT|null
     */
    public static function takeAway(AccessGroup $group, User $member, User $by): ?string
    {
        return self::end($group->id, $member->id, KnowiiAccessReasonKind::givenByPeople(), $by->id);
    }

    /**
     * The entitlement stopped giving the group: only the reason `rule` ends. Null when the person is not in the group.
     *
     * @return self::REMOVED|self::KEPT|null
     */
    public static function releaseRule(int $groupId, int $userId): ?string
    {
        return self::end($groupId, $userId, [KnowiiAccessReasonKind::Rule]);
    }

    /**
     * Make the rule reasons of a member the wanted ones, in some groups of one community: give the missing ones, end the
     * others. No other reason changes. Returns whether the person came into a group or went out of one.
     *
     * @param  list<int>  $groupIds  All the groups of the community
     * @param  list<int>  $wantedGroupIds  The groups that a rule gives, a subset of `$groupIds`
     */
    public static function setByRule(int $communityId, int $userId, array $groupIds, array $wantedGroupIds): bool
    {
        return DB::transaction(static function () use ($communityId, $userId, $groupIds, $wantedGroupIds): bool {
            $current = AccessGroupGrant::query()->active()->where('user_id', $userId)->whereIn('access_group_id', $groupIds)
                ->where('kind', KnowiiAccessReasonKind::Rule)->get(['access_group_id'])
                ->map(static fn (AccessGroupGrant $grant): int => $grant->access_group_id)->all();
            $missing = array_values(array_diff($wantedGroupIds, $current));
            $over = array_values(array_diff($current, $wantedGroupIds));
            if (($missing === [] && $over === []) || ! self::lockMember($communityId, $userId)) {
                return false;
            }

            // The groups and the rows of the person, in the order of the id of the group, as every action that locks groups
            $present = self::lockGroups($communityId, [...$missing, ...$over]);
            $changed = false;
            foreach ($present as $groupId) {
                $outcome = in_array($groupId, $missing, true)
                    ? self::write($communityId, $groupId, $userId, AccessReason::rule())
                    : self::end($groupId, $userId, [KnowiiAccessReasonKind::Rule]);
                $changed = $changed || in_array($outcome, [self::ADDED, self::REMOVED], true);
            }

            return $changed;
        }, self::ATTEMPTS);
    }

    /**
     * The person left the community or was removed from it: they keep no group of it and no reason. The caller holds the lock
     * of the community and deleted the row of the member, in its transaction.
     */
    public static function forget(Community $community, User $member): void
    {
        $groups = AccessGroup::query()->where('community_id', $community->id)->select('id');
        AccessGroupMember::query()->where('user_id', $member->id)->whereIn('access_group_id', $groups)->delete();
        AccessGroupGrant::query()->where('user_id', $member->id)->where('community_id', $community->id)->delete();
    }

    /**
     * Whether the person is in the community now. Their row stays until the end of the transaction, so a leave or a removal at
     * the same moment comes before or after the whole change. The owner has no row. The account comes before the member, as the
     * transfer of the ownership and the deletion of an account take them: the new rows name the account and lock it anyway
     */
    private static function lockMember(int $communityId, int $userId): bool
    {
        Community::query()->whereKey($communityId)->lock('for key share')->first(['id']);
        User::query()->whereKey($userId)->lock('for key share')->first(['id']);

        return CommunityMember::query()->where('community_id', $communityId)->where('user_id', $userId)->lock('for key share')->first(['id']) !== null
            || Community::query()->whereKey($communityId)->where('owner_id', $userId)->exists();
    }

    /**
     * The groups that exist, locked before the rows of the person in them: the delete of a group locks them in the same order
     *
     * @param  list<int>  $groupIds
     * @return list<int>
     */
    private static function lockGroups(int $communityId, array $groupIds): array
    {
        return array_values(AccessGroup::query()->where('community_id', $communityId)->whereIn('id', $groupIds)->orderBy('id')
            ->lock('for key share')->get(['id'])->map(static fn (AccessGroup $group): int => $group->id)->all());
    }

    /**
     * @return self::ADDED|self::KEPT
     */
    private static function write(int $communityId, int $groupId, int $userId, AccessReason $reason): string
    {
        $isNew = self::insertOrLock($groupId, $userId);
        self::endWhatPassed($groupId, $userId);

        $exists = AccessGroupGrant::query()->where('access_group_id', $groupId)->where('user_id', $userId)
            ->where('kind', $reason->kind)->whereNull('ended_at')->exists();
        if (! $exists) {
            AccessGroupGrant::query()->create([
                'community_id' => $communityId,
                'access_group_id' => $groupId,
                'user_id' => $userId,
                'kind' => $reason->kind,
                'granted_by_id' => $reason->grantedById,
                'invite_link_id' => $reason->inviteLinkId,
                // The column keeps whole seconds and the database rounds: a later second would not have started yet
                'starts_at' => now()->startOfSecond(),
            ]);
        }

        return $isNew ? self::ADDED : self::KEPT;
    }

    /**
     * @param  list<KnowiiAccessReasonKind>  $kinds
     * @return self::REMOVED|self::KEPT|null
     */
    private static function end(int $groupId, int $userId, array $kinds, ?int $byId = null): ?string
    {
        return DB::transaction(static function () use ($groupId, $userId, $kinds, $byId): ?string {
            $row = AccessGroupMember::query()->where('access_group_id', $groupId)->where('user_id', $userId)->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }

            self::endWhatPassed($groupId, $userId);
            AccessGroupGrant::query()->where('access_group_id', $groupId)->where('user_id', $userId)->whereIn('kind', $kinds)
                ->whereNull('ended_at')->update(['ended_at' => now(), 'ended_by_id' => $byId]);
            if (AccessGroupGrant::query()->active()->where('access_group_id', $groupId)->where('user_id', $userId)->exists()) {
                return self::KEPT;
            }
            $row->delete();

            return self::REMOVED;
        }, self::ATTEMPTS);
    }

    /**
     * The row of the person in the group, inserted or locked. Returns whether it is new. An insert waits for another change
     * that inserts or deletes the same row; when that one deleted it, the insert runs again
     */
    private static function insertOrLock(int $groupId, int $userId): bool
    {
        while (true) {
            if (AccessGroupMember::query()->insertOrIgnore(['access_group_id' => $groupId, 'user_id' => $userId]) === 1) {
                return true;
            }
            if (AccessGroupMember::query()->where('access_group_id', $groupId)->where('user_id', $userId)->lockForUpdate()->first(['id']) !== null) {
                return false;
            }
        }
    }

    /**
     * A reason whose end passed is over: the next one of its kind is a new row
     */
    private static function endWhatPassed(int $groupId, int $userId): void
    {
        AccessGroupGrant::query()->where('access_group_id', $groupId)->where('user_id', $userId)
            ->whereNull('ended_at')->where('ends_at', '<=', now())
            ->update(['ended_at' => DB::raw('ends_at')]);
    }
}
