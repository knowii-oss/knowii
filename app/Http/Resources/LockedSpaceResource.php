<?php

namespace App\Http\Resources;

use App\Models\Space;
use Illuminate\Http\Request;

/**
 * The locked shape of a space (#1421, ADR 0082): what a member who sees the space locked (`SpacePolicy::viewLocked`)
 * learns of it, and nothing else. The address of the space (its slug) shows with its name, and the type tells what kind of
 * place it is. Never its description, its visibility, its posting policy, its link address, its access groups, its dates,
 * its position, a count or an activity. The alternate view of a space: `$space->toResource(LockedSpaceResource::class)`.
 *
 * @mixin Space
 */
class LockedSpaceResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: The fields MUST remain aligned with lockedSpaceSchema (space-lock-screen.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Space $space */
        $space = $this->resource;

        return [
            'cuid' => $space->cuid,
            'name' => $space->name,
            'slug' => $space->slug,
            // Never null, as in SpaceResource
            'emoji' => $space->emoji ?? '',
            'type' => $space->type,
            'space_group_cuid' => $space->relationLoaded('spaceGroup') ? $space->spaceGroup->cuid : $space->spaceGroup()->value('cuid'),
            'locked' => true,
        ];
    }
}
