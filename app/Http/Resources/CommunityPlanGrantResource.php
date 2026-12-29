<?php

namespace App\Http\Resources;

use App\Models\CommunityPlanGrant;
use App\Models\User;
use App\Support\GivenPlans;
use Illuminate\Http\Request;

/**
 * One plan that was given by hand, with who gave it and who ended it (#1910, ADR 0090): for an administrator of the instance only. The
 * managers of the community never read a name.
 *
 * @mixin CommunityPlanGrant
 */
class CommunityPlanGrantResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        return [
            'cuid' => $this->cuid,
            'plan' => GivenPlans::plan($this->plan_key),
            'reason' => $this->reason,
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on?->toDateString(),
            'given_by' => self::person($this->givenBy),
            'ended_at' => $this->ended_at,
            'end_kind' => $this->end_kind,
            'end_reason' => $this->end_reason,
            'ended_by' => self::person($this->endedBy),
        ];
    }

    /**
     * Null: the command line of the server, or an account that is gone
     *
     * @return array{cuid: string, name: string}|null
     */
    private static function person(?User $user): ?array
    {
        return $user === null ? null : ['cuid' => $user->cuid, 'name' => $user->name];
    }
}
