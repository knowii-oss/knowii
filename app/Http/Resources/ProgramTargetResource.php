<?php

namespace App\Http\Resources;

use App\Enums\KnowiiProgramStepType;
use App\Enums\KnowiiSpaceType;
use App\Models\CommunityResource;
use App\Models\Event;
use App\Models\Page;
use App\Models\Space;
use App\Support\ProgramPageAccess;
use App\Support\ProgramTargets;
use Illuminate\Http\Request;

/**
 * What a person can add to a program (#1863, #1865, ADR 0085): a page, a lesson, an event, a resource or a whole space, with
 * what the picker shows and what the address needs. ProgramTargets finds it, among what the person reads.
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
        /** @var Page|Event|CommunityResource|Space $target */
        $target = $this->resource;
        $space = $target instanceof Space ? $target : $target->space;

        return [
            'type' => (match (true) {
                $target instanceof Event => KnowiiProgramStepType::Event,
                $target instanceof CommunityResource => KnowiiProgramStepType::Resource,
                $target instanceof Space => KnowiiProgramStepType::Space,
                default => $space->type === KnowiiSpaceType::Course ? KnowiiProgramStepType::Lesson : KnowiiProgramStepType::Page,
            })->value,
            'cuid' => $target->cuid,
            'slug' => $target->slug,
            'title' => $target instanceof Page || $target instanceof Event ? $target->title : $target->name,
            // From the text of a page or of a saved copy, or from the hours of an event. Null when nothing says it
            'minutes' => match (true) {
                $target instanceof Page => ProgramTargets::minutes($target),
                $target instanceof Event => ProgramTargets::minutesOfEvent($target),
                $target instanceof CommunityResource => is_numeric($time = $target->getAttribute('reading_time')) ? (int) $time : null,
                default => null,
            },
            // For a space, the space itself
            'space' => ['cuid' => $space->cuid, 'slug' => $space->slug, 'name' => $space->name],
            'event' => $this->when($target instanceof Event, static fn (): array => $target instanceof Event ? ProgramStepResource::event($target) : []),
            'resource_type' => $this->when($target instanceof CommunityResource, static fn (): ?string => $target instanceof CommunityResource ? $target->type->value : null),
            'space_type' => $this->when($target instanceof Space, static fn (): string => $space->type->value),
            // As on a step (#1881): the editor knows a step that is not saved yet
            'page_access' => ProgramPageAccess::of($target),
        ];
    }
}
