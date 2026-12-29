import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import type { CourseProgress, Page } from '@knowii/common';
import { FaCircleCheck, FaListCheck, FaRegCircle, FaVideo } from 'react-icons/fa6';
import type { useFocusAfterRemoval } from '@/Components/ui';
import { Badge, cn, focusTargetClasses } from '@/Components/ui';
import { FREE_PREVIEW_WORDS } from './free-preview-words';

export interface PageRowsProps {
  pages: Page[];
  href: (page: Page) => string;
  /**
   * Course spaces (#1304): the progress of the member, for the check marks; null shows no mark
   */
  progress?: CourseProgress | null;
  /**
   * The outline beside a lesson (#1592): the open lesson. The rows are then smaller, and the sections are plain text,
   * so they do not mix with the headings of the lesson
   */
  currentCuid?: string;
  /**
   * The page of the space (#1577): what makes a row a target of the focus after the delete of another row
   */
  rowProps?: ReturnType<typeof useFocusAfterRemoval>['rowProps'];
  /**
   * The controls at the end of a row, for the managers of the space
   */
  actions?: (page: Page, index: number) => ReactNode;
}

/**
 * The rows of a page space or a course space, in their order: the sections as headings, the pages or lessons numbered
 * without them, with a check on each lesson that the member marked as done, a video mark and a quiz mark. The page of
 * the space (`PageList`) and the lesson page (`CourseOutline`) show the same rows. The people who manage the pages also see
 * which ones are a free preview (#1881), on the page of the space only: the outline has no room for it.
 */
export function PageRows({ pages, href, progress = null, currentCuid, rowProps, actions }: PageRowsProps) {
  const isOutline = currentCuid !== undefined;
  const done = new Set(progress?.completed_lessons ?? []);
  const numbers = new Map(pages.filter((page) => page.kind !== 'section').map((page, index) => [page.cuid, index + 1]));
  const focusClasses = rowProps && focusTargetClasses;
  const SectionTitle = isOutline ? 'p' : 'h2';

  return (
    <ol className="@container flex flex-col divide-y divide-border rounded-lg border border-border bg-well">
      {pages.map((page, index) => {
        if (page.kind === 'section') {
          return (
            <li
              key={page.cuid}
              data-list-item
              {...rowProps?.(page.cuid)}
              className={cn('flex items-center gap-3 bg-overlay/5 py-2', isOutline ? 'px-3' : 'px-4', focusClasses)}
            >
              <SectionTitle
                dir="auto"
                className={cn('min-w-0 grow font-extrabold tracking-wide wrap-anywhere uppercase', isOutline ? 'text-xs' : 'text-sm')}
              >
                {page.title}
              </SectionTitle>
              {actions?.(page, index)}
            </li>
          );
        }
        const isCurrent = page.cuid === currentCuid;
        const hasLabel = !isOutline && page.free_preview === true;
        return (
          <li
            key={page.cuid}
            data-list-item
            {...rowProps?.(page.cuid)}
            className={cn(
              'flex items-center',
              isOutline ? 'gap-2 border-l-4 px-2 py-1 text-sm' : 'gap-3 px-4 py-2',
              isOutline && (isCurrent ? 'border-l-secondary-text bg-overlay/10' : 'border-l-transparent'),
              focusClasses,
            )}
          >
            <span aria-hidden="true" className="w-6 shrink-0 text-right text-sm text-muted">
              {numbers.get(page.cuid)}.
            </span>
            {progress &&
              (done.has(page.cuid) ? (
                <FaCircleCheck aria-hidden="true" className="shrink-0 text-success" />
              ) : (
                <FaRegCircle aria-hidden="true" className="shrink-0 text-muted" />
              ))}
            {/* The label goes under a long title, and both keep their words */}
            <span className="flex min-w-0 grow flex-wrap items-center gap-x-3 gap-y-1">
              <Link
                href={href(page)}
                aria-current={isCurrent ? 'page' : undefined}
                className={cn(
                  'touch-target min-w-0 wrap-anywhere hover:underline',
                  isOutline && 'py-0.5',
                  // Without the label beside it, the link fills the row
                  !hasLabel && 'grow',
                  (!isOutline || isCurrent) && 'font-bold',
                )}
              >
                <span dir="auto">{page.title}</span>
                {progress && <span className="sr-only">{done.has(page.cuid) ? ' (done)' : ' (not done)'}</span>}
              </Link>
              {hasLabel && <Badge variant="info">{FREE_PREVIEW_WORDS.label}</Badge>}
            </span>
            {page.video && (
              <span className="flex shrink-0 items-center gap-1 text-xs text-muted">
                <FaVideo aria-hidden="true" />
                <span className="sr-only @md:not-sr-only">Video</span>
              </span>
            )}
            {page.has_quiz && (
              <span className="flex shrink-0 items-center gap-1 text-xs text-muted">
                <FaListCheck aria-hidden="true" />
                <span className="sr-only @md:not-sr-only">Quiz</span>
              </span>
            )}
            {actions?.(page, index)}
          </li>
        );
      })}
    </ol>
  );
}
