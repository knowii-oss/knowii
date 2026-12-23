import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import type { Community, CourseProgress, Page, Space } from '@knowii/common';
import { knowiiApiClient, PAGE_URL, useAppData, useSocket } from '@knowii/common';
import {
  FaArrowDown,
  FaArrowRight,
  FaArrowUp,
  FaCircleCheck,
  FaHeading,
  FaListCheck,
  FaPen,
  FaPlus,
  FaRegCircle,
  FaTrash,
  FaVideo,
} from 'react-icons/fa6';
import { useIsVisitor } from '@/Components/Reader/Reader';
import {
  Button,
  buttonClasses,
  cn,
  ConfirmDialog,
  EmptyState,
  focusTargetClasses,
  neighbourOf,
  useFocusAfterRemoval,
} from '@/Components/ui';
import type { PageEditorMode } from './PageEditor';
import { PageEditor } from './PageEditor';

export interface PageListProps {
  community: Community;
  space: Space;
  pages: Page[];
  canManagePages: boolean;
  /**
   * Course spaces (#1304): the progress of the member; null for a page space or a reader who is not a member
   */
  progress?: CourseProgress | null;
}

/**
 * The pages of a page space (#1179), or the outline of a course space (#1188): sections as headings, numbered lessons
 * with a video mark and a quiz mark (#1335), and "Start the course". The owner, the admins and the moderators add pages, lessons and sections
 * and move them with the arrow buttons (keyboard friendly, no drag and drop needed). Sections have no page: they are
 * renamed and deleted here. In a course, members see a check on each lesson they marked as done, how many they did,
 * and "Continue" to the first lesson that is not done (#1304).
 */
export function PageList({ community, space, pages: initialPages, canManagePages, progress = null }: PageListProps) {
  const { showToast } = useAppData();
  const isVisitor = useIsVisitor();
  const [pages, setPages] = useState<Page[]>(initialPages);
  const [source, setSource] = useState(initialPages);
  const [editor, setEditor] = useState<{ mode: PageEditorMode; page?: Page } | null>(null);
  const [toDelete, setToDelete] = useState<Page | null>(null);
  const [moving, setMoving] = useState<string | null>(null);
  // The button to focus again after a page moved: React moves its DOM node, and the browser drops the focus (#1360)
  const movedButton = useRef<string | null>(null);
  const container = useRef<HTMLElement>(null);
  // The list has no title of its own: without a row left, its region gets the focus
  const focus = useFocusAfterRemoval(() => container.current);

  useEffect(() => {
    if (movedButton.current !== null) {
      container.current?.querySelector<HTMLButtonElement>(`[data-move="${movedButton.current}"]`)?.focus();
      movedButton.current = null;
    }
  }, [pages]);
  const isCourse = space.type === 'course';
  const itemMode: PageEditorMode = isCourse ? 'lesson' : 'page';
  const noun = isCourse ? 'lesson' : 'page';

  // New props (a reload after a live event) replace the list
  if (source !== initialPages) {
    setSource(initialPages);
    setPages(initialPages);
  }

  const channel = useMemo(
    () => ({ type: 'space' as const, communityCuid: community.cuid, spaceCuid: space.cuid }),
    [community.cuid, space.cuid],
  );
  useSocket({
    channel,
    // A visitor gets a static page: no connection (#1387)
    enabled: !isVisitor,
    event: ['space.page.created', 'space.page.updated', 'space.page.deleted', 'space.pages.reordered'],
    callback: () => router.reload({ only: ['pages', 'progress'] }),
  });

  const href = (page: Page) => route(PAGE_URL, { communitySlug: community.slug, spaceSlug: space.slug, pageSlug: page.slug });
  const items = pages.filter((page) => page.kind !== 'section');
  const first = items[0];
  const done = new Set(isCourse && progress ? progress.completed_lessons : []);

  // Where the course button leads: the first lesson, or the first one that is not done (#1304)
  const nextLesson = progress?.next_lesson ? items.find((page) => page.cuid === progress.next_lesson) : undefined;
  const courseLink =
    !progress || progress.completed === 0
      ? first && { page: first, label: 'Start the course' }
      : nextLesson
        ? { page: nextLesson, label: 'Continue' }
        : first && { page: first, label: 'Review the course' };

  // The number of each lesson or page, sections left out
  const numbers = new Map<string, number>();
  items.forEach((page, index) => numbers.set(page.cuid, index + 1));

  const move = async (index: number, offset: -1 | 1) => {
    const target = index + offset;
    const page = pages[index];
    const other = pages[target];
    // The buttons stay enabled (aria-disabled): nothing happens at the ends of the list, and while a move runs
    if (!page || !other || moving !== null) {
      return;
    }
    const order = [...pages];
    order[index] = other;
    order[target] = page;
    setMoving(page.cuid);
    const result = await knowiiApiClient.communities.pages.reorder(
      community.cuid,
      space.cuid,
      order.map((item) => item.cuid),
    );
    setMoving(null);
    if (result.ok) {
      movedButton.current = `${page.cuid}:${offset}`;
      setPages(result.data);
    } else {
      showToast({ severity: 'error', summary: result.message });
    }
  };

  const deleteSection = async () => {
    if (!toDelete) {
      return undefined;
    }
    const result = await knowiiApiClient.communities.pages.delete(community.cuid, space.cuid, toDelete.cuid);
    if (!result.ok) {
      return result.message;
    }
    focus.removed(
      neighbourOf(
        pages.map((page) => page.cuid),
        toDelete.cuid,
      ),
    );
    setPages((current) => current.filter((page) => page.cuid !== toDelete.cuid));
    setToDelete(null);
    showToast({ severity: 'success', summary: 'Section deleted' });
    return undefined;
  };

  const moveButtons = (page: Page, index: number) => (
    <span className="flex shrink-0 gap-1">
      <Button
        variant="ghost"
        size="sm"
        iconOnly
        data-move={`${page.cuid}:-1`}
        aria-label={`Move "${page.title}" up`}
        // aria-disabled, not disabled: a disabled button loses the focus when the page reaches the end of the list
        aria-disabled={index === 0 || moving !== null || undefined}
        onClick={() => void move(index, -1)}
      >
        <FaArrowUp aria-hidden="true" />
      </Button>
      <Button
        variant="ghost"
        size="sm"
        iconOnly
        data-move={`${page.cuid}:1`}
        aria-label={`Move "${page.title}" down`}
        aria-disabled={index === pages.length - 1 || moving !== null || undefined}
        onClick={() => void move(index, 1)}
      >
        <FaArrowDown aria-hidden="true" />
      </Button>
    </span>
  );

  return (
    <section
      ref={container}
      tabIndex={-1}
      aria-label={isCourse ? `Lessons of ${space.name}` : `Pages of ${space.name}`}
      className={cn('flex flex-col gap-4', focusTargetClasses)}
    >
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm text-muted">
          {items.length === 1 ? `1 ${noun}` : `${items.length} ${noun}s`}
          {isCourse && progress && progress.total > 0 && ` · ${progress.completed} of ${progress.total} done`}
        </p>
        <div className="flex flex-wrap gap-2">
          {isCourse && courseLink && (
            <Link href={href(courseLink.page)} className={buttonClasses({ variant: canManagePages ? 'secondary' : 'primary' })}>
              {courseLink.label}
              <FaArrowRight aria-hidden="true" />
            </Link>
          )}
          {canManagePages && (
            <>
              <Button variant="secondary" onClick={() => setEditor({ mode: 'section' })}>
                <FaHeading aria-hidden="true" />
                Add a section
              </Button>
              <Button onClick={() => setEditor({ mode: itemMode })}>
                <FaPlus aria-hidden="true" />
                {isCourse ? 'Add a lesson' : 'Add a page'}
              </Button>
            </>
          )}
        </div>
      </div>

      {pages.length === 0 ? (
        <EmptyState
          icon={isCourse ? '🎓' : '📄'}
          title={isCourse ? 'No lessons yet' : 'No pages yet'}
          description={
            canManagePages
              ? isCourse
                ? 'Add sections and lessons, with a video each when you want.'
                : 'Write the first page: a welcome, the rules, a guide.'
              : isCourse
                ? 'The lessons of this course will show here, in order.'
                : 'The pages of this space will show here.'
          }
        />
      ) : (
        <ol className="flex flex-col divide-y divide-border rounded-lg border border-border bg-well">
          {pages.map((page, index) =>
            page.kind === 'section' ? (
              <li
                key={page.cuid}
                {...focus.rowProps(page.cuid)}
                className={cn('flex items-center gap-3 bg-overlay/5 px-4 py-2', focusTargetClasses)}
              >
                <h2 className="min-w-0 grow text-sm font-extrabold tracking-wide uppercase">{page.title}</h2>
                {canManagePages && (
                  <>
                    <Button
                      variant="ghost"
                      size="sm"
                      iconOnly
                      aria-label={`Rename the section "${page.title}"`}
                      onClick={() => setEditor({ mode: 'section', page })}
                    >
                      <FaPen aria-hidden="true" />
                    </Button>
                    <Button
                      variant="ghost"
                      size="sm"
                      iconOnly
                      aria-label={`Delete the section "${page.title}"`}
                      onClick={() => setToDelete(page)}
                    >
                      <FaTrash aria-hidden="true" />
                    </Button>
                    {moveButtons(page, index)}
                  </>
                )}
              </li>
            ) : (
              <li key={page.cuid} {...focus.rowProps(page.cuid)} className={cn('flex items-center gap-3 px-4 py-2', focusTargetClasses)}>
                <span aria-hidden="true" className="w-6 shrink-0 text-right text-sm text-muted">
                  {numbers.get(page.cuid)}.
                </span>
                {isCourse &&
                  progress &&
                  (done.has(page.cuid) ? (
                    <FaCircleCheck aria-hidden="true" className="shrink-0 text-success" />
                  ) : (
                    <FaRegCircle aria-hidden="true" className="shrink-0 text-muted" />
                  ))}
                <Link href={href(page)} className="touch-target min-w-0 grow font-bold hover:underline">
                  {page.title}
                  {isCourse && progress && <span className="sr-only">{done.has(page.cuid) ? ' (done)' : ' (not done)'}</span>}
                </Link>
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
                {canManagePages && moveButtons(page, index)}
              </li>
            ),
          )}
        </ol>
      )}

      {canManagePages && (
        <PageEditor
          open={editor !== null}
          communityCuid={community.cuid}
          spaceCuid={space.cuid}
          spaceName={space.name}
          mode={editor?.mode ?? itemMode}
          page={editor?.page}
          onClose={() => setEditor(null)}
          onSaved={(page) => {
            if (page.kind === 'section') {
              router.reload({ only: ['pages'] });
            } else {
              router.visit(href(page));
            }
          }}
        />
      )}

      <ConfirmDialog
        open={toDelete !== null}
        onClose={() => setToDelete(null)}
        onAfterClose={focus.onAfterClose}
        title={`Delete the section "${toDelete?.title ?? ''}"?`}
        description={
          isCourse
            ? 'The heading and its materials are deleted. The lessons under it stay, in the same order.'
            : 'The heading is deleted. The pages under it stay, in the same order.'
        }
        cannotBeUndone
        confirmLabel="Delete"
        onConfirm={deleteSection}
      />
    </section>
  );
}
