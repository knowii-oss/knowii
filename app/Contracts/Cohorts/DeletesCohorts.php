<?php

namespace App\Contracts\Cohorts;

use App\Models\Cohort;
use App\Models\User;

interface DeletesCohorts
{
    public function delete(User $user, Cohort $cohort): void;
}
