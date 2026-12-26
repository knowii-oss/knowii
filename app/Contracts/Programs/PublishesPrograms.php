<?php

namespace App\Contracts\Programs;

use App\Models\Program;
use App\Models\User;

interface PublishesPrograms
{
    /**
     * @param  array<mixed>  $input
     */
    public function publish(User $user, Program $program, array $input = []): Program;
}
