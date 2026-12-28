<?php

namespace App\Support\Rooms;

use App\Enums\KnowiiMediaSource;

/**
 * One stream of one person in a room
 */
final readonly class MediaTrack
{
    public function __construct(public string $id, public KnowiiMediaSource $source, public bool $isMuted) {}
}
