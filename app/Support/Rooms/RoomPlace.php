<?php

namespace App\Support\Rooms;

use Carbon\CarbonInterface;
use SensitiveParameter;

/**
 * What a person gets to go in a live room (#1931, ADR 0092): the public address of the media server and the signed place. It opens
 * the room for the length of MediaPlace::SECONDS, and goes to no log
 */
final readonly class RoomPlace
{
    public function __construct(
        public string $url,
        #[SensitiveParameter] public string $token,
        public CarbonInterface $expiresAt,
        /** The name of the place, for an answer about the recording (#1939). "": the instance has no recordings */
        public string $id = '',
    ) {}
}
