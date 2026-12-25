<?php

namespace App\Contracts\Programs;

use App\Models\Program;
use App\Models\User;

interface PublishesPrograms
{
    public function publish(User $user, Program $program): Program;
}
