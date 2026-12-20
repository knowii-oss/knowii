<?php

namespace App\Contracts\Spaces;

use App\Models\Space;
use App\Models\SpaceLockScreen;
use App\Models\User;

interface UpdatesSpaceLockScreens
{
    /**
     * Replaces the lock screen of a space and its switch "show locked" in one write (#1421, ADR 0082).
     *
     * @param  array<mixed>  $input
     */
    public function update(User $user, Space $space, array $input): SpaceLockScreen;
}
