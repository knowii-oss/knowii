<?php

namespace App\Support;

use App\Enums\KnowiiCohortPhase;
use App\Enums\KnowiiCohortRefusal;
use App\Enums\KnowiiFeature;
use App\Models\Cohort;
use App\Models\CohortHost;
use App\Models\CohortMember;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;

/** Which cohorts the pages of a person show, and in which order (#2063, ADR 0108, design 3.1). No page chooses one, or works out a right */
final class CohortPages
{
    /** The states of a person in the order of the page of a program, after the cohorts that they can enter */
    private const array ORDER = [CohortSeat::KEPT => 0, CohortSeat::IN => 1, CohortSeat::HOST => 2, CohortSeat::NONE => 3];

    /**
     * The page of a program: first the cohort that the reader is in, then the ones that they can enter, then the rest in `ORDER`. One that is
     * over is there only for its person. A member gets a full one too. Who writes the programs gets each one that is not over.
     *
     * @param  ?Cohort  $asked  The cohort of the address, for a person who is in it: it takes the place of the one of today
     * @return Collection<int, Cohort>
     */
    public static function ofProgram(User $reader, Program $program, bool $manages, ?Cohort $asked = null): Collection
    {
        if (! Features::exists(KnowiiFeature::Cohorts)) {
            return new Collection;
        }
        $cohorts = $program->cohorts()->unless($manages, static fn (Builder $all): Builder => $all->knownTo($reader))
            ->where(static fn (Builder $shown): Builder => $shown->whereRaw('ends_on >= (?::timestamptz AT TIME ZONE cohorts.time_zone)::date', [now()])
                ->orWhereIn('id', CohortMember::query()->where('user_id', $reader->id)->whereNull('ended_at')->select('cohort_id')))
            ->orderBy('starts_on')->orderBy('id')->get();
        if ($cohorts->isEmpty()) {
            return $cohorts;
        }
        CohortAccess::load($reader, $program, $cohorts);

        $mine = $cohorts->firstWhere('id', $asked?->id) ?? self::ofToday($cohorts);
        $others = $cohorts->reject(static fn (Cohort $cohort): bool => $cohort->is($mine) || $cohort->hasEnded())
            ->filter(static fn (Cohort $cohort): bool => $cohort->readerRuns || $cohort->seat?->state !== CohortSeat::NONE || $cohort->seat->canEnter() || $cohort->seat->refusal === KnowiiCohortRefusal::Full)
            ->sortBy(static fn (Cohort $cohort): array => [$cohort->seat?->canEnter() === true ? 0 : 1, self::ORDER[$cohort->seat->state ?? CohortSeat::NONE]]);

        return ($mine === null ? $others : $others->prepend($mine))->values();
    }

    /**
     * The ones that are over, for who runs them (#2064): all of them for who writes the programs, and for a host the ones that they host. The
     * last one that ended comes first. Nobody else gets one: a person who was in it has it on the page of the program
     *
     * @return Collection<int, Cohort>
     */
    public static function over(User $reader, Program $program, bool $manages): Collection
    {
        if (! Features::exists(KnowiiFeature::Cohorts)) {
            return new Collection;
        }
        $cohorts = $program->cohorts()->unless($manages, static fn (Builder $all): Builder => $all->whereIn('id', CohortHost::query()->where('user_id', $reader->id)->select('cohort_id')))
            ->whereRaw('ends_on < (?::timestamptz AT TIME ZONE cohorts.time_zone)::date', [now()])
            ->orderByDesc('ends_on')->orderByDesc('id')->get();
        if ($cohorts->isNotEmpty()) {
            CohortAccess::load($reader, $program, $cohorts);
        }

        return $cohorts;
    }

    /**
     * The cards of a person, in one community or in all of them: the kept places, then one cohort for each program that they do with others
     *
     * @return Collection<int, Cohort>
     */
    public static function ofPerson(User $person, ?Community $community = null): Collection
    {
        if (! Features::exists(KnowiiFeature::Cohorts)) {
            return new Collection;
        }
        $cohorts = CohortAccess::ofPerson($person)->when($community !== null, static fn (Builder $all): Builder => $all->where('community_id', $community?->id))->get();
        if ($cohorts->isEmpty()) {
            return $cohorts;
        }
        CohortAccess::loadForPerson($person, $cohorts);

        return new Collection([
            ...$cohorts->filter(static fn (Cohort $cohort): bool => $cohort->seat?->state === CohortSeat::KEPT)->all(),
            ...$cohorts->groupBy('program_id')->map(static fn (Collection $ofProgram): ?Cohort => self::ofToday($ofProgram))->filter()->all(),
        ]);
    }

    /**
     * The cohort of the address. One that this reader does not know of answers as one that does not exist
     *
     * @throws ModelNotFoundException<Cohort>
     */
    public static function findBySlug(User $reader, Program $program, string $slug): Cohort
    {
        $cohort = $program->cohorts()->where('slug', $slug)->first()?->setRelation('program', $program)->setRelation('community', $program->community);
        if ($cohort === null || ! Gate::forUser($reader)->allows('view', $cohort)) {
            throw (new ModelNotFoundException)->setModel(Cohort::class, [$slug]);
        }
        CohortAccess::load($reader, $program, new Collection([$cohort]));

        return $cohort;
    }

    /**
     * The one of these that the person is in: the one that runs, else the next one, else the last one that ended. Of two, the latest entry
     *
     * @param  Collection<int, Cohort>  $cohorts
     */
    private static function ofToday(Collection $cohorts): ?Cohort
    {
        $rank = static fn (Cohort $cohort): array => [
            ...match ($cohort->phase()) {
                KnowiiCohortPhase::Running => [0, 0],
                KnowiiCohortPhase::Coming => [1, $cohort->starts_on->getTimestamp()],
                KnowiiCohortPhase::Ended => [2, -$cohort->ends_on->getTimestamp()],
            },
            -(float) $cohort->seat?->enteredAt?->getPreciseTimestamp(),
        ];

        return $cohorts->filter(static fn (Cohort $cohort): bool => $cohort->seat?->isIn() === true)
            ->sort(static fn (Cohort $one, Cohort $other): int => $rank($one) <=> $rank($other))->first();
    }
}
