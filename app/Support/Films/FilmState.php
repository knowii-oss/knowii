<?php

namespace App\Support\Films;

use App\Enums\KnowiiFilmPhase;
use App\Enums\KnowiiFilmProblem;

/**
 * Where a film is, as the film maker says (#1939)
 */
final readonly class FilmState
{
    /**
     * @param  string  $order  The sum of the order that this is about, as the film maker counts it
     * @param  ?KnowiiFilmProblem  $problem  Only when it failed
     * @param  int  $lengthMs  0 while the film maker listens
     * @param  int  $bytes  This and the next ones: only when it is done
     * @param  int  $missingMs  The time in which something of the order is not in the film
     * @param  array<string, int>  $recordings  Where each recording begins in the film, in milliseconds
     */
    public function __construct(
        public KnowiiFilmPhase $phase,
        public string $order,
        public ?KnowiiFilmProblem $problem = null,
        public int $doneMs = 0,
        public int $lengthMs = 0,
        public int $bytes = 0,
        public int $missingMs = 0,
        public array $recordings = [],
    ) {}

    /**
     * The share that is done, in percent. The pictures are 94 of 100, and the sound and the joining come after them
     */
    public function progress(): int
    {
        return match (true) {
            $this->phase === KnowiiFilmPhase::Done => 100,
            $this->lengthMs === 0 => 0,
            default => min(94, intdiv(max(0, $this->doneMs) * 94, $this->lengthMs)),
        };
    }
}
