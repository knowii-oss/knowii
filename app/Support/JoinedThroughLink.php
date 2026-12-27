<?php

namespace App\Support;

use App\Models\Community;

/**
 * What a join through an invite link did (#1391): the community, and the access groups of the link that gave nothing, because
 * the person had them for a time before (#1452, ADR 0088)
 *
 * @phpstan-import-type EarlierAccess from AccessReasonFor
 */
final readonly class JoinedThroughLink
{
    /**
     * @param  list<EarlierAccess>  $hadAccess
     */
    public function __construct(
        public Community $community,
        public array $hadAccess,
    ) {}
}
