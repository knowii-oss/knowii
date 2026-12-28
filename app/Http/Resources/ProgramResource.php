<?php

namespace App\Http\Resources;

use App\Enums\KnowiiProgramDoor;
use App\Models\AccessGroup;
use App\Models\Program;
use App\Support\InvitationGrants;
use App\Support\NextPrograms;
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
            // Nobody new can start it, and the people who started it go on (#1868)
            'archived' => $program->isArchived(),
            // `closed` comes with the stages only
            'counts' => $this->when($program->counts !== null, fn () => $program->counts?->toArray()),
            'stages' => $this->whenLoaded('stages', fn (Collection $stages) => $stages->toResourceCollection(ProgramStageResource::class)),
            // Of the reader of the answer only: nobody reads the progress of another person
            'can_start' => $this->when($program->canStart !== null, fn () => $program->canStart),
            // How a person gets access whom the door does not let in (#1867), null for the others. In a list, the link only
            'way_in' => $this->when($program->canStart !== null, fn () => $program->wayIn?->toArray()),
            'progress' => $this->when($program->progress !== null, fn () => $program->progress?->toArray()),
            // What comes next (#1868), after NextPrograms::load only: a list has none
            'next_programs' => $this->when($program->next !== null, fn () => $program->next?->toResourceCollection(NextProgramResource::class)),
            // At the end, when nothing of `next_programs` is left to start: the other programs that this person can start
            'other_programs' => $this->when($program->others !== null && $program->others->isNotEmpty(), fn () => NextPrograms::othersInWords($program->others)),
            // For the people who write the programs only
            'state' => $this->when($program->readerManages, fn () => $program->state->value),
            'version' => $this->when($program->readerManages, fn () => $program->version),
            // Who can start it, and the link for the others (#1867). The names of the groups are in no answer to a member
            'door' => $this->when($program->readerManages, fn () => $program->door->value),
            'access_groups' => $this->when($program->readerManages, static fn (): ?array => self::groups($program, $request)),
            'way_in_name' => $this->when($program->readerManages, fn () => $program->way_in_name),
            'way_in_url' => $this->when($program->readerManages, fn () => $program->way_in_url),
        ];
    }

    /**
     * The groups of the door. Null for a token that cannot read the groups
     *
     * @return list<array{cuid: string, name: string}>|null
     */
    private static function groups(Program $program, Request $request): ?array
    {
        $reader = $request->user();
        if ($reader === null || ! InvitationGrants::tokenAllows($reader, 'groups:read')) {
            return null;
        }

        return $program->door === KnowiiProgramDoor::Members ? [] : array_values($program->accessGroups->map(static fn (AccessGroup $group): array => ['cuid' => $group->cuid, 'name' => $group->name])->all());
    }
}
