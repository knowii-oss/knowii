<?php

namespace App\Support;

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiModeratorPermission;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The role rules of ADR 0017 (#1240), shared by the policies: the owner and the admins have every moderator right;
 * a moderator has the rights that the community switched on.
 */
final class CommunityRoles
{
    /**
     * The role of members of a community, known for the length of one callback (see withKnownAdmins), by community id and
     * user id: null for a person who has no row, as the owner. Empty outside a callback: the rule then reads the database,
     * as always.
     *
     * @var array<int, array<int, KnowiiCommunityMemberRole|null>>
     */
    private static array $knownRoles = [];

    /**
     * Run the callback with the role of the given members of a community already known, so that the check of many members
     * (the fan-out of a notification, #1475) does not ask the database once per member. The role is read now, with one
     * query for all the members, and forgotten when the callback ends.
     *
     * The callback only reads: it changes no role and starts no action that does (`tests/Unit/KnownRolesTest.php` holds the
     * list of the callers).
     *
     * @template TReturn
     *
     * @param  list<int>  $userIds
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function withKnownAdmins(Community $community, array $userIds, Closure $callback)
    {
        return self::withKnownAdminsIn([$community], $userIds, $callback);
    }

    /**
     * The same for the one reader of a page or of an answer. The owner needs no role: nothing is read for them
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function withKnownReader(User $reader, Community $community, Closure $callback)
    {
        return $reader->ownsCommunity($community) ? $callback() : self::withKnownAdmins($community, [$reader->id], $callback);
    }

    /**
     * The same for the members of several communities, with one query for all the communities and all the members: the
     * communities of a page of "Your events" (#1515), whatever their number.
     *
     * @template TReturn
     *
     * @param  array<array-key, Community>  $communities
     * @param  list<int>  $userIds
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function withKnownAdminsIn(array $communities, array $userIds, Closure $callback)
    {
        // The roles of before of each community to read now, by community id. Nested calls for the same members (a check
        // inside a check) do not ask again
        $missing = [];
        foreach ($communities as $community) {
            $before = self::$knownRoles[$community->id] ?? null;
            if ($before === null || array_diff_key(array_flip($userIds), $before) !== []) {
                $missing[$community->id] = $before;
            }
        }
        if ($missing === []) {
            return $callback();
        }

        $roles = [];
        $rows = DB::table('community_members')->whereIn('community_id', array_keys($missing))->whereIn('user_id', $userIds)->get(['community_id', 'user_id', 'role']);
        foreach ($rows as $row) {
            if (is_numeric($row->community_id) && is_numeric($row->user_id) && is_string($row->role)) {
                $roles[(int) $row->community_id][(int) $row->user_id] = KnowiiCommunityMemberRole::from($row->role);
            }
        }
        foreach ($missing as $communityId => $before) {
            $known = [];
            foreach ($userIds as $userId) {
                $known[$userId] = $roles[$communityId][$userId] ?? null;
            }
            self::$knownRoles[$communityId] = $known + ($before ?? []);
        }

        try {
            return $callback();
        } finally {
            foreach ($missing as $communityId => $before) {
                if ($before === null) {
                    unset(self::$knownRoles[$communityId]);
                } else {
                    self::$knownRoles[$communityId] = $before;
                }
            }
        }
    }

    public static function isOwnerOrAdmin(User $user, Community $community): bool
    {
        return $user->ownsCommunity($community) || self::has($user, $community, KnowiiCommunityMemberRole::Admin);
    }

    public static function allows(User $user, Community $community, KnowiiModeratorPermission $permission): bool
    {
        // What the moderators can do is on the community: the role is read only when it decides
        return self::isOwnerOrAdmin($user, $community)
            || ($community->moderatorsCan($permission) && self::has($user, $community, KnowiiCommunityMemberRole::Moderator));
    }

    /**
     * The roles of a membership row that have this right, for a list of its people: the rule of `allows` beside the owner, who has no row
     *
     * @return list<KnowiiCommunityMemberRole>
     */
    public static function rolesWith(Community $community, KnowiiModeratorPermission $permission): array
    {
        return [KnowiiCommunityMemberRole::Admin, ...($community->moderatorsCan($permission) ? [KnowiiCommunityMemberRole::Moderator] : [])];
    }

    /**
     * Whether a member has this role: the known one inside a callback of `withKnownAdmins`, else the one of the database
     */
    public static function has(User $user, Community $community, KnowiiCommunityMemberRole $role): bool
    {
        return array_key_exists($user->id, self::$knownRoles[$community->id] ?? [])
            ? self::$knownRoles[$community->id][$user->id] === $role && $user->belongsToCommunity($community)
            : $user->hasCommunityRole($community, $role);
    }

    /**
     * The name of the role of a user in a community: owner, admin, moderator, member, or null for a non-member.
     */
    public static function roleName(User $user, Community $community): ?string
    {
        if ($user->ownsCommunity($community)) {
            return 'owner';
        }

        return $community->getMemberById($user->id)?->role->value;
    }

    /**
     * The rank of a role in the hierarchy of #1242: owner 4, admin 3, moderator 2, member 1. Null is the owner.
     */
    public static function rankOf(?KnowiiCommunityMemberRole $role): int
    {
        return match ($role) {
            null => 4,
            KnowiiCommunityMemberRole::Admin => 3,
            KnowiiCommunityMemberRole::Moderator => 2,
            KnowiiCommunityMemberRole::Member => 1,
        };
    }

    /**
     * The rank of a user in a community: 0 when they are not a member.
     */
    public static function rankOfUser(User $user, Community $community): int
    {
        if ($user->ownsCommunity($community)) {
            return self::rankOf(null);
        }

        $member = $community->getMemberById($user->id);

        return $member === null ? 0 : self::rankOf($member->role);
    }

    /**
     * The ranks of these users in the community, with one query: 0 for a person who is not a member
     *
     * @param  list<int>  $userIds
     * @return array<int, int>
     */
    public static function ranksOf(Community $community, array $userIds): array
    {
        $ranks = array_fill_keys($userIds, 0);
        foreach (CommunityMember::query()->where('community_id', $community->id)->whereIn('user_id', $userIds)->get(['user_id', 'role']) as $member) {
            $ranks[$member->user_id] = self::rankOf($member->role);
        }
        if (array_key_exists($community->owner_id, $ranks)) {
            $ranks[$community->owner_id] = self::rankOf(null);
        }

        return $ranks;
    }

    /**
     * Whether the user ranks above the author of an item (#1394, decision 7 of the reports design): nobody of the team judges
     * a person of the same or a higher rank. A deleted account (null) and a person who is not a member have rank 0.
     */
    public static function ranksAbove(User $user, ?int $authorId, Community $community): bool
    {
        $authorRank = $authorId === null ? 0 : self::ranksOf($community, [$authorId])[$authorId];

        return self::rankOfUser($user, $community) > $authorRank;
    }

    /**
     * The role hierarchy of member management (#1242, ADR 0017): with the "manage members" right, a user acts only on
     * members whose role is lower than their own (null target: the owner, whom nobody changes or removes).
     */
    public static function canActOn(User $user, Community $community, ?KnowiiCommunityMemberRole $targetRole): bool
    {
        return self::allows($user, $community, KnowiiModeratorPermission::ManageMembers)
            && self::rankOf($targetRole) < self::rankOfUser($user, $community);
    }

    /**
     * A user with the "manage members" right gives only roles lower than their own: only the owner makes admins.
     */
    public static function canGrant(User $user, Community $community, KnowiiCommunityMemberRole $role): bool
    {
        return self::allows($user, $community, KnowiiModeratorPermission::ManageMembers)
            && self::rankOf($role) < self::rankOfUser($user, $community);
    }
}
