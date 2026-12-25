<?php

namespace App\Contracts\Programs;

use App\Models\Community;
use App\Models\Program;
use App\Models\User;

interface CreatesPrograms
{
    /**
     * @param  array<mixed>  $input
     */
    public function create(User $user, Community $community, array $input): Program;
}
