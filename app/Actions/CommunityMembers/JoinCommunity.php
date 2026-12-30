<?php

namespace App\Actions\CommunityMembers;

use App\Contracts\CommunityMembers\JoinsCommunities;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiGettingStartedState;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\JoinPausedException;
use App\Exceptions\PlanRefusalException;
use App\Models\Community;
use App\Models\User;
use App\Support\CarriedMemberListChoice;
use App\Support\EntitlementReads;
use App\Support\InviteLinkTexts;
use App\Support\JoinGrants;
use App\Support\NewMemberGrants;
use App\Support\PlanGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class JoinCommunity implements JoinsCommunities
{
    /**
     * A signed-in person joins an open community by themselves, as a member (#1486, ADR 0044). It needs a verified email
     * address, a community that is open (never a personal one), a person who is not a member yet, and a person whom no
     * manager removed (CommunityJoinBlock): they ask the team for an invitation instead.
     *
     * Joining gives the access groups that the managers marked for every new member (#1398, ADR 0083), in the
     * transaction of the join (NewMemberGrants, JoinGrants), and no other group by itself. The entitlement rules run when
     * a person becomes a member (#1386, ADR 0047): in a community that has rules, a read of the entitlements of the person
     * is queued (the same hook as an accepted invitation).
     *
     * During a pause of the joins (#1910), nobody new comes in here. A new member also needs a free place in the plan of the community
     * (#1910, ADR 0090). These are the last two questions, in this order: a person who cannot join for another reason hears that reason.
     *
     * @throws BusinessException
     */
    final public function join(User $user, Community $community): Community
    {
        if (! $user->hasVerifiedEmail()) {
            throw new BusinessException('Verify your email address before you join a community');
        }

        $join = static function () use ($user, $community): ?PlanRefusalException {
            // Two joins at once come one after the other, so nobody is added twice, and the second one counts the member of the first one.
            // Nobody passes a removal or a change of who can join that happens now: the lock is the full one, with and without plans
            $gate = PlanGate::lockForPlan($community, isAlone: true);
            $locked = $gate->community;

            if (! $locked->isOpen()) {
                throw new BusinessException('This community is by invitation only. Ask the team for an invitation.');
            }

            // The memberships as they are stored now: another join of this person can have come first
            if ($user->unsetRelation('communities')->belongsToCommunity($locked)) {
                throw new BusinessException(InviteLinkTexts::ALREADY_MEMBER);
            }

            if ($locked->joinBlocks()->where('user_id', $user->id)->exists()) {
                throw new BusinessException('You cannot join this community by yourself. Ask the team for an invitation.');
            }

            $paused = $locked->joinsPausedUntil();
            if ($paused !== null) {
                throw new JoinPausedException($locked, $user, $paused);
            }
            $refusal = $gate->member();
            if ($refusal !== null) {
                return $refusal;
            }

            // The "Getting started" card of the new member is open (#1398, ADR 0083)
            $locked->users()->attach($user, ['role' => KnowiiCommunityMemberRole::Member, 'getting_started' => KnowiiGettingStartedState::Open]);
            // The access groups that every new member gets (#1398, ADR 0083)
            JoinGrants::apply($locked, $user, NewMemberGrants::lockDefaults($locked), [], isNew: true);
            // The choice that an invitation carries applies at every way to join (#1396, ADR 0079)
            CarriedMemberListChoice::applyAtJoin($locked, $user);
            $gate->joined();

            return null;
        };
        // 3 attempts, as each other way in: a deadlock or a serialization failure runs the join again. The refusal of the plan comes out of
        // it as a value, because the message to the managers stays
        $refusal = DB::transaction($join, 3);
        if ($refusal !== null) {
            throw $refusal;
        }

        // The memberships and the access groups of this request are loaded again: the person is a member from now on, with
        // the groups that the join gave (#1398, design 3.11.1)
        $user->unsetRelation('communities')->unsetRelation('accessGroups');

        Log::info('Member joined the community', ['community' => $community->cuid, 'member' => $user->cuid]);
        CommunityMembersChanged::dispatch($community->cuid);
        // A community with entitlement rules gives the person their groups at once (#1386, ADR 0047)
        EntitlementReads::afterJoin($user, $community);

        return $community;
    }
}
