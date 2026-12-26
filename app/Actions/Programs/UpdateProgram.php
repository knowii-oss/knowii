<?php

namespace App\Actions\Programs;

use App\Contracts\Programs\UpdatesPrograms;
use App\Events\Programs\ProgramsChanged;
use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class UpdateProgram implements UpdatesPrograms
{
    /**
     * Change the fields of a program (#1861, ADR 0085): the people who manage the spaces of the community. Only the fields of
     * the request change, and null clears one. The address (the slug) stays after a change of the title. A published program
     * keeps an outcome.
     */
    final public function update(User $user, Program $program, array $input): Program
    {
        Gate::forUser($user)->authorize('manage', [Program::class, $program->community]);

        ProgramInputRules::clean($input);
        /** @var array{title?: string, emoji?: string|null, outcome?: string|null, description?: string|null, expected_version?: int|string} $validated */
        $validated = Validator::make($input, [...ProgramInputRules::fields(false), ...ProgramInputRules::expectedVersion()])->validate();
        $expectedVersion = $validated[ProgramInputRules::FIELD_EXPECTED_VERSION] ?? null;
        unset($validated[ProgramInputRules::FIELD_EXPECTED_VERSION]);

        $saved = DB::transaction(static function () use ($program, $validated, $expectedVersion): Program {
            $stored = ProgramInputRules::lock($program, $expectedVersion);
            $stored->fill($validated);
            ProgramPublication::ensureStaysPublished($stored);
            // A request that changes nothing: another person keeps the version that they read
            if ($stored->isDirty()) {
                $stored->version++;
                $stored->save();
            }

            return $stored;
        });

        Log::info('Program updated', ['program' => $saved->cuid, 'fields' => array_keys($validated)]);
        if ($saved->wasChanged('version')) {
            ProgramsChanged::announce($saved);
        }

        return $saved;
    }
}
