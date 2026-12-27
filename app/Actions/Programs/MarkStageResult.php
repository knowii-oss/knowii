<?php

namespace App\Actions\Programs;

use App\Contracts\Programs\MarksStageResults;
use App\Exceptions\BusinessException;
use App\Models\Program;
use App\Models\ProgramStage;
use App\Models\User;
use App\Support\DoableItems;
use App\Support\DoneItems;
use App\Support\StartedProgram;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * "I have the result" (#1865, design 4.1): the word of the person about the result of a stage. It is for themselves: it
 * completes nothing, nothing waits for it, and nobody else reads it. To mark asks for a start and for a result. To take the
 * mark back asks for one thing: that it is their own.
 *
 * No log line and no live event: the progress is private to the person.
 */
class MarkStageResult implements MarksStageResults
{
    public const string NO_RESULT = 'This stage has no result';

    /**
     * @throws AuthorizationException
     * @throws BusinessException
     */
    final public function mark(User $user, Program $program, string $stageCuid): void
    {
        StartedProgram::change($user, $program, static function (Program $stored) use ($user, $stageCuid): void {
            $stage = $stored->stages->firstWhere('cuid', $stageCuid) ?? self::noStage($stageCuid);
            if ($stage->result === null) {
                throw new BusinessException(self::NO_RESULT);
            }
            DoneItems::add($user, $stored->community_id, self::resultOf($stage));
        });
    }

    final public function unmark(User $user, Program $program, string $stageCuid): void
    {
        $stage = $program->stages()->where('cuid', $stageCuid)->first() ?? self::noStage($stageCuid);
        DoneItems::remove($user, $program->community_id, self::resultOf($stage));
    }

    private static function resultOf(ProgramStage $stage): DoableItems
    {
        return new DoableItems(marks: ['program_stage_id' => [$stage->id]]);
    }

    private static function noStage(string $cuid): never
    {
        throw (new ModelNotFoundException)->setModel(ProgramStage::class, [$cuid]);
    }
}
