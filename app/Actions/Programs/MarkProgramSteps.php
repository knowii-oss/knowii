<?php

namespace App\Actions\Programs;

use App\Constants;
use App\Contracts\Programs\MarksProgramSteps;
use App\Enums\KnowiiProgramStepKind;
use App\Enums\KnowiiProgramStepType;
use App\Exceptions\BusinessException;
use App\Models\Page;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramStage;
use App\Models\ProgramStep;
use App\Models\User;
use App\Support\DoneItems;
use App\Support\InvitationGrants;
use App\Support\ProgramLocks;
use App\Support\ProgramPaths;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * A person marks the steps of a program that they started (#1864, design 4.1). To mark asks for a start and for a step that
 * the person can open now. To take a mark back asks for one thing: that it is their own. The step of a lesson is the lesson
 * itself, so a token also needs `pages:read` for it, as on the route of the lesson.
 *
 * No log line and no live event: the progress is private to the person.
 */
class MarkProgramSteps implements MarksProgramSteps
{
    public const string START_FIRST = 'Start the program first';

    public const string CLOSED = 'This step is not open for you';

    public const string LESSONS_NEED_PAGES = 'This token cannot mark lessons: it needs the ability pages:read';

    /**
     * @throws BusinessException
     */
    final public function mark(User $user, Program $program, string $stepCuid): void
    {
        self::ofStarted($user, $program, static function (Program $stored) use ($user, $stepCuid): array {
            $step = self::stepsOf($stored)->firstWhere('cuid', $stepCuid) ?? self::noStep($stepCuid);
            if ($step->view?->isOpen !== true) {
                throw new AuthorizationException(self::CLOSED);
            }
            // Somebody deleted its page meanwhile
            self::add($user, $stored, [$step]) !== [] || self::noStep($stepCuid);

            return [$stepCuid];
        });
    }

    /**
     * @throws AuthorizationException
     */
    final public function unmark(User $user, Program $program, string $stepCuid): void
    {
        ProgramPaths::load($user, new Collection([$program]), false);
        $step = self::stepsOf($program)->firstWhere('cuid', $stepCuid) ?? self::noStep($stepCuid);
        self::remove($user, $program, [$step]);
    }

    /**
     * @return list<string>
     *
     * @throws BusinessException
     */
    final public function markStage(User $user, Program $program, string $stageCuid): array
    {
        return self::ofStarted($user, $program, static function (Program $stored) use ($user, $stageCuid): array {
            $steps = array_values(self::stage($stored, $stageCuid)->steps->filter(static fn (ProgramStep $step): bool => $step->required && $step->view?->isOpen === true && $step->isDone !== true)->all());

            return array_map(static fn (ProgramStep $step): string => $step->cuid, self::add($user, $stored, $steps));
        });
    }

    /**
     * @throws AuthorizationException
     */
    final public function unmarkStage(User $user, Program $program, string $stageCuid, array $input): void
    {
        /** @var array{steps: list<string>} $validated */
        $validated = Validator::make($input, ['steps' => ['required', 'array', 'list', 'max:'.Constants::MAX_STEPS_PER_PROGRAM], 'steps.*' => ['required', 'string', 'distinct']])->validate();

        ProgramPaths::load($user, new Collection([$program]), false);
        // A step that left the stage meanwhile has nothing to take back here
        self::remove($user, $program, array_values(self::stage($program, $stageCuid)->steps->whereIn('cuid', $validated['steps'])->all()));
    }

    /**
     * Runs the change on the program as it is stored now, with its path for this person, when they started it
     *
     * @param  Closure(Program): list<string>  $change
     * @return list<string> The steps that the change marked
     *
     * @throws BusinessException
     */
    private static function ofStarted(User $user, Program $program, Closure $change): array
    {
        return DB::transaction(static function () use ($user, $program, $change): array {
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

            $result = $change($stored);
            ProgramEnrolment::query()->where('user_id', $user->id)->where('program_id', $stored->id)->update(['last_activity_at' => now()]);

            return $result;
        }, ProgramLocks::ATTEMPTS);
    }

    /**
     * @param  list<ProgramStep>  $steps  Open steps
     * @return list<ProgramStep> Without the ones whose page somebody deleted meanwhile
     *
     * @throws AuthorizationException
     */
    private static function add(User $user, Program $program, array $steps): array
    {
        self::ensureTokenMarks($user, $steps);
        $lessons = [];
        $pages = [];
        $links = [];
        foreach ($steps as $step) {
            $page = $step->view?->page;
            if ($page instanceof Page) {
                $step->view->type === KnowiiProgramStepType::Lesson ? $lessons[] = $page : $pages[] = $page->id;
            } elseif ($step->kind === KnowiiProgramStepKind::Link) {
                $links[] = $step->id;
            }
        }

        $left = DoneItems::add($user, $program->community_id, $lessons, $pages, $links);

        return array_values(array_filter($steps, static fn (ProgramStep $step): bool => $step->page_id === null || in_array($step->page_id, $left, true)));
    }

    /**
     * @param  list<ProgramStep>  $steps
     *
     * @throws AuthorizationException
     */
    private static function remove(User $user, Program $program, array $steps): void
    {
        self::ensureTokenMarks($user, $steps);
        $lessons = [];
        $pages = [];
        $links = [];
        foreach ($steps as $step) {
            if ($step->kind === KnowiiProgramStepKind::Link) {
                $links[] = $step->id;
            } elseif ($step->page_id !== null) {
                $step->view?->type === KnowiiProgramStepType::Lesson ? $lessons[] = $step->page_id : $pages[] = $step->page_id;
            }
        }

        DoneItems::remove($user, $program->community_id, $lessons, $pages, $links);
    }

    /**
     * @param  list<ProgramStep>  $steps
     *
     * @throws AuthorizationException
     */
    private static function ensureTokenMarks(User $user, array $steps): void
    {
        $withLesson = array_any($steps, static fn (ProgramStep $step): bool => $step->view?->type === KnowiiProgramStepType::Lesson);
        if ($withLesson && ! InvitationGrants::tokenAllows($user, 'pages:read')) {
            throw new AuthorizationException(self::LESSONS_NEED_PAGES);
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
