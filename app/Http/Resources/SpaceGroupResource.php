<?php

namespace App\Http\Resources;

use App\Models\Space;
use App\Models\SpaceGroup;
use App\Support\ReaderMembership;
use App\Support\SpaceTree;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SpaceGroup
 */
class SpaceGroupResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: The fields MUST remain aligned with spaceGroupSchema and navigationSpaceGroupSchema (space.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var SpaceGroup $group */
        $group = $this->resource;

        return [
            'cuid' => $this->cuid,
            'name' => $this->name,
            // The place in the navigation. The lists are in this order already: the number is for the people who manage the
            // spaces only
            'position' => $this->when(ReaderMembership::managesSpaces($request, $group), fn () => $this->position),
            // Only the spaces that the current user can see (see SpaceTree). In the navigation, a space that the user sees
            // locked has its locked shape only (#1421, ADR 0082)
            'spaces' => $this->whenLoaded('spaces', fn () => $this->spaces->map(
                static fn (Space $space): JsonResource => array_key_exists(SpaceTree::LOCKED_MARKER, $space->getAttributes())
                    ? $space->toResource(LockedSpaceResource::class)
                    : $space->toResource(SpaceResource::class),
            )->values()->all()),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
