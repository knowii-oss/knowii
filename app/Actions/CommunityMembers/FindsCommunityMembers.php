<?php

namespace App\Actions\CommunityMembers;

use App\Enums\KnowiiCommunityMemberRole;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;

trait FindsCommunityMembers
{
    /**
     * The member whose user cuid is given, with their role (null: the owner). A user who is not a member gives a 404.
     *
     * @param  bool  $forUpdate  Locks the row of the member until the end of the transaction: a member who leaves at this moment comes first
     *                           or after
     * @return array{0: User, 1: ?KnowiiCommunityMemberRole}
     */
    private function findMember(Community $community, string $memberCuid, bool $forUpdate = false): array
    {
        $target = User::query()->where('cuid', $memberCuid)->first();
        if ($target === null) {
            throw (new ModelNotFoundException)->setModel(User::class, [$memberCuid]);
        }

        if ($target->ownsCommunity($community)) {
            return [$target, null];
        }

        $membership = $forUpdate
            ? CommunityMember::query()->where('community_id', $community->id)->where('user_id', $target->id)->lockForUpdate()->first()
            : $community->getMemberById($target->id);
        if ($membership === null) {
            throw (new ModelNotFoundException)->setModel(User::class, [$memberCuid]);
        }

        return [$target, $membership->role];
    }
}
