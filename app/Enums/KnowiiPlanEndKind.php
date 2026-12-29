<?php

namespace App\Enums;

/**
 * How a plan that was given by hand ended (#1910, ADR 0090). WARNING: aligned with the check of `community_plan_grants.end_kind`
 */
enum KnowiiPlanEndKind: string
{
    /**
     * Its last day is over
     */
    case LastDay = 'last_day';

    /**
     * An administrator of the instance ended it, with a reason
     */
    case ByHand = 'by_hand';

    /**
     * The same plan was given again, with another reason or another last day
     */
    case Replaced = 'replaced';
}
