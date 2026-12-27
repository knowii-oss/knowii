<?php

namespace App\Contracts\AccessGroups;

use App\Models\AccessGroupGrant;
use App\Models\User;

interface ChangesAccessEnds
{
    /**
     * Give a reason for access that a person of the community gave another end, or none (`ends_at` null)
     *
     * @param  array<mixed>  $input
     */
    public function change(User $user, AccessGroupGrant $grant, array $input): void;
}
