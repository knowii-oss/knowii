<?php

namespace App\Contracts\Chat;

use App\Models\Space;
use App\Models\User;

interface MarksChatAsRead
{
    /**
     * Remember the last message that the member read in a chat space (#1185), or the last reply that they read in a thread of it.
     *
     * @param  array<mixed>  $input  message_cuid
     */
    public function markAsRead(User $user, Space $space, array $input): void;
}
