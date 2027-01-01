<?php

namespace App\Support;

use App\Models\AccessGroup;
use App\Models\Community;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The access groups that every new member of a community gets (#1398, ADR 0083): the groups that the managers marked
 * (`for_new_members`) and that no entitlement rule feeds.
 *
 * Each of the three joins (JoinCommunity, AcceptCommunityInvitation for a person who becomes a member now,
 * JoinCommunityThroughInviteLink) reads them in its transaction, right after the insert of the membership, and gives them
 * with the groups of its way in through JoinGrants::apply(), with the reason `new_member` (ADR 0088). A join reads the marks of that moment, and nothing
 * gives them again later: a hand removal holds, and a mark added later gives the group to nobody who is a member.
 */
final class NewMemberGrants
{
    /**
     * The marked groups without a rule, read with a shared lock. The caller holds the lock of the community row first,
     * as UpdateOnboarding does before it locks the groups, so a change of the setting waits for the join or comes before
     * it. SetAccessGroupRules locks the row of a group before it adds a rule and clears the mark: a group that gets a rule
     * meanwhile is read with its mark cleared. A group deleted meanwhile is not read.
     *
     * A way in that gives groups of its own passes their ids: one statement locks them all, in the order of the id.
     *
     * @param  list<int>  $givenIds  Groups of the community that the way in gives, also without the mark
     * @param  bool  $givenByRuleToo  Whether a given group that a rule feeds is given
     * @return Collection<int, AccessGroup>
     */
    public static function lockDefaults(Community $community, array $givenIds = [], bool $givenByRuleToo = false): Collection
    {
        return AccessGroup::query()->ofPeople()
            ->where('community_id', $community->id)
            ->where(static fn (Builder $either) => $either
                ->where(static fn (Builder $marked) => $marked->where('for_new_members', true)->whereDoesntHave('rules'))
                ->orWhere(static fn (Builder $given) => $given
                    ->whereIn('id', $givenIds)
                    ->when(! $givenByRuleToo, static fn (Builder $query) => $query->whereDoesntHave('rules'))))
            ->orderBy('id')
            ->sharedLock()
            ->get();
    }
}
