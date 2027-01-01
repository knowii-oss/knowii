<?php

namespace App\Contracts\Events;

use App\Models\Event;
use App\Models\User;

/** A newer replay of an event (#1941), for the people who run it. Each one takes `expected_version`, which is Event::nextReplayVersion() */
interface MakesNextReplays
{
    /** @param  array<mixed>  $input */
    public function make(User $user, Event $event, array $input = []): Event;

    /** @param  array<mixed>  $input  Also `published`, which is true: it takes the place of the replay of now */
    public function publish(User $user, Event $event, array $input): Event;

    /** @param  array<mixed>  $input */
    public function drop(User $user, Event $event, array $input = []): Event;
}
