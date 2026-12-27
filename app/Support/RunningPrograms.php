<?php

namespace App\Support;

use App\Enums\KnowiiFeature;
use App\Enums\KnowiiProgramState;
use App\Models\Community;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * The program that a member goes on with, for the home of the community (#1864)
 */
final class RunningPrograms
{
    /**
     * A program whose open steps are all done waits for a manager, not for the person: the one before it can go on
     */
    private const int LOOKS_AT = 3;

    /**
     * The published program that the person used last and did not complete, when a step is there to go on with. Without one, the
     * last one that waits for an event to come (#1865). One query for a person who has none; with one, the queries of one path
     * (ProgramPaths). An instance without programs has none (#1908)
     */
    public static function latest(User $member, Community $community): ?Program
    {
        if (! Features::exists(KnowiiFeature::Programs)) {
            return null;
        }

        $enrolments = ProgramEnrolment::query()->where('user_id', $member->id)->where('community_id', $community->id)->whereNull('completed_at')
            ->whereHas('program', static fn ($program) => $program->where('state', KnowiiProgramState::Published))
            ->with('program')->orderByDesc('last_activity_at')->orderByDesc('id')->limit(self::LOOKS_AT)->get();
        if ($enrolments->isEmpty()) {
            return null;
        }

        $programs = new Collection($enrolments->map(static fn (ProgramEnrolment $enrolment): Program => $enrolment->program->setRelation('community', $community))->all());
        ProgramPaths::load($member, $programs, false);

        return $programs->first(static fn (Program $program): bool => $program->progress?->next !== null)
            ?? $programs->first(static fn (Program $program): bool => ProgramProgress::nextEvent($program) !== null);
    }
}
