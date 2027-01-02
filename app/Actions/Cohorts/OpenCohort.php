<?php

namespace App\Actions\Cohorts;

use App\Contracts\Cohorts\OpensCohorts;
use App\Enums\KnowiiCohortRefusal;
use App\Enums\KnowiiCohortState;
use App\Enums\KnowiiProgramState;
use App\Models\Cohort;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\CohortHosts;
use App\Support\CohortMessages;
use App\Support\CohortPeople;
use App\Support\CohortSpaces;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class OpenCohort implements OpensCohorts
{
    /**
     * People can enter from now on (#2062, ADR 0108): a draft opens, and a closed cohort opens again. For the people who write the programs
     * and the hosts. The program is published, the last day is not over, the cohort has a host, and the plan of the community has cohorts.
     * Each person with a kept place is told now, and not before. A second request changes nothing, and asks nothing.
     */
    final public function open(User $user, Cohort $cohort): Cohort
    {
        Gate::forUser($user)->authorize('change', $cohort);

        return DB::transaction(static function () use ($user, $cohort): Cohort {
            [$stored, $gate] = CohortInputRules::lock($user, $cohort);
            if ($stored->state === KnowiiCohortState::Open) {
                return $stored;
            }
            $refusal = match (true) {
                $stored->hasEnded() => KnowiiCohortRefusal::Ended,
                $stored->program->state !== KnowiiProgramState::Published => KnowiiCohortRefusal::ProgramNotPublished,
                CohortHosts::of($stored) === [] => KnowiiCohortRefusal::NoHost,
                default => null,
            };
            if ($refusal !== null) {
                throw $refusal->exception();
            }
            CohortSpaces::ensureCanGive($user, $stored);
            $gate->openCohort($user);

            $stored->update(['state' => KnowiiCohortState::Open, 'opened_at' => $stored->opened_at ?? now()]);
            Log::info('Cohort opened', ['cohort' => $stored->cuid]);
            CohortPeople::tell($stored);
            CohortMessages::places($stored);

            return $stored;
        }, AccessGroupMemberships::ATTEMPTS);
    }
}
