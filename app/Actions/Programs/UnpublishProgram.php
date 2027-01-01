<?php

namespace App\Actions\Programs;

use App\Contracts\Programs\UnpublishesPrograms;
use App\Enums\KnowiiProgramState;
use App\Events\Programs\ProgramsChanged;
use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class UnpublishProgram implements UnpublishesPrograms
{
    /**
     * Take a published program back to draft (#1863, ADR 0085): the people who manage the spaces of the community. The members
     * no longer see it. A second request changes nothing. The date of the first publication stays,
     * and the version rises. A program with a cohort stays published (#2062).
     */
    final public function unpublish(User $user, Program $program): Program
    {
        Gate::forUser($user)->authorize('manage', [Program::class, $program->community]);

        return DB::transaction(static function () use ($user, $program): Program {
            $stored = ProgramInputRules::lock($user, $program);
            if ($stored->state !== KnowiiProgramState::Published) {
                return $stored;
            }
            ProgramInputRules::ensureNoCohort($stored);

            $stored->update(['state' => KnowiiProgramState::Draft, 'version' => $stored->version + 1]);
            Log::info('Program taken back to draft', ['program' => $stored->cuid]);
            // The members saw it until now, so this change of a draft is for them
            ProgramsChanged::dispatch($stored->community->cuid);

            return $stored;
        });
    }
}
