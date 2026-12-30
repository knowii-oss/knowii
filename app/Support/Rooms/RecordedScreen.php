<?php

namespace App\Support\Rooms;

/**
 * One shared screen that may be stored, in one recording (#1939, ADR 0101). The page names it after it closed the pictures of the others.
 * The next screen has other tracks, and the next recording another name, so this word never counts for them
 */
final readonly class RecordedScreen
{
    /**
     * @param  string  $track  The track of the picture on the media server
     * @param  string|null  $sound  The track of the sound of a shared tab
     */
    public function __construct(public string $recording, public string $track, public ?string $sound = null) {}

    /**
     * @return list<string>
     */
    public function tracks(): array
    {
        return $this->sound === null ? [$this->track] : [$this->track, $this->sound];
    }
}
