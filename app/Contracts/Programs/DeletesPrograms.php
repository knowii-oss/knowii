<?php

namespace App\Contracts\Programs;

use App\Models\Program;
use App\Models\User;

interface DeletesPrograms
{
    public function delete(User $user, Program $program): void;
}
