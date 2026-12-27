<?php

namespace App\Support;

use App\Enums\KnowiiAccessReasonKind;
use App\Models\AccessGroup;
use App\Models\AccessGroupGrant;
use App\Models\Community;
use App\Models\User;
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
 * - A person reads their own reasons that hold, with the name of who invited them, and never the name of a manager.
 *
 * WARNING: aligned with accessReasonSchema (access-group.schema.ts)
 *
 * @phpstan-type ReasonPerson array{cuid: string, name: string}
 * @phpstan-type Reason array{cuid: ?string, kind: string, granted_by: ?ReasonPerson, invite_link: ?array{cuid: string, name: string}, account: ?string, starts_at: ?string, ends_at: ?string, note: ?string, removable: bool, ended_at: ?string, ended_by: ?ReasonPerson}
 */
final class AccessReasonFor
{
    /** The newest reasons that ended, for each person of a list */
    public const int MAX_ENDED = 20;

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
     * Loads what managed() reads, for all these people at once: the reasons that hold, and the newest ones that ended
     *
     * @param  Collection<int, User>  $people
     */
    public static function load(Collection $people, AccessGroup $group, User $reader): void
    {
        $names = ['grantedBy:id,cuid,name', 'inviteLink:id,cuid,name', 'endedBy:id,cuid,name'];
        $kinds = self::readsEverything($reader, $group->community) ? KnowiiAccessReasonKind::cases() : self::MODERATOR_KINDS;

        $people->load([
            'accessGroupGrants' => static function (HasMany $grants) use ($group, $names): void {
                AccessGroupGrant::whereActive($grants->getQuery());
                $grants->where('access_group_id', $group->id)->with($names)->orderBy('starts_at')->orderBy('id');
            },
            'endedAccessGroupGrants' => static fn (HasMany $grants) => $grants->where('access_group_id', $group->id)->whereIn('kind', $kinds)
                ->with($names)->orderByDesc('ended_at')->orderByDesc('id')->limit(self::MAX_ENDED),
        ]);
    }

    /**
     * The reasons of a person in a group, for a reader who manages the members or the groups. load() comes first
     *
     * @return array{reasons: list<Reason>, ended_reasons: list<Reason>}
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
            'reasons' => [...$reasons, ...$hidden],
            'ended_reasons' => array_values($person->endedAccessGroupGrants
                ->filter(static fn (AccessGroupGrant $grant): bool => $all || in_array($grant->kind, self::MODERATOR_KINDS, true))
                ->map(static fn (AccessGroupGrant $grant): array => self::whole($grant, $all))->all()),
        ];
    }

    /**
     * The groups of a person in a community, by name, each with their own reasons that hold
     *
     * @return list<array{group: array{cuid: string, name: string}, reasons: list<Reason>}>
     */
    public static function own(User $person, Community $community): array
    {
        $grants = AccessGroupGrant::query()->active()->where('user_id', $person->id)->where('community_id', $community->id)
            ->with('grantedBy:id,cuid,name')->orderBy('starts_at')->orderBy('id')->get()->groupBy('access_group_id');
        $groups = $person->accessGroups()->where('access_groups.community_id', $community->id)
            ->orderBy('access_groups.name')->orderBy('access_groups.id')->get();

        $access = [];
        foreach ($groups as $group) {
            $reasons = [];
            foreach ($grants->get($group->id) ?? [] as $grant) {
                $reasons[] = [
                    ...self::NOTHING,
                    'cuid' => $grant->cuid,
                    'kind' => $grant->kind->value,
                    'granted_by' => $grant->kind === KnowiiAccessReasonKind::Invitation ? self::person($grant->grantedBy) : null,
                    'account' => self::account($grant),
                    'starts_at' => $grant->starts_at->toIso8601String(),
                    'ends_at' => $grant->ends_at?->toIso8601String(),
                    'note' => $grant->note,
                    'removable' => false,
                ];
            }
            $access[] = ['group' => ['cuid' => $group->cuid, 'name' => $group->name], 'reasons' => $reasons];
        }

        return $access;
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
            'removable' => $grant->ended_at === null && in_array($grant->kind, KnowiiAccessReasonKind::givenByPeople(), true),
            'ended_at' => $grant->ended_at?->toIso8601String(),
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
