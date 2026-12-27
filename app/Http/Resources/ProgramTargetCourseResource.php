<?php

namespace App\Http\Resources;

use App\Models\Page;
use App\Models\Space;
use App\Support\ProgramPageAccess;
use App\Support\ProgramTargets;
use Illuminate\Http\Request;

/**
 * A course whose lessons a person can add to a program (#1863, ADR 0085). ProgramTargets finds it, among the courses that the
 * person reads: with the number of its lessons in a list, with its sections and lessons alone.
 *
 * @mixin Space
 */
class ProgramTargetCourseResource extends AbstractKnowiiJsonResource
{
    /**
     * WARNING: aligned with programTargetCourseSchema (program.schema.ts)
     *
     * @return array<string, mixed>
     */
    final public function toArray(Request $request): array
    {
        /** @var Space $course */
        $course = $this->resource;

        return [
            'cuid' => $course->cuid,
            'slug' => $course->slug,
            'name' => $course->name,
            // Never null, as in SpaceResource
            'emoji' => $course->emoji ?? '',
            'lessons_count' => self::lessonsOf($course),
            // The time of its lessons. Null when one of them says none
            'minutes' => self::minutesOf($course),
            // Of the course as one step (#1881)
            'page_access' => ProgramPageAccess::of($course),
            'sections' => $this->when($course->relationLoaded('pages'), static fn (): array => array_map(
                static fn (array $section): array => ['title' => $section['title'], 'lessons' => array_map(static fn (Page $lesson) => $lesson->toResource(ProgramTargetResource::class), $section['lessons'])],
                ProgramTargets::sections($course),
            )),
        ];
    }

    private static function lessonsOf(Space $course): int
    {
        if ($course->relationLoaded('pages')) {
            return $course->pages->reject(static fn (Page $page): bool => $page->isSection())->count();
        }
        // ProgramTargets::search counted them
        $counted = $course->getAttribute('lessons_count');

        return is_numeric($counted) ? (int) $counted : 0;
    }

    private static function minutesOf(Space $course): ?int
    {
        if (! $course->relationLoaded('pages')) {
            $counted = $course->getAttribute('lessons_minutes');

            return is_numeric($counted) ? (int) $counted : null;
        }
        $total = null;
        foreach ($course->pages->reject(static fn (Page $page): bool => $page->isSection()) as $lesson) {
            $minutes = ProgramTargets::minutes($lesson);
            if ($minutes === null) {
                return null;
            }
            $total += $minutes;
        }

        return $total;
    }
}
