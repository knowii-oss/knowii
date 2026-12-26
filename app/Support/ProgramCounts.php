<?php

namespace App\Support;

use App\Models\Program;
use App\Models\ProgramStep;

/**
 * The numbers of a program (#1862): the one place that makes them, so a card and the page of a program always say the same.
 *
 * Only required steps count, a closed one too: the total of a program does not depend on what a person can open. A step that
 * lost its target does not count.
 */
final readonly class ProgramCounts
{
    public function __construct(
        public int $stages,
        // The required steps
        public int $steps,
        // The time of the required steps. Null when one of them has no time: the program then gives no total
        public ?int $minutes,
        // The required steps that are closed for the reader. Null without the path: a list does not know it
        public ?int $closed = null,
    ) {}

    /**
     * Whether the step counts in the numbers of its program, and for its completion
     */
    public static function countsStep(ProgramStep $step): bool
    {
        return $step->required && ! $step->hasLostItsTarget() && $step->view?->isGone !== true;
    }

    /**
     * The numbers of a program whose path ProgramPaths::load gave to a reader
     */
    public static function ofPath(Program $program): self
    {
        $steps = 0;
        $minutes = 0;
        $closed = 0;
        $withoutTime = false;
        foreach ($program->stages as $stage) {
            foreach ($stage->steps as $step) {
                if (! self::countsStep($step)) {
                    continue;
                }
                $steps++;
                $minutes += $step->minutes ?? 0;
                $withoutTime = $withoutTime || $step->minutes === null;
                if ($step->view?->isOpen !== true) {
                    $closed++;
                }
            }
        }

        return new self($program->stages->count(), $steps, $steps === 0 || $withoutTime ? null : $minutes, $closed);
    }

    /**
     * @return array{stages: int, steps: int, minutes: int|null, closed?: int}
     */
    public function toArray(): array
    {
        return ['stages' => $this->stages, 'steps' => $this->steps, 'minutes' => $this->minutes, ...($this->closed === null ? [] : ['closed' => $this->closed])];
    }
}
