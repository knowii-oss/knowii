<?php

namespace App\Contracts\Plans;

use App\Models\Community;
use App\Models\CommunityPlanGrant;
use App\Models\User;

interface GivesCommunityPlans
{
    /**
     * An administrator of the instance gives a plan, or an exemption, to a community
     *
     * @param  array<string, mixed>  $input  `plan`, `reason` and `until`
     */
    public function give(User $administrator, Community $community, array $input): CommunityPlanGrant;

    /**
     * The same from the command line of the server, where no account acts. Never for a request
     *
     * @param  array<string, mixed>  $input
     */
    public function giveFromTheServer(Community $community, array $input): CommunityPlanGrant;
}
