<?php

namespace App\Actions\Rooms;

use App\Contracts\Rooms\JoinsRooms;
use App\Models\Event;
use App\Models\User;
use App\Support\Rooms\RoomPlace;
use App\Support\Rooms\RoomPlaces;

/**
 * A member goes in the live room of an event, and out of it (#1931, ADR 0093): EventPolicy::joinRoom, which RoomPlaces asks before
 * and after the signature. No log line says who came or went.
 */
class JoinRoom implements JoinsRooms
{
    final public function join(User $user, Event $event): RoomPlace
    {
        return RoomPlaces::give($user, $event);
    }

    final public function leave(User $user, Event $event): void
    {
        RoomPlaces::leave($user, $event);
    }
}
