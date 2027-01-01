<?php

namespace App\Actions\AccessGroups;

use App\Contracts\AccessGroups\RemovesAccessGroupMembers;
use App\Models\AccessGroup;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\AccessNews;
use App\Support\CohortGroups;
use App\Support\RightOfNow;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class RemoveAccessGroupMember implements RemovesAccessGroupMembers
{
    /**
     * Remove a member from an access group (#1241): they lose the spaces that only this group opened. A member who is
     * not in the group gives a 404. Only the reasons that people of the community gave end (#1452, ADR 0088): a member whom
     * an entitlement rule gives the group stays in it.
     *
     * @return ?User The member, when they stay in the group; null when they left it
     */
    final public function remove(User $user, AccessGroup $group, string $memberCuid): ?User
    {
        $community = $group->community;
        Gate::forUser($user)->authorize('manageAccessGroupMembers', $community);
        CohortGroups::refuse($group);

        $member = $group->members()->where('users.cuid', $memberCuid)->first();
        $outcome = $member === null ? null : DB::transaction(static function () use ($user, $community, $group, $member): ?string {
            RightOfNow::lock($user, 'manageAccessGroupMembers', $community);

            return AccessGroupMemberships::takeAway($group, $member, $user);
        }, AccessGroupMemberships::ATTEMPTS);
        if ($outcome === null) {
            throw (new ModelNotFoundException)->setModel(User::class, [$memberCuid]);
        }

        Log::info('Access group member removed', ['group' => $group->cuid, 'member' => $memberCuid, 'stays' => $outcome === AccessGroupMemberships::KEPT]);
        AccessNews::tell($community->cuid, $member, $outcome);

        return $outcome === AccessGroupMemberships::REMOVED ? null : $member;
    }
}
