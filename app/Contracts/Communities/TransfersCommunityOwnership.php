<?php

namespace App\Contracts\Communities;

use App\Models\Community;
use App\Models\User;

interface TransfersCommunityOwnership
{
    /**
     * The owner gives the community to one of its members (#1339, #1910). Returns the new owner.
     *
     * @param  array<mixed>  $input  member (the user cuid of a member), password and code (of the current owner), and accept_member_role: the
     *                               current owner agrees to become a member when the team has no free place for them
     */
    public function transfer(User $user, Community $community, array $input): User;
}
