<?php

namespace App\Contracts\Cohorts;

use App\Models\Cohort;
use App\Models\User;

interface SetsCohortHosts
{
    /**
     * @param  array<mixed>  $input
     */
    public function set(User $user, Cohort $cohort, array $input): Cohort;
}
