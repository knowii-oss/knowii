<?php

namespace App\Support;

use App\ApiRoutes;
use App\Enums\KnowiiCohortState;
use App\Models\Cohort;
use App\Models\CohortHost;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;

/**
 * The answer for a cohort that a person does not know of (#2062, ADR 0108): the one of a cohort that does not exist, on every route.
 */
final class CohortAccess
{
    /** A page of cohorts, and of their people, when the request names no limit */
    public const int PER_PAGE = 20;

    /**
     * The binding of `{cohort}`, after the one of `{program}` (ProgramAccess): the cohort of this program, when this reader knows of it
     *
     * @throws ModelNotFoundException<Cohort>
     */
    public static function bindRoute(string $cuid, Route $route): Cohort
    {
        $program = $route->parameter(ApiRoutes::PARAM_PROGRAM);
        $reader = request()->user();
        $cohort = $program instanceof Program
            ? Cohort::query()->where('program_id', $program->id)->where('cuid', $cuid)->first()?->setRelation('program', $program)->setRelation('community', $program->community)
            : null;
        if ($cohort === null || $reader === null || ! Gate::forUser($reader)->allows('view', $cohort)) {
            throw (new ModelNotFoundException)->setModel(Cohort::class, [$cuid]);
        }

        return $cohort;
    }

    /**
     * What an answer shows of these cohorts of one program to this reader: the hosts, who runs which one, and the reader in it. The number of
     * queries does not grow with the cohorts or with their people
     *
     * @param  Collection<int, Cohort>  $cohorts
     */
    public static function load(User $reader, Program $program, Collection $cohorts): void
    {
        foreach ($cohorts as $cohort) {
            $cohort->setRelation('program', $program)->setRelation('community', $program->community);
        }
        self::read($reader, $cohorts, Gate::forUser($reader)->allows('manage', [Program::class, $program->community]));
    }

    /**
     * The cohorts of a person in all their communities (#2063): the ones that they are in or host, and the ones with a kept place that they can
     * still take. The ones that are over come last, and in each part the one that starts first
     *
     * @return Builder<Cohort>
     */
    public static function ofPerson(User $person): Builder
    {
        $today = '(?::timestamptz AT TIME ZONE cohorts.time_zone)::date';

        return Cohort::query()->with(['program', 'community'])
            ->whereIn('community_id', Community::query()->sharedWith($person)->select('id'))
            ->where(static fn (Builder $cohorts): Builder => $cohorts
                ->whereIn('id', CohortHost::query()->where('user_id', $person->id)->select('cohort_id'))
                ->orWhereIn('id', CohortMember::query()->where('user_id', $person->id)->whereNull('ended_at')->select('cohort_id'))
                ->orWhere(static fn (Builder $kept): Builder => $kept->where('state', KnowiiCohortState::Open)->whereRaw("ends_on >= {$today}", [now()])
                    ->whereIn('id', CohortPlace::query()->where('user_id', $person->id)->whereNull('declined_at')->select('cohort_id'))))
            ->orderByRaw("ends_on < {$today}", [now()])->orderBy('starts_on')->orderBy('id');
    }

    /**
     * The cohorts of `ofPerson()` for their answer. Only a host reads what is for who runs a cohort here: the right to write the programs is not
     * asked in each community
     *
     * @param  Collection<int, Cohort>  $cohorts  With their program and their community
     */
    public static function loadForPerson(User $person, Collection $cohorts): void
    {
        foreach ($cohorts as $cohort) {
            $cohort->program->setRelation('community', $cohort->community);
        }
        self::read($person, $cohorts, false);
    }

    /**
     * @param  Collection<int, Cohort>  $cohorts
     */
    private static function read(User $reader, Collection $cohorts, bool $manages): void
    {
        $cohorts->load('hosts');
        CohortSeat::load($reader, $cohorts);
        foreach ($cohorts as $cohort) {
            $cohort->readerRuns = $manages || $cohort->seat?->state === CohortSeat::HOST;
        }
    }
}
