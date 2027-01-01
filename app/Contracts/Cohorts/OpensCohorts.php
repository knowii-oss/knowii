<?php

namespace App\Contracts\Cohorts;

use App\Models\Cohort;
use App\Models\User;

interface OpensCohorts
{
    public function open(User $user, Cohort $cohort): Cohort;
}
