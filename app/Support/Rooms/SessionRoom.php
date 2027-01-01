<?php

namespace App\Support\Rooms;

use App\Models\RoomGroup;
use App\Models\RoomSession;

/** One of the rooms of a live session on the media server (ADR 0106): the one of the session itself, or the one of a small group */
final readonly class SessionRoom
{
    public function __construct(public RoomSession $session, public ?RoomGroup $group = null) {}

    public function name(): string
    {
        return ($this->group ?? $this->session)->room_name;
    }

    /** Its name in the cache. It stays when the room is made again */
    public function key(): string
    {
        return $this->session->cuid.($this->group === null ? '' : ':'.$this->group->cuid);
    }
}
