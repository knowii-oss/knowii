<?php

namespace App\Support;

use App\Enums\KnowiiAccessReasonKind;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\AccessGroupMember;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of `access_group_members` and of `access_group_grants` (#1452, ADR 0088). A person has one row for each
 * reason why they are in a group (a grant), and one row of `access_group_members` exactly while one of their grants is active.
 * Everything that reads access reads that one row, and never a grant.
 *
 * Each change is one transaction with one order of the locks: the community, the account, the row of the member, the group,
 * then the row of the person in the group, inserted or locked before the grants are read or written. So two changes for one person and
 * group wait for each other, also when no row was there. A reason exists only for a member of the community.
 *
 * The dates of a reason change nothing by themselves: readers read the row and no date. `access:settle` writes what the clock
 * changed, each minute (AccessDates), and each change of one person and group first writes it for them, under its locks. So no
 * change works on a reason whose end passed, and none brings one back. `access:compare` compares the two tables each night.
 *
 * The daily prune deletes the reasons that ended long ago (ADR 0030): that changes no access.
 *
 * The caller sends the events, and only when the person came in or went out (ADDED, REMOVED). A change that keeps the row
 * (KEPT) makes no difference for anybody.
 *
 * The group of a cohort takes the reason `cohort` of this cohort and no other one, and no other group takes it (ADR 0108).
 */
final class AccessGroupMemberships
{
    public const string ADDED = 'added';

    public const string REMOVED = 'removed';

    public const string KEPT = 'kept';

    /** Nobody came in: the only reason of the person starts later */
    public const string WAITS = 'waits';

    /** A deadlock or a serialization failure runs the change again, when no caller holds a transaction */
    public const int ATTEMPTS = 3;

    /**
     * Give a person one more reason to be in a group. The same kind of reason twice changes nothing: the first one stays, with
     * its giver and its date, and takes only the end that the giver chose. A reason that starts later lets nobody in now. Null when the person is not a member of the community at this moment, the group is gone, or it does not take a reason of this kind.
     *
     * @return self::ADDED|self::KEPT|self::REMOVED|self::WAITS|null
     */
    public static function give(AccessGroup $group, User $member, AccessReason $reason): ?string
    {
        return DB::transaction(static function () use ($group, $member, $reason): ?string {
            // The giver of an invitation is read under the lock of the invitation, which already holds a deletion of the account
            $byId = $reason->kind === KnowiiAccessReasonKind::Manual ? $reason->grantedById : null;
            if (! self::lockMember($group->community_id, $member->id, $byId) || self::lockGroups($group->community_id, [$group->id], $reason) === []) {
                return null;
            }

            return self::write($group->community_id, $group->id, $member->id, $reason);
        }, self::ATTEMPTS);
    }

    /**
     * "Remove from the group": end the reasons that people of the community gave. A reason with an end of its own (an
     * entitlement rule) stays, and the person with it (KEPT). Null when the person is not in the group.
     *
     * @return self::REMOVED|self::KEPT|null
     */
    public static function takeAway(AccessGroup $group, User $member, User $by): ?string
    {
        return self::end($group->id, $member->id, KnowiiAccessReasonKind::givenByPeople(), $by->id);
    }

    /**
     * Give one reason that a person of the community gave another end, or none. The person who changed it is kept. Null when the
     * reason ended, also when its end passed just now: it never comes back.
     *
     * @return self::ADDED|self::REMOVED|self::KEPT|self::WAITS|null
     */
    public static function changeEnd(AccessGroupGrant $grant, ?CarbonImmutable $end, User $by): ?string
    {
        return self::changeOne($grant, $by, static function (AccessGroupGrant $open) use ($end, $by): void {
            $open->fill(['ends_at' => $end]);
            if ($open->isDirty()) {
                $open->fill(['changed_by_id' => $by->id, 'reminded_at' => null, 'ends_set_at' => now()])->save();
            }
        });
    }

    /**
     * The person is reminded of this end now (AccessReminders), in the locks of a change: false when the reason ended, its end
     * moved, another reason keeps the person for longer, or another run was first. The caller holds the locks of the community
     * and of the account, and writes the line in the same transaction.
     */
    public static function claimReminder(AccessGroupGrant $grant): bool
    {
        return AccessGroupMember::query()->where('access_group_id', $grant->access_group_id)->where('user_id', $grant->user_id)->lockForUpdate()->first(['id']) !== null
            && AccessNotices::thatEndTheAccess(AccessGroupGrant::query()->whereKey($grant->id)->whereNull('reminded_at')->where('ends_at', $grant->ends_at))->exists()
            && AccessGroupGrant::query()->whereKey($grant->id)->update(['reminded_at' => now()]) === 1;
    }

    /**
     * End one reason that a person of the community gave, also one that starts later. Null when it ended before
     *
     * @return self::ADDED|self::REMOVED|self::KEPT|self::WAITS|null
     */
    public static function endReason(AccessGroupGrant $grant, User $by): ?string
    {
        return self::changeOne($grant, $by, static function (AccessGroupGrant $open) use ($by): void {
            $open->fill(['ended_at' => now(), 'ended_by_id' => $by->id])->save();
        });
    }

    /**
     * The entitlement stopped giving the group: only the reason `rule` ends. Null when the person is not in the group.
     *
     * @return self::REMOVED|self::KEPT|null
     */
    public static function releaseRule(int $groupId, int $userId): ?string
    {
        return self::end($groupId, $userId, [KnowiiAccessReasonKind::Rule]);
    }

    /**
     * The person is no host and none of the people of the cohort any more: only the reason `cohort` ends. Null when the person is not in
     * its group.
     *
     * @return self::REMOVED|self::KEPT|null
     */
    public static function releaseCohort(int $groupId, int $userId): ?string
    {
        return self::end($groupId, $userId, [KnowiiAccessReasonKind::Cohort]);
    }

    /**
     * Make the rule reasons of a member the wanted ones, in some groups of one community: give the missing ones, end the
     * others. No other reason changes. Returns whether the person came into a group or went out of one.
     *
     * @param  list<int>  $groupIds  All the groups of the community
     * @param  list<int>  $wantedGroupIds  The groups that a rule gives, a subset of `$groupIds`
     */
    public static function setByRule(int $communityId, int $userId, array $groupIds, array $wantedGroupIds): bool
    {
        return DB::transaction(static function () use ($communityId, $userId, $groupIds, $wantedGroupIds): bool {
            $current = AccessGroupGrant::query()->active()->where('user_id', $userId)->whereIn('access_group_id', $groupIds)
                ->where('kind', KnowiiAccessReasonKind::Rule)->get(['access_group_id'])
                ->map(static fn (AccessGroupGrant $grant): int => $grant->access_group_id)->all();
            $missing = array_values(array_diff($wantedGroupIds, $current));
            $over = array_values(array_diff($current, $wantedGroupIds));
            if (($missing === [] && $over === []) || ! self::lockMember($communityId, $userId)) {
                return false;
            }

            // The groups and the rows of the person, in the order of the id of the group, as every action that locks groups
            $present = self::lockGroups($communityId, [...$missing, ...$over]);
            $changed = false;
            foreach ($present as $groupId) {
                $outcome = in_array($groupId, $missing, true)
                    ? self::write($communityId, $groupId, $userId, AccessReason::rule())
                    : self::end($groupId, $userId, [KnowiiAccessReasonKind::Rule]);
                $changed = $changed || in_array($outcome, [self::ADDED, self::REMOVED], true);
            }

            return $changed;
        }, self::ATTEMPTS);
    }

    /**
     * Whether the person got this group for a number of days before, also when it ended or when they left the community. An
     * invitation or a link with a length then gives nothing: without this rule, a leave and a new join start the days again. A
     * manager can always give the group again by hand.
     */
    public static function hadLength(int $groupId, int $userId): bool
    {
        return AccessGroupGrant::query()->where('user_id', $userId)->where('access_group_id', $groupId)->whereNotNull('access_days')->exists();
    }

    /**
     * The person left the community or was removed from it: they keep no group of it. Every reason goes, but a reason that came
     * with a length: it ends and stays (hadLength()), until the daily prune deletes it. The caller holds the lock of the
     * community and deleted the row of the member, in its transaction.
     */
    public static function forget(Community $community, User $member): void
    {
        $groups = AccessGroup::query()->where('community_id', $community->id)->select('id');
        AccessGroupMember::query()->where('user_id', $member->id)->whereIn('access_group_id', $groups)->delete();
        $reasons = AccessGroupGrant::query()->where('user_id', $member->id)->where('community_id', $community->id);
        $reasons->clone()->whereNull('access_days')->delete();
        $open = $reasons->whereNull('ended_at');
        $open->clone()->where('ends_at', '<=', now())->update(['ended_at' => DB::raw('ends_at')]);
        $open->update(['ended_at' => now()]);
    }

    /**
     * What the clock ended, for at most `$limit` people and groups at once (`access:settle`, each minute): each reason whose
     * end passed is over at its own end, and a person whom no other reason keeps goes out. The rows are locked in the order of
     * the group and the person, then everything is read again: a change of the same moment comes before or after it. A run that
     * comes late, or a second one, gives the same rows.
     *
     * @return array{pairs: int, out: list<array{community_id: int, user_id: int}>} How many people and groups had such a reason, and who went out
     */
    public static function settleEnds(int $limit): array
    {
        return DB::transaction(static function () use ($limit): array {
            $now = now();
            $due = AccessGroupGrant::query()->whereNull('ended_at')->where('ends_at', '<=', $now)
                ->distinct()->orderBy('access_group_id')->orderBy('user_id')->limit($limit)->get(['community_id', 'access_group_id', 'user_id']);
            if ($due->isEmpty()) {
                return ['pairs' => 0, 'out' => []];
            }

            $pairs = self::isOneOf(
                array_values($due->map(static fn (AccessGroupGrant $grant): int => $grant->access_group_id)->all()),
                array_values($due->map(static fn (AccessGroupGrant $grant): int => $grant->user_id)->all()),
            );
            // The line of an end names the community and the account: a deletion of one of them comes before or after the batch
            Community::query()->whereKey($due->pluck('community_id')->unique()->all())->orderBy('id')->lock('for key share')->get(['id']);
            self::lockAccounts(array_values($due->map(static fn (AccessGroupGrant $grant): int => $grant->user_id)->unique()->all()), null);
            AccessGroupMember::query()->where($pairs)->orderBy('access_group_id')->orderBy('user_id')->lockForUpdate()->get(['id']);
            // The last end of each pair is the last one of the list
            $ending = AccessGroupGrant::query()->where($pairs)->whereNull('ended_at')->where('ends_at', '<=', $now)
                ->orderBy('ends_at')->orderBy('id')->lockForUpdate()->get(['id', 'access_group_id', 'user_id']);
            AccessGroupGrant::query()->whereIntegerInRaw('id', $ending->modelKeys())->update(['ended_at' => DB::raw('ends_at')]);
            $over = AccessGroupMember::query()->where($pairs)->with('accessGroup:id,community_id')
                ->whereNotExists(self::activeOfTheRow($now))->get();
            AccessGroupMember::query()->whereKey($over->modelKeys())->delete();
            $last = $ending->keyBy(static fn (AccessGroupGrant $grant): string => $grant->access_group_id.':'.$grant->user_id);
            AccessNotices::forgetReminders(array_values($ending->map(static fn (AccessGroupGrant $grant): int => $grant->id)->all()));
            AccessNotices::ended(array_values(array_filter($over->map(static fn (AccessGroupMember $row): ?int => $last->get($row->access_group_id.':'.$row->user_id)?->id)->all())));

            return [
                'pairs' => $due->count(),
                'out' => array_values($over->map(static fn (AccessGroupMember $row): array => ['community_id' => $row->accessGroup->community_id, 'user_id' => $row->user_id])->all()),
            ];
        }, self::ATTEMPTS);
    }

    /**
     * The people whose access starts now, for at most `$limit` reasons whose start came: each one comes into the group, in the
     * locks of every other way in. One at a time: only the API gives a later start.
     *
     * @return array{reasons: int, in: list<array{community_id: int, user_id: int}>} How many of these reasons wait no more, and who came in
     */
    public static function settleStarts(int $limit): array
    {
        $reasons = 0;
        $in = [];
        $due = AccessGroupGrant::query()->where('waits_for_start', true)->whereNull('ended_at')->where('starts_at', '<=', now())
            ->orderBy('access_group_id')->orderBy('user_id')->limit($limit)->get();
        foreach ($due as $grant) {
            $outcome = self::repair($grant->community_id, $grant->access_group_id, $grant->user_id);
            $reasons += $outcome === null ? 0 : 1;
            if ($outcome === self::ADDED) {
                $in[] = ['community_id' => $grant->community_id, 'user_id' => $grant->user_id];
            }
        }

        return ['reasons' => $reasons, 'in' => $in];
    }

    /**
     * The people and the groups where the row and the reasons do not say the same (`access:compare`, each night), read by
     * `$chunk`. It writes nothing. A reason that is due is not a difference: settleEnds() and settleStarts() come first
     *
     * @return Generator<int, array{community_id: int, access_group_id: int, user_id: int}>
     */
    public static function differences(int $chunk): Generator
    {
        foreach (AccessGroupMember::query()->with('accessGroup:id,community_id')->whereNotExists(self::activeOfTheRow(now()))->lazyById($chunk) as $row) {
            yield ['community_id' => $row->accessGroup->community_id, 'access_group_id' => $row->access_group_id, 'user_id' => $row->user_id];
        }
        $withoutRow = AccessGroupGrant::query()->active()->whereNotExists(static fn (Query $rows) => $rows->selectRaw('1')->from('access_group_members')
            ->whereColumn('access_group_members.access_group_id', 'access_group_grants.access_group_id')
            ->whereColumn('access_group_members.user_id', 'access_group_grants.user_id'));
        foreach ($withoutRow->lazyById($chunk) as $grant) {
            yield ['community_id' => $grant->community_id, 'access_group_id' => $grant->access_group_id, 'user_id' => $grant->user_id];
        }
    }

    /**
     * Make the row of one person and group say what their reasons say. The reasons decide. Null when the group is gone, or when
     * the person is not a member of the community: nothing changes then.
     *
     * @return self::ADDED|self::KEPT|self::REMOVED|self::WAITS|null
     */
    public static function repair(int $communityId, int $groupId, int $userId): ?string
    {
        return DB::transaction(static function () use ($communityId, $groupId, $userId): ?string {
            if (! self::lockMember($communityId, $userId) || self::lockGroups($communityId, [$groupId]) === []) {
                return null;
            }
            $isNew = self::insertOrLock($groupId, $userId);

            return self::finish($groupId, $userId, $isNew, self::settlePair($groupId, $userId));
        }, self::ATTEMPTS);
    }

    /**
     * The active reasons of the person and the group of a row of `access_group_members`
     *
     * @return Builder<AccessGroupGrant>
     */
    private static function activeOfTheRow(CarbonInterface $now): Builder
    {
        $grants = AccessGroupGrant::query()->selectRaw('1')
            ->whereColumn('access_group_grants.access_group_id', 'access_group_members.access_group_id')
            ->whereColumn('access_group_grants.user_id', 'access_group_members.user_id');
        AccessGroupGrant::whereActive($grants, $now);

        return $grants;
    }

    /**
     * Change one reason, in the locks of every other way in or out: the row of the person is there or not, because a reason can
     * start later
     *
     * @param  Closure(AccessGroupGrant): void  $change
     * @return self::ADDED|self::REMOVED|self::KEPT|self::WAITS|null
     */
    private static function changeOne(AccessGroupGrant $grant, User $by, Closure $change): ?string
    {
        return DB::transaction(static function () use ($grant, $by, $change): ?string {
            if (! self::lockMember($grant->community_id, $grant->user_id, $by->id) || self::lockGroups($grant->community_id, [$grant->access_group_id]) === []) {
                return null;
            }
            $isNew = self::insertOrLock($grant->access_group_id, $grant->user_id);
            $reasons = AccessGroupGrant::query()->whereKey($grant->id)->whereIn('kind', KnowiiAccessReasonKind::givenByPeople());
            AccessGroupGrant::whereOpen($reasons);
            $open = $reasons->first();
            if ($open === null) {
                // Nothing changes: `access:settle` writes the end of a reason that passed, and tells it
                if ($isNew) {
                    AccessGroupMember::query()->where('access_group_id', $grant->access_group_id)->where('user_id', $grant->user_id)->delete();
                }

                return null;
            }
            // This reason holds or starts later: an end that passed is not what puts the person out
            self::settlePair($grant->access_group_id, $grant->user_id);
            $change($open->refresh());

            return self::finish($grant->access_group_id, $grant->user_id, $isNew);
        }, self::ATTEMPTS);
    }

    /**
     * Whether the person is in the community now. Their row stays until the end of the transaction, so a leave or a removal at
     * the same moment comes before or after the whole change. The owner has no row. The account comes before the member, as the
     * transfer of the ownership and the deletion of an account take them: the new rows name the account and lock it anyway.
     * The account that makes the change is locked with it: the reason names it
     *
     * @throws ModelNotFoundException<User> The account that makes the change is gone
     */
    private static function lockMember(int $communityId, int $userId, ?int $byId = null): bool
    {
        Community::query()->whereKey($communityId)->lock('for key share')->first(['id']);
        self::lockAccounts($byId === null ? [$userId] : [$userId, $byId], $byId);

        return CommunityMember::query()->where('community_id', $communityId)->where('user_id', $userId)->lock('for key share')->first(['id']) !== null
            || Community::query()->whereKey($communityId)->where('owner_id', $userId)->exists();
    }

    /**
     * The accounts of a change, in the order of their ids: a deletion of one of them comes before or after the whole change
     *
     * @param  list<int>  $userIds
     *
     * @throws ModelNotFoundException<User> The account that makes the change is gone
     */
    private static function lockAccounts(array $userIds, ?int $byId): void
    {
        $present = User::query()->whereKey($userIds)->orderBy('id')->lock('for key share')->get(['id']);
        if ($byId !== null && ! $present->contains($byId)) {
            throw (new ModelNotFoundException)->setModel(User::class);
        }
    }

    /**
     * The groups that exist, locked before the rows of the person in them: the delete of a group locks them in the same order
     *
     * @param  list<int>  $groupIds
     * @param  ?AccessReason  $for  A new reason: only the groups that take it
     * @return list<int>
     */
    private static function lockGroups(int $communityId, array $groupIds, ?AccessReason $for = null): array
    {
        return array_values(AccessGroup::query()->where('community_id', $communityId)->whereIn('id', $groupIds)->orderBy('id')
            ->when($for !== null, static fn (Builder $groups) => $groups->where('cohort_id', $for?->cohortId))
            ->lock('for key share')->get(['id'])->map(static fn (AccessGroup $group): int => $group->id)->all());
    }

    /**
     * @return self::ADDED|self::KEPT|self::REMOVED|self::WAITS
     */
    private static function write(int $communityId, int $groupId, int $userId, AccessReason $reason): string
    {
        $isNew = self::insertOrLock($groupId, $userId);
        $endedId = self::settlePair($groupId, $userId);

        if ($reason->days !== null && self::hadLength($groupId, $userId)) {
            return self::finish($groupId, $userId, $isNew, $endedId);
        }

        $end = $reason->days === null ? $reason->endsAt : AccessLength::endOf($reason->days, User::query()->findOrFail($userId));
        // The column keeps whole seconds and the database rounds: a later second would not have started yet
        $now = CarbonImmutable::now()->startOfSecond();
        $start = $reason->startsAt !== null && $reason->startsAt->greaterThan($now) ? $reason->startsAt : $now;
        $open = AccessGroupGrant::query()->where('access_group_id', $groupId)->where('user_id', $userId)
            ->where('kind', $reason->kind)->whereNull('ended_at')->first();
        if ($open !== null) {
            self::giveAgain($open, $reason, $start, $end);
        } else {
            AccessGroupGrant::query()->create([
                'community_id' => $communityId,
                'access_group_id' => $groupId,
                'user_id' => $userId,
                'kind' => $reason->kind,
                'granted_by_id' => $reason->grantedById,
                'invite_link_id' => $reason->inviteLinkId,
                'cohort_id' => $reason->cohortId,
                'starts_at' => $start,
                'ends_at' => $end,
                'ends_set_at' => $end === null ? null : $now,
                'access_days' => $reason->days,
                'waits_for_start' => $start->greaterThan($now),
            ]);
        }

        return self::finish($groupId, $userId, $isNew, $endedId);
    }

    /**
     * The same kind of reason again: the one that is there stays, with its giver and its date. It takes the end that the giver
     * chose now, and a start that did not come yet moves to the new one: an end that is not after it goes. A length never makes
     * an access shorter
     */
    private static function giveAgain(AccessGroupGrant $open, AccessReason $reason, CarbonImmutable $start, ?CarbonImmutable $end): void
    {
        if ($open->waits_for_start) {
            $open->fill(['starts_at' => $start, 'waits_for_start' => $start->isFuture()]);
            if ($open->ends_at?->lessThanOrEqualTo($start) === true) {
                $open->fill(['ends_at' => null]);
            }
        }
        if ($reason->choosesTheEnd) {
            $open->fill(['ends_at' => $end]);
        } elseif ($reason->days !== null && $end !== null && $open->ends_at !== null && $open->ends_at->lessThan($end)) {
            $open->fill(['ends_at' => $end, 'access_days' => $reason->days]);
        }
        if ($open->isDirty('ends_at')) {
            $open->fill(['ends_set_at' => now(), 'reminded_at' => null]);
        }
        if ($open->isDirty()) {
            $open->fill(['changed_by_id' => $reason->grantedById])->save();
        }
    }

    /**
     * @param  list<KnowiiAccessReasonKind>  $kinds
     * @return self::REMOVED|self::KEPT|null
     */
    private static function end(int $groupId, int $userId, array $kinds, ?int $byId = null): ?string
    {
        return DB::transaction(static function () use ($groupId, $userId, $kinds, $byId): ?string {
            // The line of an end that passed names the community and the account. The reason names who ended it: the order of the
            // ids holds for both accounts
            Community::query()->whereIn('id', AccessGroup::query()->whereKey($groupId)->select('community_id'))->lock('for key share')->first(['id']);
            self::lockAccounts($byId === null ? [$userId] : [$userId, $byId], $byId);
            $row = AccessGroupMember::query()->where('access_group_id', $groupId)->where('user_id', $userId)->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }

            $endedId = self::settlePair($groupId, $userId);
            AccessGroupGrant::query()->where('access_group_id', $groupId)->where('user_id', $userId)->whereIn('kind', $kinds)
                ->whereNull('ended_at')->update(['ended_at' => now(), 'ended_by_id' => $byId]);

            return self::finish($groupId, $userId, false, $endedId) === self::KEPT ? self::KEPT : self::REMOVED;
        }, self::ATTEMPTS);
    }

    /**
     * The row of the person in the group, inserted or locked. Returns whether it is new. An insert waits for another change
     * that inserts or deletes the same row; when that one deleted it, the insert runs again
     */
    private static function insertOrLock(int $groupId, int $userId): bool
    {
        while (true) {
            if (AccessGroupMember::query()->insertOrIgnore(['access_group_id' => $groupId, 'user_id' => $userId, 'created_at' => now()]) === 1) {
                return true;
            }
            if (AccessGroupMember::query()->where('access_group_id', $groupId)->where('user_id', $userId)->lockForUpdate()->first(['id']) !== null) {
                return false;
            }
        }
    }

    /**
     * What the clock changed for one person and group, before any other change of them: a reason whose end passed is over, at
     * its own end, and the next one of its kind is a new row; a reason whose start came waits no more.
     *
     * @return ?int The reason whose end puts the person out, when no other one holds: the change can still keep them
     */
    private static function settlePair(int $groupId, int $userId): ?int
    {
        $open = AccessGroupGrant::query()->where('access_group_id', $groupId)->where('user_id', $userId)->whereNull('ended_at');
        $last = $open->clone()->where('ends_at', '<=', now())->orderByDesc('ends_at')->orderByDesc('id')->first(['id']);
        if ($last !== null) {
            $open->clone()->where('ends_at', '<=', now())->update(['ended_at' => DB::raw('ends_at')]);
        }
        $open->clone()->where('waits_for_start', true)->where('starts_at', '<=', now())->update(['waits_for_start' => false]);

        return $last === null || $open->active()->exists() ? null : $last->id;
    }

    /**
     * The rule of the two tables, at the end of each change: the row stays exactly while one reason holds. A reminder that is
     * not true any more goes, and a person whom an end put out gets the line of it
     *
     * @param  ?int  $endedId  The answer of settlePair()
     * @return self::ADDED|self::KEPT|self::REMOVED|self::WAITS
     */
    private static function finish(int $groupId, int $userId, bool $isNew, ?int $endedId = null): string
    {
        AccessNotices::forgetStaleReminders($groupId, $userId);
        if (AccessGroupGrant::query()->active()->where('access_group_id', $groupId)->where('user_id', $userId)->exists()) {
            return $isNew ? self::ADDED : self::KEPT;
        }
        AccessGroupMember::query()->where('access_group_id', $groupId)->where('user_id', $userId)->delete();
        if (! $isNew && $endedId !== null) {
            AccessNotices::ended([$endedId]);
        }

        return $isNew ? self::WAITS : self::REMOVED;
    }

    /**
     * The rows of these people in these groups, and no other pair of them
     *
     * @param  list<int>  $groupIds
     * @param  list<int>  $userIds  The person at the same place of the other list
     * @return Closure(Builder<covariant Model>): void
     */
    private static function isOneOf(array $groupIds, array $userIds): Closure
    {
        return static function (Builder $query) use ($groupIds, $userIds): void {
            $query->whereRaw('(access_group_id, user_id) IN (SELECT * FROM unnest(?::bigint[], ?::bigint[]))', ['{'.implode(',', $groupIds).'}', '{'.implode(',', $userIds).'}']);
        };
    }
}
