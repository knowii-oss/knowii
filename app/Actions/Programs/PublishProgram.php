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
use Illuminate\Support\Facades\Validator;

class PublishProgram implements PublishesPrograms
{
    /**
     * Show a program to the members (#1861, ADR 0085): the people who manage the spaces of the community. A second publish
     * changes nothing. An archived program comes back with the same checks (#1868). The date is the one of the first publication. With `expected_version`, only the version that the person
     * read becomes public. The plan of the community has to have programs (#1910).
     */
    final public function publish(User $user, Program $program, array $input = []): Program
    {
        Gate::forUser($user)->authorize('manage', [Program::class, $program->community]);

        /** @var array{expected_version?: int|string} $validated */
        $validated = Validator::make($input, ProgramInputRules::expectedVersion())->validate();
        $expectedVersion = $validated[ProgramInputRules::FIELD_EXPECTED_VERSION] ?? null;

        return DB::transaction(static function () use ($user, $program, $expectedVersion): Program {
            [$stored, $gate] = ProgramInputRules::lockWithGate($user, $program, $expectedVersion, $program->state === KnowiiProgramState::Archived);
            if ($stored->state === KnowiiProgramState::Published) {
                return $stored;
            }

            $gate->publication($user);
            ProgramPublication::ensureCanBePublished($stored);
            // The order of the managers leaves the archived programs out (#1868): one that comes back is the last
            $last = $stored->state === KnowiiProgramState::Archived ? $stored->community->programs()->max('position') : null;
            // The version rises with the state: a save from the draft would put its changes before every member
            $stored->update([...(is_numeric($last) ? ['position' => (int) $last + 1] : []), 'state' => KnowiiProgramState::Published, 'published_at' => $stored->published_at ?? now(), 'version' => $stored->version + 1]);
            Log::info('Program published', ['program' => $stored->cuid]);
            ProgramsChanged::announce($stored);

            return $stored;
        });
    }
}
