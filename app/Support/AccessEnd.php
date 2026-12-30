<?php

namespace App\Support;

use App\Enums\KnowiiSpaceVisibility;
use App\Models\AccessGroupGrant;
use App\Models\Space;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * When a person cannot read a space any more, because each way to it ends (#1934): the last end over the access groups that open it.
 * Null when nothing ends: the space needs no group, the person is the owner or an admin, or one of their reasons has no end.
 *
 * It says what is planned now, for the words of a page. The rule itself stays in SpacePolicy::view.
 */
final class AccessEnd
{
    public static function of(User $user, Space $space): ?CarbonInterface
    {
        if ($space->visibility !== KnowiiSpaceVisibility::Groups || CommunityRoles::isOwnerOrAdmin($user, $space->community)) {
            return null;
        }

        $end = null;
        $reasons = AccessGroupGrant::query()->whereIn('access_group_id', $space->openingAccessGroupIds())->where('user_id', $user->id);
        AccessGroupGrant::whereOpen($reasons);
        // One that starts later goes on where the ones of before end, or it comes too late
        foreach ($reasons->orderBy('starts_at')->get(['id', 'starts_at', 'ends_at']) as $reason) {
            if ($reason->starts_at->gt($end ?? now())) {
                break;
            }
            if ($reason->ends_at === null) {
                return null;
            }
            $end = $end === null || $reason->ends_at->gt($end) ? $reason->ends_at : $end;
        }

        return $end;
    }
}
