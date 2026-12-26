<?php

namespace App\Support;

use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiProgramStepType;
use App\Models\ProgramStep;

/**
 * Items that a person marks as done, or takes back, together (#1864, #1865): the ids of the lessons, and the ids of the others
 * by the column of their mark: the result of a stage too. A whole course is no item: its lessons are.
 */
final readonly class DoableItems
{
    /**
     * @param  list<int>  $lessons  Pages of a course space
     * @param  array<string, list<int>>  $marks  By the column of `program_marks`, with one id at least
     */
    public function __construct(
        public array $lessons = [],
        public array $marks = [],
    ) {}

    /**
     * The items of these steps
     *
     * @param  list<ProgramStep>  $steps  As ProgramPaths gave them to the person
     * @param  list<int>  $lessons  Lessons beside them: the ones of the courses
     */
    public static function ofSteps(array $steps, array $lessons = []): self
    {
        $marks = [];
        foreach ($steps as $step) {
            $id = $step->targetId();
            if ($step->kind === KnowiiProgramStepKind::Link) {
                $marks['program_step_id'][] = $step->id;
            } elseif ($id !== null && $step->view?->type === KnowiiProgramStepType::Lesson) {
                $lessons[] = $id;
            } elseif ($id !== null && $step->view?->type !== KnowiiProgramStepType::Course) {
                $marks[(string) $step->kind->column()][] = $id;
            }
        }

        return new self(array_values(array_unique($lessons)), $marks);
    }

    /**
     * @return list<int>
     */
    public function of(string $column): array
    {
        return $this->marks[$column] ?? [];
    }

    /**
     * Whether the item of the step is one of them
     */
    public function hold(ProgramStep $step): bool
    {
        return $step->kind === KnowiiProgramStepKind::Link
            ? in_array($step->id, $this->of('program_step_id'), true)
            : in_array($step->targetId(), $step->view?->type === KnowiiProgramStepType::Lesson ? $this->lessons : $this->of((string) $step->kind->column()), true);
    }

    public function isEmpty(): bool
    {
        return $this->lessons === [] && $this->marks === [];
    }
}
