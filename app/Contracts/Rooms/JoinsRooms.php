<?php

namespace App\Contracts\Rooms;

use App\Models\Event;
use App\Models\User;
use App\Support\Rooms\RoomPlace;

interface JoinsRooms
{
    /**
     * Give the member a place in the open session of the live room (#1931, ADR 0093): the members who read the meeting address of
     * the event, and whom the team did not remove from the session.
     *
     * @param  array<mixed>  $input  `device`: a word of the device, to know it again. `again`: it comes back by itself after a lost
     *                               connection, and never in place of another device (#1934)
     */
    public function join(User $user, Event $event, array $input): RoomPlace;

    /**
     * Change what the member may send in the room beside the microphone (#1933, #1934), the camera or the shared screen, or raise and lower
     * their hand (#1935). One of them at a time.
     *
     * @param  array<mixed>  $input  `camera`, `screen` or `hand`: true or false. `instead_of`: the cuid of the person whose shared screen ends for it
     */
    public function change(User $user, Event $event, array $input): void;

    /**
     * Take the member out of the room, on their own word. They can join again.
     *
     * @param  array<mixed>  $input  `device`: the device that leaves. Nothing changes when the member went on with another one
     */
    public function leave(User $user, Event $event, array $input): void;

    /**
     * Give a place back that the member did not use. Somebody who is in the room, on any device, stays there, and a newer place stays.
     *
     * @param  array<mixed>  $input  `expires_at`: the one that came with the place
     */
    public function giveBack(User $user, Event $event, array $input): void;
}
