<?php

namespace App\Enums;

/**
 * Where a recording of a live room is (#1939). WARNING: aligned with the check of `recordings.state`, and the first three with
 * eventRoomSchema (event-room.schema.ts)
 */
enum KnowiiRecordingState: string
{
    /**
     * The countdown: nothing is stored
     */
    case Starting = 'starting';

    case Running = 'running';

    /**
     * It has to stop, and the recorder has not said yet that it did. The mark stays
     */
    case Stopping = 'stopping';

    case Stopped = 'stopped';

    /**
     * The recorder does not know it any more: it was stopped by force. Its files are there, up to about the last two seconds
     */
    case Lost = 'lost';

    /**
     * It never began
     */
    case Failed = 'failed';
}
