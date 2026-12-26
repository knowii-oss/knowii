<?php

namespace App\Support;

use App\Enums\KnowiiProgramState;
use App\Enums\KnowiiSpaceType;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The day a person completed a program (#1864, design 4.2): every step that counts is done, and there is one. A step counts
 * when it is required and did not lose its target, closed or open: the rule of ProgramCounts. So the day does not depend on
 * what the person can read, and nothing here names the reader's access.
 */
final class ProgramCompletion
{
    /**
     * For a wrong press on the last step: later, an undo takes the mark and the day stays
     */
    private const int UNDO_HOURS = 24;

    /**
     * A step of the program that counts. Without a page and without an address, it lost its target
     */
    private const string COUNTING = 'program_steps.program_id = program_enrolments.program_id AND program_steps.required AND (program_steps.page_id IS NOT NULL OR program_steps.url IS NOT NULL)';

    /**
     * Whether the person did it: a lesson by `lesson_progress`, the rest by a mark. The type of the space decides now
     */
    private const string DONE = <<<'SQL'
        CASE
            WHEN program_steps.page_id IS NULL
                THEN EXISTS (SELECT 1 FROM program_marks WHERE program_marks.user_id = program_enrolments.user_id AND program_marks.program_step_id = program_steps.id)
            WHEN EXISTS (SELECT 1 FROM pages JOIN spaces ON spaces.id = pages.space_id WHERE pages.id = program_steps.page_id AND spaces.type = ?)
                THEN EXISTS (SELECT 1 FROM lesson_progress WHERE lesson_progress.user_id = program_enrolments.user_id AND lesson_progress.page_id = program_steps.page_id)
            ELSE EXISTS (SELECT 1 FROM program_marks WHERE program_marks.user_id = program_enrolments.user_id AND program_marks.page_id = program_steps.page_id)
        END
        SQL;

    /**
     * A step that counts is not done
     */
    private const string LEFT = 'EXISTS (SELECT 1 FROM program_steps WHERE '.self::COUNTING.' AND NOT '.self::DONE.')';

    /**
     * Write the day once for the programs that are complete now. The caller holds the person and the programs (ProgramLocks)
     *
     * @param  list<int>  $programIds
     */
    public static function settle(User $user, array $programIds, CarbonInterface $at): void
    {
        if ($programIds === []) {
            return;
        }

        self::enrolments($user, $programIds)
            ->whereNull('completed_at')
            // A draft waits: the next page load after its publication writes the day
            ->whereIn('program_id', DB::table('programs')->where('state', '!=', KnowiiProgramState::Draft)->select('id'))
            ->whereRaw('EXISTS (SELECT 1 FROM program_steps WHERE '.self::COUNTING.')')
            ->whereRaw('NOT '.self::LEFT, [KnowiiSpaceType::Course->value])
            ->update(['completed_at' => $at]);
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
     * The person took back the marks of these moments: the day that one of them wrote goes with it, when a step is left to
     * do now. An older or a newer mark never takes the day away, and no mark does it after a day: the person completed the
     * program then. The caller holds the person and the programs (ProgramLocks)
     *
     * @param  list<int>  $programIds
     * @param  list<string>  $moments
     */
    public static function takeBack(User $user, array $programIds, array $moments): void
    {
        if ($programIds === [] || $moments === []) {
            return;
        }

        self::enrolments($user, $programIds)
            ->whereIn('completed_at', $moments)
            ->where('completed_at', '>', now()->subHours(self::UNDO_HOURS))
            ->whereRaw(self::LEFT, [KnowiiSpaceType::Course->value])
            ->update(['completed_at' => null]);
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
