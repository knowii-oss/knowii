import { useLayoutEffect, useRef } from 'react';
import type { CourseProgress, Page } from '@knowii/common';
import { Collapsible } from '@/Components/ui';
import { PageRows } from './PageRows';

/**
 * From the `xl` breakpoint (styles.css), the outline is a column beside the lesson
 */
export const OUTLINE_COLUMN_QUERY = '(min-width: 1920px)';

export interface CourseOutlineProps {
  pages: Page[];
  currentCuid: string;
  /**
   * The progress of the member; null for a reader who has none: no check mark and no count
   */
  progress: CourseProgress | null;
  href: (page: Page) => string;
  /**
   * column: beside the lesson, it scrolls by itself. disclosure: above the lesson, closed at first
   */
  layout: 'column' | 'disclosure';
}

/**
 * The outline of a course on the page of a lesson (#1592): the rows of the course page, with the open lesson marked and
 * no editing controls.
 */
export function CourseOutline({ pages, currentCuid, progress, href, layout }: CourseOutlineProps) {
  const list = useRef<HTMLDivElement>(null);
  const total = pages.filter((page) => page.kind !== 'section').length;
  const title = progress ? `Lessons (${progress.completed} of ${progress.total} done)` : `Lessons (${total})`;

  // A long column opens with the current lesson in its middle. Only the column scrolls, not the page
  useLayoutEffect(() => {
    const current = list.current?.querySelector('[aria-current="page"]');
    if (layout !== 'column' || !list.current || !current) {
      return;
    }
    const box = list.current.getBoundingClientRect();
    const row = current.getBoundingClientRect();
    list.current.scrollTop += row.top - box.top - (box.height - row.height) / 2;
  }, [layout, currentCuid]);

  const rows = <PageRows pages={pages} href={href} progress={progress} currentCuid={currentCuid} />;

  return layout === 'column' ? (
    <nav aria-label="Course outline" className="sticky top-4 flex max-h-[calc(100dvh-2rem)] w-80 shrink-0 flex-col gap-2">
      <p className="text-sm font-bold">{title}</p>
      <div ref={list} className="min-h-0 overflow-y-auto">
        {rows}
      </div>
    </nav>
  ) : (
    <nav aria-label="Course outline" className="readable-width">
      <Collapsible title={title}>{rows}</Collapsible>
    </nav>
  );
}
