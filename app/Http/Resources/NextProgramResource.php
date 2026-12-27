<?php

namespace App\Http\Resources;

use App\Models\Program;
use Illuminate\Http\Request;

/**
 * A program that comes after another one (#1868), after NextPrograms::load only
 *
 * @mixin Program
 */
class NextProgramResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: aligned with nextProgramSchema (program.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Program $program */
        $program = $this->resource;

        return [
            'cuid' => $program->cuid,
            'title' => $program->title,
            'slug' => $program->slug,
            'emoji' => $program->emoji ?? '',
            // In the words of the managers
            'for_whom' => $program->getAttribute('for_whom'),
            // Of the reader of the answer only
            'can_start' => $program->canStart === true,
            'progress' => $program->progress?->toArray(),
            // For the people who write the programs only: a member gets the published ones
            'state' => $this->when($program->readerManages, static fn () => $program->state->value),
        ];
    }
}
