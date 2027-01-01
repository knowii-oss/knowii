<?php

namespace App\Contracts\Chat;

use App\Models\ChatMessage;
use App\Models\Event;
use App\Models\Space;
use App\Models\User;
use App\Support\TextKey;

interface CreatesChatMessages
{
    /**
     * Write a message in a chat space or in the open session of an event (#1935), or a reply in a thread (#1185).
     *
     * @param  array<mixed>  $input
     */
    public function create(User $user, Space|Event $place, array $input, ?TextKey $key = null): ChatMessage;
}
