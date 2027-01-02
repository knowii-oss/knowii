<?php

namespace App\Http\Resources;

use App\Models\CohortMember;
use Illuminate\Http\Request;

/**
 * A person who is in a cohort, or was (#2063, ADR 0108). Of who is in it, an answer has the name only, as the notice of the entry says
 * (CohortNotice). Who is not in it any more has the end, in the list for the hosts
 *
 * WARNING: aligned with cohortPersonSchema (cohort.schema.ts)
 *
 * @mixin CohortMember
 */
class CohortMemberResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        return [
            'person' => AuthorResource::make($this->user),
            'ended_at' => $this->whenNotNull($this->ended_at),
            'end_reason' => $this->whenNotNull($this->end_reason?->value),
        ];
    }
}
