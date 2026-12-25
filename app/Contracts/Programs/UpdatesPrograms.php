<?php

namespace App\Contracts\Programs;

use App\Models\Program;
use App\Models\User;

interface UpdatesPrograms
{
    /**
     * @param  array<mixed>  $input
     */
    public function update(User $user, Program $program, array $input): Program;
}
