<?php

namespace App\Actions\Programs;

use App\Contracts\Programs\FollowsPrograms;
use App\Exceptions\ProgressQueryException;
use App\Models\Program;
use App\Models\ProgramEnrolment;
use App\Models\ProgramMark;
use App\Models\ProgramStep;
use App\Models\User;
use App\Support\ProgramCompletion;
use App\Support\ProgramLocks;
use App\Support\ProgramPaths;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * A member starts a program, goes on and leaves it (#1864, design 4.3 and 4.4). The progress is private to the person: these
 * calls write no log line, send no live event and do not touch the row of the program, so nobody else can tell that they ran.
 */
class FollowProgram implements FollowsPrograms
{
    /**
     * @throws AuthorizationException
     */
    final public function start(User $user, Program $program): void
    {
        Gate::forUser($user)->authorize('start', $program);

        DB::transaction(static function () use ($user, $program): void {
            ProgramLocks::member($user, $program->community_id);
            // As it is stored now: a manager can take the program back to a draft meanwhile
            $stored = ProgramLocks::program($program);
            Gate::forUser($user)->authorize('start', $stored);

            ProgramEnrolment::query()->insertOrIgnore([
                'user_id' => $user->id,
                'community_id' => $stored->community_id,
                'program_id' => $stored->id,
                'started_at' => now(),
                'last_activity_at' => now(),
            ]);
            // What the person did before counts at once
            ProgramCompletion::settle($user, [$stored->id], now());
        }, ProgramLocks::ATTEMPTS);
    }

    final public function leave(User $user, Program $program, bool $forget): void
    {
        DB::transaction(static function () use ($user, $program, $forget): void {
            ProgramLocks::member($user, $program->community_id);
            $stored = ProgramLocks::program($program);
            ProgramEnrolment::query()->where('user_id', $user->id)->where('program_id', $stored->id)->delete();

            if ($forget) {
                self::forget($user, $stored);
            }
        }, ProgramLocks::ATTEMPTS);
    }

    final public function next(User $user, Program $program, bool $opens): ?ProgramStep
    {
        if (! $opens) {
            return self::nextOf($user, $program);
        }

        return DB::transaction(static function () use ($user, $program): ?ProgramStep {
            ProgramLocks::member($user, $program->community_id);
            $stored = ProgramLocks::program($program);
            $step = self::nextOf($user, $stored);
            if ($step !== null) {
                self::open($user, $stored, $step->id);
            }

            return $step;
        }, ProgramLocks::ATTEMPTS);
    }

    final public function visited(User $user, Program $program, int $stepId): void
    {
        try {
            DB::transaction(static function () use ($user, $program, $stepId): void {
                ProgramLocks::member($user, $program->community_id);
                $stored = ProgramLocks::program($program);
                if (! $stored->isDraft() && ProgramStep::query()->whereKey($stepId)->where('program_id', $stored->id)->exists()) {
                    self::open($user, $stored, $stepId);
                }
            }, ProgramLocks::ATTEMPTS);
        } catch (ModelNotFoundException) {
            // The person left the community, or the program is gone
        } catch (QueryException $e) {
            // Also a query on a table that is not one of the progress: its values are the person and the program
            throw ProgressQueryException::without($e);
        }
    }

    /**
     * Nothing for a person who did not start the program
     */
    private static function open(User $user, Program $program, int $stepId): void
    {
        ProgramEnrolment::query()->where('user_id', $user->id)->where('program_id', $program->id)
            ->update(['last_step_id' => $stepId, 'last_activity_at' => now()]);
    }

    private static function nextOf(User $user, Program $program): ?ProgramStep
    {
        ProgramPaths::load($user, new Collection([$program]), false);

        return $program->progress?->startedAt === null ? null : $program->progress->next;
    }

    /**
     * The marks on the steps of this program, and on its pages that no other program of the person holds. The marks on a page
     * that no program holds any more go too: the person has no other place to take them back
     */
    private static function forget(User $user, Program $program): void
    {
        $others = ProgramEnrolment::query()->where('user_id', $user->id)->select('program_id');

        ProgramMark::query()->where('user_id', $user->id)->where('community_id', $program->community_id)
            ->where(static fn (Builder $mark): Builder => $mark
                ->whereIn('program_step_id', ProgramStep::query()->where('program_id', $program->id)->select('id'))
                ->orWhere(static fn (Builder $page): Builder => $page
                    ->whereNotNull('page_id')
                    ->whereNotExists(ProgramStep::query()->whereColumn('program_steps.page_id', 'program_marks.page_id')->whereIn('program_id', $others))
                    ->where(static fn (Builder $held): Builder => $held
                        ->whereExists(ProgramStep::query()->whereColumn('program_steps.page_id', 'program_marks.page_id')->where('program_id', $program->id))
                        ->orWhereNotExists(ProgramStep::query()->whereColumn('program_steps.page_id', 'program_marks.page_id')))))
            ->delete();
    }
}
