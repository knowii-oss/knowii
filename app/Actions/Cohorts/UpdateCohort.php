<?php

namespace App\Actions\Cohorts;

use App\Contracts\Cohorts\UpdatesCohorts;
use App\Enums\KnowiiCohortEntry;
use App\Enums\KnowiiCohortState;
use App\Exceptions\BusinessException;
use App\Models\Cohort;
use App\Models\User;
use App\Support\CohortPeople;
use App\Support\CohortSpaces;
use App\Support\PlainText;
use App\Support\TimeZones;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class UpdateCohort implements UpdatesCohorts
{
    /**
     * Change the fields of a cohort (#2062, ADR 0108): the people who write the programs, and its hosts. With `version_at`, a change that
     * another person made first refuses this one. A cohort that was opened and gets longer asks the plan: without it, the cohort goes on to
     * the last day that it has. Every other change asks nothing.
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

            $before = clone $stored;
            $stored->fill([...array_intersect_key($validated, ['title' => 1, 'entry' => 1]), ...CohortInputRules::days($validated, $stored)]);
            if (isset($validated['time_zone'])) {
                $stored->time_zone = TimeZones::current($validated['time_zone']) ?? $stored->time_zone;
            }
            if (array_key_exists('places', $validated)) {
                $stored->places = $validated['places'] === null ? null : (int) $validated['places'];
                self::ensureRoomFor(CohortPeople::taken($stored), $stored->places);
            }
            // A door that opens or changes lets people in. Another title does not
            if ($stored->entry === KnowiiCohortEntry::Door && array_diff_key($stored->getDirty(), ['title' => 1, 'slug' => 1]) !== []) {
                CohortSpaces::ensureCanGive($user, $stored);
            }
            if (self::getsLonger($before, $stored)) {
                $gate->longerCohort($user);
            }
            if ($stored->isDirty()) {
                $stored->save();
                Log::info('Cohort changed', ['cohort' => $stored->cuid]);
                CohortPeople::tell($stored, wasForEveryMember: $before->isForEveryMember());
            }

            return $stored;
        });
    }

    /**
     * A smaller number of places puts nobody out, so it is not under the people and the kept places (#2063)
     *
     * @throws BusinessException
     */
    private static function ensureRoomFor(int $taken, ?int $places): void
    {
        if ($places !== null && $places < $taken) {
            $message = $taken === 1 ? '1 place of this cohort is taken or kept. Choose at least 1' : "{$taken} places of this cohort are taken or kept. Choose at least {$taken}";
            throw new BusinessException($message, errors: ['places' => [$message]]);
        }
    }

    /**
     * A later last day, more days in all, or a cohort that was over and is not any more (also by its time zone). The opening of a draft asks for
     * itself
     */
    private static function getsLonger(Cohort $before, Cohort $after): bool
    {
        $days = static fn (Cohort $of): float => CarbonImmutable::parse($of->starts_on->toDateString(), 'UTC')->diffInDays(CarbonImmutable::parse($of->ends_on->toDateString(), 'UTC'));

        return $before->state !== KnowiiCohortState::Draft
            && ($after->ends_on->greaterThan($before->ends_on)
                || $days($after) > $days($before)
                || ($before->hasEnded() && ! $after->hasEnded()));
    }
}
