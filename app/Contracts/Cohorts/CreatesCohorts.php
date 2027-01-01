<?php

namespace App\Contracts\Cohorts;

use App\Models\Cohort;
use App\Models\Program;
use App\Models\User;

interface CreatesCohorts
{
    /**
     * @param  array<mixed>  $input
     */
    public function create(User $user, Program $program, array $input): Cohort;
}
