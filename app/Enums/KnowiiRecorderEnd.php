<?php

namespace App\Enums;

/**
 * Why a recording stopped (#1938). The values are the words of the recorder
 */
enum KnowiiRecorderEnd: string
{
    case Asked = 'asked';
    case RoomEnded = 'room_ended';
    /**
     * The media server was away for more than 30 seconds
     */
    case Connection = 'connection';
    /**
     * Less was free on the disk than MEDIA_MIN_FREE_GB
     */
    case DiskFull = 'disk';
    /**
     * A file could not be written
     */
    case WriteFailed = 'write';
    case TooLong = 'too_long';
    /**
     * The application did not ask for four minutes
     */
    case NotAsked = 'not_asked';
    /**
     * The recorder itself was stopped, for example by an update
     */
    case Shutdown = 'shutdown';
    /**
     * A word of a newer recorder
     */
    case Other = 'other';
}
