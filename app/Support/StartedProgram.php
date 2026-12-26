<?php

namespace App\Support;

use App\Exceptions\BusinessException;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * A change that a person makes in a program that they started (#1864, design 4.1): a mark on a step, on a stage or on a result
 */
final class StartedProgram
{
    public const string START_FIRST = 'Start the program first';

    /**
     * Runs the change on the program as it is stored now, with its path for this person, when they started it
     *
     * @param  Closure(Program): void  $change
     *
     * @throws BusinessException
     */
    public static function change(User $user, Program $program, Closure $change): void
    {
        DB::transaction(static function () use ($user, $program, $change): void {
            ProgramLocks::member($user, $program->community_id);
            $stored = ProgramLocks::program($program);
            // As it is stored now: a manager can take the program back to a draft meanwhile
            if (! Gate::forUser($user)->allows('view', $stored)) {
                throw (new ModelNotFoundException)->setModel(Program::class, [$stored->cuid]);
            }
            ProgramPaths::load($user, new Collection([$stored]), false);
            if ($stored->progress?->startedAt === null) {
                throw new BusinessException(self::START_FIRST);
            }

            $change($stored);
            ProgramEnrolment::query()->where('user_id', $user->id)->where('program_id', $stored->id)->update(['last_activity_at' => now()]);
        }, ProgramLocks::ATTEMPTS);
    }
}
