<?php

namespace App\Support;

use App\Exceptions\BusinessException;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The start of a program, and a change that a person makes in a program that they started (#1864, design 4.1): a mark on a step, on a stage or on a result.
 * A person who tries the program (#1881, ProgramContext::tries) marks its free lessons and pages, and has no start.
 */
final class StartedProgram
{
    public const string START_FIRST = 'Start the program first';

    public const string CANNOT_START = 'You cannot start this program';

    /**
     * Write the start of a person: the button "Start", or the entry into a cohort (#2063). A start that is there stays as it is. What the
     * person did before counts at once. The caller checks the door, and holds the person and the program (ProgramLocks)
     */
    public static function begin(User $user, int $communityId, int $programId): void
    {
        ProgramEnrolment::query()->insertOrIgnore([
            'user_id' => $user->id,
            'community_id' => $communityId,
            'program_id' => $programId,
            'started_at' => now(),
            'last_activity_at' => now(),
        ]);
        ProgramCompletion::settle($user, [$programId], now());
    }

    /**
     * Runs the change on the program as it is stored now, with its path for this person, when they started it
     *
     * @param  Closure(Program): void  $change
     * @param  bool  $orTries  Also for a person who tries the program: the change then says what they can do
     *
     * @throws AuthorizationException
     * @throws BusinessException
     */
    public static function change(User $user, Program $program, Closure $change, bool $orTries = false): void
    {
        DB::transaction(static function () use ($user, $program, $change, $orTries): void {
            ProgramLocks::member($user, $program->community_id);
            $stored = ProgramLocks::program($program);
            // As it is stored now: a manager can take the program back to a draft meanwhile
            if (! Gate::forUser($user)->allows('view', $stored)) {
                throw (new ModelNotFoundException)->setModel(Program::class, [$stored->cuid]);
            }
            ProgramPaths::load($user, new Collection([$stored]), false);
            if ($stored->progress?->startedAt === null) {
                if (! ProgramContext::tries($user, $stored, hasStarted: false)) {
                    throw new BusinessException(self::START_FIRST);
                }
                // "Start the program first" is no help for a person whom its door does not let in
                if (! $orTries) {
                    throw new AuthorizationException(self::CANNOT_START);
                }
            }

            $change($stored);
            // No row for a person who tries
            ProgramEnrolment::query()->where('user_id', $user->id)->where('program_id', $stored->id)->update(['last_activity_at' => now()]);
        }, ProgramLocks::ATTEMPTS);
    }
}
