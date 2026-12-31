<?php

namespace App\Support\Rooms;

use App\Enums\KnowiiMediaSource;

/**
 * One file of a recording (#1938): what one microphone, camera or screen sent, from one moment to another. The times are in
 * milliseconds since the recording began
 */
final readonly class RecordingPart
{
    /**
     * @param  string  $track  The parts of one track follow each other: a new size of the picture begins a new file
     * @param  int|null  $width  Of the picture. Null for a sound
     * @param  bool  $isClosed  False: the recorder did not close it, and it ends at the last moment that was safe on the disk
     * @param  int  $list  The number of the list of our server that allowed the track (ADR 0101). 0: the recorder names none
     */
    public function __construct(
        public string $file,
        public string $track,
        public string $person,
        public KnowiiMediaSource $source,
        public string $codec,
        public ?int $width,
        public ?int $height,
        public int $fromMs,
        public int $toMs,
        public int $bytes,
        public bool $isClosed,
        public int $list = 0,
    ) {}

    /**
     * The same file with an earlier end
     */
    public function until(int $toMs): self
    {
        return clone($this, ['toMs' => min($this->toMs, $toMs)]);
    }
}
