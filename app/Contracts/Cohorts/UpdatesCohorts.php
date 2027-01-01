<?php

namespace App\Contracts\Cohorts;

use App\Models\Cohort;
use App\Models\User;

interface UpdatesCohorts
{
    /**
     * @param  array<mixed>  $input
     */
    public function update(User $user, Cohort $cohort, array $input): Cohort;
}
