<?php

namespace App\Actions\AccessGroups;

use App\Contracts\AccessGroups\EndsAccessReasons;
use App\Models\AccessGroupGrant;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\AccessNews;
use App\Support\RightOfNow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class EndAccessReason implements EndsAccessReasons
{
    /**
     * End one reason for access now (#1452, ADR 0088), also one that did not start yet. The person keeps the group while
     * another reason holds. Only a reason that a person of the community gave and that did not end (404 for another one).
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException<AccessGroupGrant>
     */
    final public function end(User $user, AccessGroupGrant $grant): void
    {
        $community = $grant->accessGroup->community;
        Gate::forUser($user)->authorize('manageAccessGroupMembers', $community);

        $outcome = DB::transaction(static function () use ($user, $community, $grant): ?string {
            RightOfNow::lock($user, 'manageAccessGroupMembers', $community);

            return AccessGroupMemberships::endReason($grant, $user);
        }, AccessGroupMemberships::ATTEMPTS);
        if ($outcome === null) {
            throw (new ModelNotFoundException)->setModel(AccessGroupGrant::class, [$grant->cuid]);
        }

        Log::info('One reason of an access ended', ['community' => $community->cuid, 'reason' => $grant->cuid, 'stays' => $outcome === AccessGroupMemberships::KEPT]);
        AccessNews::tell($community->cuid, $grant->user, $outcome);
    }
}
