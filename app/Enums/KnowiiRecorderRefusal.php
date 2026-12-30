<?php

namespace App\Enums;

/**
 * Why the recorder did not do what the application asked (#1938). The values are its words
 */
enum KnowiiRecorderRefusal: string
{
    /**
     * A recording with this name ran already, and no file is ever written over
     */
    case Ended = 'ended';
    /**
     * It does not know the recording
     */
    case Unknown = 'unknown';
    /**
     * The media server refuses the place, or the room is not there
     */
    case Refused = 'refused';
    /**
     * The media server does not answer the recorder
     */
    case Unreachable = 'unreachable';
    /**
     * As many recordings run as may
     */
    case Busy = 'busy';
    /**
     * The disk of the server is too full
     */
    case Space = 'space';
    /**
     * A list of the people with a higher number counts already
     */
    case Newer = 'newer';
    /**
     * This number belongs to another list of the people
     */
    case Number = 'number';
    /**
     * It does not have the list yet that the recording begins with
     */
    case List = 'list';
    /**
     * A value that it does not accept, or a word of a newer recorder
     */
    case Other = 'other';

    /**
     * Whether the same call can work later, without a change in it
     */
    public function canPass(): bool
    {
        return in_array($this, [self::Unreachable, self::Busy, self::Space, self::List], true);
    }
}
