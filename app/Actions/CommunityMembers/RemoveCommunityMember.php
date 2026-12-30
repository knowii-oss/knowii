<?php

namespace App\Actions\CommunityMembers;

use App\Actions\Reports\TeamRemovals;
use App\Contracts\CommunityMembers\RemovesCommunityMembers;
use App\Enums\KnowiiModerationContentAction;
use App\Enums\KnowiiReportItemKind;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Models\Community;
use App\Models\CommunityJoinBlock;
use App\Models\User;
use App\Support\CommunityRoles;
use App\Support\LiveConnections;
use App\Support\RemovalReason;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class RemoveCommunityMember implements RemovesCommunityMembers
{
    use FindsCommunityMembers;

    /**
     * Remove a member, within the role hierarchy (#1242, ADR 0017). What they wrote stays in the community. A manager
     * removed them: they cannot join the community again by themselves, even when it is open, until an invitation that
     * they accept or a manager lifts it (#1486). A member who leaves by themselves keeps that freedom.
     *
     * With a `ground`, the removal is because of what the member wrote or of their profile (#1394, decision 15 of the reports
     * design): it makes a decided case with the copy of the profile, or decides the open report on the profile, and the
     * member reads a statement with the note. Without it, the removal is for another reason and makes none. A decision in
     * the queue (DecideModerationCase) gives no `ground` here: its case holds it.
     *
     * The transaction locks the community as each way in does, so nobody comes in until the block is there, and reads the right and the
     * member again: a removal comes after a change of a role, a transfer or a leave, or before it. The people who write in the community
     * do not wait for it.
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException<Community|User>
     */
    final public function remove(User $user, Community $community, string $memberCuid, array $input = []): void
    {
        $target = $this->memberToRemove($user, $community, $memberCuid);

        // A removal with a rule is a decision: the right comes before the fields
        if (($input['ground'] ?? null) !== null) {
            TeamRemovals::assertMayDecide($user, $community, KnowiiReportItemKind::Profile, $target->id, null);
        }
        $reason = RemovalReason::forMember($input);
        $remove = static function (User $member) use ($community): void {
            $community->removeUser($member);
            CommunityJoinBlock::query()->firstOrCreate(['community_id' => $community->id, 'user_id' => $member->id]);
        };
        if ($reason === null) {
            DB::transaction(function () use ($user, $community, $memberCuid, $remove): void {
                $now = Community::query()->whereKey($community->id)->lock('for no key update')->firstOrFail();
                $remove($this->memberToRemove($user, $now, $memberCuid));
            }, 3);
        } else {
            TeamRemovals::remove($user, $community, KnowiiReportItemKind::Profile, $target, $reason, KnowiiModerationContentAction::Kept, true, $remove);
        }

        Log::info('Community member removed', ['community' => $community->cuid, 'member' => $target->cuid]);
        CommunityMembersChanged::dispatch($community->cuid);
        LiveConnections::endFor($target);
    }

    /**
     * The member, when this person may remove them
     *
     * @throws AuthorizationException
     */
    private function memberToRemove(User $user, Community $community, string $memberCuid): User
    {
        Gate::forUser($user)->authorize('removeCommunityMember', $community);
        [$member, $role] = $this->findMember($community, $memberCuid);
        if (! CommunityRoles::canActOn($user, $community, $role)) {
            throw new AuthorizationException('You cannot remove this member');
        }

        return $member;
    }
}
