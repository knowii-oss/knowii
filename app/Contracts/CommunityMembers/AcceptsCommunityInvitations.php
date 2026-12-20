<?php

namespace App\Contracts\CommunityMembers;

use App\Models\CommunityInvitation;
use App\Models\User;
use App\Support\AcceptedInvitation;

interface AcceptsCommunityInvitations
{
    /**
     * The signed-in user joins the community of the invitation with its role. Returns the community, and whether the user
     * became a member now (false for a person who was a member already).
     */
    public function accept(User $user, CommunityInvitation $invitation): AcceptedInvitation;
}
