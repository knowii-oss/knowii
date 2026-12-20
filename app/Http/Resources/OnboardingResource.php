<?php

namespace App\Http\Resources;

use App\Models\AccessGroup;
use App\Models\Community;
use Illuminate\Http\Request;

/**
 * The setting "New members" of a community (#1398, ADR 0083), for the owner and the admins: an alternate view of the
 * community. The caller loads `newMemberAccessGroups` (with `withExists('rules')`, by name) and `landingSpace`.
 *
 * @mixin Community
 */
class OnboardingResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        $space = $this->landingSpace;

        return [
            // The marked groups, by name. `fed_by_rule` is always false: a group that an entitlement rule feeds loses its mark
            'access_groups' => $this->newMemberAccessGroups->map(static fn (AccessGroup $group): array => [
                'cuid' => $group->cuid,
                'name' => $group->name,
                'fed_by_rule' => (bool) $group->rules_exists,
            ])->values()->all(),
            // Null: the new members land on the community home
            'landing_space' => $space === null ? null : [
                'cuid' => $space->cuid,
                'name' => $space->name,
                'slug' => $space->slug,
                'type' => $space->type,
                'visibility' => $space->visibility,
            ],
        ];
    }
}
