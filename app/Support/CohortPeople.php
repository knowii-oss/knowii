<?php

namespace App\Support;

use App\Constants;
use App\Enums\KnowiiCohortEnd;
use App\Enums\KnowiiModeratorPermission;
use App\Events\AccessGroups\AccessGroupsChanged;
use App\Events\Cohorts\CohortChanged;
use App\Events\Programs\ProgramsChanged;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\Cohort;
use App\Models\CohortHost;
use App\Models\CohortMember;
use App\Models\CohortPlace;
use App\Models\CommunityMember;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;

/**
 * The people of a cohort (#2063, ADR 0108): the locks of each change of them, the end of an access, and who hears of a change
 */
final class CohortPeople
{
    /**
     * The stored cohort for an act about these people, inside a transaction only. Each act that changes who is in a cohort, or how many places
     * it has, takes the same rows in the same order: the community, the program, the accounts, the cohort. Then the right of now: `view` for an
     * act about oneself, where a person who does not know of the cohort gets the answer of one that does not exist
     *
     * @param  list<int>  $userIds
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException<Cohort>
     */
    public static function lock(User $user, Cohort $cohort, string $ability, array $userIds = []): Cohort
    {
        $community = RightOfNow::hold($cohort->community);
        $program = ProgramLocks::program($cohort->program)->setRelation('community', $community);
        User::query()->whereKey([$user->id, ...$userIds])->orderBy('id')->lock('for key share')->get(['id']);
        $stored = Cohort::query()->whereKey($cohort->id)->lockForUpdate()->firstOrFail()->setRelation('program', $program)->setRelation('community', $community);

        $gate = Gate::forUser(RightOfNow::person($user));
        if ($ability === 'view' && ! $gate->allows('view', $stored)) {
            throw (new ModelNotFoundException)->setModel(Cohort::class, [$cohort->cuid]);
        }
        $gate->authorize($ability, $stored);

        return $stored;
    }

    /**
     * The places that are not free: the people who are in it, and the kept ones without an answer
     */
    public static function taken(Cohort $cohort): int
    {
        return CohortMember::query()->where('cohort_id', $cohort->id)->whereNull('ended_at')->count()
            + CohortPlace::query()->where('cohort_id', $cohort->id)->whereNull('declined_at')->count();
    }

    /**
     * The person is not in it any more, and has nothing of it from the commit on. The caller holds the cohort. What they did in the program stays
     * theirs, and so does an access with another reason
     *
     * @return bool Whether the person was in it
     */
    public static function end(Cohort $cohort, int $userId, KnowiiCohortEnd $reason): bool
    {
        $ended = CohortMember::query()->where('cohort_id', $cohort->id)->where('user_id', $userId)->whereNull('ended_at')->update(['ended_at' => now(), 'end_reason' => $reason]);
        if ($ended === 0) {
            return false;
        }
        CohortMessages::settle($cohort, [$userId]);
        AccessGroupMemberships::releaseCohort($cohort->accessGroup->id, $userId);
        self::tellAboutSpaces($cohort);
        LiveConnections::endForIds([$userId]);
        self::tell($cohort, [$userId]);

        return true;
    }

    /**
     * The open pages hear that the spaces of somebody changed
     */
    public static function tellAboutSpaces(Cohort $cohort): void
    {
        AccessGroupsChanged::dispatch($cohort->community->cuid);
        SpaceTreeChanged::dispatch($cohort->community->cuid);
    }

    /**
     * The open pages of the people who may know that this cohort changed. An open one with the entry by the door is on a page of every member, so
     * it takes the message of the programs. Each other one is told to its own people and to who writes the programs, who read every cohort: each on
     * their own channel, so nobody else learns that it exists
     *
     * @param  list<int>  $also  A person who is not in it any more, and read it until now
     */
    public static function tell(Cohort $cohort, array $also = [], bool $wasForEveryMember = false): void
    {
        if ($wasForEveryMember || $cohort->isForEveryMember()) {
            ProgramsChanged::announce($cohort->program);

            return;
        }

        $community = $cohort->community;
        $people = User::query()->whereKey([...$also, $community->owner_id])
            ->orWhereIn('id', CommunityMember::query()->where('community_id', $community->id)->whereIn('role', CommunityRoles::rolesWith($community, KnowiiModeratorPermission::ManageSpaces))->select('user_id'))
            ->orWhereIn('id', CohortHost::query()->where('cohort_id', $cohort->id)->select('user_id'))
            ->orWhereIn('id', CohortMember::query()->where('cohort_id', $cohort->id)->whereNull('ended_at')->select('user_id'))
            // A person with a kept place knows nothing of a draft
            ->when(! $cohort->isDraft(), static fn ($users) => $users->orWhereIn('id', CohortPlace::query()->where('cohort_id', $cohort->id)->whereNull('declined_at')->select('user_id')))
            ->pluck('cuid');
        /** @var list<string> $cuids */
        foreach ($people->chunk(Constants::WS_MAX_CHANNELS_PER_EVENT) as $cuids) {
            CohortChanged::dispatch(array_values(collect($cuids)->all()), $community->cuid, $cohort->program->cuid, $cohort->cuid);
        }
    }
}
