<?php

namespace App\Support;

use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiLimit;
use App\Models\Community;
use Illuminate\Support\Facades\DB;

/**
 * How much of each limit a community uses (#1910, section 5.2 of the design): the one count, for what a manager or an operator reads.
 *
 * - `members`: the owner and the members. The owner has no row in `community_members`
 * - `team`: the admins and the moderators, without the owner
 * - `spaces`: every space
 * - `storage`: the bytes of its files (StorageUse)
 */
final class CommunityUse
{
    /**
     * The spaces alone: a new one counts them under the lock of the community
     */
    public static function spaces(Community $community): int
    {
        return $community->spaces()->count();
    }

    /**
     * The owner and the members
     */
    public static function members(Community $community): int
    {
        // The rows alone, without the accounts: a join counts them while it holds the lock of the community
        return DB::table('community_members')->where('community_id', $community->id)->count() + 1;
    }

    /**
     * The admins and the moderators, without the owner
     */
    public static function team(Community $community): int
    {
        return DB::table('community_members')->where('community_id', $community->id)->whereIn('role', [KnowiiCommunityMemberRole::Admin->value, KnowiiCommunityMemberRole::Moderator->value])->count();
    }

    /**
     * Whether the community has this many members. For a page that everybody can open: it reads no more rows than it needs
     */
    public static function hasMembers(Community $community, int $number): bool
    {
        $rows = DB::table('community_members')->where('community_id', $community->id)->select('user_id')->limit(max(0, $number - 1));

        return DB::query()->fromSub($rows, 'some_members')->count() + 1 >= $number;
    }

    /**
     * By the value of KnowiiLimit
     *
     * @return array<string, int>
     */
    public static function of(Community $community): array
    {
        /** @var object{members: int, team: int, spaces: int} $counts */
        $counts = DB::selectOne(
            'SELECT (SELECT count(*) FROM community_members WHERE community_id = ?) + 1 AS members, '
            .'(SELECT count(*) FROM community_members WHERE community_id = ? AND role IN (?, ?)) AS team, '
            .'(SELECT count(*) FROM spaces WHERE community_id = ?) AS spaces',
            [$community->id, $community->id, KnowiiCommunityMemberRole::Admin->value, KnowiiCommunityMemberRole::Moderator->value, $community->id],
        );

        return [
            KnowiiLimit::Members->value => $counts->members,
            KnowiiLimit::Team->value => $counts->team,
            KnowiiLimit::Spaces->value => $counts->spaces,
            KnowiiLimit::Storage->value => StorageUse::of($community),
        ];
    }

    /**
     * The same for every community, by its id: each table is read one time, for an operator who reads about all of them. A personal
     * community has its own files here, without the other ones of the account
     *
     * @return array<int, array<string, int>>
     */
    public static function ofEach(): array
    {
        /** @var list<object{id: int, members: int, team: int, spaces: int}> $rows */
        $rows = DB::select(
            'SELECT communities.id, coalesce(people.members, 0) + 1 AS members, coalesce(people.team, 0) AS team, coalesce(rooms.spaces, 0) AS spaces FROM communities '
            .'LEFT JOIN (SELECT community_id, count(*) AS members, count(*) FILTER (WHERE role IN (?, ?)) AS team FROM community_members GROUP BY community_id) AS people ON people.community_id = communities.id '
            .'LEFT JOIN (SELECT community_id, count(*) AS spaces FROM spaces GROUP BY community_id) AS rooms ON rooms.community_id = communities.id',
            [KnowiiCommunityMemberRole::Admin->value, KnowiiCommunityMemberRole::Moderator->value],
        );
        $bytes = StorageUse::ofEach();
        $each = [];
        foreach ($rows as $row) {
            $each[$row->id] = [
                KnowiiLimit::Members->value => $row->members,
                KnowiiLimit::Team->value => $row->team,
                KnowiiLimit::Spaces->value => $row->spaces,
                KnowiiLimit::Storage->value => $bytes[$row->id] ?? 0,
            ];
        }

        return $each;
    }
}
