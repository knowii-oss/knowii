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
 * The card of the home of a community (#1864, #1868): the program that a member goes on with, or, after the end of one, the
 * program that comes next, or the others that they can start
 */
final class RunningPrograms
{
    /**
     * A program whose open steps are all done waits for a manager, not for the person: the one before it can go on
     */
    private const int LOOKS_AT = 3;

    /**
     * How long the home says what comes next after a program
     */
    private const int DAYS_AFTER = 30;

    /**
     * The program that the person used last and did not complete, when a step is there to go on with. Without one, the
     * last one that waits for an event to come (#1865). One query for a person who has none; with one, the queries of one path
     * (ProgramPaths). An instance without programs has none (#1908)
     */
    public static function latest(User $member, Community $community): ?Program
    {
        return self::home($member, $community)['running'];
    }

    /**
     * `after` is there when no program runs: the program that the person completed last, in the last 30 days, with the first one
     * after it that they can start and did not start. When the team chose none, with the other programs that they can start and did
     * not start. The start of another program ends it
     *
     * @return array{running: Program|null, after: array{completed: Program, next: Program|null, others: Collection<int, Program>|null}|null}
     */
    public static function home(User $member, Community $community): array
    {
        $enrolments = Features::exists(KnowiiFeature::Programs)
            ? ProgramEnrolment::query()->where('user_id', $member->id)->where('community_id', $community->id)
                ->whereHas('program', static fn ($program) => $program->where('state', '!=', KnowiiProgramState::Draft))
                ->orderByDesc('last_activity_at')->orderByDesc('id')->get()
            : new Collection;
        $running = self::running($member, $community, $enrolments->whereNull('completed_at')->take(self::LOOKS_AT));

        return ['running' => $running, 'after' => $running === null ? self::after($member, $community, $enrolments) : null];
    }

    /**
     * @param  Collection<int, ProgramEnrolment>  $enrolments
     */
    private static function running(User $member, Community $community, Collection $enrolments): ?Program
    {
        if ($enrolments->isEmpty()) {
            return null;
        }

        $enrolments->load('program');
        $programs = new Collection($enrolments->map(static fn (ProgramEnrolment $enrolment): Program => $enrolment->program->setRelation('community', $community))->values()->all());
        ProgramPaths::load($member, $programs, false);

        return $programs->first(static fn (Program $program): bool => $program->progress?->next !== null)
            ?? $programs->first(static fn (Program $program): bool => ProgramProgress::nextEvent($program) !== null);
    }

    /**
     * @param  Collection<int, ProgramEnrolment>  $enrolments  Every start of the person in the community
     * @return array{completed: Program, next: Program|null, others: Collection<int, Program>|null}|null
     */
    private static function after(User $member, Community $community, Collection $enrolments): ?array
    {
        $last = $enrolments->whereNotNull('completed_at')->sortByDesc('completed_at')->first();
        $completedAt = $last?->completed_at;
        if ($last === null || $completedAt === null || $completedAt->lessThan(now()->subDays(self::DAYS_AFTER))
            || $enrolments->contains(static fn (ProgramEnrolment $other): bool => $other->started_at->greaterThan($completedAt))) {
            return null;
        }

        $completed = $last->load('program')->program->setRelation('community', $community);
        [$next, $others] = CommunityRoles::withKnownReader($member, $community, static function () use ($member, $completed): array {
            NextPrograms::load($member, $completed, false);
            $next = NextPrograms::toStart($completed);

            return [$next, $next === null ? NextPrograms::others($member, $completed) : null];
        });
        if ($next !== null) {
            return ['completed' => $completed, 'next' => $next, 'others' => null];
        }

        return $others === null || $others->isEmpty() ? null : ['completed' => $completed, 'next' => null, 'others' => $others];
    }
}
