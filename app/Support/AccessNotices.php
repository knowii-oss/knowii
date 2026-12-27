<?php

namespace App\Support;

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiNotificationKind;
use App\Models\AccessGroupGrant;
use App\Models\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Visus\Cuid2\Cuid2;

/**
 * The lines about the end of an access (#1452, ADR 0088): the reminder before it, and one line when it came. A line points to the
 * reason that ends and holds no text and no date: the words come from the live data.
 *
 * The caller holds the locks of AccessGroupMemberships and writes the change in the same transaction. The events wait for the
 * commit. The owner and the admins get none: they read every space, so an end changes nothing for them.
 */
final class AccessNotices
{
    /**
     * The access ended by itself, and these reasons were the last ones: one line for each person. No email
     *
     * @param  list<int>  $grantIds
     */
    public static function ended(array $grantIds): void
    {
        self::write(KnowiiNotificationKind::AccessEnded, $grantIds);
    }

    /**
     * The access of these reasons ends soon. The caller claimed each one: a reason has one reminder for each end
     *
     * @param  list<int>  $grantIds
     */
    public static function endsSoon(array $grantIds): void
    {
        self::write(KnowiiNotificationKind::AccessEndsSoon, $grantIds);
    }

    /**
     * The reminders of these reasons go: the access ended
     *
     * @param  list<int>  $grantIds
     */
    public static function forgetReminders(array $grantIds): void
    {
        self::delete(self::reminders()->whereIntegerInRaw('access_group_grant_id', $grantIds));
    }

    /**
     * A reminder of one person and group that is not true any more goes: its end moved or passed, or another reason keeps the
     * person for longer
     */
    public static function forgetStaleReminders(int $groupId, int $userId): void
    {
        $ofPair = AccessGroupGrant::query()->where('access_group_id', $groupId)->where('user_id', $userId);
        self::delete(self::reminders()->where('user_id', $userId)->whereIn('access_group_grant_id', $ofPair->clone()->select('id'))
            ->whereNotIn('access_group_grant_id', self::thatEndTheAccess($ofPair->whereNotNull('reminded_at'))->select('id')));
    }

    /**
     * The reasons that hold now and whose end is the end of the access of the person: no other reason keeps them in the group for
     * longer. Of two reasons with the same end, one
     *
     * @param  Builder<AccessGroupGrant>  $grants
     * @return Builder<AccessGroupGrant>
     */
    public static function thatEndTheAccess(Builder $grants): Builder
    {
        AccessGroupGrant::whereActive($grants);

        return $grants->whereNotNull('ends_at')->whereNotExists(static fn (Query $other) => $other->selectRaw('1')->from('access_group_grants as other')
            ->whereColumn('other.access_group_id', 'access_group_grants.access_group_id')
            ->whereColumn('other.user_id', 'access_group_grants.user_id')
            ->whereNull('other.ended_at')
            ->whereColumn('other.starts_at', '<=', 'access_group_grants.ends_at')
            ->where(static fn (Query $longer) => $longer->whereNull('other.ends_at')
                ->orWhereRaw('(other.ends_at, other.id) > (access_group_grants.ends_at, access_group_grants.id)')));
    }

    /**
     * The reasons of the people whose access counts: not the owner and the admins of the community
     *
     * @param  Builder<AccessGroupGrant>  $grants
     * @return Builder<AccessGroupGrant>
     */
    public static function ofMembersWhoNeedTheirGroups(Builder $grants): Builder
    {
        return $grants
            ->whereNotExists(static fn (Query $owned) => $owned->selectRaw('1')->from('communities')
                ->whereColumn('communities.id', 'access_group_grants.community_id')->whereColumn('communities.owner_id', 'access_group_grants.user_id'))
            ->whereNotExists(static fn (Query $admins) => $admins->selectRaw('1')->from('community_members')
                ->whereColumn('community_members.community_id', 'access_group_grants.community_id')->whereColumn('community_members.user_id', 'access_group_grants.user_id')
                ->where('community_members.role', KnowiiCommunityMemberRole::Admin->value));
    }

    /**
     * @param  list<int>  $grantIds
     */
    private static function write(KnowiiNotificationKind $kind, array $grantIds): void
    {
        if ($grantIds === []) {
            return;
        }
        $now = now();
        $lines = self::ofMembersWhoNeedTheirGroups(AccessGroupGrant::query()->whereIntegerInRaw('id', $grantIds))->orderBy('id')->get(['id', 'community_id', 'user_id'])
            ->map(static fn (AccessGroupGrant $grant): array => [
                'cuid' => (new Cuid2(24))->toString(),
                'user_id' => $grant->user_id,
                'community_id' => $grant->community_id,
                'kind' => $kind->value,
                'access_group_grant_id' => $grant->id,
                'dedupe_key' => $kind->value.':'.$grant->id,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
        if ($lines === []) {
            return;
        }
        // The index of the table holds one line for each person, reason and kind
        Notification::query()->insertOrIgnore($lines);
        NotificationEvents::changed(Notification::query()->whereIn('cuid', array_column($lines, 'cuid'))->get(['id', 'cuid', 'user_id', 'community_id']));
    }

    /**
     * @return Builder<Notification>
     */
    private static function reminders(): Builder
    {
        return Notification::query()->where('kind', KnowiiNotificationKind::AccessEndsSoon->value);
    }

    /**
     * In the order of the ids, as every action that locks lines (ADR 0042, point 21)
     *
     * @param  Builder<Notification>  $lines
     */
    private static function delete(Builder $lines): void
    {
        $found = $lines->orderBy('id')->lockForUpdate()->get(['id', 'cuid', 'user_id', 'community_id']);
        if ($found->isNotEmpty()) {
            Notification::query()->whereIntegerInRaw('id', $found->modelKeys())->delete();
            NotificationEvents::changed($found, isNews: false);
        }
    }
}
