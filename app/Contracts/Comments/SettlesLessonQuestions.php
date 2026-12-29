<?php

namespace App\Contracts\Comments;

use App\Models\Community;
use App\Models\User;
use App\Support\LessonQuestion;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

interface SettlesLessonQuestions
{
    /**
     * Say that a thread of the list of the lesson comments needs no answer (#1440), or take that back
     *
     * @param  string  $comment  The cuid of the first comment of the thread
     * @param  array<mixed>  $input  The last comment of the thread that the person read. A later one waits again
     *
     * @throws AuthorizationException for a person who manages the pages of no space
     * @throws ModelNotFoundException for a thread that their list does not hold
     * @throws ValidationException
     */
    public function set(User $user, Community $community, string $comment, bool $isSettled, array $input = []): LessonQuestion;
}
