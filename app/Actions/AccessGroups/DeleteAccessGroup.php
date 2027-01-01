<?php

namespace App\Actions\AccessGroups;

use App\Contracts\AccessGroups\DeletesAccessGroups;
use App\Enums\KnowiiProgramState;
use App\Events\AccessGroups\AccessGroupsChanged;
use App\Events\Programs\ProgramsChanged;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\AccessGroup;
use App\Models\User;
use App\Support\CohortGroups;
use App\Support\LiveConnections;
use App\Support\RightOfNow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class DeleteAccessGroup implements DeletesAccessGroups
{
    /**
     * Delete an access group (#1241): its members lose the spaces it opened. A "groups" space without any group left
     * stays visible to the owner and the admins only. A program whose door has the group stays too, with its people (#1867):
     * without another group, nobody new can start it.
     */
    final public function delete(User $user, AccessGroup $group): void
    {
        $community = $group->community;
        Gate::forUser($user)->authorize('manageAccessGroups', $community);
        CohortGroups::refuse($group);

        $isInADoor = DB::transaction(static function () use ($user, $community, $group): bool {
            RightOfNow::lock($user, 'manageAccessGroups', $community);
            $isInADoor = $group->programs()->where('state', '!=', KnowiiProgramState::Draft)->exists();
            $group->delete();

            return $isInADoor;
        });

        Log::info('Access group deleted', ['community' => $community->cuid, 'group' => $group->cuid]);
        AccessGroupsChanged::dispatch($community->cuid);
        SpaceTreeChanged::dispatch($community->cuid);
        if ($isInADoor) {
            ProgramsChanged::dispatch($community->cuid);
        }
        LiveConnections::endForMembersOf($community);
    }
}
