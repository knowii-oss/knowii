<?php

namespace App\Contracts\Rooms;

use App\Models\Event;
use App\Models\User;

interface ModeratesRooms
{
    /**
     * Turn off the microphone or the shared screen of a person in the live room (#1931, ADR 0092), or lower their hand (#1935): the
     * people who run the room and the moderators of the space. Nobody turns something of another person on.
     *
     * @param  array<mixed>  $input  `microphone`, `screen` or `hand`, each only false
     */
    public function turnOff(User $user, Event $event, string $personCuid, array $input): void;

    /**
     * Lower the hands of everybody in the room (#1935), also when none is up.
     *
     * @param  array<mixed>  $input  `until`: the time of the newest hand that the caller saw. A hand that came later stays up
     */
    public function lowerHands(User $user, Event $event, array $input): void;

    /**
     * Remove a person from the session, until it ends: a person with a lower role, never oneself. A host removes every person whose
     * role is member.
     */
    public function remove(User $user, Event $event, string $personCuid): void;
}
