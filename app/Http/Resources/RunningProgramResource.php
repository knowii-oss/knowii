<?php

namespace App\Http\Resources;

use App\Models\Program;
use App\Support\ProgramProgress;
use Illuminate\Http\Request;

/**
 * The program that a member goes on with, for the card of the community home (#1864), for that member only: what the card
 * shows, without the path.
 *
 * @mixin Program
 */
class RunningProgramResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: aligned with runningProgramSchema (program.schema.ts)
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
            'steps' => $program->counts?->steps,
            'done' => $program->progress?->done,
            // Nothing to do now: the event that the person waits for
            'next' => ($program->progress->next ?? ProgramProgress::nextEvent($program))?->toResource(ProgramStepResource::class),
        ];
    }
}
