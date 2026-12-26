<?php

namespace App\Http\Resources;

use App\Models\ProgramStage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/**
 * A stage of a program (#1861, ADR 0085). Its place is its place in the list
 *
 * @mixin ProgramStage
 */
class ProgramStageResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: aligned with programStageSchema (program.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        return [
            'cuid' => $this->cuid,
            // Null while the program has one stage
            'title' => $this->title,
            'text' => $this->text,
            'result' => $this->result,
            // The numbers of its required steps, and the ones that the reader did (ProgramPaths::load)
            'counts' => ['steps' => $this->counts->steps ?? 0, 'minutes' => $this->counts?->minutes, 'done' => $this->done],
            // Whether the reader said "I have the result": their own word, which nobody else gets
            'has_result' => $this->hasResult,
            'steps' => $this->whenLoaded('steps', fn (Collection $steps) => $steps->toResourceCollection(ProgramStepResource::class)),
        ];
    }
}
