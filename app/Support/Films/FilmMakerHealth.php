<?php

namespace App\Support\Films;

/**
 * What the film maker says about itself (#1939)
 */
final readonly class FilmMakerHealth
{
    /**
     * @param  string  $busy  The film that it makes, or empty
     * @param  string  $filmsMark  The content of a small file in the volume of the films: the application reads the same one when both share it
     * @param  string  $recordingsMark  The same for the volume of the recordings
     */
    public function __construct(
        public string $version,
        public int $orderVersion,
        public int $freeBytes,
        public string $busy,
        public string $filmsMark,
        public string $recordingsMark,
    ) {}
}
