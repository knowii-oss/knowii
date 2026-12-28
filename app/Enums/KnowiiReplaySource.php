<?php

namespace App\Enums;

/**
 * Where the replay of an event comes from (#1936, ADR 0096)
 * WARNING: aligned with eventReplaySchema (event.schema.ts) and with a check of the table `replays`
 */
enum KnowiiReplaySource: string
{
    // The recording of a room
    case Recording = 'recording';
    // A video that a person of the team sent
    case File = 'file';
    // An address of another place: never opened by the server
    case Link = 'link';
}
