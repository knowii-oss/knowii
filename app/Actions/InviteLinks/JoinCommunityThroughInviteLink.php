<?php

namespace App\Actions\InviteLinks;

use App\Contracts\InviteLinks\JoinsCommunitiesThroughInviteLinks;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiGettingStartedState;
use App\Enums\KnowiiInviteLinkStatus;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\InviteLinkUnusableException;
use App\Exceptions\JoinPausedException;
use App\Exceptions\PlanRefusalException;
use App\Models\AccessGroup;
use App\Models\Community;
use App\Models\InviteLink;
use App\Models\InviteLinkUse;
use App\Models\User;
use App\Support\AccessReason;
use App\Support\AccessReasonFor;
use App\Support\CarriedMemberListChoice;
use App\Support\EntitlementReads;
use App\Support\InviteLinkTexts;
use App\Support\JoinedThroughLink;
use App\Support\JoinGrants;
use App\Support\NewMemberGrants;
use App\Support\PlanGate;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class JoinCommunityThroughInviteLink implements JoinsCommunitiesThroughInviteLinks
{
    /**
     * A signed-in person joins a community through an invite link (#1391, ADR 0062), as a member, in a community by
     * invitation as in an open one. It does not go through JoinCommunity, which refuses a community that is not open.
     *
     * The checks, in this order: a verified email address; a token that finds a link; then, in one transaction that locks
     * the community (the lock of an accepted invitation and of a removal, PlanGate::lockToCount(), with and without plans)
     * and then the link, always in this order as the accept of an invitation: a link that works (on, before its end, below its maximum) of a community that
     * is not personal; a person who is not a member (the owner counts); a person whom no manager removed (a link does not
     * lift the block); no pause of the joins (#1910); a free place in the plan of the community (#1910, ADR 0090). Then the person becomes a member, the count of the link goes up by one, the join is recorded, and
     * the groups and the tags of the link are given (JoinGrants), with the access groups that the managers marked for
     * every new member (#1398, ADR 0083, NewMemberGrants). A group that a rule on an entitlement feeds at that moment is
     * not given. A length of the link counts from the join, and gives nothing to a person who had one for the group before.
     *
     * A link that does not work, whatever the reason, gives InviteLinkUnusableException. A member, a removed person, a
     * pause and a full community give a BusinessException, and nothing changes: no group, no tag, no count, no row.
     *
     * @throws BusinessException
     * @throws InviteLinkUnusableException
     */
    final public function join(User $user, string $token): JoinedThroughLink
    {
        self::ensureVerified($user);

        return self::joinThrough($user, InviteLink::findByToken($token));
    }

    /**
     * The same join, for the sha256 of the token (the page of a link, whose session keeps the hash only)
     *
     * @throws BusinessException
     * @throws InviteLinkUnusableException
     */
    final public function joinWithTokenHash(User $user, string $tokenHash): JoinedThroughLink
    {
        self::ensureVerified($user);

        return self::joinThrough($user, InviteLink::findByTokenHash($tokenHash));
    }

    /**
     * @throws BusinessException
     */
    private static function ensureVerified(User $user): void
    {
        if (! $user->hasVerifiedEmail()) {
            throw new BusinessException(InviteLinkTexts::VERIFY_EMAIL);
        }
    }

    /**
     * @throws BusinessException
     * @throws InviteLinkUnusableException
     */
    private static function joinThrough(User $user, ?InviteLink $link): JoinedThroughLink
    {
        if ($link === null) {
            throw new InviteLinkUnusableException;
        }

        try {
            // 3 attempts: a deadlock or a serialization failure runs the join again. The closure writes only rows; the
            // events of the join wait for the commit. The refusal of the plan is a value: the message to the managers stays
            $result = DB::transaction(static function () use ($user, $link): array|PlanRefusalException {
                $gate = PlanGate::lockToCount((new Community)->forceFill(['id' => $link->community_id]));
                $community = $gate->community;
                // The link as it is stored now, locked until the commit: two joins at the last use take it one after the other
                $locked = InviteLink::query()->whereKey($link->id)->lockForUpdate()->first();
                if ($locked === null || $community->visibility === KnowiiCommunityVisibility::Personal || $locked->status() !== KnowiiInviteLinkStatus::Active) {
                    throw new InviteLinkUnusableException;
                }

                // The memberships as they are stored now (a join that committed meanwhile, or a new attempt)
                $user->unsetRelation('communities');
                if ($user->belongsToCommunity($community)) {
                    throw new BusinessException(InviteLinkTexts::ALREADY_MEMBER);
                }
                if ($community->joinBlocks()->where('user_id', $user->id)->exists()) {
                    throw new BusinessException(InviteLinkTexts::BLOCKED);
                }
                $paused = $community->joinsPausedUntil();
                if ($paused !== null) {
                    throw new JoinPausedException($community, $user, $paused);
                }
                $refusal = $gate->member(hasLink: true);
                if ($refusal !== null) {
                    return $refusal;
                }

                // The "Getting started" card of the new member is open (#1398, ADR 0083)
                $community->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member, 'getting_started' => KnowiiGettingStartedState::Open]);
                // Only the join writes the count; the time of the last change of the link stays
                InviteLink::query()->whereKey($locked->id)->toBase()->increment('uses_count');
                InviteLinkUse::query()->create(['invite_link_id' => $locked->id, 'user_id' => $user->id]);

                // Read in the transaction with a shared lock: a group or a tag deleted meanwhile is skipped. A group that a
                // rule fed after the save of the link is not given. The access groups of every new member come with them
                // (#1398, ADR 0083); a group that the link gives too has both reasons (#1452)
                $givenIds = array_values($locked->accessGroups->map(static fn (AccessGroup $group): int => $group->id)->all());
                $groups = NewMemberGrants::lockDefaults($community, $givenIds);
                $tags = $locked->memberTags()->orderBy('member_tags.id')->sharedLock()->get();
                $hadBefore = JoinGrants::apply($community, $user, $groups, $tags, isNew: true, given: AccessReason::inviteLink($locked->id)->forDays($locked->access_days), givenIds: $givenIds);
                // The choice that an invitation carries applies at every way to join (#1396, ADR 0079)
                CarriedMemberListChoice::applyAtJoin($community, $user);
                $gate->joined();

                return [$community, $hadBefore];
            }, 3);
        } catch (ModelNotFoundException) {
            // The community was deleted at this moment, and its links with it
            throw new InviteLinkUnusableException;
        }
        if ($result instanceof PlanRefusalException) {
            throw $result;
        }
        [$community, $hadBefore] = $result;

        // The memberships and the access groups of this request are loaded again: the person is a member from now on, with
        // the groups that the join gave (#1398, design 3.11.1)
        $user->unsetRelation('communities')->unsetRelation('accessGroups');

        Log::info('Member joined the community through an invite link', ['community' => $community->cuid, 'link' => $link->cuid, 'member' => $user->cuid]);
        CommunityMembersChanged::dispatch($community->cuid);
        // A community with entitlement rules gives the person their groups at once (#1386, ADR 0047)
        EntitlementReads::afterJoin($user, $community);

        return new JoinedThroughLink($community, AccessReasonFor::earlier($user, $community, $hadBefore));
    }
}
