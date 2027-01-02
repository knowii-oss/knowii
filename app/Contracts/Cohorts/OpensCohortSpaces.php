<?php

namespace App\Contracts\Cohorts;

use App\Models\Cohort;
use App\Models\User;

interface OpensCohortSpaces
{
    /**
     * @param  array<mixed>  $input
     */
    public function open(User $user, Cohort $cohort, array $input): Cohort;
}
