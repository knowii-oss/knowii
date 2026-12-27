<?php

namespace App\Support;

use App\Enums\KnowiiProgramState;
use App\Models\Community;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a person started, in all their communities (#1868, design 6.4): "Your programs" and the dashboard. Always the programs of the
 * reader of the answer. A program that the managers took back to draft is in "Your programs" only, and UserProgramResource
 * says nothing of its content.
 */
final class UserPrograms
{
    public const int PER_PAGE = 20;

    /**
     * The programs of the last activity on the dashboard
     */
    private const int ON_THE_DASHBOARD = 3;

    /**
     * The starts of the person in the communities that they are in now: the programs that run first, then the completed ones, and
     * in each part the last activity first
     *
     * @return Builder<ProgramEnrolment>
     */
    public static function query(User $user): Builder
    {
        return self::starts($user)->with('program.community')
            // A draft again has no completion to show
            ->orderByRaw('(completed_at IS NOT NULL AND EXISTS (SELECT 1 FROM programs WHERE programs.id = program_enrolments.program_id AND programs.state <> ?))', [KnowiiProgramState::Draft->value])
            ->orderByDesc('last_activity_at')->orderByDesc('id');
    }

    /**
     * The programs of these starts, in their order, each with the path as this person gets it. One pass for all the
     * communities: the number of queries does not grow with the programs
     *
     * @param  Collection<int, ProgramEnrolment>  $enrolments  With their program and its community
     * @return Collection<int, Program>
     */
    public static function load(User $user, Collection $enrolments): Collection
    {
        // A program that was deleted after the starts were read is not in the answer
        $enrolments = $enrolments->filter(static fn (ProgramEnrolment $enrolment): bool => $enrolment->getRelation('program') instanceof Program && $enrolment->program->getRelation('community') instanceof Community);
        $programs = new Collection($enrolments->map(static fn (ProgramEnrolment $enrolment): Program => $enrolment->program)->values()->all());
        // Nothing of a draft is read. Its start is a fact of the person
        $here = $programs->reject(static fn (Program $program): bool => $program->isDraft());
        if ($here->isNotEmpty()) {
            ProgramPaths::load($user, $here->values(), false, $enrolments);
        }
        foreach ($enrolments as $enrolment) {
            if ($enrolment->program->isDraft()) {
                $enrolment->program->progress = ProgramProgress::since($enrolment);
            }
        }

        return $programs;
    }

    /**
     * The programs of the last activity that the person did not complete
     *
     * @return Collection<int, Program>
     */
    public static function onDashboard(User $user): Collection
    {
        $enrolments = self::starts($user)->with('program.community')->whereNull('completed_at')
            ->whereHas('program', static fn (Builder $program): Builder => $program->where('state', '!=', KnowiiProgramState::Draft))
            ->orderByDesc('last_activity_at')->orderByDesc('id')->limit(self::ON_THE_DASHBOARD)->get();

        return self::load($user, $enrolments);
    }

    /**
     * For a person who started nothing: their communities that have a program for the members, by name, with its number
     *
     * @return list<array{cuid: string, name: string, slug: string, programs_count: int}>
     */
    public static function placesToStart(User $user): array
    {
        $isPublished = static fn (Builder $program): Builder => $program->where('state', KnowiiProgramState::Published);

        return array_values(Community::query()->sharedWith($user)->whereHas('programs', $isPublished)->withCount(['programs' => $isPublished])->orderBy('name')->get()
            ->map(static fn (Community $community): array => ['cuid' => $community->cuid, 'name' => $community->name, 'slug' => $community->slug, 'programs_count' => (int) $community->programs_count])->all());
    }

    /**
     * @return Builder<ProgramEnrolment>
     */
    private static function starts(User $user): Builder
    {
        return ProgramEnrolment::query()->where('user_id', $user->id)->whereIn('community_id', Community::query()->sharedWith($user)->select('id'));
    }
}
