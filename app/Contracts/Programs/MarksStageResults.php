<?php

namespace App\Contracts\Programs;

use App\Models\Program;
use App\Models\User;

interface MarksStageResults
{
    /**
     * "I have the result" of a stage of a started program (#1865). Idempotent: a second mark keeps the first date.
     */
    public function mark(User $user, Program $program, string $stageCuid): void;

    /**
     * Take the mark back. It is the person's own: it works without a start. Idempotent.
     */
    public function unmark(User $user, Program $program, string $stageCuid): void;
}
