<?php

namespace App\Actions\Programs;

use App\Constants;
use App\Contracts\Programs\MarksProgramSteps;
use App\Enums\KnowiiEventState;
use App\Enums\KnowiiPageKind;
use App\Enums\KnowiiProgramStepType;
use App\Exceptions\BusinessException;
use App\Models\LessonProgress;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\User;
use App\Support\DoableItems;
use App\Support\DoneItems;
use App\Support\ProgramLocks;
use App\Support\ProgramPaths;
use App\Support\ProgramTargets;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * A person marks the steps of a program that they started (#1864, design 4.1). To mark asks for a start and for a step that
 * the person can open now. To take a mark back asks for one thing: that it is their own. The step of a lesson is the lesson
 * itself, so a token also needs `pages:read` for it, as on the route of the lesson, and `events:read` for an event, because
 * its start decides on the mark. A whole course has no mark: its lessons say it (#1865).
 *
 * No log line and no live event: the progress is private to the person.
 */
class MarkProgramSteps implements MarksProgramSteps
{
    public const string START_FIRST = 'Start the program first';

    public const string CLOSED = 'This step is not open for you';

    /**
     * The kinds whose mark is about the target itself. A token needs the ability to read them
     */
    private const array READ_TO_MARK = [KnowiiProgramStepType::Lesson, KnowiiProgramStepType::Course, KnowiiProgramStepType::Event];

    public const string NOT_STARTED_YET = 'This event did not start yet: you can mark it from its start on';

    public const string CANCELLED = 'This event is cancelled';

    public const string BY_ITS_LESSONS = 'A course is done when its lessons are done';

    /**
     * @throws BusinessException
     */
    final public function mark(User $user, Program $program, string $stepCuid): void
    {
        self::ofStarted($user, $program, static function (Program $stored) use ($user, $stepCuid): void {
            $step = self::stepsOf($stored)->firstWhere('cuid', $stepCuid) ?? self::noStep($stepCuid);
            // First: nothing else is said about the target of a closed step
            if ($step->view?->isOpen !== true) {
                throw new AuthorizationException(self::CLOSED);
            }
            // Before what the state of the target says
            self::ensureTokenMarks($user, [$step]);
            self::ensureCanBeMarked($step);
            // Somebody deleted its target meanwhile
            DoneItems::add($user, $stored->community_id, DoableItems::ofSteps([$step]))->hold($step) || self::noStep($stepCuid);
        });
    }

    /**
     * @throws AuthorizationException
     * @throws BusinessException
     */
    final public function unmark(User $user, Program $program, string $stepCuid): void
    {
        ProgramPaths::load($user, new Collection([$program]), false);
        $step = self::stepsOf($program)->firstWhere('cuid', $stepCuid) ?? self::noStep($stepCuid);
        self::ensureHasAMark($step);
        self::ensureTokenMarks($user, [$step]);
        DoneItems::remove($user, $program->community_id, DoableItems::ofSteps([$step]));
    }

    /**
     * @throws BusinessException
     */
    final public function markStage(User $user, Program $program, string $stageCuid): array
    {
        $marked = ['steps' => [], 'lessons' => []];
        self::ofStarted($user, $program, static function (Program $stored) use ($user, $stageCuid, &$marked): void {
            $open = self::stage($stored, $stageCuid)->steps->filter(static fn (ProgramStep $step): bool => $step->required && $step->view?->isOpen === true && $step->isDone !== true);
            self::ensureTokenMarks($user, array_values($open->all()));
            $steps = array_values($open->filter(static fn (ProgramStep $step): bool => ! $step->isOnHold() && $step->view?->event()?->hasStarted() !== false)->all());
            $lessons = self::lessonsOf($steps)->whereNotIn('id', LessonProgress::query()->where('user_id', $user->id)->select('page_id'))->get(['id', 'cuid']);

            $done = DoneItems::add($user, $stored->community_id, DoableItems::ofSteps($steps, array_values($lessons->map(static fn (Page $lesson): int => $lesson->id)->all())));
            $marked = [
                // A course is there with the lessons that this call marked, so an undo leaves the others
                'steps' => array_values(array_map(static fn (ProgramStep $step): string => $step->cuid, array_filter($steps, static fn (ProgramStep $step): bool => $step->view?->course() !== null || $done->hold($step)))),
                'lessons' => array_values($lessons->whereIn('id', $done->lessons)->map(static fn (Page $lesson): string => $lesson->cuid)->all()),
            ];
        });

        return $marked;
    }

    /**
     * @throws AuthorizationException
     */
    final public function unmarkStage(User $user, Program $program, string $stageCuid, array $input): void
    {
        /** @var array{steps: list<string>, lessons?: list<string>} $validated */
        $validated = Validator::make($input, [
            'steps' => ['required', 'array', 'list', 'max:'.Constants::MAX_STEPS_PER_PROGRAM],
            'steps.*' => ['required', 'string', 'distinct'],
            'lessons' => ['sometimes', 'array', 'list', 'max:'.Constants::MAX_LESSONS_TO_TAKE_BACK],
            'lessons.*' => ['required', 'string'],
        ])->validate();

        ProgramPaths::load($user, new Collection([$program]), false);
        // A step that left the stage meanwhile has nothing to take back here
        $steps = array_values(self::stage($program, $stageCuid)->steps->whereIn('cuid', $validated['steps'])->all());
        self::ensureTokenMarks($user, $steps);
        $lessons = self::lessonsOf($steps)->whereIn('cuid', $validated['lessons'] ?? [])->pluck('id');
        DoneItems::remove($user, $program->community_id, DoableItems::ofSteps($steps, array_values($lessons->map(static fn ($id): int => is_numeric($id) ? (int) $id : 0)->all())));
    }

    /**
     * The lessons of the steps that are a whole course
     *
     * @param  list<ProgramStep>  $steps
     * @return Builder<Page>
     */
    private static function lessonsOf(array $steps): Builder
    {
        $courses = array_filter($steps, self::isCourse(...));

        return Page::query()->where('kind', KnowiiPageKind::Page)->whereIn('space_id', array_map(static fn (ProgramStep $step): ?int => $step->space_id, $courses));
    }

    private static function isCourse(ProgramStep $step): bool
    {
        return $step->view?->type === KnowiiProgramStepType::Course;
    }

    /**
     * @throws BusinessException
     */
    private static function ensureCanBeMarked(ProgramStep $step): void
    {
        self::ensureHasAMark($step);
        $event = $step->view?->event();
        // A mark that is there stays, whatever happened to its event since
        if ($event !== null && $step->isDone !== true) {
            if ($event->state === KnowiiEventState::Cancelled) {
                throw new BusinessException(self::CANCELLED);
            }
            if (! $event->hasStarted()) {
                throw new BusinessException(self::NOT_STARTED_YET);
            }
        }
    }

    /**
     * @throws BusinessException
     */
    private static function ensureHasAMark(ProgramStep $step): void
    {
        if (self::isCourse($step)) {
            throw new BusinessException(self::BY_ITS_LESSONS);
        }
    }

    /**
     * Runs the change on the program as it is stored now, with its path for this person, when they started it
     *
     * @param  Closure(Program): void  $change
     *
     * @throws BusinessException
     */
    private static function ofStarted(User $user, Program $program, Closure $change): void
    {
        DB::transaction(static function () use ($user, $program, $change): void {
            ProgramLocks::member($user, $program->community_id);
            $stored = ProgramLocks::program($program);
            // As it is stored now: a manager can take the program back to a draft meanwhile
            if (! Gate::forUser($user)->allows('view', $stored)) {
                throw (new ModelNotFoundException)->setModel(Program::class, [$stored->cuid]);
            }
            ProgramPaths::load($user, new Collection([$stored]), false);
            if ($stored->progress?->startedAt === null) {
                throw new BusinessException(self::START_FIRST);
            }

            $change($stored);
            ProgramEnrolment::query()->where('user_id', $user->id)->where('program_id', $stored->id)->update(['last_activity_at' => now()]);
        }, ProgramLocks::ATTEMPTS);
    }

    /**
     * @param  list<ProgramStep>  $steps
     *
     * @throws AuthorizationException
     */
    private static function ensureTokenMarks(User $user, array $steps): void
    {
        foreach ($steps as $step) {
            $type = $step->view?->type;
            if ($type !== null && in_array($type, self::READ_TO_MARK, true) && ! ProgramTargets::canRead($user, $type)) {
                throw new AuthorizationException('This token cannot mark this step: it needs the ability '.$type->readAbility());
            }
        }
    }

    /**
     * @return Collection<int, ProgramStep>
     */
    private static function stepsOf(Program $program): Collection
    {
        $steps = new Collection;
        foreach ($program->stages as $stage) {
            $steps->push(...$stage->steps->all());
        }

        return $steps;
    }

    private static function stage(Program $program, string $cuid): ProgramStage
    {
        return $program->stages->firstWhere('cuid', $cuid) ?? throw (new ModelNotFoundException)->setModel(ProgramStage::class, [$cuid]);
    }

    /**
     * A step that is not in the program, or that lost its target: one answer
     */
    private static function noStep(string $cuid): never
    {
        throw (new ModelNotFoundException)->setModel(ProgramStep::class, [$cuid]);
    }
}
