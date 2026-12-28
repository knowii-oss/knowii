<?php

namespace App\Support\Rooms;

/**
 * What the recorder says about itself (#1938)
 */
final readonly class RecorderHealth
{
    /**
     * @param  string  $diskMark  The content of a small file in the volume: the application reads the same one when both share it
     */
    public function __construct(
        public string $version,
        public int $listVersion,
        public int $freeBytes,
        public int $running,
        public string $diskMark,
    ) {}
}
