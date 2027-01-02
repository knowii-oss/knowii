<?php

namespace App\Actions\Cohorts;

use App\Constants;
use App\Contracts\Cohorts\OpensCohortSpaces;
use App\Enums\KnowiiSpaceVisibility;
use App\Models\Cohort;
use App\Models\Space;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\CohortPeople;
use App\Support\CohortSpaces;
use App\Support\RightOfNow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class OpenCohortSpaces implements OpensCohortSpaces
{
    public const string FIELD = 'spaces';

    public const string NOT_OF_THE_PROGRAM = 'A space holds a step of this program, is for some groups, and is one that you can open. At least one of these spaces is not';

    /**
     * Open closed spaces of the program for the people of a cohort (#2064, ADR 0108, design 6.3): its group is added to them. Only for the people
     * who manage the access groups. A space that the cohort opens already stays as it is. It costs no plan: the group is there.
     */
    final public function open(User $user, Cohort $cohort, array $input): Cohort
    {
        Gate::forUser($user)->authorize('manageAccessGroups', $cohort->community);

        /** @var array{spaces: list<string>} $validated */
        $validated = Validator::make($input, [
            self::FIELD => ['required', 'array', 'list', 'min:1', 'max:'.Constants::MAX_SPACES_OPENED_AT_ONCE],
            self::FIELD.'.*' => ['string', 'distinct:strict'],
        ])->validate();

        return DB::transaction(static function () use ($user, $cohort, $validated): Cohort {
            $stored = CohortPeople::lock($user, $cohort, 'change');
            $person = RightOfNow::person($user);
            Gate::forUser($person)->authorize('manageAccessGroups', $stored->community);

            $wanted = array_intersect_key(CohortSpaces::ofTheProgram($person, $stored->program), array_flip($validated[self::FIELD]));
            $ids = array_map(static fn (Space $space): int => $space->id, array_values($wanted));
            // A space that changes at this moment comes before or after
            $held = Space::query()->whereKey($ids)->where('visibility', KnowiiSpaceVisibility::Groups)->orderBy('id')->lockForUpdate()->get(['id']);
            if ($held->count() !== count($validated[self::FIELD])) {
                throw ValidationException::withMessages([self::FIELD => self::NOT_OF_THE_PROGRAM]);
            }
            $added = $stored->accessGroup->spaces()->syncWithoutDetaching($ids)['attached'];
            if ($added !== []) {
                Log::info('Spaces opened for a cohort', ['cohort' => $stored->cuid, 'spaces' => count($added)]);
                CohortPeople::tellAboutSpaces($stored);
                CohortPeople::tell($stored);
            }

            return $stored;
        }, AccessGroupMemberships::ATTEMPTS);
    }
}
