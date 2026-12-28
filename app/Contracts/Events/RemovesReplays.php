<?php

namespace App\Contracts\Events;

use App\Models\Event;
use App\Models\User;

interface RemovesReplays
{
    /**
     * Remove the replay of an event, or take "there is no replay" back (#1936). Only the people who run the event and can see
     * it. Nothing happens when there is nothing to remove.
     */
    public function remove(User $user, Event $event): Event;
}
