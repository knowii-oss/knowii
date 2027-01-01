<?php

namespace App\Actions\Cohorts;

use App\Contracts\Cohorts\UpdatesCohorts;
use App\Enums\KnowiiCohortState;
use App\Models\Cohort;
use App\Models\User;
use App\Support\PlainText;
use App\Support\TimeZones;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class UpdateCohort implements UpdatesCohorts
{
    /**
     * Change the fields of a cohort (#2062, ADR 0108): the people who write the programs, and its hosts. With `version_at`, a change that
     * another person made first refuses this one. A cohort that is over and gets a later last day runs again, so it asks the plan, as an
     * opening. One that runs asks nothing.
     */
    final public function update(User $user, Cohort $cohort, array $input): Cohort
    {
        Gate::forUser($user)->authorize('change', $cohort);

        PlainText::clean($input, ['title']);
        /** @var array{title?: string, starts_on?: string, ends_on?: string, time_zone?: string, entry?: string, entry_until?: string|null, places?: int|string|null, version_at?: string|null} $validated */
        $validated = Validator::make($input, [...CohortInputRules::fields(false), ...CohortInputRules::versionAt()], CohortInputRules::messages())->validate();

        return DB::transaction(static function () use ($user, $cohort, $validated): Cohort {
            [$stored, $gate] = CohortInputRules::lock($user, $cohort);
            CohortInputRules::ensureNotChanged($stored, $validated['version_at'] ?? null);

            $wasOver = $stored->hasEnded();
            $stored->fill([...array_intersect_key($validated, ['title' => 1, 'entry' => 1]), ...CohortInputRules::days($validated, $stored)]);
            if (isset($validated['time_zone'])) {
                $stored->time_zone = TimeZones::current($validated['time_zone']) ?? $stored->time_zone;
            }
            if (array_key_exists('places', $validated)) {
                $stored->places = $validated['places'] === null ? null : (int) $validated['places'];
            }
            if ($wasOver && ! $stored->hasEnded() && $stored->state !== KnowiiCohortState::Draft) {
                $gate->openCohort($user);
            }
            if ($stored->isDirty()) {
                $stored->save();
                Log::info('Cohort changed', ['cohort' => $stored->cuid]);
            }

            return $stored;
        });
    }
}
