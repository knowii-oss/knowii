<?php

namespace App\Contracts\Cohorts;

use App\Models\Cohort;
use App\Models\User;

interface ClosesCohorts
{
    public function close(User $user, Cohort $cohort): Cohort;
}
