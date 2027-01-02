<?php

namespace App\Actions\Cohorts;

use App\Contracts\Cohorts\ClosesCohorts;
use App\Enums\KnowiiCohortRefusal;
use App\Enums\KnowiiCohortState;
use App\Models\Cohort;
use App\Models\User;
use App\Support\CohortPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class CloseCohort implements ClosesCohorts
{
    /**
     * Nobody new can enter from now on, and the people who are in the cohort stay (#2062, ADR 0108): the people who write the programs, and
     * its hosts. A second request changes nothing. A draft has nothing to close.
     */
    final public function close(User $user, Cohort $cohort): Cohort
    {
        Gate::forUser($user)->authorize('change', $cohort);

        return DB::transaction(static function () use ($user, $cohort): Cohort {
            [$stored] = CohortInputRules::lock($user, $cohort);
            if ($stored->state === KnowiiCohortState::Draft) {
                throw KnowiiCohortRefusal::Draft->exception();
            }
            if ($stored->state === KnowiiCohortState::Open) {
                $wasForEveryMember = $stored->isForEveryMember();
                $stored->update(['state' => KnowiiCohortState::Closed]);
                Log::info('Cohort closed', ['cohort' => $stored->cuid]);
                CohortPeople::tell($stored, wasForEveryMember: $wasForEveryMember);
            }

            return $stored;
        });
    }
}
