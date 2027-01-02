<?php

namespace App\Actions\Cohorts;

use App\Contracts\Cohorts\DeletesCohorts;
use App\Events\AccessGroups\AccessGroupsChanged;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\Cohort;
use App\Models\Program;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\CohortPeople;
use App\Support\LiveConnections;
use App\Support\RightOfNow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class DeleteCohort implements DeletesCohorts
{
    /**
     * Delete a cohort in any state (#2062, ADR 0108): the people who write the programs of the community, not its hosts. Its group goes with
     * it, and so does each access that it gave. What a person did in the program stays. Nothing undoes it.
     */
    final public function delete(User $user, Cohort $cohort): void
    {
        $community = $cohort->community;
        Gate::forUser($user)->authorize('manage', [Program::class, $community]);

        $people = DB::transaction(static function () use ($user, $community, $cohort): array {
            RightOfNow::lock($user, 'manageSpaces', $community);
            $stored = CohortInputRules::lockRow($cohort);
            $people = $stored->accessGroup->members()->pluck('users.cuid')->all();
            // While its people are known. The message goes after the commit
            CohortPeople::tell($stored);
            // The group, its people and their reasons go with the row (the database)
            $stored->delete();

            return $people;
        }, AccessGroupMemberships::ATTEMPTS);

        Log::info('Cohort deleted', ['community' => $community->cuid, 'cohort' => $cohort->cuid]);
        if ($people !== []) {
            AccessGroupsChanged::dispatch($community->cuid);
            SpaceTreeChanged::dispatch($community->cuid);
            /** @var list<string> $people */
            LiveConnections::endFor(...$people);
        }
    }
}
