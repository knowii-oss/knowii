<?php

namespace App\Http\Resources;

use App\Models\Program;
use App\Support\ProgramProgress;
use Illuminate\Http\Request;

/**
 * A program that the reader of the answer started (#1864, #1868), for the cards of the home, of the dashboard and of "Your
 * programs": what the card shows, without the path. A program that the managers took back to draft has its community and the day of
 * the start only: its content is for the people who write it, and its person can leave it.
 *
 * @mixin Program
 */
class UserProgramResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: aligned with userProgramSchema (program.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Program $program */
        $program = $this->resource;
        $community = $program->community;
        $facts = [
            'is_here' => ! $program->isDraft(),
            'cuid' => $program->cuid,
            'community' => ['cuid' => $community->cuid, 'name' => $community->name, 'slug' => $community->slug],
            'started_at' => $program->progress?->startedAt,
        ];
        if ($program->isDraft()) {
            return $facts;
        }

        return [
            ...$facts,
            'title' => $program->title,
            'slug' => $program->slug,
            'emoji' => $program->emoji ?? '',
            // The managers do not keep it up to date any more
            'archived' => $program->isArchived(),
            'steps' => $program->counts?->steps,
            'done' => $program->progress?->done,
            // Nothing to do now: the event that the person waits for. Null: nothing is left that they can do
            'next' => ($program->progress->next ?? ProgramProgress::nextEvent($program))?->toResource(ProgramStepResource::class),
            'completed_at' => $program->progress?->completedAt,
            // The required steps that came after the completion
            'new_steps' => $program->progress->newSteps ?? 0,
        ];
    }
}
