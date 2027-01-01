<?php

namespace App\Support;

use App\Enums\KnowiiAccessReasonKind;
use App\Enums\KnowiiCommunityMemberRole;
use App\Http\Resources\AuthorResource;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\Community;
use App\Models\CommunityMember;
use App\Models\Space;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Gate;

/**
 * Who reads what of a reason for access (#1452, ADR 0088, design 4.5). The one place that decides it: the API, the pages and
 * the resources take its answer.
 *
 * - The owner and the admins read every reason of every member.
 * - A moderator who sees the access groups reads the kinds of a list, without the name of an invite link: only the owner and
 *   the admins manage the links. Every kind that is not on the list is `other`, one time, with nothing else.
 * - A reason whose end passed reads as ended, also in the minute before `access:settle` writes it.
 * - A person reads their own reasons that hold, with the name of who invited them, and never the name of a manager.
 *
 * The reasons of a cohort are not here: its pages say who is in it (ADR 0108).
 *
 * WARNING: aligned with accessReasonSchema (access-group.schema.ts)
 *
 * @phpstan-type ReasonPerson array{cuid: string, name: string}
 * @phpstan-type Reason array{cuid: ?string, kind: string, granted_by: ?ReasonPerson, invite_link: ?array{cuid: string, name: string}, account: ?string, starts_at: ?string, ends_at: ?string, note: ?string, removable: bool, ended_at: ?string, ended_by: ?ReasonPerson}
 * @phpstan-type OwnAccess array{group: array{cuid: string, name: string}, state: string, at: ?string, once: bool, reasons: list<Reason>}
 * @phpstan-type EarlierAccess array{group: array{cuid: string, name: string}, state: string, at: string}
 */
final class AccessReasonFor
{
    /** The newest reasons that ended, for each person of a list */
    public const int MAX_ENDED = 20;

    /** How long a person reads that their access ended, or that a new join gave nothing. The lock page says it for as long */
    public const int ENDED_DAYS = 30;

    /**
     * What a moderator reads. A new kind is `other` until somebody adds it here
     *
     * @var list<KnowiiAccessReasonKind>
     */
    private const array MODERATOR_KINDS = [KnowiiAccessReasonKind::Manual, KnowiiAccessReasonKind::Invitation, KnowiiAccessReasonKind::InviteLink, KnowiiAccessReasonKind::NewMember];

    private const array NOTHING = [
        'cuid' => null, 'granted_by' => null, 'invite_link' => null, 'account' => null, 'starts_at' => null, 'ends_at' => null, 'note' => null, 'ended_at' => null, 'ended_by' => null,
    ];

    /**
     * Loads what managed() reads, for all these people at once: the reasons that did not end, and the newest ones that ended.
     * Returns the ids of the ones who read every space of the community, with or without the group: the owner and the admins
     *
     * @param  Collection<int, User>  $people
     * @return list<int>
     */
    public static function load(Collection $people, AccessGroup $group, User $reader): array
    {
        $names = ['grantedBy:id,cuid,name', 'inviteLink:id,cuid,name', 'endedBy:id,cuid,name'];
        $kinds = self::readsEverything($reader, $group->community) ? KnowiiAccessReasonKind::cases() : self::MODERATOR_KINDS;

        $people->load([
            'accessGroupGrants' => static function (HasMany $grants) use ($group, $names): void {
                AccessGroupGrant::whereOpen($grants->getQuery());
                $grants->where('access_group_id', $group->id)->with($names)->orderBy('starts_at')->orderBy('id');
            },
            'endedAccessGroupGrants' => static fn (HasMany $grants) => $grants->where('access_group_id', $group->id)->whereIn('kind', $kinds)
                ->with($names)->orderByRaw('coalesce(ended_at, ends_at) desc')->orderByDesc('id')->limit(self::MAX_ENDED),
        ]);

        $ids = array_values($people->map(static fn (User $person): int => $person->id)->all());
        $admins = CommunityMember::query()->where('community_id', $group->community_id)->where('role', KnowiiCommunityMemberRole::Admin)
            ->whereIn('user_id', $ids)->get(['user_id'])->map(static fn (CommunityMember $member): int => $member->user_id)->all();

        return array_values(array_intersect($ids, [$group->community->owner_id, ...$admins]));
    }

    /**
     * The people of a group whose access has an end before this moment: no reason of them holds without an end, and the end of
     * the access is the latest one
     *
     * @return Builder<AccessGroupGrant>
     */
    public static function endsOf(AccessGroup $group, CarbonInterface $before): Builder
    {
        return AccessGroupGrant::query()->active()->where('access_group_id', $group->id)
            ->select('user_id')->selectRaw('max(ends_at) as ends_at')->groupBy('user_id')
            ->havingRaw('bool_and(ends_at is not null) and max(ends_at) < ?', [$before]);
    }

    /**
     * The reasons of a community that did not end, that this reader reads: with a moment, the ones that end before it, the first
     * end first; else the oldest first
     *
     * @return Builder<AccessGroupGrant>
     */
    public static function openIn(Community $community, User $reader, ?CarbonInterface $endsBefore): Builder
    {
        // The group of a cohort is in no list of groups (#2062)
        $grants = AccessGroupGrant::query()->where('community_id', $community->id)->whereNull('cohort_id');
        AccessGroupGrant::whereOpen($grants);
        if (! self::readsEverything($reader, $community)) {
            $grants->whereIn('kind', self::MODERATOR_KINDS);
        }
        if ($endsBefore !== null) {
            $grants->where('ends_at', '<', $endsBefore)->orderBy('ends_at');
        }

        return $grants->orderBy('id');
    }

    /**
     * These reasons as lines of the list of a community, each with its group and its member
     *
     * @param  Collection<int, AccessGroupGrant>  $grants
     * @return list<array{group: array{cuid: string, name: string}, member: AuthorResource, cuid: ?string, kind: string, granted_by: ?ReasonPerson, invite_link: ?array{cuid: string, name: string}, account: ?string, starts_at: ?string, ends_at: ?string, note: ?string, removable: bool, ended_at: ?string, ended_by: ?ReasonPerson}>
     */
    public static function lines(Collection $grants, Community $community, User $reader): array
    {
        $grants->load(['accessGroup:id,cuid,name', 'user', 'grantedBy:id,cuid,name', 'inviteLink:id,cuid,name', 'endedBy:id,cuid,name']);
        $all = self::readsEverything($reader, $community);

        return array_values($grants->map(static fn (AccessGroupGrant $grant): array => [
            'group' => ['cuid' => $grant->accessGroup->cuid, 'name' => $grant->accessGroup->name],
            'member' => AuthorResource::make($grant->user),
            ...self::whole($grant, $all),
        ])->all());
    }

    /**
     * The reasons of a person in a group, for a reader who manages the members or the groups, and the end of the access: null
     * while a reason holds without an end, also one that the reader does not see. load() comes first
     *
     * @return array{ends_at: ?string, reasons: list<Reason>, ended_reasons: list<Reason>}
     */
    public static function managed(User $person, AccessGroup $group, User $reader): array
    {
        $all = self::readsEverything($reader, $group->community);
        $reasons = [];
        $hidden = [];
        foreach ($person->accessGroupGrants as $grant) {
            if ($all || in_array($grant->kind, self::MODERATOR_KINDS, true)) {
                $reasons[] = self::whole($grant, $all);
            } else {
                $hidden = [[...self::NOTHING, 'kind' => 'other', 'removable' => false]];
            }
        }

        return [
            'ends_at' => self::endOf($person)?->toIso8601String(),
            'reasons' => [...$reasons, ...$hidden],
            'ended_reasons' => array_values($person->endedAccessGroupGrants
                ->filter(static fn (AccessGroupGrant $grant): bool => $all || in_array($grant->kind, self::MODERATOR_KINDS, true))
                ->map(static fn (AccessGroupGrant $grant): array => self::whole($grant, $all))->all()),
        ];
    }

    /**
     * The access of a person in a community, by the name of the group: the groups that they have, the ones that start later, and
     * the ones that ended in the last days.
     *
     * - `holds`: `at` is the end, null without one, with the reasons that hold.
     * - `starts`: `at` is the start. - `ended`: the end passed, `at` is that end. A group that a person took away is not a line.
     * - `had`: the person came to the community again, and had the group for a number of days before (AccessGroupMemberships::
     *   hadLength()): `at` is when it ended.
     *
     * @return list<OwnAccess>
     */
    public static function own(User $person, Community $community): array
    {
        return self::ownAccess($person, $community);
    }

    /**
     * The groups that a way in with a length did not give, because the person had a length for them before: `holds` with its end,
     * else `had` with the moment when it ended. A group without an end is not in the list: nothing is missing
     *
     * @param  list<int>  $groupIds
     * @return list<EarlierAccess>
     */
    public static function earlier(User $person, Community $community, array $groupIds): array
    {
        $earlier = [];
        foreach ($groupIds === [] ? [] : self::ownAccess($person, $community, $groupIds) as $line) {
            if ($line['at'] !== null) {
                $earlier[] = ['group' => $line['group'], 'state' => $line['state'] === 'ended' ? 'had' : $line['state'], 'at' => $line['at']];
            }
        }

        return $earlier;
    }

    /**
     * On the lock page of a space: the groups that open it and that the person had, or that open for them later. No other group
     * is named, so the page never says which groups open a space
     *
     * @return list<EarlierAccess>
     */
    public static function ofLockedSpace(User $person, Space $space): array
    {
        $opening = AccessGroup::query()->whereKey($space->openingAccessGroupIds())->pluck('cuid')->all();
        $access = [];
        foreach ($opening === [] ? [] : self::ownAccess($person, $space->community) as $line) {
            if ($line['at'] !== null && $line['state'] !== 'holds' && in_array($line['group']['cuid'], $opening, true)) {
                $access[] = ['group' => $line['group'], 'state' => $line['state'], 'at' => $line['at']];
            }
        }

        return $access;
    }

    /**
     * "You had Club until 3 March." for each of these groups, in the time zone of the person
     *
     * @param  list<EarlierAccess>  $earlier
     */
    public static function earlierInWords(array $earlier, User $person): string
    {
        $zone = NotificationMailChoices::zoneOf($person);

        return implode(' ', array_map(static fn (array $line): string => 'You '.($line['state'] === 'holds' ? 'have ' : 'had ').$line['group']['name']
            .' until '.AccessLength::inWords(CarbonImmutable::parse($line['at']), $zone).'.', $earlier));
    }

    /**
     * @param  ?list<int>  $groupIds  Only these groups, whenever they ended
     * @return list<OwnAccess>
     */
    private static function ownAccess(User $person, Community $community, ?array $groupIds = null): array
    {
        $since = now()->subDays(self::ENDED_DAYS);
        $grants = AccessGroupGrant::query()->where('user_id', $person->id)->where('community_id', $community->id)->whereNull('cohort_id')
            ->when($groupIds !== null, static fn (Builder $only) => $only->whereIn('access_group_id', $groupIds ?? []))
            ->where(static fn (Builder $which) => $which->whereNull('ended_at')->orWhere('ended_at', '>=', $since)->orWhereNotNull('access_days'))
            ->with(['grantedBy:id,cuid,name', 'accessGroup:id,cuid,name'])->orderBy('starts_at')->orderBy('id')->get()->groupBy('access_group_id');
        $joinedAt = CommunityMember::query()->where('community_id', $community->id)->where('user_id', $person->id)->first(['created_at'])?->created_at;

        $access = [];
        foreach ($grants as $ofGroup) {
            $line = self::ownLine($ofGroup, $joinedAt, $groupIds === null ? $since : null);
            if ($line !== null) {
                $access[] = $line;
            }
        }
        usort($access, static fn (array $a, array $b): int => [mb_strtolower($a['group']['name']), $a['group']['cuid']] <=> [mb_strtolower($b['group']['name']), $b['group']['cuid']]);

        return $access;
    }

    /**
     * One line of the own access, from all the reasons of the person for one group. Null when there is nothing to say
     *
     * @param  Collection<int, AccessGroupGrant>  $grants
     * @param  ?CarbonInterface  $since  The oldest end or new join that is still said, null for all of them
     * @return ?OwnAccess
     */
    private static function ownLine(Collection $grants, ?CarbonInterface $joinedAt, ?CarbonInterface $since): ?array
    {
        $group = $grants->firstOrFail()->accessGroup;
        $open = $grants->filter(static fn (AccessGroupGrant $grant): bool => $grant->endedAt() === null);
        // An access for a number of days is given once: it does not come back after a leave or a removal
        // (AccessGroupMemberships::hadLength()). An invitation without a length can take the end away
        $once = $open->contains(static fn (AccessGroupGrant $grant): bool => $grant->access_days !== null && $grant->ends_at !== null);
        $holding = $open->reject(static fn (AccessGroupGrant $grant): bool => $grant->starts_at->isFuture());
        if ($holding->isNotEmpty()) {
            return self::line($group, 'holds', self::latestEnd($holding), array_values($holding->map(self::ownReason(...))->all()), $once);
        }
        if ($open->isNotEmpty()) {
            return self::line($group, 'starts', $open->sortBy('starts_at')->first()?->starts_at, once: $once);
        }

        $last = $grants->sortByDesc(static fn (AccessGroupGrant $grant) => $grant->endedAt())->firstOrFail();
        $endedAt = $last->endedAt();
        if ($joinedAt !== null && $endedAt !== null && $endedAt->lessThanOrEqualTo($joinedAt)) {
            // Only a reason with a length stays after a leave
            return $last->access_days !== null && ($since === null || $joinedAt->greaterThan($since)) ? self::line($group, 'had', $endedAt) : null;
        }
        $endedByItself = $last->ends_at !== null && $endedAt !== null && $last->ends_at->equalTo($endedAt);

        return $endedByItself && ($since === null || $endedAt->greaterThan($since)) ? self::line($group, 'ended', $endedAt) : null;
    }

    /**
     * @param  list<Reason>  $reasons
     * @return OwnAccess
     */
    private static function line(AccessGroup $group, string $state, ?CarbonInterface $at, array $reasons = [], bool $once = false): array
    {
        return ['group' => ['cuid' => $group->cuid, 'name' => $group->name], 'state' => $state, 'at' => $at?->toIso8601String(), 'once' => $once, 'reasons' => $reasons];
    }

    /**
     * @return Reason
     */
    private static function ownReason(AccessGroupGrant $grant): array
    {
        return [
            ...self::NOTHING,
            'cuid' => $grant->cuid,
            'kind' => $grant->kind->value,
            'granted_by' => $grant->kind === KnowiiAccessReasonKind::Invitation ? self::person($grant->grantedBy) : null,
            'account' => self::account($grant),
            'starts_at' => $grant->starts_at->toIso8601String(),
            'ends_at' => $grant->ends_at?->toIso8601String(),
            // The note of the old reasons is about the history of the software: it tells the person nothing
            'note' => $grant->note === AccessGroupGrant::NOTE_OF_BEFORE ? null : $grant->note,
            'removable' => false,
        ];
    }

    /**
     * The end of these reasons: the latest one, null when one has none
     *
     * @param  Collection<int, AccessGroupGrant>  $holding
     */
    private static function latestEnd(Collection $holding): ?CarbonInterface
    {
        return $holding->contains(static fn (AccessGroupGrant $grant): bool => $grant->ends_at === null)
            ? null
            : $holding->map(static fn (AccessGroupGrant $grant) => $grant->ends_at)->filter()->sortDesc()->first();
    }

    /**
     * The end of the access of a person: the latest end of the reasons that hold, null when one has none. In the minute after
     * the last end, that end
     */
    private static function endOf(User $person): ?CarbonInterface
    {
        $holding = $person->accessGroupGrants->filter(static fn (AccessGroupGrant $grant): bool => ! $grant->starts_at->isFuture());

        return $holding->isEmpty() ? $person->endedAccessGroupGrants->first()?->endedAt() : self::latestEnd($holding);
    }

    private static function readsEverything(User $reader, Community $community): bool
    {
        return Gate::forUser($reader)->allows('manageAccessGroups', $community);
    }

    /**
     * @return Reason
     */
    private static function whole(AccessGroupGrant $grant, bool $withLink): array
    {
        $link = $withLink ? $grant->inviteLink : null;

        return [
            'cuid' => $grant->cuid,
            'kind' => $grant->kind->value,
            'granted_by' => self::person($grant->grantedBy),
            'invite_link' => $link === null ? null : ['cuid' => $link->cuid, 'name' => $link->name],
            'account' => self::account($grant),
            'starts_at' => $grant->starts_at->toIso8601String(),
            'ends_at' => $grant->ends_at?->toIso8601String(),
            'note' => $grant->note,
            'removable' => $grant->endedAt() === null && in_array($grant->kind, KnowiiAccessReasonKind::givenByPeople(), true),
            'ended_at' => $grant->endedAt()?->toIso8601String(),
            'ended_by' => self::person($grant->endedBy),
        ];
    }

    /**
     * The name of the sign-in provider whose account gives the reason; null when the instance has none any more
     */
    private static function account(AccessGroupGrant $grant): ?string
    {
        $label = $grant->kind === KnowiiAccessReasonKind::Rule ? OpenIdConnect::label() : '';

        return $label === '' ? null : $label;
    }

    /**
     * @return ?ReasonPerson
     */
    private static function person(?User $user): ?array
    {
        return $user === null ? null : ['cuid' => $user->cuid, 'name' => $user->name];
    }
}
