<?php

namespace App\Enums;

/**
 * What happens with the replays that show a person who deletes their account (#1941, ADR 0104, point 10). Both are for good: nobody can take
 * them out later. So there is no default: without an answer nothing is deleted.
 *
 * WARNING: aligned with ReplaysOfAccount (jetstream-inertia.intf.ts)
 */
enum KnowiiReplaysOfAccount: string
{
    /**
     * The replays are made again without them. One that cannot be made again is deleted
     */
    case TakeOut = 'take_out';
    /**
     * Their voice, their picture and their name stay
     */
    case Leave = 'leave';
}
