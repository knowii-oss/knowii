<?php

namespace App\Http\Resources;

use App\Models\Cohort;
use Illuminate\Http\Request;

/**
 * A cohort of a program (#2062, ADR 0108). The dates are days of `time_zone`. CohortAccess::load() sets who reads it. Its access group is in no
 * answer.
 *
 * WARNING: aligned with cohortSchema (cohort.schema.ts)
 *
 * @mixin Cohort
 */
class CohortResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        return [
            'cuid' => $this->cuid,
            'title' => $this->title,
            'slug' => $this->slug,
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on->toDateString(),
            'entry_until' => $this->entry_until?->toDateString(),
            'time_zone' => $this->time_zone,
            'phase' => $this->phase()->value,
            'places' => $this->places,
            'hosts' => AuthorResource::collection($this->hosts),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            // For its hosts and the people who write the programs only
            'state' => $this->when($this->readerRuns, fn (): string => $this->state->value),
            'entry' => $this->when($this->readerRuns, fn (): string => $this->entry->value),
            'opened_at' => $this->when($this->readerRuns, fn () => $this->opened_at),
        ];
    }
}
