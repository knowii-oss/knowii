<?php

namespace App\Http\Resources;

use App\Support\CommunityPlanPage;
use Illuminate\Http\Request;

/**
 * The plan of a community, for its owner and its admins (#1910, ADR 0090). The caller checked the right: for everybody else, this does
 * not exist.
 *
 * @mixin CommunityPlanPage
 */
class CommunityPlanResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: The fields MUST remain aligned with communityPlanSchema (community-plan.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var CommunityPlanPage $page */
        $page = $this->resource;

        return [
            'plan' => $page->plan,
            'source' => $page->source,
            'reason' => $page->reason,
            'ends_on' => $page->endsOn,
            'kept_plan' => $page->keptPlan,
            'can_be_private' => $page->canBePrivate,
            'features' => $page->features,
            'limits' => $page->limits,
            'plans' => $page->plans,
            'acts' => $page->acts,
        ];
    }
}
