<?php

namespace App\Support;

use App\Enums\KnowiiProgramState;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\User;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The day a person completed a program (#1864, design 4.2): every step that counts is done, and there is one. What counts
 * depends on what the person can open (ProgramCounts), so their own path decides, as ProgramPaths gives it to a member: the
 * day, the numbers of the page and "Continue" always say the same.
 */
final class ProgramCompletion
{
    /**
     * For a wrong press on the last step: later, an undo takes the mark and the day stays
     */
    private const int UNDO_HOURS = 24;

    /**
     * Write the day once for the programs that are complete now. The caller holds the person and the programs (ProgramLocks)
     *
     * @param  list<int>  $programIds
     */
    public static function settle(User $user, array $programIds, CarbonInterface $at): void
    {
        // A draft waits: the next page load after its publication writes the day
        $open = self::enrolments($user, $programIds)->whereNull('completed_at')
            ->whereIn('program_id', DB::table('programs')->where('state', '!=', KnowiiProgramState::Draft)->select('id'));
        $complete = self::among($user, $open, self::isComplete(...));
        if ($complete !== []) {
            self::enrolments($user, $complete)->whereNull('completed_at')->update(['completed_at' => $at]);
        }
    }

    /**
     * For a page load: a program can become complete without a mark, when the managers take the last open step out
     */
    public static function settleNow(User $user, Program $program): void
    {
        DB::transaction(static function () use ($user, $program): void {
            ProgramLocks::member($user, $program->community_id);
            self::settle($user, [ProgramLocks::program($program)->id], now());
        }, ProgramLocks::ATTEMPTS);
    }

    /**
     * The person took back the marks of these moments: the day that one of them wrote goes with it, when the program is not
     * complete any more. An older or a newer mark never takes the day away, and no mark does it after a day: the person completed the
     * program then. The caller holds the person and the programs (ProgramLocks)
     *
     * @param  list<int>  $programIds
     * @param  list<string>  $moments
     */
    public static function takeBack(User $user, array $programIds, array $moments): void
    {
        if ($moments === []) {
            return;
        }

        $undone = self::enrolments($user, $programIds)->whereIn('completed_at', $moments)->where('completed_at', '>', now()->subHours(self::UNDO_HOURS));
        $stay = self::among($user, clone $undone, self::isComplete(...));
        $undone->whereNotIn('program_id', $stay)->update(['completed_at' => null]);
    }

    private static function isComplete(Program $program): bool
    {
        return $program->progress?->isComplete($program) === true;
    }

    /**
     * The programs of these starts for which the test holds, with their path as this person gets it now
     *
     * @param  Builder<ProgramEnrolment>  $enrolments
     * @param  Closure(Program): bool  $test
     * @return list<int> The ids of the programs
     */
    private static function among(User $user, Builder $enrolments, Closure $test): array
    {
        $programs = Program::query()->whereIn('id', $enrolments->select('program_id'))->get();
        if ($programs->isEmpty()) {
            return [];
        }
        // The path of a member, for the people who write the program too: the day is about what a member does
        ProgramPaths::load($user, $programs, false);

        return array_values($programs->filter($test)->map(static fn (Program $program): int => $program->id)->all());
    }

    /**
     * @param  list<int>  $programIds
     * @return Builder<ProgramEnrolment>
     */
    private static function enrolments(User $user, array $programIds): Builder
    {
        return ProgramEnrolment::query()->where('user_id', $user->id)->whereIn('program_id', $programIds);
    }
}
