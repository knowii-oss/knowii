<?php

namespace App\Support;

use App\Events\AccessGroups\AccessGroupsChanged;
use App\Events\Spaces\SpaceTreeChanged;
use App\Models\User;

/**
 * What the open pages hear when one person came into an access group or went out of it (#1452, ADR 0088). A change that keeps
 * the person where they were tells nobody. The events and the job wait for the commit of the change
 */
final class AccessNews
{
    /**
     * @param  ?string  $outcome  The answer of AccessGroupMemberships
     */
    public static function tell(string $communityCuid, User $member, ?string $outcome): void
    {
        if (! in_array($outcome, [AccessGroupMemberships::ADDED, AccessGroupMemberships::REMOVED], true)) {
            return;
        }
        AccessGroupsChanged::dispatch($communityCuid);
        SpaceTreeChanged::dispatch($communityCuid);
        if ($outcome === AccessGroupMemberships::REMOVED) {
            LiveConnections::endFor($member);
        }
    }
}
