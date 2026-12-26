<?php

namespace App\Actions\Programs;

use App\Contracts\Programs\PublishesPrograms;
use App\Enums\KnowiiProgramState;
use App\Events\Programs\ProgramsChanged;
use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class PublishProgram implements PublishesPrograms
{
    /**
     * Show a program to the members (#1861, ADR 0085): the people who manage the spaces of the community. A second publish
     * changes nothing. The date is the one of the first publication, and the version stays: the words did not change.
     */
    final public function publish(User $user, Program $program): Program
    {
        Gate::forUser($user)->authorize('manage', [Program::class, $program->community]);

        return DB::transaction(static function () use ($program): Program {
            $stored = ProgramInputRules::lock($program);
            if ($stored->state === KnowiiProgramState::Published) {
                return $stored;
            }

            ProgramPublication::ensureCanBePublished($stored);
            // The version rises with the state: a save from the draft would put its changes before every member
            $stored->update(['state' => KnowiiProgramState::Published, 'published_at' => $stored->published_at ?? now(), 'version' => $stored->version + 1]);
            Log::info('Program published', ['program' => $stored->cuid]);
            ProgramsChanged::announce($stored);

            return $stored;
        });
    }
}
