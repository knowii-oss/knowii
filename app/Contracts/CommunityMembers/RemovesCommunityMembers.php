<?php

namespace App\Contracts\CommunityMembers;

use App\Models\Community;
use App\Models\User;

interface RemovesCommunityMembers
{
    /**
     * Remove the member whose user cuid is given from the community. Input: `ground` and `note`, for a removal because of what
     * the member wrote or of their profile (#1394): the member reads them in their statement. Without them, the removal is
     * for another reason.
     *
     * @param  array<mixed>  $input
     */
    public function remove(User $user, Community $community, string $memberCuid, array $input = []): void;
}
