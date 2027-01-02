<?php

namespace App\Support;

use App\Constants;
use App\Events\AccessGroups\AccessGroupsChanged;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\Cohort;
use App\Models\CohortHost;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\Community;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The one writer of the hosts of a cohort (#2062, ADR 0108). A host is in the group of the cohort while the row is there, with the reason
 * `cohort`: the two change together.
 */
final class CohortHosts
{
    public const string FIELD = 'hosts';

    public const string NOT_A_MEMBER = 'A host is a member of this community. At least one of these people is not';

    /**
     * @return array<string, list<string>>
     */
    public static function rules(string $presence): array
    {
        return [
            self::FIELD => [$presence, 'array', 'list', 'min:1', 'max:'.Constants::MAX_HOSTS_PER_COHORT],
            self::FIELD.'.*' => ['string', 'distinct:strict'],
        ];
    }

    /**
     * The accounts of these people. One that is not there gets the answer of one that is no member
     *
     * @param  list<string>  $cuids
     * @return list<int>
     *
     * @throws ValidationException
     */
    public static function idsOf(array $cuids): array
    {
        $ids = array_values(User::query()->whereIn('cuid', $cuids)->get(['id'])->map(static fn (User $person): int => $person->id)->all());
        if (count($ids) !== count($cuids)) {
            throw self::notAMember();
        }

        return $ids;
    }

    /**
     * Make these people the hosts, and nobody else. The caller holds the community, so no other change of the hosts runs, and its transaction
     * starts again after a deadlock. The accounts are locked in the order of the ids, then the cohort: a deletion of an account comes before or
     * after the whole change. After the commit, the open pages hear that the spaces of somebody changed.
     *
     * @param  list<int>  $wanted
     *
     * @throws ValidationException
     */
    public static function set(Cohort $cohort, Community $community, array $wanted): void
    {
        $before = self::of($cohort);
        $added = array_values(array_diff($wanted, $before));
        $removed = array_values(array_diff($before, $wanted));
        $people = User::query()->whereKey([...$added, ...$removed])->orderBy('id')->lock('for key share')->get();
        $group = Cohort::query()->whereKey($cohort->id)->lockForUpdate()->firstOrFail()->accessGroup;

        $hasNews = false;
        foreach ($removed as $userId) {
            CohortHost::query()->where('cohort_id', $cohort->id)->where('user_id', $userId)->delete();
            $hasNews = AccessGroupMemberships::releaseCohort($group->id, $userId) === AccessGroupMemberships::REMOVED || $hasNews;
        }
        foreach ($added as $userId) {
            $host = $people->find($userId) ?? throw self::notAMember();
            $outcome = AccessGroupMemberships::give($group, $host, AccessReason::cohort($cohort->id));
            // The membership is locked now: a person who leaves at this moment came before
            if ($outcome === null) {
                throw self::notAMember();
            }
            CohortHost::query()->create(['cohort_id' => $cohort->id, 'community_id' => $community->id, 'user_id' => $host->id, 'added_at' => now()]);
            // A host is not one of its people, and takes no place (#2063). Their access goes on
            CohortMember::query()->where('cohort_id', $cohort->id)->where('user_id', $host->id)->delete();
            CohortPlace::query()->where('cohort_id', $cohort->id)->where('user_id', $host->id)->delete();
            $hasNews = $outcome === AccessGroupMemberships::ADDED || $hasNews;
        }
        $cohort->unsetRelation('hosts');
        CohortMessages::settle($cohort, $added);
        CohortMessages::hosts($cohort, $added);

        if ($hasNews) {
            AccessGroupsChanged::dispatch($community->cuid);
            SpaceTreeChanged::dispatch($community->cuid);
        }
        if ($removed !== []) {
            LiveConnections::endForIds($removed);
        }
    }

    /**
     * @return list<int>
     */
    public static function of(Cohort $cohort): array
    {
        return array_values(CohortHost::query()->where('cohort_id', $cohort->id)->orderBy('user_id')->get(['user_id'])->map(static fn (CohortHost $host): int => $host->user_id)->all());
    }

    private static function notAMember(): ValidationException
    {
        return ValidationException::withMessages([self::FIELD => self::NOT_A_MEMBER]);
    }
}
