<?php

namespace App\Actions\Programs;

use App\Constants;
use App\Contracts\Programs\UpdatesPrograms;
use App\Events\Programs\ProgramsChanged;
use App\Exceptions\BusinessException;
use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class UpdateProgram implements UpdatesPrograms
{
    public const string START_HERE_IS_FULL = '"Start here" has '.Constants::MAX_PROGRAMS_TO_START_HERE.' programs already. Take one out first';

    /**
     * Change the fields of a program (#1861, ADR 0085): the people who manage the spaces of the community. Only the fields of
     * the request change, and null clears one. The address (the slug) stays after a change of the title. A published program
     * keeps an outcome. `start_here_for` puts the program in the list "Start here" (#1864), which stays short.
     *
     * With `stages`, the request also replaces the path, with the rules of SaveProgramPath: the words and the path are saved
     * together or not at all, and the version rises once.
     */
    final public function update(User $user, Program $program, array $input): Program
    {
        Gate::forUser($user)->authorize('manage', [Program::class, $program->community]);

        ProgramInputRules::clean($input);
        /** @var array{title?: string, emoji?: string|null, outcome?: string|null, description?: string|null, start_here_for?: string|null, expected_version?: int|string} $validated */
        $validated = Validator::make($input, [...ProgramInputRules::fields(false), ...ProgramInputRules::expectedVersion()])->validate();
        $expectedVersion = $validated[ProgramInputRules::FIELD_EXPECTED_VERSION] ?? null;
        unset($validated[ProgramInputRules::FIELD_EXPECTED_VERSION]);

        $stages = array_key_exists('stages', $input) ? ProgramPathInputRules::validate(['stages' => $input['stages']])['stages'] : null;

        $saved = DB::transaction(static function () use ($user, $program, $validated, $expectedVersion, $stages): Program {
            $startsHere = ($validated['start_here_for'] ?? null) !== null;
            $stored = ProgramInputRules::lock($program, $expectedVersion, $startsHere);
            if ($startsHere && $stored->start_here_for === null) {
                self::ensureRoomToStartHere($stored);
            }
            $stored->fill($validated);
            $newPath = $stages !== null && SaveProgramPath::write($user, $stored, $stages);
            ProgramPublication::ensureStaysPublished($stored);
            // A request that changes nothing: another person keeps the version that they read
            if ($newPath || $stored->isDirty()) {
                $stored->version++;
                $stored->save();
            }

            return $stored;
        }, SaveProgramPath::ATTEMPTS);

        Log::info('Program updated', ['program' => $saved->cuid, 'fields' => [...array_keys($validated), ...($stages === null ? [] : ['stages'])]]);
        if ($saved->wasChanged('version')) {
            ProgramsChanged::announce($saved);
        }

        return $saved;
    }

    /**
     * The caller holds the row of the community, so two managers cannot pass the limit together. A draft takes its place too
     *
     * @throws BusinessException
     */
    private static function ensureRoomToStartHere(Program $program): void
    {
        $marked = Program::query()->where('community_id', $program->community_id)->whereNotNull('start_here_for')->count();
        if ($marked >= Constants::MAX_PROGRAMS_TO_START_HERE) {
            throw new BusinessException(self::START_HERE_IS_FULL, errors: ['start_here_for' => [self::START_HERE_IS_FULL]]);
        }
    }
}
