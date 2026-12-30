<?php

namespace App\Actions\CommunityMembers;

use App\Contracts\CommunityMembers\LeavesCommunities;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\User;
use App\Support\LiveConnections;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class LeaveCommunity implements LeavesCommunities
{
    /**
     * A member leaves the community (#1338). They also leave its access groups and lose their course progress, like a
     * removed member (Community::removeUser). What they wrote stays in the community, and they lose the rights on it
     * (authorization audit, rule 2).
     *
     * The owner cannot leave: a community always has an owner. They ask a member to become the owner first (#1339) or delete
     * the community. The transaction locks the community and reads its owner again, as a transfer and a removal do: a member
     * who gets the community at the same moment stays in it.
     *
     * @throws AuthorizationException
     * @throws BusinessException
     */
    final public function leave(User $user, Community $community): void
    {
        self::assertNotOwner($user, $community);

        Gate::forUser($user)->authorize('leave', $community);

        DB::transaction(static function () use ($user, $community): void {
            $now = Community::query()->whereKey($community->id)->lock('for no key update')->firstOrFail();
            self::assertNotOwner($user, $now);
            $now->removeUser($user);
        }, 3);

        Log::info('Member left the community', ['community' => $community->cuid, 'member' => $user->cuid]);
        CommunityMembersChanged::dispatch($community->cuid);
        LiveConnections::endFor($user);
    }

    /**
     * @throws BusinessException
     */
    private static function assertNotOwner(User $user, Community $community): void
    {
        if ($user->ownsCommunity($community)) {
            throw new BusinessException('The owner cannot leave the community. Ask a member to become the owner first, or delete the community');
        }
    }
}
