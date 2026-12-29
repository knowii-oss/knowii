<?php

namespace App\Support;

use App\Enums\KnowiiCommunityNextStep;
use App\Models\Community;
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

        return null;
    }
}
