<?php

namespace App\Contracts\Events;

use App\Exceptions\ConflictException;
use App\Models\Event;
use App\Models\User;

interface RemovesReplays
{
    /**
     * Remove the replay of an event, or take "there is no replay" back (#1936). Only the people who run the event and can see
     * it. Nothing happens when there is nothing to remove.
     *
     * @param  array<mixed>  $input  `expected_version`: the version that the person saw
     *
     * @throws ConflictException When the replay is another one now
     */
    public function remove(User $user, Event $event, array $input = []): Event;
}
