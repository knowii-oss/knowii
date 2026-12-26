<?php

namespace App\Contracts\Pages;

use App\Models\Community;
use App\Models\Page;
use App\Models\User;

interface TracksLessonProgress
{
    /**
     * Mark a lesson of a course space as done for the user (#1304). Idempotent: a lesson already done stays done.
     */
    public function complete(User $user, Page $page): void;

    /**
     * Mark a lesson as not done. Idempotent.
     */
    public function reopen(User $user, Page $page): void;

    /**
     * Take the own mark back on a lesson or a page of this community, also when it is closed for the person now. Nothing
     * happens for a cuid without a mark of this person, whatever it is (#1881, ADR 0086)
     */
    public function takeBack(User $user, Community $community, string $pageCuid): void;
}
