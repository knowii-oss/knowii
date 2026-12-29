<?php

namespace App\Contracts\Plans;

use App\Models\CommunityPlanGrant;
use App\Models\User;

interface EndsCommunityPlans
{
    /**
     * An administrator of the instance ends a plan, or an exemption, that was given by hand
     *
     * @param  array<string, mixed>  $input  `reason`
     */
    public function end(User $administrator, CommunityPlanGrant $grant, array $input): CommunityPlanGrant;

    /**
     * The same from the command line of the server, where no account acts. Never for a request
     *
     * @param  array<string, mixed>  $input
     */
    public function endFromTheServer(CommunityPlanGrant $grant, array $input): CommunityPlanGrant;
}
