<?php

namespace App\Support;

use App\Models\Comment;
use App\Models\Page;
use App\Models\Space;

/**
 * A thread of the list of the lesson comments for the team (LessonQuestions), with what the list says about it
 */
final readonly class LessonQuestion
{
    /**
     * @param  Comment  $comment  The first comment of the thread
     * @param  Comment|null  $lastWords  The last reply of the thread, when it is by the person who started it
     */
    public function __construct(
        public Comment $comment,
        public Page $page,
        public Space $space,
        public int $repliesCount,
        public ?Comment $lastWords,
        public bool $isAnsweredByTheTeam,
        public bool $isSettled,
        public bool $isWaiting,
        public bool $canReply,
    ) {}
}
