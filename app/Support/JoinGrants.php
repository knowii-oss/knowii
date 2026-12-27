<?php

namespace App\Support;

use App\Events\AccessGroups\AccessGroupsChanged;
use App\Events\Spaces\SpaceTreeChanged;
use App\Exceptions\BusinessException;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\MemberTag;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Gives the access groups and the member tags of an invitation (#1390, ADR 0061), and later of an invite link (#1391), to
 * a person who becomes a member, with the access groups of every new member (#1398, ADR 0083, NewMemberGrants): each of
 * the three joins calls it. The caller calls it inside the transaction of the join, after the attach: a failure
 * fails the whole join, and nothing stays. The caller reads the groups and the tags in that transaction with a shared
 * lock (as AcceptCommunityInvitation, or InvitationGrants::lockPresent), so a group or a tag that is gone is not given.
 *
 * Groups go through AccessGroupMemberships::give, tags through MemberTagAssignments::add: the one writer of each table. A
 * group has the reason of its way in (the invitation, the link), and the reason `new_member` when it is one of the groups of
 * every new member: a group that both give gets both reasons, so the end of one leaves the other (#1452, ADR 0088). A tag
 * past the limit of 20 tags of a member is skipped with a log line: the join never fails for a tag. A person who is a member
 * already gets them too, and keeps their role.
 *
 * After the commit, when the person came into a group: AccessGroupsChanged and SpaceTreeChanged, one time each (the
 * navigation of the member shows the spaces of the groups). No broadcast for a tag (ADR 0060 decision 20).
 */
final class JoinGrants
{
    /**
     * @param  iterable<AccessGroup>  $accessGroups  Groups of the community
     * @param  iterable<MemberTag>  $memberTags  Tags of the community
     * @param  bool  $isNew  The person becomes a member now: the groups with the mark have the reason `new_member`
     * @param  ?AccessReason  $given  The reason of the way in, for the groups that it gives itself
     * @param  list<int>  $givenIds  The ids of these groups
     * @return list<int> The groups of the way in that gave nothing: the person had them for a number of days before (#1452)
     */
    public static function apply(Community $community, User $member, iterable $accessGroups, iterable $memberTags, bool $isNew, ?AccessReason $given = null, array $givenIds = []): array
    {
        $changed = false;
        $goesOut = false;
        $hadBefore = [];
        foreach ($accessGroups as $group) {
            // A group of another community never comes this way: the reader of the lists checks it (InvitationGrants)
            if ($group->community_id !== $community->id) {
                continue;
            }
            $reasons = [
                ...($given !== null && in_array($group->id, $givenIds, true) ? [$given] : []),
                ...($isNew && $group->isForNewMembers() ? [AccessReason::newMember()] : []),
            ];
            foreach ($reasons as $reason) {
                if ($reason->days !== null && AccessGroupMemberships::hadLength($group->id, $member->id)) {
                    $hadBefore[] = $group->id;
                }
                $outcome = AccessGroupMemberships::give($group, $member, $reason);
                $changed = in_array($outcome, [AccessGroupMemberships::ADDED, AccessGroupMemberships::REMOVED], true) || $changed;
                // An access whose end passed, which the task of the minute did not settle yet
                $goesOut = $outcome === AccessGroupMemberships::REMOVED || $goesOut;
            }
        }

        foreach ($memberTags as $tag) {
            if ($tag->community_id !== $community->id) {
                continue;
            }
            $tag->setRelation('community', $community);
            try {
                MemberTagAssignments::add($tag, $member);
            } catch (BusinessException) {
                Log::warning('Member tag of the join skipped: the member has the most tags', ['community' => $community->cuid, 'tag' => $tag->cuid, 'member' => $member->cuid]);
            }
        }

        if ($changed) {
            // Both events wait for the commit of the join (ShouldDispatchAfterCommit), and are dropped by a rollback
            AccessGroupsChanged::dispatch($community->cuid);
            SpaceTreeChanged::dispatch($community->cuid);
        }
        if ($goesOut) {
            LiveConnections::endFor($member);
        }

        return $hadBefore;
    }
}
