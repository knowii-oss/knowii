<?php

namespace App\Support\Rooms;

use App\Enums\KnowiiRoomEndReason;
use Carbon\CarbonImmutable;

/**
 * When an open session closes by itself, and why (#1932): the rooms are booked for another event, or it lasted as long as it can
 */
final readonly class RoomClosing
{
    /**
     * The people in the room read it this long before: a slot of another event, and the longest session
     */
    public const int BOOKED_WARNING_MINUTES = 15;

    public const int TOO_LONG_WARNING_MINUTES = 10;

    /**
     * @param  KnowiiRoomEndReason::Booked|KnowiiRoomEndReason::TooLong  $reason
     */
    public function __construct(public CarbonImmutable $at, public KnowiiRoomEndReason $reason) {}

    public function isNow(): bool
    {
        return ! $this->at->isFuture();
    }

    /**
     * Before this, nobody reads that the rooms are booked later
     */
    public function isAnnounced(): bool
    {
        $minutes = $this->reason === KnowiiRoomEndReason::Booked ? self::BOOKED_WARNING_MINUTES : self::TOO_LONG_WARNING_MINUTES;

        return $this->at->subMinutes($minutes)->lte(CarbonImmutable::now());
    }
}
