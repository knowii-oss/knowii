<?php

namespace App\Support;

use App\Enums\KnowiiProgramState;
use App\Models\Program;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Gate;

/**
 * What comes next (#1868, design 6.4): the programs after a program, for one reader. It is the only class that reads them for a
 * person: a member gets the published ones, and the people who write the programs get the drafts and the archived ones too. When
 * the team chose nothing that the person can start, it gives the other programs instead (`Program::$others`).
 */
final class NextPrograms
{
    /**
     * Puts the list on the program (`Program::$next`), in the order of the managers, with whether the reader can start each
     * program and what they did in it. One query, and at most two for the groups of the doors, whatever the list, when the caller
     * knows the role of the reader (CommunityRoles). One more for the others, at the end of the program only
     *
     * @param  bool  $manages  Whether the reader writes the programs of the community (`ProgramPolicy::manage`)
     */
    public static function load(User $reader, Program $program, bool $manages): void
    {
        $programs = Program::query()
            ->join('program_links', 'program_links.next_program_id', '=', 'programs.id')
            ->leftJoin('program_enrolments', static fn (JoinClause $mine) => $mine->on('program_enrolments.program_id', '=', 'programs.id')->where('program_enrolments.user_id', $reader->id))
            ->where('program_links.program_id', $program->id)
            ->unless($manages, static fn (Builder $next): Builder => $next->where('programs.state', KnowiiProgramState::Published))
            ->orderBy('program_links.position')
            ->select(['programs.*', 'program_links.for_whom', 'program_enrolments.started_at', 'program_enrolments.completed_at'])
            ->withCasts(['for_whom' => 'string', 'started_at' => 'datetime', 'completed_at' => 'datetime'])
            ->get();
        foreach ($programs as $next) {
            $next->setRelation('community', $program->community);
            $next->readerManages = $manages;
            $next->progress = ProgramProgress::ofRow($next);
        }
        ProgramWayIn::loadList($reader, $program->community, $programs);
        $program->next = $programs;
        $program->others = $program->progress?->completedAt !== null && self::toStart($program) === null ? self::others($reader, $program) : null;
    }

    /**
     * The first program of the list that the reader can start and did not start, after `load`
     */
    public static function toStart(Program $program): ?Program
    {
        return $program->next?->first(static fn (Program $next): bool => $next->canStart === true && $next->progress?->startedAt === null);
    }

    /**
     * The published programs of the community that this member can start and did not start, in the order of the managers: the way
     * on after a program for which the team chose nothing. The program itself is not one of them: the person started it. One query,
     * when the caller knows the role of the reader. The people who write the programs can start each one (ProgramPolicy::start)
     *
     * @return Collection<int, Program>
     */
    public static function others(User $reader, Program $program): Collection
    {
        $manages = Gate::forUser($reader)->allows('manage', [Program::class, $program->community]);

        return Program::query()->where('community_id', $program->community_id)->where('state', KnowiiProgramState::Published)
            ->unless($manages, static fn (Builder $open): Builder => $open->letsIn($reader))
            ->whereDoesntHave('enrolments', static fn (Builder $mine): Builder => $mine->where('user_id', $reader->id))
            ->orderBy('position')->orderBy('id')->get(['id', 'title', 'slug']);
    }

    /**
     * What a page says of these programs: their number, and the name of the only one. Null without one
     *
     * WARNING: aligned with otherProgramsSchema (program.schema.ts)
     *
     * @param  Collection<int, Program>|null  $others
     * @return array{count: int, program: array{title: string, slug: string}|null}|null
     */
    public static function othersInWords(?Collection $others): ?array
    {
        $first = $others?->first();

        return $others === null || $first === null ? null : [
            'count' => $others->count(),
            'program' => $others->count() === 1 ? ['title' => $first->title, 'slug' => $first->slug] : null,
        ];
    }
}
