<?php

namespace App\Actions\Programs;

use App\Contracts\Programs\UpdatesPrograms;
use App\Enums\KnowiiProgramState;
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
    /**
     * Change the fields of a program (#1861, ADR 0085): the people who manage the spaces of the community. Only the fields of
     * the request change, and null clears one. The address (the slug) stays after a change of the title. A published program
     * keeps an outcome. `start_here_for` puts the program in the list "Start here" (#1864), which stays short.
     * `door` says who can start it, `access_groups` is the whole list of its groups, and `way_in_name` with `way_in_url` is the
     * link for the others (#1867): the door `members` clears the groups and the link. `next_programs` is the whole list of what
     * comes next (#1868).
     *
     * With `stages`, the request also replaces the path, with the rules of SaveProgramPath: the words and the path are saved
     * together or not at all, and the version rises once.
     */
    final public function update(User $user, Program $program, array $input): Program
    {
        Gate::forUser($user)->authorize('manage', [Program::class, $program->community]);

        ProgramInputRules::clean($input);
        /** @var array{title?: string, emoji?: string|null, outcome?: string|null, description?: string|null, start_here_for?: string|null, door?: string, access_groups?: list<string>, way_in_name?: string|null, way_in_url?: string|null, next_programs?: list<array{program: string, for_whom: string}>, expected_version?: int|string} $validated */
        $validated = Validator::make($input, [...ProgramInputRules::fields(false), ...ProgramInputRules::expectedVersion()])->validate();
        $expectedVersion = $validated[ProgramInputRules::FIELD_EXPECTED_VERSION] ?? null;
        unset($validated[ProgramInputRules::FIELD_EXPECTED_VERSION]);

        $stages = array_key_exists('stages', $input) ? ProgramPathInputRules::validate(['stages' => $input['stages']])['stages'] : null;

        // The groups of the door and the list of what comes next are no field of the row
        $fields = $validated;
        unset($fields['access_groups'], $fields['next_programs']);

        $saved = DB::transaction(static function () use ($user, $program, $validated, $fields, $expectedVersion, $stages): Program {
            $startsHere = ($validated['start_here_for'] ?? null) !== null;
            $holdsPrograms = $startsHere || array_key_exists('next_programs', $validated);
            // Only a path asks the plan, so a correction of the words alone does not wait for one
            [$stored, $gate] = $stages === null
                ? [ProgramInputRules::lock($user, $program, $expectedVersion, $holdsPrograms), null]
                : ProgramInputRules::lockWithGate($user, $program, $expectedVersion, $holdsPrograms);
            if ($startsHere && $stored->state === KnowiiProgramState::Archived) {
                throw new BusinessException(ProgramInputRules::ARCHIVED_STARTS_NOBODY, errors: ['start_here_for' => [ProgramInputRules::ARCHIVED_STARTS_NOBODY]]);
            }
            if ($startsHere && $stored->start_here_for === null) {
                ProgramInputRules::ensureRoomToStartHere($stored->community_id);
            }
            // The groups can go by themselves: the managers can still save the rest
            $hadNobody = $stored->hasDoorWithoutGroup();
            $stored->fill($fields);
            ProgramDoor::setWayIn($stored);
            $newDoor = ProgramDoor::writeGroups($stored, $validated['access_groups'] ?? null);
            $newNext = ProgramNext::write($stored, $validated['next_programs'] ?? null);
            $newPath = $stages !== null && $gate !== null && SaveProgramPath::write($user, $stored, $stages, $gate);
            ProgramPublication::ensureStaysPublished($stored);
            if (! $hadNobody) {
                ProgramPublication::ensureKeepsAGroup($stored);
            }
            // A request that changes nothing: another person keeps the version that they read
            if ($newPath || $newDoor || $newNext || $stored->isDirty()) {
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
}
