<?php

namespace App\Contracts\Cohorts;

use App\Exceptions\ConflictException;
use App\Models\Cohort;
use App\Models\User;
use Illuminate\Validation\ValidationException;

interface KeepsCohortPlaces
{
    /**
     * Keep a place for each of these members: for all of them, or for nobody.
     *
     * @param  array<mixed>  $input
     *
     * @throws ValidationException
     * @throws ConflictException
     */
    public function keep(User $user, Cohort $cohort, array $input): Cohort;

    /**
     * Take a kept place back. For a person without one, nothing changes.
     */
    public function takeBack(User $user, Cohort $cohort, string $userCuid): void;

    /**
     * Take a person out of the cohort. For a person who is not in it, nothing changes.
     */
    public function takeOut(User $user, Cohort $cohort, string $userCuid): void;
}
