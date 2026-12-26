<?php

namespace App\Contracts\Programs;

use App\Models\Program;
use App\Models\User;

interface UnpublishesPrograms
{
    public function unpublish(User $user, Program $program): Program;
}
