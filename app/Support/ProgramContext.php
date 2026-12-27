<?php

namespace App\Support;

use App\Contracts\Programs\FollowsPrograms;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiFeature;
use App\Enums\KnowiiProgramState;
use App\Enums\KnowiiSpaceType;
use App\Http\Resources\ProgramResource;
use App\Models\Community;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Program;
use App\Models\Space;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

use function Illuminate\Support\defer;

/**
 * The program beside a page (#1866, design 6.3): the one that the address names (`?program=<slug>`), when the reader started it
 * and the page is one of its steps: a lesson or a page, an event, a resource or a space (#1865). Without it, the page has one line about the started program that holds it.
 * A person who tries the program (#1881, `tries`) also has it beside the lesson or the page that is a step by itself, and
 * nothing is written for them.
 *
 * A program opens nothing: the page is open for this reader before anything here runs.
 */
final readonly class ProgramContext
{
    private function __construct(
        private ?User $reader = null,
        // The program of the address. Null: the page is the page of today
        public ?Program $program = null,
        public ?int $stepId = null,
        // The lesson of the page, when the step is its whole course (#1865)
        public ?int $lessonId = null,
        /** @var array{title: string, slug: string, step: int|null}|null The line of a page without the program. No number for a step that does not count */
        public ?array $line = null,
        private bool $hasStarted = true,
    ) {}

    /**
     * One query, whatever the person started, and none for a visitor; a few more when this step or one before it is an
     * event or a space (StepsOnHold). A program that is unknown, a draft, of another community
     * or not started by a person who can start it gives the same answer as no program, and so does each one on an instance
     * without programs (#1908).
     *
     * @param  array<array-key, array<array-key, string>|string|null>|string|null  $slug  The address, as the person wrote it
     * @param  bool  $isPreview  The person reads the page as a free preview only: the course of the lesson is closed (#1881)
     */
    public static function of(?User $reader, Community $community, Page|Event|CommunityResource|Space $item, array|string|null $slug, bool $isPreview = false): self
    {
        if (! Features::exists(KnowiiFeature::Programs) || $reader === null || $community->visibility === KnowiiCommunityVisibility::Personal || ($item instanceof Event && $item->isDraft())) {
            return new self;
        }
        // A byte that is not text is no slug: the database refuses it
        $asked = is_string($slug) && mb_check_encoding($slug, 'UTF-8') ? $slug : '';

        $found = Program::query()
            ->join('program_steps', 'program_steps.program_id', '=', 'programs.id')
            ->join('program_stages', 'program_stages.id', '=', 'program_steps.program_stage_id')
            ->leftJoin('program_enrolments', static fn (JoinClause $join) => $join->on('program_enrolments.program_id', '=', 'programs.id')->where('program_enrolments.user_id', $reader->id))
            ->where(static fn (Builder $step): Builder => self::holds($step, $item, $isPreview))
            // Without a start: only the program of the address, and only for the step that is this page. `tries` says the rest
            ->where(static fn (Builder $program): Builder => $program->whereNotNull('program_enrolments.id')
                ->when($item instanceof Page, static fn (Builder $tried): Builder => $tried->orWhere(static fn (Builder $one): Builder => $one->where('programs.slug', $asked)->where('program_steps.page_id', $item->id))))
            ->whereIn('programs.state', [KnowiiProgramState::Published, KnowiiProgramState::Archived])
            // A completed program shows when the person opens it, and says nothing by itself
            ->where(static fn (Builder $program): Builder => $program->whereNull('program_enrolments.completed_at')->orWhere('programs.slug', $asked))
            ->orderByRaw('programs.slug = ? DESC', [$asked])
            // The program of the address comes before every start: with it, the first started one is the second row
            ->orderByDesc('program_enrolments.last_activity_at')->orderByDesc('program_enrolments.id')
            ->select(['programs.*', 'program_enrolments.id AS enrolment_id', 'program_steps.id AS step_id', 'program_steps.required AS step_required', 'program_steps.space_id AS step_space_id'])
            ->selectRaw('ARRAY('.self::upTo().' AND '.StepsOnHold::there('other').') AS steps_until')
            ->selectRaw('ARRAY('.self::upTo().' AND (other.event_id IS NOT NULL OR other.space_id IS NOT NULL)) AS steps_with_a_state')
            ->limit(2)->get();

        $tried = $found->first(static fn (Program $program): bool => $program->getAttribute('enrolment_id') === null);
        if ($tried !== null) {
            ProgramPaths::loadDoors(new Collection([$tried->setRelation('community', $community)]));
            if (self::tries($reader, $tried, hasStarted: false)) {
                return new self($reader, $tried, self::number($tried, 'step_id'), hasStarted: false);
            }
        }

        $found = $found->first(static fn (Program $program): bool => $program->getAttribute('enrolment_id') !== null);
        if ($found === null || Gate::forUser($reader)->denies('view', $found->setRelation('community', $community))) {
            return new self;
        }

        if ($found->slug === $asked) {
            return new self($reader, $found, self::number($found, 'step_id'), $item instanceof Page && self::number($found, 'step_space_id') !== 0 ? $item->id : null);
        }

        return new self($reader, line: ['title' => $found->title, 'slug' => $found->slug, 'step' => self::numberOf($reader, $found, self::number($found, 'step_id'))]);
    }

    /**
     * The person who tries (#1867, design free-preview.md, 2), the one definition: a member who did not start the program,
     * while it is published, and whom its door does not let in. Everybody else follows it, or can start it
     */
    public static function tries(User $reader, Program $program, bool $hasStarted): bool
    {
        $gate = Gate::forUser($reader);

        return ! $hasStarted && $program->state === KnowiiProgramState::Published && $gate->allows('view', $program) && $gate->denies('start', $program);
    }

    /**
     * After the answer, and only for a page that opened: the person does not wait for the write of where they are, and its
     * failure is not theirs. A person who tries the program has no place in it
     */
    public function followVisit(Request $request): void
    {
        [$reader, $program, $stepId, $lessonId] = [$this->reader, $this->program, $this->stepId, $this->lessonId];
        if ($this->hasStarted && $reader !== null && $program !== null && $stepId !== null && Visit::isFull($request)) {
            defer(static fn () => app(FollowsPrograms::class)->visited($reader, $program, $stepId, $lessonId));
        }
    }

    /**
     * The props of a page that can be a step
     *
     * @return array{program: Closure(): ?ProgramResource, inProgram: array{title: string, slug: string, step: int|null}|null}
     */
    public function toProps(): array
    {
        return [
            // The program that the reader follows from step to step, or tries (#1881), with its path (#1866). A closure: a live event asks for it alone
            'program' => fn (): ?ProgramResource => $this->toResource(),
            // Without it: the started program that holds this page
            'inProgram' => $this->line,
        ];
    }

    /**
     * The program with its path, as a member gets it: a person who writes the programs follows this one here
     */
    public function toResource(): ?ProgramResource
    {
        if ($this->reader === null || $this->program === null) {
            return null;
        }
        ProgramPaths::load($this->reader, new Collection([$this->program]), false);
        // The end of the last step says what comes next (#1868). Before it, the page has no place for it
        if ($this->program->progress?->startedAt !== null && $this->program->progress->next === null) {
            NextPrograms::load($this->reader, $this->program, false);
        }

        return $this->program->toResource();
    }

    /**
     * The steps that are this item. A lesson is also a part of its whole course, but not for a reader of the free preview: a
     * step that is a closed course is not beside its free lesson (ADR 0086, design 5.3)
     *
     * @param  Builder<Program>  $step
     * @return Builder<Program>
     */
    private static function holds(Builder $step, Page|Event|CommunityResource|Space $item, bool $isPreview): Builder
    {
        return match (true) {
            $item instanceof Event => $step->where('program_steps.event_id', $item->id),
            $item instanceof CommunityResource => $step->where('program_steps.community_resource_id', $item->id),
            $item instanceof Space => $step->where('program_steps.space_id', $item->id),
            $isPreview => $step->where('program_steps.page_id', $item->id),
            default => $step->where('program_steps.page_id', $item->id)
                ->orWhereIn('program_steps.space_id', Space::query()->whereKey($item->space_id)->where('type', KnowiiSpaceType::Course)->select('id')),
        };
    }

    private static function number(Program $found, string $column): int
    {
        return is_numeric($value = $found->getAttribute($column)) ? (int) $value : 0;
    }

    /**
     * The required steps of the program up to this one, in the order of the path
     *
     * @return literal-string
     */
    private static function upTo(): string
    {
        return 'SELECT other.id FROM program_steps AS other JOIN program_stages AS its_stage ON its_stage.id = other.program_stage_id'
            .' WHERE other.program_id = program_steps.program_id AND other.required'
            .' AND (its_stage.position, its_stage.id, other.position, other.id) <= (program_stages.position, program_stages.id, program_steps.position, program_steps.id)';
    }

    /**
     * The number of the step in the path, as the page of the program gives it: a step that does not count for the reader has
     * none and moves no other (ProgramCounts::countsStep)
     */
    private static function numberOf(User $reader, Program $found, int $stepId): ?int
    {
        $ids = static fn (string $column): array => is_string($list = $found->getAttribute($column)) ? array_map(intval(...), array_filter(explode(',', trim($list, '{}')))) : [];
        // More queries only for these kinds. StepsOnHold keeps the ones that nobody can do now
        $onHold = StepsOnHold::of($reader, $found->community, array_values($ids('steps_with_a_state')));
        $counting = array_diff($ids('steps_until'), $onHold);

        return in_array($stepId, $counting, true) ? count($counting) : null;
    }
}
