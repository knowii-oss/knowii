<?php

namespace App\Support;

use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiProgramStepType;
use App\Models\LessonProgress;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramMark;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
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
     * Puts on each program and on its steps what this person did, and the numbers of the program (`Program::$counts`).
     * ProgramPaths gave the path to the same person before
     *
     * @param  Collection<int, Program>  $programs
     * @param  Collection<int, ProgramEnrolment>|null  $enrolments  The starts of this person in these programs, when the caller read them
     */
    public static function load(User $reader, Collection $programs, ?Collection $enrolments = null): void
    {
        $enrolments = $enrolments?->keyBy('program_id') ?? self::enrolmentsOf($reader, $programs);
        self::loadDoneSteps($reader, $programs, $enrolments);
        $gate = Gate::forUser($reader);

        foreach ($programs as $program) {
            $enrolment = $enrolments->get($program->id);
            foreach (self::stepsOf($program) as $step) {
                $step->isNew = $enrolment !== null && $step->isDone !== true && $step->created_at->greaterThan($enrolment->started_at);
            }
            // What the person did decides on the steps that count
            $program->counts = ProgramCounts::ofPath($program);
            foreach ($program->stages as $stage) {
                $stage->counts = ProgramCounts::of($stage);
                $stage->done = $stage->steps->filter(static fn (ProgramStep $step): bool => ProgramCounts::countsStep($step) && $step->isDone === true)->count();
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

    /**
     * For a program without its path: a start alone
     */
    public static function since(ProgramEnrolment $enrolment): self
    {
        return new self($enrolment->started_at, $enrolment->completed_at);
    }

    /**
     * The same from the columns `started_at` and `completed_at` that a query of programs brought from the start of the reader
     */
    public static function ofRow(Program $program): self
    {
        [$startedAt, $completedAt] = [$program->getAttribute('started_at'), $program->getAttribute('completed_at')];

        return new self($startedAt instanceof Carbon ? $startedAt : null, $completedAt instanceof Carbon ? $completedAt : null);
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
     * The event to come that is first in time, among the steps that count and that the person can open (design 6.4): what they
     * wait for when nothing is left to do now
     */
    public static function nextEvent(Program $program): ?ProgramStep
    {
        $toCome = array_filter(self::stepsOf($program), static fn (ProgramStep $step): bool => ProgramCounts::countsStep($step) && $step->isDone !== true
            && $step->view?->event()?->hasStarted() === false);

        return collect($toCome)->sortBy(static fn (ProgramStep $step): ?Carbon => $step->view?->event()?->starts_at)->first();
    }

    /**
     * "Continue" (design 4.3): the step that the person opened last, optional or not, while they can do it now. Else the first
     * required step that they can do now: in the stage of that step, then in the later stages, then in the earlier ones. A
     * step that is not open, that is done, that is on hold, an event that did not start and a draft are passed
     */
    private static function nextStep(Program $program, ?int $lastStepId): ?ProgramStep
    {
        $canDo = static fn (ProgramStep $step): bool => $step->view?->isOpen === true && $step->isDone !== true && ! $step->isOnHold()
            && ! $step->view->isDraft() && $step->view->event()?->hasStarted() !== false;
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
     * Whether this person did the item of each step (`ProgramStep::$isDone`), and what they did in each course, and whether
     * they said that they have the result of each stage (`ProgramStage::$hasResult`). A closed step
     * too: it is their own data. But not for a closed course: whether it is done says how many lessons it has now
     *
     * @param  Collection<int, Program>  $programs
     * @param  Collection<int, ProgramEnrolment>  $enrolments
     */
    private static function loadDoneSteps(User $reader, Collection $programs, Collection $enrolments): void
    {
        $steps = array_merge(...array_values($programs->map(self::stepsOf(...))->all()));
        $stages = $programs->flatMap(static fn (Program $program): Collection => $program->stages);
        $lessons = [];
        $courses = [];
        // "I have the result" is in the same read (#1865). A stage without a result has nothing to mark
        $results = array_values($stages->filter(static fn (ProgramStage $stage): bool => $stage->result !== null)->map(static fn (ProgramStage $stage): int => $stage->id)->all());
        $marked = $results === [] ? [] : ['program_stage_id' => $results];
        foreach ($steps as $step) {
            $id = $step->targetId();
            if ($step->kind === KnowiiProgramStepKind::Link) {
                $marked['program_step_id'][] = $step->id;
            } elseif ($id !== null) {
                match ($step->view?->type) {
                    KnowiiProgramStepType::Lesson => $lessons[] = $id,
                    KnowiiProgramStepType::Course => $courses[] = $id,
                    default => $marked[(string) $step->kind->column()][] = $id,
                };
            }
        }

        $done = self::marksOf($reader, $marked);
        if ($lessons !== []) {
            $done['lesson'] = LessonProgress::query()->where('user_id', $reader->id)->whereIn('page_id', $lessons)->pluck('page_id')->flip()->all();
        }
        foreach ($stages as $stage) {
            $stage->hasResult = isset($done['program_stage_id'][$stage->id]);
        }
        $progress = self::coursesOf($reader, $courses, array_values(array_filter($enrolments->pluck('last_page_id')->all(), is_int(...))));

        foreach ($steps as $step) {
            $id = $step->targetId() ?? 0;
            $step->course = $step->view?->type === KnowiiProgramStepType::Course ? $progress[$id] ?? new CourseStepProgress(0, 0, 0, null) : null;
            $step->isDone = match ($step->view?->type) {
                KnowiiProgramStepType::Lesson => isset($done['lesson'][$id]),
                KnowiiProgramStepType::Course => $step->view->isOpen && $step->course?->isDone() === true,
                KnowiiProgramStepType::Link => isset($done['program_step_id'][$step->id]),
                default => isset($done[(string) $step->kind->column()][$id]),
            };
        }
    }

    /**
     * What this person marked among these items
     *
     * @param  array<string, list<int>>  $items  The ids of the items, by the column of a mark
     * @return array<string, array<int, true>> The same, with the ids that are marked as keys
     */
    private static function marksOf(User $reader, array $items): array
    {
        if ($items === []) {
            return [];
        }
        $marks = ProgramMark::query()->where('user_id', $reader->id)->where(static function (Builder $mark) use ($items): void {
            foreach ($items as $column => $ids) {
                $mark->orWhereIn($column, $ids);
            }
        })->toBase()->get(array_keys($items));

        $marked = [];
        foreach ($marks as $mark) {
            foreach (array_keys($items) as $column) {
                if (is_numeric($mark->{$column})) {
                    $marked[$column][(int) $mark->{$column}] = true;
                }
            }
        }

        return $marked;
    }

    /**
     * The lessons of these courses, counted by the database with one query. Lessons are new when the person did all the others
     * and every one that is left came after that
     *
     * @param  list<int>  $spaceIds
     * @param  list<int>  $lastPageIds  The lessons that the person opened last
     * @return array<int, CourseStepProgress> By the id of the space
     */
    private static function coursesOf(User $reader, array $spaceIds, array $lastPageIds): array
    {
        if ($spaceIds === []) {
            return [];
        }
        $last = StepsOnHold::arrayOf($lastPageIds);

        $rows = Page::query()->toBase()
            ->leftJoin('lesson_progress', static fn (JoinClause $join) => $join->on('lesson_progress.page_id', '=', 'pages.id')->where('lesson_progress.user_id', $reader->id))
            ->whereIn('pages.space_id', $spaceIds)->where('pages.kind', KnowiiPageKind::Page)
            ->groupBy('pages.space_id')
            ->select('pages.space_id')
            ->selectRaw('count(*) AS lessons, count(lesson_progress.id) AS done')
            ->selectRaw('CASE WHEN min(pages.created_at) FILTER (WHERE lesson_progress.id IS NULL) > max(lesson_progress.completed_at) THEN count(*) - count(lesson_progress.id) ELSE 0 END AS new_lessons')
            // The first lesson that is left, after the one that was open last
            ->selectRaw('(array_agg(pages.slug ORDER BY pages.id = ANY(?) DESC, pages.position, pages.id) FILTER (WHERE lesson_progress.id IS NULL))[1] AS next_slug', [$last])
            ->selectRaw('(array_agg(pages.title ORDER BY pages.id = ANY(?) DESC, pages.position, pages.id) FILTER (WHERE lesson_progress.id IS NULL))[1] AS next_title', [$last])
            ->get();

        $courses = [];
        foreach ($rows as $row) {
            $number = static fn (string $column): int => is_numeric($row->{$column}) ? (int) $row->{$column} : 0;
            $lesson = is_string($row->next_slug) && is_string($row->next_title) ? ['slug' => $row->next_slug, 'title' => $row->next_title] : null;
            $courses[$number('space_id')] = new CourseStepProgress($number('lessons'), $number('done'), $number('new_lessons'), $lesson);
        }

        return $courses;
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
