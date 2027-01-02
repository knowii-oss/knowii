<?php

namespace App\Support;

use App\Enums\KnowiiCohortEnd;
use App\Enums\KnowiiCohortEntry;
use App\Enums\KnowiiCohortRefusal;
use App\Enums\KnowiiCohortState;
use App\Models\Cohort;
use App\Models\CohortHost;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * One person and one cohort (#2063, ADR 0108): are they in it, is a place kept for them, and can they enter now. One query for all the cohorts
 * of an answer, whatever the number of their people. The entry asks it too, under its locks: so the page never offers what the entry refuses.
 */
final readonly class CohortSeat
{
    public const string IN = 'in';

    public const string HOST = 'host';

    public const string KEPT = 'kept';

    public const string NONE = 'none';

    /**
     * @param  self::IN|self::HOST|self::KEPT|self::NONE  $state
     * @param  ?string  $keptBy  The name of the person who keeps the place, when this person gets it
     * @param  int  $people  How many people are in it
     * @param  int  $kept  How many places are kept for people who did not answer
     * @param  ?KnowiiCohortRefusal  $refusal  Why the person cannot enter now. Null: they can, or they are in it
     */
    private function __construct(
        public string $state,
        public ?string $keptBy,
        public ?CarbonImmutable $enteredAt,
        public ?CarbonImmutable $noticeAt,
        public ?int $noticeVersion,
        public int $people,
        public int $kept,
        public ?KnowiiCohortRefusal $refusal,
    ) {}

    public function isIn(): bool
    {
        return $this->state === self::IN;
    }

    public function canEnter(): bool
    {
        return ! $this->isIn() && $this->refusal === null;
    }

    /**
     * Set the seat of this person on each cohort, with its program
     *
     * @param  Collection<int, Cohort>  $cohorts
     */
    public static function load(User $person, Collection $cohorts): void
    {
        $rows = self::rows($person, $cohorts->modelKeys());
        /** @var array<int, bool> $canStart The door of the program, asked once for each program and only when it counts */
        $canStart = [];
        foreach ($cohorts as $cohort) {
            $row = $rows[$cohort->id] ?? null;
            if ($row === null) {
                // Somebody deleted the cohort since it was read: the next answer does not have it
                continue;
            }
            $state = match (true) {
                $row['is_host'] => self::HOST,
                $row['entered_at'] !== null && $row['end_reason'] === null => self::IN,
                $row['is_kept'] => self::KEPT,
                default => self::NONE,
            };
            $cohort->seat = new self(
                $state,
                $state === self::KEPT ? $row['kept_by'] : null,
                ...($state === self::IN ? [self::date($row['entered_at']), self::date($row['notice_at']), $row['notice_version']] : [null, null, null]),
                people: $row['people'],
                kept: $row['kept'],
                refusal: $state === self::IN ? null : self::refusalFor($cohort, $state, $row, static function () use ($person, $cohort, &$canStart): bool {
                    return $canStart[$cohort->program_id] ??= Gate::forUser($person)->allows('start', $cohort->program);
                }),
            );
        }
    }

    /**
     * The first rule that says no. A kept place passes by the door, the last day of the entry and the number of places: it is one of the places,
     * and the host let the person in
     *
     * @param  array{end_reason: ?string, people: int, kept: int}  $row
     * @param  callable(): bool  $canStart
     */
    private static function refusalFor(Cohort $cohort, string $state, array $row, callable $canStart): ?KnowiiCohortRefusal
    {
        return match (true) {
            $state === self::HOST => KnowiiCohortRefusal::IsHost,
            $cohort->state === KnowiiCohortState::Draft => KnowiiCohortRefusal::Draft,
            $cohort->hasEnded() => KnowiiCohortRefusal::Ended,
            $cohort->state === KnowiiCohortState::Closed => KnowiiCohortRefusal::Closed,
            $state === self::KEPT => null,
            $row['end_reason'] === KnowiiCohortEnd::TakenOut->value => KnowiiCohortRefusal::TakenOut,
            $cohort->entry !== KnowiiCohortEntry::Door => KnowiiCohortRefusal::Named,
            $cohort->entryIsOver() => KnowiiCohortRefusal::EntryOver,
            ! $canStart() => KnowiiCohortRefusal::ProgramDoor,
            $cohort->places !== null && $cohort->places <= $row['people'] + $row['kept'] => KnowiiCohortRefusal::Full,
            default => null,
        };
    }

    /**
     * @param  array<int|string>  $cohortIds
     * @return array<int, array{is_host: bool, is_kept: bool, kept_by: ?string, entered_at: ?string, notice_at: ?string, notice_version: ?int, end_reason: ?string, people: int, kept: int}>
     */
    private static function rows(User $person, array $cohortIds): array
    {
        $rows = DB::table('cohorts')->whereIn('cohorts.id', $cohortIds)
            ->leftJoin('cohort_members as mine', static fn (JoinClause $join) => $join->on('mine.cohort_id', 'cohorts.id')->where('mine.user_id', $person->id))
            ->leftJoin('cohort_places as place', static fn (JoinClause $join) => $join->on('place.cohort_id', 'cohorts.id')->where('place.user_id', $person->id)->whereNull('place.declined_at'))
            ->leftJoin('users as giver', static fn (JoinClause $join) => $join->on('giver.id', 'place.given_by_id')
                ->whereNotExists(DB::table('user_blocks')->where('blocker_id', $person->id)->whereColumn('blocked_id', 'giver.id')))
            ->select(['cohorts.id', 'mine.entered_at', 'mine.notice_at', 'mine.notice_version', 'mine.end_reason', 'giver.name as kept_by'])
            ->selectRaw('place.id IS NOT NULL AS is_kept')
            ->selectSub(self::count(CohortMember::query()->whereNull('ended_at')->toBase()), 'people')
            ->selectSub(self::count(CohortPlace::query()->whereNull('declined_at')->toBase()), 'kept')
            ->selectSub(self::count(CohortHost::query()->where('user_id', $person->id)->toBase()), 'hosts')
            ->get();

        $seats = [];
        foreach ($rows as $row) {
            /** @var object{id: int, entered_at: ?string, notice_at: ?string, notice_version: ?int, end_reason: ?string, kept_by: ?string, is_kept: bool, people: int, kept: int, hosts: int} $row */
            $seats[$row->id] = [
                'is_host' => $row->hosts > 0,
                'is_kept' => $row->is_kept,
                'kept_by' => $row->kept_by,
                'entered_at' => $row->entered_at,
                'notice_at' => $row->notice_at,
                'notice_version' => $row->notice_version,
                'end_reason' => $row->end_reason,
                'people' => $row->people,
                'kept' => $row->kept,
            ];
        }

        return $seats;
    }

    private static function count(Builder $of): Builder
    {
        return $of->selectRaw('count(*)')->whereColumn('cohort_id', 'cohorts.id');
    }

    private static function date(?string $at): ?CarbonImmutable
    {
        return $at === null ? null : CarbonImmutable::parse($at);
    }
}
