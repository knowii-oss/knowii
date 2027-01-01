<?php

namespace App\Actions\Programs;

use App\Contracts\Programs\DeletesPrograms;
use App\Enums\KnowiiProgramStepKind;
use App\Events\Programs\ProgramsChanged;
use App\Models\Program;
use App\Models\ProgramMark;
use App\Models\ProgramStep;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class DeleteProgram implements DeletesPrograms
{
    /**
     * Delete a program with its path (#1861, ADR 0085): the people who manage the spaces of the community. What the steps
     * point at stays. The starts of the members go with it (the database), and their marks on an item that no program holds any
     * more, because no screen shows these. A program with a cohort stays (#2062). Nothing undoes it.
     */
    final public function delete(User $user, Program $program): void
    {
        Gate::forUser($user)->authorize('manage', [Program::class, $program->community]);

        // The stored state decides who hears of it: another manager can publish the program meanwhile
        $deleted = DB::transaction(static function () use ($user, $program): Program {
            $stored = ProgramInputRules::lock($user, $program);
            ProgramInputRules::ensureNoCohort($stored);
            $items = ProgramStep::query()->where('program_id', $stored->id)->toBase()->get(KnowiiProgramStepKind::columns());
            $stored->delete();
            foreach (KnowiiProgramStepKind::columns() as $column) {
                $ids = $items->pluck($column)->filter();
                if ($ids->isNotEmpty()) {
                    ProgramMark::query()->where('community_id', $stored->community_id)->whereIn($column, $ids)
                        ->whereNotExists(ProgramStep::query()->whereColumn('program_steps.'.$column, 'program_marks.'.$column))->delete();
                }
            }

            return $stored;
        });

        Log::info('Program deleted', ['program' => $deleted->cuid]);
        ProgramsChanged::announce($deleted);
    }
}
