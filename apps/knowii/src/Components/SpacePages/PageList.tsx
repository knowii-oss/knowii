import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import type { Community, CourseProgress, Page, Space } from '@knowii/common';
import { knowiiApiClient, PAGE_URL, useAppData, useSocket } from '@knowii/common';
import { FaArrowDown, FaArrowRight, FaArrowUp, FaHeading, FaPen, FaPlus, FaTrash } from 'react-icons/fa6';
import { FIRST_STEPS_WORDS } from '@/Components/Communities/first-steps-words';
import { ProgramFromCourse } from '@/Components/Programs/ProgramFromCourse';
import { useIsVisitor } from '@/Components/Reader/Reader';
import { readersOf } from '@/Components/Spaces/readers';
import {
  Button,
  buttonClasses,
  cn,
  ConfirmDialog,
  EmptyState,
  focusTargetClasses,
  neighbourOf,
  useFocusAfterEmptyBox,
  useFocusAfterRemoval,
  sentence,
} from '@/Components/ui';
import type { PageEditorMode } from './PageEditor';
import { PageEditor } from './PageEditor';
import { PageRows } from './PageRows';

export interface PageListProps {
  community: Community;
  space: Space;
  pages: Page[];
  canManagePages: boolean;
  /**
   * Whether the reader writes the programs of the community (#1865): a course can become one
   */
  canMakeProgram?: boolean;
  /**
   * Course spaces (#1304): the progress of the member; null for a page space or a reader who is not a member
   */
  progress?: CourseProgress | null;
  /**
   * The slug of the program that the member follows, when this course is one of its steps (#1865): each lesson opens with it
   */
  program?: string | undefined;
}

/**
 * The pages of a page space (#1179), or the outline of a course space (#1188): sections as headings, numbered lessons
 * with a video mark and a quiz mark (#1335), and "Start the course". The owner, the admins and the moderators add pages, lessons and sections
 * and move them with the arrow buttons (keyboard friendly, no drag and drop needed). Sections have no page: they are
 * renamed and deleted here. In a course, members see a check on each lesson they marked as done, how many they did,
 * and "Continue" to the first lesson that is not done (#1304).
 */
export function PageList({
  community,
  space,
  pages: initialPages,
  canManagePages,
  canMakeProgram = false,
  progress = null,
  program,
}: PageListProps) {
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
    // The bar of the program says how many lessons are done and left
    callback: () => router.reload({ only: ['pages', 'progress', ...(program ? ['program'] : [])] }),
  });

  const href = (page: Page) =>
    route(PAGE_URL, { communitySlug: community.slug, spaceSlug: space.slug, pageSlug: page.slug, ...(program ? { program } : {}) });
  const items = pages.filter((page) => page.kind !== 'section');
  const first = items[0];

  // The first action is in the box, and over the list once there is a page or a section (#1589)
  const isEmpty = pages.length === 0;
  useFocusAfterEmptyBox(container, isEmpty);
  // "Make a program from this course" can go with the focus: the plan of the community has no programs any more
  useFocusAfterEmptyBox(container, canMakeProgram);
  const addWords = isCourse ? 'Add a lesson' : 'Add a page';
  const personalWords = isCourse ? FIRST_STEPS_WORDS.personalLists.lessons : FIRST_STEPS_WORDS.personalLists.pages;
  const managerWords = isCourse
    ? 'Add sections and lessons, with a video each when you want.'
    : 'Write the first page: a welcome, the rules, a guide.';
  const readerWords = isCourse ? 'The lessons of this course will show here, in order.' : 'The pages of this space will show here.';

  // Where the course button leads: the first lesson, or the first one that is not done (#1304)
  const nextLesson = progress?.next_lesson ? items.find((page) => page.cuid === progress.next_lesson) : undefined;
  const courseLink =
    !progress || progress.completed === 0
      ? first && { page: first, label: 'Start the course' }
      : nextLesson
        ? { page: nextLesson, label: 'Continue' }
        : first && { page: first, label: 'Review the course' };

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

  // The controls of a row: a section has no page, so it is renamed and deleted here
  const rowActions = (page: Page, index: number) => (
    <>
      {page.kind === 'section' && (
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
          <Button variant="ghost" size="sm" iconOnly aria-label={`Delete the section "${page.title}"`} onClick={() => setToDelete(page)}>
            <FaTrash aria-hidden="true" />
          </Button>
        </>
      )}
      {moveButtons(page, index)}
    </>
  );

  return (
    <section
      ref={container}
      data-focus-place
      tabIndex={-1}
      aria-label={isCourse ? `Lessons of ${space.name}` : `Pages of ${space.name}`}
      className={cn('flex flex-col gap-4', focusTargetClasses)}
    >
      {!isEmpty && (
        <div className="flex flex-wrap items-center justify-between gap-2">
          <p className="text-sm text-muted">
            {items.length > 0 && (items.length === 1 ? `1 ${noun}` : `${items.length} ${noun}s`)}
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
                  {addWords}
                </Button>
              </>
            )}
          </div>
        </div>
      )}

      {isEmpty ? (
        <EmptyState
          titleAs="h2"
          icon={isCourse ? '🎓' : '📄'}
          title={isCourse ? 'No lessons yet' : 'No pages yet'}
          description={!canManagePages ? readerWords : community.visibility === 'personal' ? personalWords : managerWords}
          action={
            canManagePages && (
              <div className="flex flex-wrap justify-center gap-2">
                <Button onClick={() => setEditor({ mode: itemMode })}>
                  <FaPlus aria-hidden="true" />
                  {addWords}
                </Button>
                {isCourse && (
                  <Button variant="secondary" onClick={() => setEditor({ mode: 'section' })}>
                    <FaHeading aria-hidden="true" />
                    Add a section
                  </Button>
                )}
              </div>
            )
          }
        />
      ) : (
        <PageRows
          pages={pages}
          href={href}
          progress={isCourse ? progress : null}
          rowProps={focus.rowProps}
          {...(canManagePages ? { actions: rowActions } : {})}
        />
      )}

      {canMakeProgram && isCourse && items.length > 0 && <ProgramFromCourse community={community} course={space} />}

      {/* The right can go while the person writes: the form stays with the words until they close it */}
      {(canManagePages || editor !== null) && (
        <PageEditor
          open={editor !== null}
          communityCuid={community.cuid}
          spaceCuid={space.cuid}
          spaceName={space.name}
          readers={canManagePages ? readersOf(community, space) : null}
          mode={editor?.mode ?? itemMode}
          page={editor?.page}
          onClose={() => {
            setEditor(null);
            // Without the right, the button that opened the form is gone
            if (!canManagePages) {
              focus.removed(undefined);
              focus.onAfterClose();
            }
          }}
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
        title={sentence`Delete the section "${toDelete?.title ?? ''}"?`}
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
