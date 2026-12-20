<?php

namespace App\Contracts\Communities;

use App\Models\Community;
use App\Models\User;

interface UpdatesOnboarding
{
    /**
     * Replace the setting "New members" of the community: the access groups that every new member gets and the landing
     * space (#1398, ADR 0083).
     *
     * @param  array<mixed>  $input
     */
    public function update(User $user, Community $community, array $input): Community;
}
