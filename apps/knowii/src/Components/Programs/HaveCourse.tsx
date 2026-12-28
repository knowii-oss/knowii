import { Link } from '@inertiajs/react';
import type { Community, CourseForProgram } from '@knowii/common';
import { SPACE_URL } from '@knowii/common';
import { cn } from '@/Components/ui';
import { PROGRAM_WORDS } from './program-words';

export interface HaveCourseProps {
  community: Pick<Community, 'slug'>;
  /**
   * A course that this person can make a program from. Null: the community has none
   */
  course: CourseForProgram | null | undefined;
  className?: string;
}

/**
 * For the people who write the programs, before their first one: the way that starts at a course (#1865). The button is on the page of
 * the course
 */
export function HaveCourse({ community, course, className }: HaveCourseProps) {
  return (
    course && (
      <p className={cn('text-sm wrap-break-word', className)}>
        {PROGRAM_WORDS.haveCourse(course.count)}{' '}
        <Link
          href={route(SPACE_URL, { communitySlug: community.slug, spaceSlug: course.slug })}
          className="touch-target rounded font-bold text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
        >
          <span dir="auto">{course.name}</span>
        </Link>
      </p>
    )
  );
}
