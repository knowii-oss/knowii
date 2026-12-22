<?php

namespace App\Policies;

use App\Models\CommunityResource;
use App\Models\User;
use App\Support\CommunityRoles;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Gate;

/**
 * Who can read a resource of a resources space and comment it (#1034). Adding resources is SpacePolicy::contribute.
 */
class CommunityResourcePolicy
{
    use HandlesAuthorization;

    final public function view(?User $user, CommunityResource $resource): bool
    {
        return Gate::forUser($user)->check('view', $resource->space);
    }

    /**
     * Members who can read the space comment its resources, like posts (PostPolicy::comment).
     */
    final public function comment(User $user, CommunityResource $resource): bool
    {
        return $user->belongsToCommunity($resource->community) && Gate::forUser($user)->check('view', $resource->space);
    }

    /**
     * Start the capture again (ADR 0018): the same members as for a change
     */
    final public function capture(User $user, CommunityResource $resource): bool
    {
        return $this->update($user, $resource);
    }

    /**
     * Delete the resource (#324): its curator, and a moderator of the space who ranks above the curator, as in the queue of
     * reports (#1394, ModerationCasePolicy). A resource without a curator is nobody's content: the members who manage the
     * spaces delete it too. This is the one place of the rule: the removal with a rule (TeamRemovals) asks this policy
     */
    final public function delete(User $user, CommunityResource $resource): bool
    {
        $mayChange = $this->update($user, $resource);
        if ($mayChange && self::isCurator($user, $resource)) {
            return true;
        }

        // "Manage spaces" alone does not delete the resource of another person: without the test of the curator, it does
        if ($mayChange && $resource->curator_id === null) {
            return true;
        }

        return Gate::forUser($user)->check('moderate', $resource->space)
            && CommunityRoles::ranksAbove($user, $resource->curator?->user_id, $resource->community);
    }

    /**
     * Change the type or the level (#1246): the curator, or a member who manages the spaces of the community
     */
    final public function update(User $user, CommunityResource $resource): bool
    {
        // A public space is readable by anyone: the curator must still be a member of the community (#1324)
        if (! $user->belongsToCommunity($resource->community) || ! Gate::forUser($user)->check('view', $resource->space)) {
            return false;
        }

        return self::isCurator($user, $resource) || Gate::forUser($user)->check('manageSpaces', $resource->community);
    }

    private static function isCurator(User $user, CommunityResource $resource): bool
    {
        return $resource->curator_id !== null && $resource->curator_id === $user->profile->id;
    }
}
