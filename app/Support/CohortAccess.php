<?php

namespace App\Support;

use App\ApiRoutes;
use App\Models\Cohort;
use App\Models\Program;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;

/**
 * The answer for a cohort that a person does not know of (#2062, ADR 0108): the one of a cohort that does not exist, on every route.
 */
final class CohortAccess
{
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
     * What an answer shows of these cohorts of one program to this reader: the hosts, and who runs which one
     *
     * @param  Collection<int, Cohort>  $cohorts
     */
    public static function load(User $reader, Program $program, Collection $cohorts): void
    {
        $manages = Gate::forUser($reader)->allows('manage', [Program::class, $program->community]);
        $cohorts->load('hosts');
        foreach ($cohorts as $cohort) {
            $cohort->setRelation('program', $program)->setRelation('community', $program->community);
            $cohort->readerRuns = $manages || $cohort->hosts->contains($reader);
        }
    }
}
