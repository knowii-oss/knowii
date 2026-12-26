<?php

namespace App\Contracts\Programs;

use App\Exceptions\ProgressQueryException;
use App\Models\Program;
use App\Models\ProgramStep;
use App\Models\User;

interface FollowsPrograms
{
    /**
     * Start the program (#1864). Idempotent: a second start keeps the date of the first one.
     */
    public function start(User $user, Program $program): void;

    /**
     * Leave the program. What the person marked stays; with `$forget`, the marks on its items go too, and the lessons stay.
     * Idempotent.
     */
    public function leave(User $user, Program $program, bool $forget): void;

    /**
     * The step that "Continue" opens now, or null: the person did not start the program, or nothing is left that they can
     * open. With `$opens`, it becomes the step that the person opened last.
     */
    public function next(User $user, Program $program, bool $opens): ?ProgramStep;

    /**
     * The person opened the page of this step (#1866): it becomes the step that they opened last. Nothing is written when the
     * person left the program or the community meanwhile, when the program is a draft again, or when the step left it.
     *
     * @param  int  $stepId  The id of a step of the program
     * @param  int|null  $lessonId  The id of the lesson of this page, when the step is a whole course (#1865)
     *
     * @throws ProgressQueryException A failure says nothing of the person, of the program or of the step
     */
    public function visited(User $user, Program $program, int $stepId, ?int $lessonId = null): void;
}
