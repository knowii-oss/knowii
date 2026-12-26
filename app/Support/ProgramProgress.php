<?php

namespace App\Support;

use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiProgramStepType;
use App\Models\LessonProgress;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramMark;
use App\Models\ProgramStep;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * What one person did in a program (#1864, design 4). It is always the progress of the reader of the answer: nothing here
 * takes another account. ProgramPaths loads it with each path.
 */
final readonly class ProgramProgress
{
    private function __construct(
        // Null: the person did not start the program
        public ?Carbon $startedAt = null,
        public ?Carbon $completedAt = null,
        // The steps that count and that the person did, also before the start. Null without the path, as the next two
        public ?int $done = null,
        // The step that "Continue" opens. Null: nothing is left that the person can open
        public ?ProgramStep $next = null,
        // The steps that count and that are left to do since the day of completion
        public ?int $newSteps = null,
    ) {}

    /**
     * Puts on each program and on its steps what this person did. ProgramPaths gave the path to the same person before
     *
     * @param  Collection<int, Program>  $programs
     */
    public static function load(User $reader, Collection $programs): void
    {
        $enrolments = self::enrolmentsOf($reader, $programs);
        $done = self::doneSteps($reader, $programs);
        $gate = Gate::forUser($reader);

        foreach ($programs as $program) {
            $enrolment = $enrolments->get($program->id);
            foreach (self::stepsOf($program) as $step) {
                $step->isDone = isset($done[$step->id]);
                $step->isNew = $enrolment !== null && ! $step->isDone && $step->created_at->greaterThan($enrolment->started_at);
            }
            $counting = array_filter(self::stepsOf($program), ProgramCounts::countsStep(...));
            $left = array_filter($counting, static fn (ProgramStep $step): bool => ! $step->isDone);
            $completedAt = $enrolment?->completed_at;

            $program->canStart = $gate->allows('start', $program);
            $program->progress = new self(
                $enrolment?->started_at,
                $completedAt,
                count($counting) - count($left),
                $left === [] ? null : self::nextStep($program, $enrolment?->last_step_id),
                // A step that the person took back is left too, and it is not new
                $completedAt === null ? 0 : count(array_filter($left, static fn (ProgramStep $step): bool => $step->created_at->greaterThan($completedAt))),
            );
        }
    }

    /**
     * For a list, which has no steps: whether the person started and completed each program. One query
     *
     * @param  Collection<int, Program>  $programs
     */
    public static function dates(User $reader, Collection $programs): void
    {
        $enrolments = self::enrolmentsOf($reader, $programs);
        foreach ($programs as $program) {
            $enrolment = $enrolments->get($program->id);
            $program->progress = new self($enrolment?->started_at, $enrolment?->completed_at);
        }
    }

    public function isComplete(Program $program): bool
    {
        return $this->done !== null && $this->done > 0 && $this->done === $program->counts?->steps;
    }

    /**
     * @return array{started_at: Carbon|null, completed_at: Carbon|null, done?: int, next_step?: string|null, new_steps?: int|null}
     */
    public function toArray(): array
    {
        return [
            'started_at' => $this->startedAt,
            'completed_at' => $this->completedAt,
            ...($this->done === null ? [] : ['done' => $this->done, 'next_step' => $this->next?->cuid, 'new_steps' => $this->newSteps]),
        ];
    }

    /**
     * "Continue" (design 4.3): the step that the person opened last, optional or not, while it is open and not done. Else the
     * first required step that is open and not done: in the stage of that step, then in the later stages, then in the earlier
     * ones
     */
    private static function nextStep(Program $program, ?int $lastStepId): ?ProgramStep
    {
        $canDo = static fn (ProgramStep $step): bool => $step->view?->isOpen === true && $step->isDone !== true;
        $stages = array_values($program->stages->all());
        $from = 0;
        foreach ($stages as $index => $stage) {
            $last = $stage->steps->firstWhere('id', $lastStepId);
            if ($last !== null) {
                if ($canDo($last)) {
                    return $last;
                }
                $from = $index;
            }
        }

        foreach ([...array_slice($stages, $from), ...array_slice($stages, 0, $from)] as $stage) {
            $step = $stage->steps->first(static fn (ProgramStep $step): bool => $step->required && $canDo($step));
            if ($step !== null) {
                return $step;
            }
        }

        return null;
    }

    /**
     * The ids of the steps whose item this person did, as keys. A closed step too: it is their own data
     *
     * @param  Collection<int, Program>  $programs
     * @return array<int, true>
     */
    private static function doneSteps(User $reader, Collection $programs): array
    {
        $lessons = [];
        $pages = [];
        $links = [];
        foreach ($programs as $program) {
            foreach (self::stepsOf($program) as $step) {
                if ($step->kind === KnowiiProgramStepKind::Link) {
                    $links[] = $step->id;
                } elseif ($step->page_id !== null) {
                    $step->view?->type === KnowiiProgramStepType::Lesson ? $lessons[] = $step->page_id : $pages[] = $step->page_id;
                }
            }
        }

        $done = [];
        $donePages = $lessons === [] ? [] : LessonProgress::query()->where('user_id', $reader->id)->whereIn('page_id', $lessons)->pluck('page_id')->flip()->all();
        if ($pages !== [] || $links !== []) {
            $marks = ProgramMark::query()->where('user_id', $reader->id)
                ->where(static fn ($mark) => $mark->whereIn('page_id', $pages)->orWhereIn('program_step_id', $links))->get(['page_id', 'program_step_id']);
            foreach ($marks as $mark) {
                if ($mark->program_step_id !== null) {
                    $done[$mark->program_step_id] = true;
                } elseif ($mark->page_id !== null) {
                    $donePages[$mark->page_id] = true;
                }
            }
        }
        foreach ($programs as $program) {
            foreach (self::stepsOf($program) as $step) {
                if ($step->page_id !== null && isset($donePages[$step->page_id])) {
                    $done[$step->id] = true;
                }
            }
        }

        return $done;
    }

    /**
     * @return list<ProgramStep>
     */
    private static function stepsOf(Program $program): array
    {
        $steps = [];
        foreach ($program->stages as $stage) {
            array_push($steps, ...$stage->steps->all());
        }

        return $steps;
    }

    /**
     * @param  Collection<int, Program>  $programs
     * @return Collection<int, ProgramEnrolment> By the id of the program
     */
    private static function enrolmentsOf(User $reader, Collection $programs): Collection
    {
        return ProgramEnrolment::query()->where('user_id', $reader->id)->whereIn('program_id', $programs->modelKeys())->get()->keyBy('program_id');
    }
}
