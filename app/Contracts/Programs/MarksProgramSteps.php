<?php

namespace App\Contracts\Programs;

use App\Models\Program;
use App\Models\User;

interface MarksProgramSteps
{
    /**
     * Mark a step of a started program as done (#1864). Idempotent: a step that is done already keeps its date.
     */
    public function mark(User $user, Program $program, string $stepCuid): void;

    /**
     * Take the mark back. It is the person's own: it works without a start, and when the step is closed. Idempotent.
     */
    public function unmark(User $user, Program $program, string $stepCuid): void;

    /**
     * "I know this already": mark every required step of the stage that is open and that the person can do now, and every
     * lesson of its courses. An event that did not start stays.
     *
     * @return array{steps: list<string>, lessons: list<string>} The cuids of the steps, and of the lessons of the courses among them, that this call marked
     */
    public function markStage(User $user, Program $program, string $stageCuid): array;

    /**
     * Take back these steps of the stage. Of a course, these lessons only.
     *
     * @param  array<mixed>  $input  `steps` and `lessons`: the cuids that `markStage` gave
     */
    public function unmarkStage(User $user, Program $program, string $stageCuid, array $input): void;
}
