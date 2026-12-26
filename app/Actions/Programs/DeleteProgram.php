<?php

namespace App\Actions\Programs;

use App\Contracts\Programs\DeletesPrograms;
use App\Events\Programs\ProgramsChanged;
use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class DeleteProgram implements DeletesPrograms
{
    /**
     * Delete a program with its path (#1861, ADR 0085): the people who manage the spaces of the community. What the steps
     * point at stays. Nothing undoes it.
     */
    final public function delete(User $user, Program $program): void
    {
        Gate::forUser($user)->authorize('manage', [Program::class, $program->community]);

        // The stored state decides who hears of it: another manager can publish the program meanwhile
        $deleted = DB::transaction(static function () use ($program): Program {
            $stored = ProgramInputRules::lock($program);
            $stored->delete();

            return $stored;
        });

        Log::info('Program deleted', ['program' => $deleted->cuid]);
        ProgramsChanged::announce($deleted);
    }
}
