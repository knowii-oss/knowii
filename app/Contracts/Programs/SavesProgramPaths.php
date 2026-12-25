<?php

namespace App\Contracts\Programs;

use App\Models\Program;
use App\Models\User;

interface SavesProgramPaths
{
    /**
     * @param  array<mixed>  $input
     */
    public function save(User $user, Program $program, array $input): Program;
}
