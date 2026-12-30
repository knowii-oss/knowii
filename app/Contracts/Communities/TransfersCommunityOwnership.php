<?php

namespace App\Contracts\Communities;

use App\Models\Community;
use App\Models\OwnershipOffer;
use App\Models\User;

interface TransfersCommunityOwnership
{
    /**
     * The owner asks a member to become the owner of the community (#1339, #1910)
     *
     * @param  array<mixed>  $input  member (the user cuid of a member), password and code (of the current owner), and accept_member_role: the
     *                               current owner agrees to become a member when the team has no free place for them
     */
    public function ask(User $user, Community $community, array $input): OwnershipOffer;

    /**
     * The member says yes: they own the community now. Returns the community
     *
     * @param  array<mixed>  $input  offer (the cuid of the question that the person read)
     */
    public function accept(User $user, Community $community, array $input): Community;

    /**
     * The owner takes the question back, or the member says no
     *
     * @param  array<mixed>  $input  offer, as for the yes
     */
    public function end(User $user, Community $community, array $input): void;
}
