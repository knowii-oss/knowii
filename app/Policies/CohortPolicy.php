<?php

namespace App\Policies;

use App\Models\Cohort;
use App\Models\CohortHost;
use App\Models\CohortMember;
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
     * Change it, open it and close it, keep its places and take a person out: who writes the programs, and its hosts
     */
    final public function change(User $user, Cohort $cohort): bool
    {
        return $this->manage($user, $cohort) || $this->lead($user, $cohort);
    }

    /**
     * Be one of its hosts
     */
    final public function lead(User $user, Cohort $cohort): bool
    {
        return $user->can('view', $cohort->program)
            && CohortHost::query()->where('cohort_id', $cohort->id)->where('user_id', $user->id)->exists();
    }

    /**
     * Read who is in it (#2063): its people, its hosts and who writes the programs
     */
    final public function seePeople(User $user, Cohort $cohort): bool
    {
        return $this->change($user, $cohort) || ($user->can('view', $cohort->program)
            && CohortMember::query()->where('cohort_id', $cohort->id)->where('user_id', $user->id)->whereNull('ended_at')->exists());
    }

    /**
     * Delete it and name its hosts: who writes the programs of the community
     */
    final public function manage(User $user, Cohort $cohort): bool
    {
        return $user->can('manage', [Program::class, $cohort->community]);
    }
}
