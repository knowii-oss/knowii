<?php

namespace App\Support;

use App\Enums\KnowiiCommunityNextStep;
use App\Enums\KnowiiCommunityVisibility;
use App\Enums\KnowiiInviteLinkStatus;
use App\Models\Community;
use App\Models\CommunityInvitation;
use App\Models\InviteLink;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * The next step of a person on the home of a community (#1575). The page cannot find it alone: a moderator who manages the
 * spaces does not see the ones of access groups that they do not have, so "no space" on their screen can be wrong.
 */
final class CommunityNextStep
{
    public static function of(User $user, Community $community): ?KnowiiCommunityNextStep
    {
        if (! $community->spaces()->exists()) {
            return Gate::forUser($user)->allows('manageSpaces', $community) ? KnowiiCommunityNextStep::FirstSpace : null;
        }

        return self::isAlone($user, $community) ? KnowiiCommunityNextStep::Invite : null;
    }

    /**
     * Nobody else is there or on the way, and this person can change that
     */
    private static function isAlone(User $user, Community $community): bool
    {
        return $community->visibility !== KnowiiCommunityVisibility::Personal
            && Gate::forUser($user)->allows('addCommunityMember', $community)
            // The owner has no membership row
            && ! $community->users()->exists()
            && ! $community->communityInvitations()->where('created_at', '>', now()->subDays(CommunityInvitation::VALIDITY_DAYS))->exists()
            && ! $community->inviteLinks()->where('active', true)->get()->contains(static fn (InviteLink $link): bool => $link->status() === KnowiiInviteLinkStatus::Active);
    }
}
