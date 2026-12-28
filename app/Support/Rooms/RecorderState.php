<?php

namespace App\Support\Rooms;

use App\Enums\KnowiiRecorderEnd;
use App\Enums\KnowiiRecorderPhase;

/**
 * What the recorder says about one recording (#1938). It names nobody
 */
final readonly class RecorderState
{
    /**
     * @param  KnowiiRecorderEnd|null  $end  Why it stopped. Null while it did not
     * @param  int  $storedMs  How long it stores, or stored
     * @param  int  $people  How many people are stored now
     * @param  bool  $hadPeopleLeftOut  Somebody who is not in the recording had the microphone on
     * @param  bool  $isMediaServerAway  The recorder has no connection to the room, so it stores nobody. It tries for 30 seconds, then it stops
     */
    public function __construct(
        public KnowiiRecorderPhase $phase,
        public ?KnowiiRecorderEnd $end,
        public int $storedMs,
        public int $bytes,
        public int $freeBytes,
        public int $people,
        public bool $hadPeopleLeftOut,
        public bool $isMediaServerAway,
    ) {}
}
