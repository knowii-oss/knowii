<?php

namespace App\Contracts\Communities;

use App\Exceptions\ConflictException;
use App\Models\Community;
use App\Models\User;

interface UpdatesOnboarding
{
    /**
     * Replace the setting "New members" of the community: the access groups that every new member gets and the landing
     * space (#1398, ADR 0083). With `expected`, only when the stored setting is still that one.
     *
     * @param  array<mixed>  $input
     *
     * @throws ConflictException When the stored setting is not the `expected` one
     */
    public function update(User $user, Community $community, array $input): Community;
}
