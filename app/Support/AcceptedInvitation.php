<?php

namespace App\Support;

use App\Models\Community;

/**
 * What an accepted invitation did (#1398, design 3.4.5): the community, and whether the person became a member now. A
 * person who was a member already gets the groups and the tags of the invitation only, and goes to the community home.
 */
final readonly class AcceptedInvitation
{
    public function __construct(
        public Community $community,
        public bool $joined,
    ) {}
}
