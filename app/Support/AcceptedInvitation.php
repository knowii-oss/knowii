<?php

namespace App\Support;

use App\Models\Community;

/**
 * What an accepted invitation did (#1398, design 3.4.5): the community, and whether the person became a member now. A
 * person who was a member already gets the groups and the tags of the invitation only, and goes to the community home.
 * `hadAccess`: the access groups that gave nothing, because the person had them for a time before (#1452, ADR 0088).
 * `withoutRole`: the invitation had a role of the team, and the team had no free place in the plan, so the person joined as a member (#1910).
 *
 * @phpstan-import-type EarlierAccess from AccessReasonFor
 */
final readonly class AcceptedInvitation
{
    /**
     * @param  list<EarlierAccess>  $hadAccess
     */
    public function __construct(
        public Community $community,
        public bool $joined,
        public array $hadAccess = [],
        public bool $withoutRole = false,
    ) {}
}
