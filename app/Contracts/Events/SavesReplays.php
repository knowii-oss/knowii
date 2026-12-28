<?php

namespace App\Contracts\Events;

use App\Exceptions\ConflictException;
use App\Models\Event;
use App\Models\User;

interface SavesReplays
{
    /**
     * Save the replay of an event (#1936, ADR 0096): `url`, `published`, both, or `state` with "none" alone. Only the people
     * who run the event and can see it.
     *
     * @param  array<mixed>  $input  With `expected_version`: the version that the person saw
     *
     * @throws ConflictException When the replay is another one now
     */
    public function save(User $user, Event $event, array $input): Event;
}
