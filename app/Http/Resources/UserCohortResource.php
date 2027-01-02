<?php

namespace App\Http\Resources;

use App\Models\Cohort;
use Illuminate\Http\Request;

/**
 * A cohort of the reader of the answer, in any of their communities (#2063, ADR 0108): for the cards of the home and of the dashboard
 *
 * WARNING: aligned with userCohortSchema (cohort.schema.ts)
 *
 * @mixin Cohort
 */
class UserCohortResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        return [
            ...CohortResource::make($this->resource)->toArray($request),
            'program' => ['cuid' => $this->program->cuid, 'title' => $this->program->title, 'slug' => $this->program->slug, 'emoji' => $this->program->emoji ?? ''],
            'community' => ['cuid' => $this->community->cuid, 'name' => $this->community->name, 'slug' => $this->community->slug],
        ];
    }
}
