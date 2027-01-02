<?php

namespace App\Http\Resources;

use App\Models\Space;
use App\Support\CohortCheck;
use Illuminate\Http\Request;

/**
 * The steps that a cohort does not open, and who can open them (#2064).
 *
 * WARNING: aligned with cohortCheckSchema (cohort.schema.ts)
 *
 * @mixin CohortCheck
 */
class CohortCheckResource extends AbstractKnowiiJsonResource
{
    /**
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var CohortCheck $check */
        $check = $this->resource;

        return [
            'steps_count' => $check->steps,
            // By space, in the order of the path
            'closed' => array_map(static fn (array $one): array => ['space' => self::space($one['space']), 'steps' => $one['steps']], $check->closed),
            'drafts' => $check->drafts,
            'unknown' => $check->unknown,
            'opened_spaces' => $check->opened->map(self::space(...))->all(),
            'can_open_spaces' => $check->canOpenSpaces,
            'openers' => AuthorResource::collection($check->openers),
            'can_let_people_in' => $check->canLetPeopleIn,
        ];
    }

    /**
     * @return array{cuid: string, slug: string, name: string}
     */
    private static function space(Space $space): array
    {
        return ['cuid' => $space->cuid, 'slug' => $space->slug, 'name' => $space->name];
    }
}
