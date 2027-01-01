<?php

namespace App\Actions\Programs;

use App\Constants;
use App\Contracts\Programs\CreatesPrograms;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiProgramDoor;
use App\Enums\KnowiiProgramState;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use App\Support\PlanGate;
use App\Support\ProgramAccess;
use App\Support\RightOfNow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class CreateProgram implements CreatesPrograms
{
    public const string PERSONAL_COMMUNITY = 'A personal community has no programs';

    /**
     * Create a program (#1861, ADR 0085), a draft at the end of the list: the people who manage the spaces of the community.
     * The title is enough. With `stages`, the program comes with its path (SaveProgramPath), and with `start_here_for` it takes a
     * place in "Start here". Without `door`, every member can start it (#1867). The plan of the community has to have programs (#1910). A person who is not a member gets the answer of a community that does not exist.
     */
    final public function create(User $user, Community $community, array $input): Program
    {
        ProgramAccess::ensureMember($user, $community);
        // Only its owner comes here
        if ($community->visibility === KnowiiCommunityVisibility::Personal) {
            throw new BusinessException(self::PERSONAL_COMMUNITY);
        }
        Gate::forUser($user)->authorize('manage', [Program::class, $community]);

        ProgramInputRules::clean($input);
        /** @var array{title: string, emoji?: string|null, outcome?: string|null, description?: string|null, start_here_for?: string|null, door?: string, access_groups?: list<string>, way_in_name?: string|null, way_in_url?: string|null, next_programs?: list<array{program: string, for_whom: string}>} $validated */
        $validated = Validator::make($input, ProgramInputRules::fields(true))->validate();

        $stages = array_key_exists('stages', $input) ? ProgramPathInputRules::validate(['stages' => $input['stages']])['stages'] : null;

        $program = DB::transaction(static function () use ($user, $community, $validated, $stages): Program {
            // Two creates at once cannot pass the limit, take one slug or take one place
            $gate = PlanGate::lockForPlan($community, isAlone: true);
            Gate::forUser(RightOfNow::person($user))->authorize('manage', [Program::class, $gate->community]);
            if ($community->programs()->count() >= Constants::MAX_PROGRAMS_PER_COMMUNITY) {
                throw new BusinessException('A community can have at most '.Constants::MAX_PROGRAMS_PER_COMMUNITY.' programs');
            }
            $gate->programs($user);
            if (($validated['start_here_for'] ?? null) !== null) {
                ProgramInputRules::ensureRoomToStartHere($community->id);
            }
            $last = $community->programs()->max('position');

            // Every field is set here: the answer holds them all (data rule 7)
            $created = $community->programs()->make([
                'title' => $validated['title'],
                'emoji' => $validated['emoji'] ?? null,
                'outcome' => $validated['outcome'] ?? null,
                'description' => $validated['description'] ?? null,
                'start_here_for' => $validated['start_here_for'] ?? null,
                'door' => KnowiiProgramDoor::from($validated['door'] ?? KnowiiProgramDoor::Members->value),
                'way_in_name' => $validated['way_in_name'] ?? null,
                'way_in_url' => $validated['way_in_url'] ?? null,
                'state' => KnowiiProgramState::Draft,
                'position' => is_numeric($last) ? (int) $last + 1 : 0,
                'version' => 1,
                'published_at' => null,
            ]);
            ProgramDoor::setWayIn($created);
            $created->save();
            $created->setRelation('community', $community);
            ProgramDoor::writeGroups($created, $validated['access_groups'] ?? null);
            ProgramNext::write($created, $validated['next_programs'] ?? null);
            if ($stages !== null) {
                SaveProgramPath::write($user, $created, $stages, $gate);
            }

            return $created;
        }, SaveProgramPath::ATTEMPTS);

        Log::info('Program created', ['community' => $community->cuid, 'program' => $program->cuid]);

        return $program;
    }
}
