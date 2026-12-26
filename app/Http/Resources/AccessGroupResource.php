<?php

namespace App\Http\Resources;

use App\Models\AccessGroup;
use App\Models\Program;
use App\Models\SpaceGroup;
use Illuminate\Http\Request;

/**
 * @mixin AccessGroup
 */
class AccessGroupResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: aligned with accessGroupSchema (access-group.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        return [
            'cuid' => $this->cuid,
            'name' => $this->name,
            'description' => $this->description ?? '',
            'members_count' => $this->whenCounted('members'),
            'spaces_count' => $this->whenCounted('spaces'),
            'space_groups_count' => $this->whenCounted('spaceGroups'),
            // The space groups that the group opens whole (#1422, ADR 0041)
            'space_groups' => $this->whenLoaded('spaceGroups', fn () => $this->spaceGroups->map(fn (SpaceGroup $group) => ['cuid' => $group->cuid, 'name' => $group->name])->values()->all()),
            // The keys that give the group (#1386, ADR 0047): only for the people who manage the groups, in a community that may use rules
            'entitlement_keys' => $this->whenLoaded('rules', fn () => $this->rules->pluck('entitlement_key')->sort()->values()->all()),
            // The programs that the group lets its people start (#1867), drafts too, and whether another group does it as well: only
            // for the people who write the programs
            'programs' => $this->whenLoaded('programs', fn () => $this->programs->map(static fn (Program $program): array => ['cuid' => $program->cuid, 'title' => $program->title, 'slug' => $program->slug, 'state' => $program->state->value, 'has_another_group' => $program->access_groups_count > 1])->values()->all()),
            // Every new member gets the group (#1398, ADR 0083): the setting "New members" writes it
            'for_new_members' => $this->isForNewMembers(),
            'created_at' => $this->created_at,
        ];
    }
}
