<?php

namespace App\Contracts\Rooms;

use App\Models\Event;
use App\Models\RoomSession;
use App\Models\User;

interface RunsRooms
{
    /**
     * Open the live room of an event (#1931, ADR 0092), from an hour before its start until two hours after its end: the people who
     * change the event. An open session is the answer, and nothing changes.
     *
     * @return array{RoomSession, bool} The session, and whether it is new
     */
    public function open(User $user, Event $event): array;

    /**
     * End the open session for everyone, when there is one. The same people.
     */
    public function end(User $user, Event $event): void;
}
