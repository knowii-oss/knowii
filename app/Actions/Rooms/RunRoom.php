<?php

namespace App\Actions\Rooms;

use App\Contracts\Rooms\RunsRooms;
use App\Enums\KnowiiRoomEndReason;
use App\Models\Event;
use App\Models\User;
use App\Support\Rooms\RoomRights;
use App\Support\Rooms\RoomSessions;

/**
 * Open the live room of an event and end it for everyone (#1931, ADR 0092): EventPolicy::runRoom. The rows and the media server are
 * in RoomSessions.
 */
class RunRoom implements RunsRooms
{
    final public function open(User $user, Event $event): array
    {
        RoomRights::assertRuns($user, $event);

        return RoomSessions::open($user, $event);
    }

    final public function end(User $user, Event $event): void
    {
        RoomRights::assertRuns($user, $event);
        RoomSessions::endOf($event, $event->host_id === $user->id ? KnowiiRoomEndReason::Host : KnowiiRoomEndReason::Team);
    }
}
