<?php

namespace App\Http\Resources;

use App\Models\Program;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/**
 * A program (#1861, ADR 0085). The stages come with their steps after ProgramPaths::load only: a list has none.
 *
 * @mixin Program
 */
class ProgramResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: aligned with programSchema (program.schema.ts)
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
            // Never null, as in SpaceResource
            'emoji' => $program->emoji ?? '',
            // Null in a draft only
            'outcome' => $program->outcome,
            'description' => $program->description,
            'published_at' => $program->published_at,
            'created_at' => $program->created_at,
            'updated_at' => $program->updated_at,
            // For whom, in the words of the managers. Not null: the program is in the list "Start here"
            'start_here_for' => $program->start_here_for,
            // `closed` comes with the stages only
            'counts' => $this->when($program->counts !== null, fn () => $program->counts?->toArray()),
            'stages' => $this->whenLoaded('stages', fn (Collection $stages) => $stages->toResourceCollection(ProgramStageResource::class)),
            // Of the reader of the answer only: nobody reads the progress of another person
            'can_start' => $this->when($program->canStart !== null, fn () => $program->canStart),
            'progress' => $this->when($program->progress !== null, fn () => $program->progress?->toArray()),
            // For the people who write the programs only
            'state' => $this->when($program->readerManages, fn () => $program->state->value),
            'version' => $this->when($program->readerManages, fn () => $program->version),
        ];
    }
}
