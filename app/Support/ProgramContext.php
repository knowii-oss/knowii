<?php

namespace App\Support;

use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiProgramState;
use App\Http\Resources\ProgramResource;
use App\Models\Community;
use App\Models\Page;
use App\Models\Program;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Gate;

/**
 * The program beside a page (#1866, design 6.3): the one that the address names (`?program=<slug>`), when the reader started it
 * and the page is one of its steps. Without it, the page has one line about the started program that holds it.
 *
 * A program opens nothing: the page is open for this reader before anything here runs.
 */
final readonly class ProgramContext
{
    /**
     * The required steps of the program up to this one, in the order of the path. A step that lost its target does not count
     * (ProgramCounts::countsStep)
     */
    private const string NUMBER = <<<'SQL'
        (SELECT count(*) FROM program_steps AS other JOIN program_stages AS its_stage ON its_stage.id = other.program_stage_id
         WHERE other.program_id = program_steps.program_id AND other.required AND NOT (other.kind = 'page' AND other.page_id IS NULL)
           AND (its_stage.position, its_stage.id, other.position, other.id) <= (program_stages.position, program_stages.id, program_steps.position, program_steps.id)) AS step_number
        SQL;

    private function __construct(
        private ?User $reader = null,
        // The program of the address. Null: the page is the page of today
        public ?Program $program = null,
        public ?int $stepId = null,
        /** @var array{title: string, slug: string, step: int|null}|null The line of a page without the program. No number for an optional step */
        public ?array $line = null,
    ) {}

    /**
     * One query, whatever the person started, and none for a visitor. A program that is unknown, a draft, of another community
     * or not started gives the same answer as no program.
     *
     * @param  array<array-key, array<array-key, string>|string|null>|string|null  $slug  The address, as the person wrote it
     */
    public static function of(?User $reader, Community $community, Page $page, array|string|null $slug): self
    {
        if ($reader === null || $community->visibility === KnowiiCommunityVisibility::Personal) {
            return new self;
        }
        // A byte that is not text is no slug: the database refuses it
        $asked = is_string($slug) && mb_check_encoding($slug, 'UTF-8') ? $slug : '';

        $found = Program::query()
            ->join('program_steps', 'program_steps.program_id', '=', 'programs.id')
            ->join('program_stages', 'program_stages.id', '=', 'program_steps.program_stage_id')
            ->join('program_enrolments', static fn (JoinClause $join) => $join->on('program_enrolments.program_id', '=', 'programs.id')->where('program_enrolments.user_id', $reader->id))
            ->where('program_steps.page_id', $page->id)
            ->whereIn('programs.state', [KnowiiProgramState::Published, KnowiiProgramState::Archived])
            // A completed program shows when the person opens it, and says nothing by itself
            ->where(static fn (Builder $program): Builder => $program->whereNull('program_enrolments.completed_at')->orWhere('programs.slug', $asked))
            ->orderByRaw('programs.slug = ? DESC', [$asked])
            ->orderByDesc('program_enrolments.last_activity_at')->orderByDesc('program_enrolments.id')
            ->select(['programs.*', 'program_steps.id AS step_id', 'program_steps.required AS step_required'])->selectRaw(self::NUMBER)
            ->first();
        if ($found === null || Gate::forUser($reader)->denies('view', $found->setRelation('community', $community))) {
            return new self;
        }

        $number = static fn (string $column): int => is_numeric($value = $found->getAttribute($column)) ? (int) $value : 0;

        return $found->slug === $asked
            ? new self($reader, $found, $number('step_id'))
            : new self($reader, line: ['title' => $found->title, 'slug' => $found->slug, 'step' => $found->getAttribute('step_required') === true ? $number('step_number') : null]);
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

        return $this->program->toResource();
    }
}
