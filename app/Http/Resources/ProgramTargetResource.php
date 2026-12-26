<?php

namespace App\Http\Resources;

use App\Enums\KnowiiProgramStepType;
use App\Enums\KnowiiSpaceType;
use App\Models\Page;
use App\Support\ProgramTargets;
use Illuminate\Http\Request;

/**
 * A page or a lesson that a person can add to a program (#1863, ADR 0085): what the picker shows, and what the address of the
 * page needs. ProgramTargets finds it, among the pages that the person reads.
 *
 * @mixin Page
 */
class ProgramTargetResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: aligned with programTargetSchema (program.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Page $page */
        $page = $this->resource;

        return [
            'type' => ($page->space->type === KnowiiSpaceType::Course ? KnowiiProgramStepType::Lesson : KnowiiProgramStepType::Page)->value,
            'cuid' => $page->cuid,
            'slug' => $page->slug,
            'title' => $page->title,
            // From the text. Null when the text does not say it
            'minutes' => ProgramTargets::minutes($page),
            'space' => ['cuid' => $page->space->cuid, 'slug' => $page->space->slug, 'name' => $page->space->name],
        ];
    }
}
