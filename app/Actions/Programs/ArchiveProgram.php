<?php

namespace App\Actions\Programs;

use App\Contracts\Programs\ArchivesPrograms;
use App\Enums\KnowiiProgramState;
use App\Events\Programs\ProgramsChanged;
use App\Exceptions\BusinessException;
use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class ArchiveProgram implements ArchivesPrograms
{
    public const string NOT_PUBLISHED = 'Publish the program first. The members never saw this draft';

    /**
     * Archive a published program (#1868, ADR 0085): the people who manage the spaces of the community. It leaves the catalog,
     * "Start here" and what comes next after another program, and nobody can start it. The people who started it go on. A
     * second request changes nothing. The version rises.
     */
    final public function archive(User $user, Program $program): Program
    {
        Gate::forUser($user)->authorize('manage', [Program::class, $program->community]);

        return DB::transaction(static function () use ($user, $program): Program {
            $stored = ProgramInputRules::lock($user, $program);
            if ($stored->state === KnowiiProgramState::Archived) {
                return $stored;
            }
            if ($stored->state !== KnowiiProgramState::Published) {
                throw new BusinessException(self::NOT_PUBLISHED);
            }

            // Its place in "Start here" is free for another program
            $stored->update(['state' => KnowiiProgramState::Archived, 'start_here_for' => null, 'version' => $stored->version + 1]);
            Log::info('Program archived', ['program' => $stored->cuid]);
            ProgramsChanged::announce($stored);

            return $stored;
        });
    }
}
