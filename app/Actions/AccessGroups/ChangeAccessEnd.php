<?php

namespace App\Actions\AccessGroups;

use App\Contracts\AccessGroups\ChangesAccessEnds;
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
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ChangeAccessEnd implements ChangesAccessEnds
{
    /**
     * Change the end of one reason for access (#1452, ADR 0088): a later or an earlier one, or none. Only for a reason that a
     * person of the community gave and that did not end: a rule on an entitlement has its own end, and a reason that ended
     * never comes back (404 for both). A change counts for the reminder again.
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException<AccessGroupGrant>
     * @throws ValidationException
     */
    final public function change(User $user, AccessGroupGrant $grant, array $input): void
    {
        $community = $grant->accessGroup->community;
        Gate::forUser($user)->authorize('manageAccessGroupMembers', $community);

        /** @var array{ends_at: string|null} $validated */
        $validated = Validator::make($input, ['ends_at' => AccessDateRules::instant('present')])->validate();
        $end = AccessDateRules::end($validated['ends_at'], $grant->starts_at->isFuture() ? $grant->starts_at->toImmutable() : null);

        $outcome = DB::transaction(static function () use ($user, $community, $grant, $end): ?string {
            RightOfNow::lock($user, 'manageAccessGroupMembers', $community);

            return AccessGroupMemberships::changeEnd($grant, $end, $user);
        }, AccessGroupMemberships::ATTEMPTS);
        if ($outcome === null) {
            throw (new ModelNotFoundException)->setModel(AccessGroupGrant::class, [$grant->cuid]);
        }

        Log::info('End of an access changed', ['community' => $community->cuid, 'reason' => $grant->cuid, 'has_an_end' => $end !== null]);
        AccessNews::tell($community->cuid, $grant->user, $outcome);
    }
}
