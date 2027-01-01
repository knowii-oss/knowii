<?php

namespace App\Actions\Programs;

use App\Constants;
use App\Enums\KnowiiCohortRefusal;
use App\Enums\KnowiiProgramDoor;
use App\Exceptions\BusinessException;
use App\Exceptions\ConflictException;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use App\Rules\WholeNumber;
use App\Support\PlainText;
use App\Support\PlanGate;
use App\Support\RightOfNow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * The fields of a program (#1861, ADR 0085), and the version that a client read before its change
 */
final class ProgramInputRules
{
    public const string START_HERE_IS_FULL = '"Start here" has '.Constants::MAX_PROGRAMS_TO_START_HERE.' programs already. Take one out first';

    public const string ARCHIVED_STARTS_NOBODY = 'An archived program has no place in "Start here". Publish it again first';

    /**
     * What a request can write of a program, but for its path
     */
    public const array FIELDS = ['title', 'emoji', 'outcome', 'description', 'start_here_for', 'door', 'access_groups', 'way_in_name', 'way_in_url', 'next_programs'];

    public const string FIELD_EXPECTED_VERSION = 'expected_version';

    public const string CHANGED_MEANWHILE = 'Another person changed this program in the meantime. Nothing was saved';

    /**
     * Every text of a program is plain text (ADR 0069)
     *
     * @param  array<mixed>  $input
     */
    public static function clean(array &$input): void
    {
        PlainText::clean($input, ['title', 'emoji', 'outcome', 'start_here_for', 'way_in_name', 'way_in_url'], ['description']);
        if (is_array($input['next_programs'] ?? null)) {
            foreach ($input['next_programs'] as $key => $entry) {
                if (is_array($entry)) {
                    PlainText::clean($entry, ['for_whom']);
                    $input['next_programs'][$key] = $entry;
                }
            }
        }
    }

    /**
     * @return array<string, list<string|Enum>>
     */
    public static function fields(bool $isNew): array
    {
        return [
            'title' => [$isNew ? 'required' : 'sometimes', ...($isNew ? [] : ['required']), 'string', 'min:'.Constants::MIN_LENGTH_PROGRAM_TITLE, 'max:'.Constants::MAX_LENGTH_PROGRAM_TITLE],
            'emoji' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_SPACE_EMOJI, 'not_regex:/[\p{L}\p{N}<>]/u'],
            'outcome' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_PROGRAM_OUTCOME],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_PROGRAM_DESCRIPTION],
            'start_here_for' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_PROGRAM_START_HERE_FOR],
            'door' => ['sometimes', 'string', Rule::enum(KnowiiProgramDoor::class)],
            'access_groups' => ['sometimes', 'array', 'list', 'max:'.Constants::MAX_GROUPS_PER_PROGRAM_DOOR],
            'access_groups.*' => ['string'],
            'way_in_name' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_PROGRAM_WAY_IN_NAME],
            'way_in_url' => ['sometimes', 'nullable', 'string', Constants::RULE_WEB_ADDRESS, 'max:'.Constants::MAX_LENGTH_SPACE_URL],
            // What comes next (#1868): the whole list
            'next_programs' => ['sometimes', 'array', 'list', 'max:'.Constants::MAX_NEXT_PROGRAMS],
            'next_programs.*' => ['array:program,for_whom'],
            'next_programs.*.program' => ['required', 'string'],
            'next_programs.*.for_whom' => ['required', 'string', 'max:'.Constants::MAX_LENGTH_PROGRAM_NEXT_FOR_WHOM],
        ];
    }

    /**
     * Optional: without it, the request replaces what is stored
     *
     * @return array<string, list<string|ValidationRule>>
     */
    public static function expectedVersion(): array
    {
        return [self::FIELD_EXPECTED_VERSION => ['sometimes', 'bail', new WholeNumber, 'integer', 'min:1']];
    }

    /**
     * The caller holds the row of the community `for update`, so two managers cannot pass the limit together. A draft takes its
     * place too
     *
     * @throws BusinessException
     */
    public static function ensureRoomToStartHere(int $communityId): void
    {
        if (Program::query()->where('community_id', $communityId)->whereNotNull('start_here_for')->count() >= Constants::MAX_PROGRAMS_TO_START_HERE) {
            throw new BusinessException(self::START_HERE_IS_FULL, errors: ['start_here_for' => [self::START_HERE_IS_FULL]]);
        }
    }

    /**
     * A program with a cohort is published or archived, and is not deleted (#2062, ADR 0108). The caller holds its row, and a new cohort takes
     * the row too
     *
     * @throws ConflictException
     */
    public static function ensureNoCohort(Program $stored): void
    {
        if ($stored->cohorts()->exists()) {
            throw KnowiiCohortRefusal::ProgramHasCohorts->exception();
        }
    }

    /**
     * The stored program, locked for a change: the row of the community first, then the row of the program. Inside a
     * transaction only
     *
     * @param  int|string|null  $expectedVersion  The version that the client read; null: none was sent
     * @param  bool  $holdsPrograms  The change asks for the other programs of the community: no other one changes them meanwhile
     *
     * @throws AuthorizationException
     * @throws ConflictException
     */
    public static function lock(User $user, Program $program, int|string|null $expectedVersion = null, bool $holdsPrograms = false): Program
    {
        $community = $holdsPrograms
            ? Community::query()->whereKey($program->community_id)->lockForUpdate()->firstOrFail()
            : RightOfNow::hold($program->community);
        self::assertMayManage($user, $community);

        return self::lockRow($program, $expectedVersion);
    }

    /**
     * The same for a change that the plan of the community can refuse (#1910): with the gate that the action asks
     *
     * @param  int|string|null  $expectedVersion  As in lock()
     * @param  bool  $holdsPrograms  As in lock()
     * @return array{Program, PlanGate}
     *
     * @throws AuthorizationException
     * @throws ConflictException
     */
    public static function lockWithGate(User $user, Program $program, int|string|null $expectedVersion = null, bool $holdsPrograms = false): array
    {
        $gate = PlanGate::lockForPlan($program->community, $holdsPrograms, asksRight: true);
        self::assertMayManage($user, $gate->community);

        return [self::lockRow($program, $expectedVersion), $gate];
    }

    /**
     * @throws AuthorizationException
     */
    private static function assertMayManage(User $user, Community $community): void
    {
        Gate::forUser(RightOfNow::person($user))->authorize('manage', [Program::class, $community]);
    }

    /**
     * @throws ConflictException
     */
    private static function lockRow(Program $program, int|string|null $expectedVersion): Program
    {
        $stored = Program::query()->whereKey($program->id)->lockForUpdate()->firstOrFail();
        if ($expectedVersion !== null && $stored->version !== (int) $expectedVersion) {
            throw new ConflictException(self::CHANGED_MEANWHILE);
        }

        return $stored->setRelation('community', $program->community);
    }
}
