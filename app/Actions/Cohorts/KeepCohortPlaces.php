<?php

namespace App\Actions\Cohorts;

use App\Constants;
use App\Contracts\Cohorts\KeepsCohortPlaces;
use App\Enums\KnowiiCohortEnd;
use App\Enums\KnowiiCohortRefusal;
use App\Models\Cohort;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\CommunityMember;
use App\Models\User;
use App\Support\AccessGroupMemberships;
use App\Support\CohortHosts;
use App\Support\CohortMessages;
use App\Support\CohortPeople;
use App\Support\CohortSpaces;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The hosts of a cohort, and the people who write the programs, keep places for members and take people out (#2063, ADR 0108, design 5.1). The
 * log says that it happened, and names no person.
 */
class KeepCohortPlaces implements KeepsCohortPlaces
{
    public const string FIELD_PEOPLE = 'people';

    public const string NOT_ENOUGH_PLACES = 'There are fewer free places than people, so nobody got one. Choose fewer people, or give the cohort more places.';

    public const string NOT_A_MEMBER = 'A place is for a member of this community. At least one of these people is not';

    /**
     * A person who said "No, thank you", who left or who was taken out can have a place again. One who is in the cohort keeps what they have
     */
    final public function keep(User $user, Cohort $cohort, array $input): Cohort
    {
        Gate::forUser($user)->authorize('change', $cohort);

        /** @var array{people: list<string>} $validated */
        $validated = Validator::make($input, [
            self::FIELD_PEOPLE => ['required', 'array', 'list', 'min:1', 'max:'.Constants::MAX_COHORT_PLACES_AT_ONCE],
            self::FIELD_PEOPLE.'.*' => ['string', 'distinct:strict'],
        ])->validate();
        $ids = self::idsOf($validated[self::FIELD_PEOPLE]);

        return DB::transaction(static function () use ($user, $cohort, $ids): Cohort {
            $stored = CohortPeople::lock($user, $cohort, 'change', $ids);
            // Each of them is a member until the commit. The owner has no row
            $members = CommunityMember::query()->where('community_id', $stored->community_id)->whereIn('user_id', $ids)->orderBy('user_id')->lock('for key share')->get(['user_id'])->map(static fn (CommunityMember $member): int => $member->user_id)->all();
            if (array_diff($ids, [...$members, $stored->community->owner_id]) !== []) {
                throw self::notAMember();
            }
            if ($stored->hasEnded()) {
                throw KnowiiCohortRefusal::Ended->exception();
            }
            if (array_intersect($ids, CohortHosts::of($stored)) !== []) {
                throw KnowiiCohortRefusal::IsHost->exception();
            }

            $isIn = CohortMember::query()->where('cohort_id', $stored->id)->whereNull('ended_at')->whereIn('user_id', $ids)->get(['user_id'])->map(static fn (CohortMember $member): int => $member->user_id)->all();
            $hasPlace = CohortPlace::query()->where('cohort_id', $stored->id)->whereNull('declined_at')->whereIn('user_id', $ids)->get(['user_id'])->map(static fn (CohortPlace $place): int => $place->user_id)->all();
            $new = array_values(array_diff($ids, $isIn, $hasPlace));
            if ($new !== [] && $stored->places !== null && CohortPeople::taken($stored) + count($new) > $stored->places) {
                throw KnowiiCohortRefusal::Full->exception(self::NOT_ENOUGH_PLACES);
            }
            if ($new !== []) {
                CohortSpaces::ensureCanGive($user, $stored);
                CohortPlace::query()->upsert(
                    array_map(static fn (int $id): array => ['cohort_id' => $stored->id, 'community_id' => $stored->community_id, 'user_id' => $id, 'given_by_id' => $user->id, 'given_at' => now(), 'declined_at' => null], $new),
                    ['cohort_id', 'user_id'],
                    ['given_by_id', 'given_at', 'declined_at'],
                );
                Log::info('Places of a cohort kept', ['cohort' => $stored->cuid, 'places' => count($new)]);
                CohortPeople::tell($stored);
                CohortMessages::places($stored, $new);
            }

            return $stored;
        }, AccessGroupMemberships::ATTEMPTS);
    }

    final public function takeBack(User $user, Cohort $cohort, string $userCuid): void
    {
        self::change($user, $cohort, $userCuid, static function (Cohort $stored, int $userId): void {
            if (CohortPlace::query()->where('cohort_id', $stored->id)->where('user_id', $userId)->delete() > 0) {
                Log::info('A place of a cohort taken back', ['cohort' => $stored->cuid]);
                CohortMessages::placeTakenBack($stored, $userId);
                // In a draft, the person did not know of the place
                CohortPeople::tell($stored, $stored->isDraft() ? [] : [$userId]);
            }
        });
    }

    /**
     * The person cannot enter again by themself: the row says it, also after they left the community (Community::removeUser). One who left
     * before is not taken out, and the answer says so
     */
    final public function takeOut(User $user, Cohort $cohort, string $userCuid): void
    {
        self::change($user, $cohort, $userCuid, static function (Cohort $stored, int $userId): void {
            if (! CohortPeople::end($stored, $userId, KnowiiCohortEnd::TakenOut)) {
                throw KnowiiCohortRefusal::NotInCohort->exception();
            }
            CohortMessages::takenOut($stored, $userId);
            Log::info('A person taken out of a cohort', ['cohort' => $stored->cuid]);
        });
    }

    /**
     * @param  callable(Cohort, int): void  $act
     */
    private static function change(User $user, Cohort $cohort, string $userCuid, callable $act): void
    {
        Gate::forUser($user)->authorize('change', $cohort);

        DB::transaction(static function () use ($user, $cohort, $userCuid, $act): void {
            // An account that is not there gets the answer of one that has nothing in this cohort
            $userId = User::query()->where('cuid', $userCuid)->first(['id'])?->id;
            $stored = CohortPeople::lock($user, $cohort, 'change', $userId === null ? [] : [$userId]);
            $act($stored, $userId ?? 0);
        }, AccessGroupMemberships::ATTEMPTS);
    }

    /**
     * @param  list<string>  $cuids
     * @return list<int>
     *
     * @throws ValidationException
     */
    private static function idsOf(array $cuids): array
    {
        $ids = array_values(User::query()->whereIn('cuid', $cuids)->get(['id'])->map(static fn (User $person): int => $person->id)->all());

        return count($ids) === count($cuids) ? $ids : throw self::notAMember();
    }

    private static function notAMember(): ValidationException
    {
        return ValidationException::withMessages([self::FIELD_PEOPLE => self::NOT_A_MEMBER]);
    }
}
