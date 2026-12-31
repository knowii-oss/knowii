<?php

namespace App\Support\Rooms;

use Carbon\CarbonImmutable;

/**
 * What one person said about being recorded, for the place that they have now (#1939). RoomAnswers keeps it
 */
final readonly class RoomAnswer
{
    /**
     * @param  string  $place  The name of the place (MediaPlace): the answer counts for no other one
     * @param  int  $number  Which answer of this place it is, as the page counts them
     * @param  bool|null  $isYes  Null: they did not answer
     * @param  string  $notice  The version of the notice that they read. "" without a yes
     * @param  CarbonImmutable|null  $agreedAt  When they said yes
     * @param  RecordedScreen|null  $screen  The shared screen that may be stored
     * @param  array<string, int>  $before  The highest number of each place before this one: the first device can go on when the second
     *                                      one never came in
     * @param  self|null  $kept  The yes of the place that they are in the room with, while this one with a yes too is not used
     * @param  bool  $isByTeam  The people who run the event took them out (#1941). Only a yes of the person ends it: a page also says no by itself
     */
    public function __construct(
        public string $place,
        public int $number = 0,
        public ?bool $isYes = null,
        public string $notice = '',
        public ?CarbonImmutable $agreedAt = null,
        public ?RecordedScreen $screen = null,
        public array $before = [],
        public ?self $kept = null,
        public bool $isByTeam = false,
    ) {}

    /**
     * The answer that counts for this place. Null: none does
     */
    public function for(string $place): ?self
    {
        return $this->place === $place ? $this : ($this->kept?->place === $place ? $this->kept : null);
    }

    /**
     * Everything that is not a yes to the notice of today is a no
     */
    public function mayBeRecorded(): bool
    {
        return $this->isYes === true && $this->agreedAt !== null && $this->notice === RecordingNotice::version();
    }

    /**
     * Whether the page can say this yes once more by itself: it counts, or our server took it back because the recorder did not get it
     * (RoomAnswers::takeBack), and the person said nothing since
     */
    public function mayBeRepeated(): bool
    {
        return $this->mayBeRecorded() || ($this->isYes === null && $this->number > 0);
    }

    /**
     * What the person reads about themselves: a yes to other words asks again
     */
    public function said(): ?bool
    {
        return $this->isYes === true && ! $this->mayBeRecorded() ? null : $this->isYes;
    }
}
