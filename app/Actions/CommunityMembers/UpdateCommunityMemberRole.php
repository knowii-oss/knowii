<?php

namespace App\Actions\CommunityMembers;

use App\Contracts\CommunityMembers\UpdatesCommunityMemberRoles;
use App\Enums\KnowiiCommunityMemberRole;
use App\Events\CommunityMembers\CommunityMembersChanged;
use App\Models\Community;
use App\Models\User;
use App\Support\CommunityRoles;
use App\Support\LiveConnections;
use App\Support\PlanGate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class UpdateCommunityMemberRole implements UpdatesCommunityMemberRoles
{
    use FindsCommunityMembers;

    /**
     * Change the role of a member, within the role hierarchy (#1242, ADR 0017): never the owner, never a member with
     * the same role or a higher one, never to a role as high as one's own.
     *
     * The transaction locks the community, then the member, and reads the rights of now: two changes come one after the other, and so do a
     * change and a transfer. A member who becomes an admin or a moderator needs a free place in the team of the plan (#1910, ADR 0090). An
     * admin who becomes a moderator, or the other way round, has one already.
     *
     * @throws AuthorizationException
     */
    final public function update(User $user, Community $community, string $memberCuid, array $input): User
    {
        Gate::forUser($user)->authorize('updateCommunityMember', $community);

        /** @var array{role: string} $validated */
        $validated = Validator::make($input, [
            'role' => ['required', 'string', Rule::enum(KnowiiCommunityMemberRole::class)],
        ])->validate();
        $role = KnowiiCommunityMemberRole::from($validated['role']);

        [$target, $currentRole] = DB::transaction(function () use ($user, $community, $memberCuid, $role): array {
            $gate = PlanGate::lockToCount($community);
            $now = $gate->community;
            Gate::forUser($user)->authorize('updateCommunityMember', $now);
            [$target, $currentRole] = $this->findMember($now, $memberCuid, forUpdate: true);

            if (! CommunityRoles::canActOn($user, $now, $currentRole)) {
                throw new AuthorizationException('You cannot change the role of this member');
            }
            if (! CommunityRoles::canGrant($user, $now, $role)) {
                throw new AuthorizationException('You cannot give this role');
            }
            if ($currentRole === KnowiiCommunityMemberRole::Member && $role !== KnowiiCommunityMemberRole::Member) {
                $gate->team($user);
            }

            $now->users()->updateExistingPivot($target->id, ['role' => $role]);

            return [$target, $currentRole];
        }, 3);

        Log::info('Community member role changed', ['community' => $community->cuid, 'member' => $target->cuid, 'role' => $role->value]);
        CommunityMembersChanged::dispatch($community->cuid);
        // A lower role takes rights away (an admin reads every space): the live connections of the member end (ADR 0075)
        if (CommunityRoles::rankOf($role) < CommunityRoles::rankOf($currentRole)) {
            LiveConnections::endFor($target);
        }

        return $target;
    }
}
