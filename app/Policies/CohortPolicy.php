<?php

namespace App\Policies;

use App\Models\Cohort;
use App\Models\CohortHost;
use App\Models\Program;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * The cohorts of a program (#2062, ADR 0108). Who writes the programs makes a cohort, deletes it and names its hosts
 * (ProgramPolicy::manage). A host is a member with a row in `cohort_hosts`, and has rights on this one cohort only.
 */
class CohortPolicy
{
    use HandlesAuthorization;

    /**
     * Know of the cohort. Everybody else gets the answer of one that does not exist
     */
    final public function view(User $user, Cohort $cohort): bool
    {
        return $user->can('view', $cohort->program)
            && ($this->manage($user, $cohort) || Cohort::query()->whereKey($cohort->id)->knownTo($user)->exists());
    }

    /**
     * Change it, open it and close it: who writes the programs, and its hosts
     */
    final public function change(User $user, Cohort $cohort): bool
    {
        return $this->manage($user, $cohort) || ($user->can('view', $cohort->program)
            && CohortHost::query()->where('cohort_id', $cohort->id)->where('user_id', $user->id)->exists());
    }

    /**
     * Delete it and name its hosts: who writes the programs of the community
     */
    final public function manage(User $user, Cohort $cohort): bool
    {
        return $user->can('manage', [Program::class, $cohort->community]);
    }
}
