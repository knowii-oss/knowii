<?php

namespace App\Support;

use App\Enums\KnowiiProgramState;
use App\Models\Program;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * What comes next (#1868, design 6.4): the programs after a program, for one reader. It is the only class that reads them for a
 * person: a member gets the published ones, and the people who write the programs get the drafts and the archived ones too.
 */
final class NextPrograms
{
    /**
     * Puts the list on the program (`Program::$next`), in the order of the managers, with whether the reader can start each
     * program and what they did in it. One query, and at most two for the groups of the doors, whatever the list, when the caller
     * knows the role of the reader (CommunityRoles)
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
    }
}
