<?php

namespace App\Support;

use App\Models\Space;

/**
 * What one person did in a course that is a step of a program (#1865, design 4.1). ProgramProgress reads it, for every course
 * of a path with one query.
 */
final readonly class CourseStepProgress
{
    public function __construct(
        public int $lessons,
        public int $done,
        // The lessons that came after the person did all the others
        public int $newLessons,
        // The lesson to go on with: the one that was open last, else the first one that is not done. Null when none is left
        /** @var array{slug: string, title: string}|null */
        public ?array $next,
    ) {}

    /**
     * Every lesson is done now, and there is one
     */
    public function isDone(): bool
    {
        return $this->lessons > 0 && $this->done === $this->lessons;
    }

    /**
     * @return array{type: string, cuid: string, slug: string, lesson: array{slug: string, title: string}|null}
     */
    public function toTarget(Space $course): array
    {
        return ['type' => 'course', 'cuid' => $course->cuid, 'slug' => $course->slug, 'lesson' => $this->next];
    }
}
