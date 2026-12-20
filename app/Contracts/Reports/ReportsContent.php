<?php

namespace App\Contracts\Reports;

use App\Models\Community;
use App\Models\Report;
use App\Models\User;

interface ReportsContent
{
    /**
     * A member reports an item of the community (#1394, ADR 0081): `item_kind`, `item_cuid`, `reason`, `text` and
     * `good_faith`. The first report of an item opens its case, with a copy of the item; a later one joins the open case.
     * A second report of the same person on the open case returns the first one, unchanged: `wasRecentlyCreated` tells
     * the two apart.
     *
     * @param  array<mixed>  $input
     */
    public function report(User $user, Community $community, array $input): Report;
}
