<?php

namespace App\Contracts\Programs;

use App\Models\Program;
use App\Models\User;

interface ArchivesPrograms
{
    /**
     * Nobody new can start the program, and the people who started it go on (#1868). Idempotent: an archived program stays as it is.
     * PublishesPrograms brings it back
     */
    public function archive(User $user, Program $program): Program;
}
