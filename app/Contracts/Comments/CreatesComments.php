<?php

namespace App\Contracts\Comments;

use App\Models\Comment;
use App\Models\User;
use App\Support\TextKey;

interface CreatesComments
{
    /**
     * @param  array<mixed>  $input
     */
    public function create(User $user, HoldsComments $subject, array $input, ?TextKey $key = null): Comment;
}
