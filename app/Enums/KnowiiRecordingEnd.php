<?php

namespace App\Enums;

/**
 * Why a recording of a live room stopped (#1939). WARNING: aligned with the check of `recordings.stop_reason` and with eventRoomSchema
 * (event-room.schema.ts)
 */
enum KnowiiRecordingEnd: string
{
    /**
     * Somebody who runs the room pressed "Stop recording"
     */
    case Asked = 'asked';

    case Session = 'session';

    /**
     * Nobody there could run the room for a minute
     */
    case NoHost = 'no_host';

    /**
     * The server has too little space
     */
    case Disk = 'disk';

    case TooLong = 'too_long';

    /**
     * The recorder lost the room, or the room was made again
     */
    case Connection = 'connection';

    /**
     * The recorder stopped by itself, or started again
     */
    case Recorder = 'recorder';

    case NotStarted = 'not_started';

    /**
     * The recorder did not answer when somebody took their yes back, so our server took it out of the room
     */
    case Answer = 'answer';

    /**
     * The operator switched the recordings off
     */
    case Off = 'off';

    /**
     * Small groups opened (#2048): nothing of them is recorded
     */
    case Groups = 'groups';

    public static function of(?KnowiiRecorderEnd $end): self
    {
        return match ($end) {
            KnowiiRecorderEnd::Asked => self::Asked,
            KnowiiRecorderEnd::DiskFull => self::Disk,
            KnowiiRecorderEnd::TooLong => self::TooLong,
            KnowiiRecorderEnd::RoomEnded, KnowiiRecorderEnd::Connection => self::Connection,
            default => self::Recorder,
        };
    }
}
