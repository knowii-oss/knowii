<?php

namespace App\Actions\Cohorts;

use App\Contracts\Cohorts\SetsCohortHosts;
use App\Models\Cohort;
use App\Models\Program;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\CohortHosts;
use App\Support\CohortPeople;
use App\Support\CohortSpaces;
use App\Support\RightOfNow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class SetCohortHosts implements SetsCohortHosts
{
    /**
     * Name the hosts of a cohort: the whole list, at least one (#2062, ADR 0108). Only the people who write the programs, so a host names
     * nobody. Each one is a member of the community, and a new one gets only spaces that the person who names them can open. A person who is not
     * in the list any more has no right and no access from now on.
     */
    final public function set(User $user, Cohort $cohort, array $input): Cohort
    {
        Gate::forUser($user)->authorize('manage', [Program::class, $cohort->community]);

        /** @var array{hosts: list<string>} $validated */
        $validated = Validator::make($input, CohortHosts::rules('required'))->validate();

        return DB::transaction(static function () use ($user, $cohort, $validated): Cohort {
            $community = RightOfNow::lock($user, 'manageSpaces', $cohort->community);
            $before = CohortHosts::of($cohort);
            $wanted = CohortHosts::idsOf($validated['hosts']);
            if (array_diff($wanted, $before) !== []) {
                CohortSpaces::ensureCanGive($user, $cohort->setRelation('community', $community));
            }
            CohortHosts::set($cohort, $community, $wanted);
            CohortPeople::tell($cohort->refresh(), $before);
            Log::info('Hosts of a cohort set', ['cohort' => $cohort->cuid, 'hosts' => count($validated['hosts'])]);

            return $cohort;
        }, AccessGroupMemberships::ATTEMPTS);
    }
}
