<?php

namespace App\Actions\Programs;

use App\Constants;
use App\Exceptions\ConflictException;
use App\Models\Community;
use App\Models\Program;
use App\Rules\WholeNumber;
use App\Support\PlainText;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The fields of a program (#1861, ADR 0085), and the version that a client read before its change
 */
final class ProgramInputRules
{
    public const string FIELD_EXPECTED_VERSION = 'expected_version';

    public const string CHANGED_MEANWHILE = 'Another person changed this program in the meantime. Nothing was saved';

    /**
     * Every text of a program is plain text (ADR 0069)
     *
     * @param  array<mixed>  $input
     */
    public static function clean(array &$input): void
    {
        PlainText::clean($input, ['title', 'emoji', 'outcome', 'start_here_for'], ['description']);
    }

    /**
     * @return array<string, list<string>>
     */
    public static function fields(bool $isNew): array
    {
        return [
            'title' => [$isNew ? 'required' : 'sometimes', ...($isNew ? [] : ['required']), 'string', 'min:'.Constants::MIN_LENGTH_PROGRAM_TITLE, 'max:'.Constants::MAX_LENGTH_PROGRAM_TITLE],
            'emoji' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_SPACE_EMOJI, 'not_regex:/[\p{L}\p{N}<>]/u'],
            'outcome' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_PROGRAM_OUTCOME],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_PROGRAM_DESCRIPTION],
            // A change only: a new program is a draft at the end of the list
            ...($isNew ? [] : ['start_here_for' => ['sometimes', 'nullable', 'string', 'max:'.Constants::MAX_LENGTH_PROGRAM_START_HERE_FOR]]),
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
     * The stored program, locked for a change: the row of the community first, then the row of the program. Inside a
     * transaction only
     *
     * @param  int|string|null  $expectedVersion  The version that the client read; null: none was sent
     * @param  bool  $countsPrograms  The change asks for the number of programs of the community: no other one changes it meanwhile
     *
     * @throws ConflictException
     */
    public static function lock(Program $program, int|string|null $expectedVersion = null, bool $countsPrograms = false): Program
    {
        Community::query()->whereKey($program->community_id)->lock($countsPrograms ? 'for update' : 'for key share')->firstOrFail(['id']);
        $stored = Program::query()->whereKey($program->id)->lockForUpdate()->firstOrFail();
        if ($expectedVersion !== null && $stored->version !== (int) $expectedVersion) {
            throw new ConflictException(self::CHANGED_MEANWHILE);
        }

        return $stored->setRelation('community', $program->community);
    }
}
