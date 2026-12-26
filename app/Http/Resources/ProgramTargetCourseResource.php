<?php

namespace App\Http\Resources;

use App\Models\Page;
use App\Models\Space;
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
            'sections' => $this->when($course->relationLoaded('pages'), static fn (): array => self::sections($course)),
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

    /**
     * The sections of the course with their lessons. The lessons before the first section heading are in a section without a
     * title; a section without a lesson has nothing to add, so it is not in the list
     *
     * @return list<array{title: string|null, lessons: list<ProgramTargetResource>}>
     */
    private static function sections(Space $course): array
    {
        $sections = [];
        $title = null;
        $lessons = [];
        // An end after the last page closes the last section
        foreach ([...$course->pages, null] as $page) {
            if ($page !== null && ! $page->isSection()) {
                $lessons[] = $page->toResource(ProgramTargetResource::class);

                continue;
            }
            if ($lessons !== []) {
                $sections[] = ['title' => $title, 'lessons' => $lessons];
            }
            $title = $page?->title;
            $lessons = [];
        }

        return $sections;
    }
}
