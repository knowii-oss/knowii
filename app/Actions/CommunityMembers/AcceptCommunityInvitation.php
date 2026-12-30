<?php

namespace App\Actions\CommunityMembers;

use App\Contracts\CommunityMembers\AcceptsCommunityInvitations;
use App\Enums\KnowiiCommunityMemberRole;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiGettingStartedState;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Exceptions\BusinessException;
use App\Exceptions\PlanRefusalException;
use App\Models\AccessGroup;
use App\Models\CommunityInvitation;
use App\Models\CommunityJoinBlock;
use App\Models\User;
use App\Support\AcceptedInvitation;
use App\Support\AccessReason;
use App\Support\AccessReasonFor;
use App\Support\CarriedMemberListChoice;
use App\Support\EntitlementReads;
use App\Support\InvitationGrants;
use App\Support\JoinGrants;
use App\Support\NewMemberGrants;
use App\Support\PlanGate;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AcceptCommunityInvitation implements AcceptsCommunityInvitations
{
    public const string EXPIRED = 'This invitation expired. Ask for a new one';

    /**
     * The signed-in user joins the community with the role of the invitation (#1242). The invitation is for one email
     * address: a forwarded link does not work for another account. An expired invitation must be sent again. A personal
     * community has no other member: its invitation does not work.
     *
     * The access groups and the member tags of the invitation are given in the transaction of the join (#1390,
     * ADR 0061), also to a person who is a member already, who keeps their role (JoinGrants). A person who becomes a member
     * now also gets the access groups that the managers marked for every new member (#1398, ADR 0083, NewMemberGrants);
     * a person who is a member already does not. An invitation that carries
     * the choice "hidden from the member list" (#1396, ADR 0079) hides a person who becomes a member now
     * (CarriedMemberListChoice), and never shows anyone. The transaction locks the
     * community, then reads the invitation again and locks it: the role, the groups and the tags are the ones stored at
     * the join. An invitation that is gone meanwhile (cancelled, or replaced by a new one) gives the answer of a link
     * of an invitation that is gone (404); one that expired meanwhile gives the answer of an expired invitation.
     *
     * A person who becomes a member needs a free place in the plan of the community (#1910, ADR 0090). Without one, nothing changes and the
     * invitation still works until its end. Nobody keeps a place for it: the first person who comes gets the next one. An invitation with a
     * role also needs a free place in the team. Without one, the person joins as a member, and the managers can give the role later.
     *
     * @throws BusinessException
     * @throws ModelNotFoundException<CommunityInvitation>
     */
    final public function accept(User $user, CommunityInvitation $invitation): AcceptedInvitation
    {
        $community = $invitation->community;

        if (mb_strtolower($user->email) !== mb_strtolower($invitation->email)) {
            throw new BusinessException('This invitation is for another email address, which starts with "'.self::startOf($invitation->email).'". Sign in with the address that got the invitation email, or create an account with it.');
        }

        if ($invitation->isExpired()) {
            throw new BusinessException(self::EXPIRED);
        }

        if ($community->visibility === KnowiiCommunityVisibility::Personal) {
            throw new BusinessException('A personal community has no other members');
        }

        // 3 attempts: a deadlock or a serialization failure runs the join again. The closure writes only rows; the
        // events of the join wait for the commit. The closure answers whether the person became a member now, the groups that
        // gave nothing because the person had them for a time before, and whether the person got no role. Or the refusal of the plan, as a
        // value: the message to the managers stays
        $result = DB::transaction(static function () use ($user, $community, $invitation): array|PlanRefusalException {
            // The community first, then the invitation. With and without plans, the lock is the one of an invite link and of a removal:
            // two joins count one after the other, and a person who joins by two ways at once is a member for the second one.
            // A deletion of the community or of an account can still take some rows in another order; the attempts of
            // this transaction cover it
            $gate = PlanGate::lockToCount($community);
            // The community of now: a transfer at the same moment can have made this person the owner
            $community = $gate->community;
            // The invitation as it is stored now, locked until the commit
            $locked = CommunityInvitation::query()->whereKey($invitation->id)->lockForUpdate()->first();
            if ($locked === null) {
                throw (new ModelNotFoundException)->setModel(CommunityInvitation::class, [$invitation->cuid]);
            }
            if ($locked->isExpired()) {
                throw new BusinessException(self::EXPIRED);
            }

            // The memberships as they are stored now (a join that committed meanwhile, or a new attempt)
            $user->unsetRelation('communities');
            $joins = ! $user->belongsToCommunity($community);
            $givenIds = array_values($locked->accessGroups->map(static fn (AccessGroup $group): int => $group->id)->all());
            // Read in the transaction with a shared lock: a group or a tag deleted meanwhile is skipped, and one that is
            // read stays until the commit
            if ($joins) {
                $refusal = $gate->invited($user, $locked->expiresAt());
                if ($refusal !== null) {
                    return $refusal;
                }
                $role = $locked->role !== KnowiiCommunityMemberRole::Member && $gate->freeTeam() === 0 ? KnowiiCommunityMemberRole::Member : $locked->role;
                // The "Getting started" card of the new member is open (#1398, ADR 0083); a member already keeps their state
                $community->users()->attach($user, ['role' => $role, 'getting_started' => KnowiiGettingStartedState::Open]);
                // A person who becomes a member now also gets the access groups of every new member (#1398, ADR 0083),
                // whatever the role; a group that the invitation gives too has both reasons (#1452)
                $groups = NewMemberGrants::lockDefaults($community, $givenIds, givenByRuleToo: true);
                $tags = InvitationGrants::lockPresent([], $locked->memberTags)[InvitationGrants::FIELD_MEMBER_TAGS];
            } else {
                ['access_groups' => $groups, 'member_tags' => $tags] = InvitationGrants::lockPresent($locked->accessGroups, $locked->memberTags);
            }
            $hadBefore = JoinGrants::apply($community, $user, $groups, $tags, isNew: $joins, given: AccessReason::invitation($locked->invited_by_id)->forDays($locked->access_days), givenIds: $givenIds);
            // The choice that an invitation carries applies at every way to join (#1396, ADR 0079): it only hides, and only
            // a person who joins now gets it. A member already chose here. Written in every attempt of the transaction: a
            // new attempt does not trust the model of a rolled back one
            if ($joins) {
                CarriedMemberListChoice::applyAtJoin($community, $user);
                $gate->joined();
            }
            // A person whom a manager removed joins again with an invitation: the block ends (#1486)
            CommunityJoinBlock::query()->where('community_id', $community->id)->where('user_id', $user->id)->delete();
            $locked->delete();

            return [$joins, $hadBefore, $joins && $role !== $locked->role];
        }, 3);
        if ($result instanceof PlanRefusalException) {
            throw $result;
        }
        [$joined, $hadBefore, $withoutRole] = $result;

        // The memberships and the access groups of this request are loaded again: the person is a member from now on, with
        // the groups that the invitation gave (#1398, design 3.11.1)
        $user->unsetRelation('communities')->unsetRelation('accessGroups');

        Log::info('Community invitation accepted', ['community' => $community->cuid, 'member' => $user->cuid]);
        CommunityMembersChanged::dispatch($community->cuid);
        // A community with entitlement rules gives the person their groups at once (#1386, ADR 0047)
        EntitlementReads::afterJoin($user, $community);

        return new AcceptedInvitation($community, $joined, AccessReasonFor::earlier($user, $community, $hadBefore), $withoutRole);
    }

    /**
     * The start of an address, one or two letters: enough for the person who has it to know which account to use. Never
     * the domain
     */
    private static function startOf(string $email): string
    {
        $name = Str::before($email, '@');

        return mb_substr($name, 0, mb_strlen($name) < 4 ? 1 : 2);
    }
}
