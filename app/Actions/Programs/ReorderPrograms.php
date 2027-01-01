<?php

namespace App\Actions\Programs;

use App\Constants;
use App\Contracts\Programs\ReordersPrograms;
use App\Enums\KnowiiProgramState;
use App\Events\Programs\ProgramsChanged;
use App\Exceptions\BusinessException;
use App\Models\Community;
use App\Models\Program;
use App\Models\User;
use App\Support\ProgramAccess;
use App\Support\RightOfNow;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class ReorderPrograms implements ReordersPrograms
{
    public const string INCOMPLETE_LIST = 'List every program that is not archived exactly once';

    /**
     * Set the order of the catalog (#1868, ADR 0085): the people who manage the spaces of the community. The drafts have their
     * place in it, and the archived programs stand after the others, in their order. The place is not a part of a program: its
     * version stays. The members hear of an order that they see.
     */
    final public function reorder(User $user, Community $community, array $input): void
    {
        ProgramAccess::ensureMember($user, $community);
        Gate::forUser($user)->authorize('manage', [Program::class, $community]);

        /** @var array{programs: list<string>} $validated */
        $validated = Validator::make($input, [
            'programs' => ['present', 'array', 'list', 'max:'.Constants::MAX_PROGRAMS_PER_COMMUNITY],
            'programs.*' => ['string'],
        ])->validate();
        $cuids = $validated['programs'];

        $isSeen = DB::transaction(static function () use ($user, $community, $cuids): bool {
            // No other request makes, archives or moves a program meanwhile
            RightOfNow::lock($user, 'manageSpaces', $community, isAlone: true);
            $programs = $community->programs()->orderBy('position')->orderBy('id')->get(['id', 'cuid', 'state', 'position']);
            [$archived, $others] = $programs->partition(static fn (Program $program): bool => $program->state === KnowiiProgramState::Archived);
            if (count($cuids) !== $others->count() || ! $others->every(static fn (Program $program): bool => in_array($program->cuid, $cuids, true))) {
                throw new BusinessException(self::INCOMPLETE_LIST, errors: ['programs' => [self::INCOMPLETE_LIST]]);
            }

            $ordered = $others->sortBy(static fn (Program $program): int => (int) array_search($program->cuid, $cuids, true));
            foreach ($ordered->concat($archived)->values() as $position => $program) {
                if ($program->position !== $position) {
                    // Without the model: a program that only moves did not change
                    Program::query()->whereKey($program->id)->toBase()->update(['position' => $position]);
                }
            }

            return self::published($others) !== self::published($ordered);
        });

        Log::info('Programs reordered', ['community' => $community->cuid]);
        if ($isSeen) {
            ProgramsChanged::dispatch($community->cuid);
        }
    }

    /**
     * What the members see of an order
     *
     * @param  Collection<int, Program>  $programs
     * @return list<int>
     */
    private static function published(Collection $programs): array
    {
        return array_values($programs->filter(static fn (Program $program): bool => $program->state === KnowiiProgramState::Published)->modelKeys());
    }
}
