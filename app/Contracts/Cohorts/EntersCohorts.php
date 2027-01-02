<?php

namespace App\Contracts\Cohorts;

use App\Exceptions\ConflictException;
use App\Models\Cohort;
use App\Models\User;
use Illuminate\Validation\ValidationException;

interface EntersCohorts
{
    /**
     * Yes, I take my place. A second yes changes nothing.
     *
     * @param  array<mixed>  $input
     *
     * @throws ValidationException
     * @throws ConflictException The state, the places or the door refuse it, or the notice is not the one of now
     */
    public function enter(User $user, Cohort $cohort, array $input): Cohort;

    /**
     * Leave the cohort. The program of the person goes on. For a person who is not in it, nothing changes.
     */
    public function leave(User $user, Cohort $cohort): void;

    /**
     * "No, thank you" to a kept place. Without one, nothing changes.
     */
    public function decline(User $user, Cohort $cohort): void;
}
