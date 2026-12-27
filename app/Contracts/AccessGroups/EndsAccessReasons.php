<?php

namespace App\Contracts\AccessGroups;

use App\Models\AccessGroupGrant;
use App\Models\User;

interface EndsAccessReasons
{
    /**
     * End one reason for access that a person of the community gave. The person keeps the group while another reason holds
     */
    public function end(User $user, AccessGroupGrant $grant): void;
}
