<?php

namespace App\Enums;

/**
 * Why a session of a live room ended (#1931, ADR 0092). WARNING: aligned with the check of `room_sessions.end_reason`
 */
enum KnowiiRoomEndReason: string
{
    /**
     * The host of the event ended it for everyone
     */
    case Host = 'host';

    /**
     * The owner or an admin ended it for everyone
     */
    case Team = 'team';

    /**
     * Nobody there could run it for some minutes
     */
    case NoHost = 'no_host';

    /**
     * Nobody was there for some minutes
     */
    case Empty = 'empty';

    /**
     * It lasted as long as a session can (`ROOMS_MAX_MINUTES`)
     */
    case TooLong = 'too_long';

    /**
     * The rooms are booked for another event
     */
    case Booked = 'booked';

    /**
     * The event is cancelled, is a draft again, or has no room any more
     */
    case Event = 'event';

    /**
     * The operator switched the rooms off
     */
    case Off = 'off';
}
