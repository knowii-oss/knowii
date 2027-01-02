<?php

namespace App\Http\Resources;

use App\Models\CohortPlace;
use Illuminate\Http\Request;

/**
 * A kept place of a cohort (#2063, ADR 0108), for who runs the cohort only
 *
 * WARNING: aligned with cohortPlaceSchema (cohort.schema.ts)
 *
 * @mixin CohortPlace
 */
class CohortPlaceResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        return [
            'person' => AuthorResource::make($this->user),
            'given_at' => $this->given_at,
            // "No, thank you": the place is free again
            'declined_at' => $this->declined_at,
        ];
    }
}
