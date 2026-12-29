<?php

namespace App\Http\Resources;

use App\Support\GivenPlans;
use Illuminate\Http\Request;

/**
 * What counts for a community, and the plans that were given to it by hand, for an administrator of the instance (#1910, ADR 0090). The
 * route checked the person: the answer is for nobody else.
 *
 * @mixin GivenPlans
 */
class GivenPlansResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var GivenPlans $plans */
        $plans = $this->resource;

        return [
            'plan' => $plans->plan === null ? null : GivenPlans::plan($plans->plan),
            'kept_plan' => $plans->keptPlan === null ? null : [...GivenPlans::plan($plans->keptPlan), 'since' => $plans->keptSince],
            'exemption' => $plans->exemption,
            'grants' => CommunityPlanGrantResource::collection($plans->grants),
        ];
    }
}
