<?php

namespace App\Enums;

/**
 * Where a recording is (#1938). The values are the words of the recorder
 */
enum KnowiiRecorderPhase: string
{
    /**
     * In the room, and nothing is stored
     */
    case Ready = 'ready';
    case Recording = 'recording';
    case Stopped = 'stopped';
}
