<?php

namespace App\Contracts\Conversations;

use App\Models\Conversation;
use App\Models\User;

interface LeavesConversations
{
    /**
     * The participant leaves the group conversation: they no longer read it, and the others read that they left
     */
    public function leave(User $user, Conversation $conversation): void;
}
