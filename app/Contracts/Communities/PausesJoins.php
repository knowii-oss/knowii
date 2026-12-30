<?php

namespace App\Contracts\Communities;

use App\Models\Community;
use App\Models\User;

interface PausesJoins
{
    /**
     * Nobody new can join the community by themselves for some days, from now (#1910)
     */
    public function pause(User $user, Community $community): Community;

    /**
     * End the pause before its end
     */
    public function end(User $user, Community $community): Community;
}
