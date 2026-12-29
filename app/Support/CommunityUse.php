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
}
