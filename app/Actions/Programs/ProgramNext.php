<?php

namespace App\Actions\Programs;

use App\Enums\KnowiiProgramState;
use App\Exceptions\BusinessException;
use App\Models\Program;
use App\Models\ProgramLink;

/**
 * What comes next after a program (#1868, ADR 0085): the one place that writes the list. Who reads it is in NextPrograms.
 */
final class ProgramNext
{
    public const string ITSELF = 'A program does not come after itself. Choose another one';

    public const string TWICE = 'This program is in the list already';

    public const string NO_SUCH_PROGRAM = 'This program does not exist in this community';

    public const string ARCHIVED = 'This program is archived. Publish it again first, or choose another one';

    /**
     * Inside the transaction of a save, with the row of the community held `for update`: no other save changes a program of the
     * list meanwhile. A draft can be in the list, and so can a program that was archived after it came there.
     *
     * @param  list<array{program: string, for_whom: string}>|null  $next  The whole list, in its order. Null: it stays
     * @return bool Whether the list changed
     *
     * @throws BusinessException
     */
    public static function write(Program $program, ?array $next): bool
    {
        if ($next === null) {
            return false;
        }

        $stored = ProgramLink::query()->where('program_id', $program->id)->orderBy('position')->get();
        $programs = Program::query()->where('community_id', $program->community_id)->whereIn('cuid', array_column($next, 'program'))->get()->keyBy('cuid');
        $wrong = [];
        $rows = [];
        foreach ($next as $position => $entry) {
            $one = $programs->get($entry['program']);
            $message = match (true) {
                $one === null => self::NO_SUCH_PROGRAM,
                $one->id === $program->id => self::ITSELF,
                in_array($one->id, array_column($rows, 'next_program_id'), true) => self::TWICE,
                $one->state === KnowiiProgramState::Archived && ! $stored->contains('next_program_id', $one->id) => self::ARCHIVED,
                default => null,
            };
            if ($message !== null) {
                $wrong['next_programs.'.$position.'.program'] = [$message];
            }
            $rows[] = ['next_program_id' => $one?->id, 'for_whom' => $entry['for_whom']];
        }
        if ($wrong !== []) {
            throw new BusinessException(array_values($wrong)[0][0], errors: $wrong);
        }
        if ($rows === $stored->map(static fn (ProgramLink $link): array => $link->only(['next_program_id', 'for_whom']))->all()) {
            return false;
        }

        ProgramLink::query()->where('program_id', $program->id)->delete();
        ProgramLink::query()->insert(array_map(static fn (array $row, int $position): array => [...$row, 'program_id' => $program->id, 'community_id' => $program->community_id, 'position' => $position], $rows, array_keys($rows)));

        return true;
    }
}
