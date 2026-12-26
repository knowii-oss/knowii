import type { KeyboardEvent, ReactNode } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import type { Community, ProgramTarget, ProgramTargetCourse } from '@knowii/common';
import { MAX_PROGRAM_TARGET_COURSES, MAX_PROGRAM_TARGETS, MAX_STEPS_PER_PROGRAM } from '@knowii/common';
import { FaChevronDown, FaMagnifyingGlass, FaPlus } from 'react-icons/fa6';
import {
  Button,
  Checkbox,
  cn,
  Dialog,
  DialogCloseButton,
  focusInView,
  InputLabel,
  Spinner,
  TextInput,
  useFocusAfterRender,
} from '@/Components/ui';
import type { PickedTarget } from './path-editor';
import { isSurelyAddress, webAddressIn } from './path-editor';
import { placeAt } from './program-steps';
import { countOf, timeText } from './program-words';
import { useTargetCourses, useTargetSearch } from './use-program-targets';

export interface StepPickerProps {
  community: Pick<Community, 'cuid' | 'slug'>;
  open: boolean;
  /**
   * The title of the step that gets another page: one choice, and the choice is the answer
   */
  replacing?: string | undefined;
  /**
   * The cuids of the pages that are steps already: a page is a step of a program once
   */
  used: ReadonlySet<string>;
  /**
   * How many steps the program can still take
   */
  room: number;
  /**
   * What is chosen stays after another search, and after the window was closed
   */
  chosen: ProgramTarget[];
  onChoose: (chosen: ProgramTarget[]) => void;
  onAdd: (targets: PickedTarget[]) => void;
  onClose: () => void;
  onAfterClose: () => void;
}

const lessonsOf = (course: ProgramTargetCourse): ProgramTarget[] => (course.sections ?? []).flatMap((section) => section.lessons);

/**
 * The targets in the order in which they become steps: as they were chosen, and the lessons of one course together, in the
 * order of the course
 */
export function inCourseOrder(chosen: ProgramTarget[], courses: ProgramTargetCourse[]): ProgramTarget[] {
  const position = new Map(courses.flatMap(lessonsOf).map((lesson, at) => [lesson.cuid, at]));
  const groups = new Map<string, ProgramTarget[]>();
  for (const target of chosen) {
    const group = target.type === 'lesson' ? target.space.cuid : target.cuid;
    groups.set(group, [...(groups.get(group) ?? []), target]);
  }
  return [...groups.values()].flatMap((group) =>
    // A lesson that a search found, in a course that was not opened: its place is not known
    group.every((target) => position.has(target.cuid))
      ? group.toSorted((one, other) => (position.get(one.cuid) ?? 0) - (position.get(other.cuid) ?? 0))
      : group,
  );
}

/**
 * One field that finds everything that can be a step (#1863): the pages, the lessons and the courses that this person can
 * open, or a web address
 */
export function StepPicker({ community, open, replacing, used, room, chosen, onChoose, onAdd, onClose, onAfterClose }: StepPickerProps) {
  const id = useId();
  const [text, setText] = useState('');
  const [openCourse, setOpenCourse] = useState<string | null>(null);
  const [linkTitle, setLinkTitle] = useState('');
  // The text that the person called a web address
  const [saidAddress, setSaidAddress] = useState<string | null>(null);
  const focusAfterRender = useFocusAfterRender();
  const search = useRef<HTMLInputElement>(null);
  const list = useRef<HTMLDivElement>(null);
  // Enter or the arrow down before the answer came: the first result gets the focus when it is there
  const goesToFirst = useRef(false);

  // The arrow down on an open course whose lessons still load: its first row gets the focus when they are there
  const goesInto = useRef<string | null>(null);

  const single = replacing !== undefined;
  const typed = webAddressIn(text);
  const place = typed === null ? null : placeAt(typed, community.slug);
  // "Node.js" is searched, and becomes an address when the person says so
  const isOutside = typed !== null && place === null && (isSurelyAddress(text) || saidAddress === text);
  const { found, loading, error, canRetry, retry } = useTargetSearch(community.cuid, !open || isOutside ? null : (place ?? text));
  const total = found === null ? 0 : found.courses.length + found.pages.length;
  // The address of a space without steps in it, as a chat, stays an address
  const address = isOutside || (place !== null && !loading && error === null && total === 0) ? typed : null;
  const canBeAddress = typed !== null && place === null && !isOutside && !single;
  const { courses, load, clear } = useTargetCourses(community.cuid);

  const link: PickedTarget | null =
    address !== null && linkTitle.trim() !== '' ? { type: 'link', url: address, title: linkTitle.trim() } : null;
  // A page that became a step after it was chosen is not added a second time
  const picks = chosen.filter((target) => !used.has(target.cuid));
  const many = picks.length + (link ? 1 : 0);
  const tooMany = many - room;
  const chosenCuids = new Set(chosen.map((target) => target.cuid));
  const free = (targets: ProgramTarget[]) => targets.filter((target) => !used.has(target.cuid));

  const startAgain = () => {
    setText('');
    setLinkTitle('');
    setSaidAddress(null);
    setOpenCourse(null);
    clear();
  };

  const rows = () => [...(list.current?.querySelectorAll<HTMLElement>('[data-row]') ?? [])];
  // The first result. Without one, the row that makes the text an address
  const firstRow = () =>
    list.current?.querySelector<HTMLElement>('[data-row]:not([data-address])') ?? list.current?.querySelector<HTMLElement>('[data-row]');
  const goToFirst = () => {
    const first = firstRow();
    if (first) {
      focusInView(first);
    }
  };

  useEffect(() => {
    if (!loading && goesToFirst.current) {
      goesToFirst.current = false;
      const first = firstRow();
      if (first && document.activeElement === search.current) {
        focusInView(first);
      }
    }
  }, [loading]);

  useEffect(() => {
    const cuid = goesInto.current;
    if (cuid !== null && courses.get(cuid)?.status !== 'loading') {
      goesInto.current = null;
      const all = [...(list.current?.querySelectorAll<HTMLElement>('[data-row]') ?? [])];
      const next = all[all.findIndex((row) => row.dataset['course'] === cuid) + 1];
      if (next && document.activeElement instanceof HTMLElement && document.activeElement.dataset['course'] === cuid) {
        focusInView(next);
      }
    }
  }, [courses]);

  const addChosen = () => {
    if (many === 0 || tooMany > 0) {
      return;
    }
    const loaded = [...courses.values()].flatMap((state) => (state.status === 'ready' ? [state.course] : []));
    onAdd([...inCourseOrder(picks, loaded), ...(link ? [link] : [])]);
  };
  const toggle = (targets: ProgramTarget[], on: boolean) => {
    const cuids = new Set(targets.map((target) => target.cuid));
    const others = chosen.filter((other) => !cuids.has(other.cuid));
    onChoose(on ? [...others, ...targets] : others);
  };

  const onSearchKeys = (event: KeyboardEvent<HTMLInputElement>) => {
    if (event.key !== 'ArrowDown' && event.key !== 'Enter') {
      return;
    }
    event.preventDefault();
    if (loading) {
      goesToFirst.current = true;
    } else {
      goToFirst();
    }
  };
  const onListKeys = (event: KeyboardEvent<HTMLElement>) => {
    const target = event.target as HTMLElement;
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      const course = target.dataset['course'];
      if (event.key === 'ArrowDown' && course !== undefined && course === openCourse && courses.get(course)?.status === 'loading') {
        goesInto.current = course;
        return;
      }
      const all = rows();
      const to = all.indexOf(target) + (event.key === 'ArrowDown' ? 1 : -1);
      if (to < 0) {
        search.current?.focus();
      } else if (all[to]) {
        focusInView(all[to]);
      }
    } else if (event.key === 'Enter' && target.matches('input')) {
      event.preventDefault();
      addChosen();
    }
  };

  const rowText = (target: ProgramTarget, isUsed: boolean, inCourse: boolean) => (
    <span className="grid min-w-0 grow grid-cols-1 gap-x-3 @lg:grid-cols-[minmax(0,1fr)_auto] @lg:items-baseline">
      <span dir="auto" className={cn('min-w-0 wrap-break-word', isUsed && 'text-muted')}>
        {target.title}
      </span>{' '}
      <span className="text-sm wrap-break-word text-muted">
        {isUsed ? (
          'In the program'
        ) : (
          <>
            {!inCourse && (
              <>
                {target.type === 'lesson' ? 'Lesson' : 'Page'} in <span dir="auto">{target.space.name}</span>,{' '}
              </>
            )}
            {target.minutes === null ? 'no time yet' : timeText(target.minutes)}
          </>
        )}
      </span>
    </span>
  );

  const row = (target: ProgramTarget, inCourse = false): ReactNode => {
    if (used.has(target.cuid)) {
      return (
        <li key={target.cuid} className={cn('flex min-h-11 items-start gap-3 px-3 py-2.5', inCourse && 'pl-10')}>
          {!single && <span className="w-6 shrink-0" />}
          {rowText(target, true, inCourse)}
        </li>
      );
    }
    return (
      <li key={target.cuid}>
        {single ? (
          <button
            type="button"
            data-row
            className="flex min-h-11 w-full scroll-mt-12 cursor-pointer items-start gap-3 rounded-lg px-3 py-2.5 text-left hover:bg-overlay/5 focus-visible:-outline-offset-2"
            onClick={() => onAdd([target])}
          >
            {rowText(target, false, inCourse)}
          </button>
        ) : (
          <label
            className={cn(
              'flex min-h-11 cursor-pointer items-start gap-3 rounded-lg px-3 py-2.5 hover:bg-overlay/5',
              inCourse && 'pl-10',
              chosenCuids.has(target.cuid) && 'bg-overlay/5',
            )}
          >
            <Checkbox
              data-row
              className="[&>input]:scroll-mt-16 [&>input]:scroll-mb-4"
              checked={chosenCuids.has(target.cuid)}
              onChange={(event) => toggle([target], event.target.checked)}
            />
            {rowText(target, false, inCourse)}
          </label>
        )}
      </li>
    );
  };

  /**
   * The checkbox above a group of lessons: it chooses all of them that are not steps yet
   */
  const chooseAll = (targets: ProgramTarget[], words: ReactNode, className?: string) => {
    const open = free(targets);
    const picked = open.filter((target) => chosenCuids.has(target.cuid)).length;
    const partial = picked > 0 && picked < open.length;
    return (
      <label
        className={cn('flex min-h-11 cursor-pointer items-start gap-3 rounded-lg px-3 py-2.5 font-bold hover:bg-overlay/5', className)}
      >
        <Checkbox
          data-row={open.length > 0 ? '' : undefined}
          checked={open.length > 0 && picked === open.length}
          partial={partial}
          disabled={open.length === 0}
          onChange={(event) => toggle(open, event.target.checked)}
        />
        <span className="min-w-0 grow wrap-break-word">{words}</span>
        {partial && <span className="shrink-0 text-sm font-normal text-muted">{picked} chosen</span>}
      </label>
    );
  };

  const lessons = (cuid: string): ReactNode => {
    const state = courses.get(cuid);
    if (state === undefined || state.status === 'loading') {
      return (
        <div className="px-10 py-3">
          <Spinner label="Loading the lessons" />
        </div>
      );
    }
    if (state.status === 'error') {
      return (
        <div className="flex flex-wrap items-center gap-3 px-10 py-2">
          <p role="alert" className="text-sm text-danger-text">
            {state.text}
          </p>
          {state.canRetry && (
            <Button
              data-row
              size="sm"
              variant="secondary"
              className="h-11 sm:h-8"
              onClick={() => {
                document.getElementById(`${id}-course-${cuid}`)?.focus();
                load(cuid);
              }}
            >
              Try again
            </Button>
          )}
        </div>
      );
    }
    const targets = lessonsOf(state.course);
    if (targets.length === 0) {
      return <p className="px-10 py-2 text-sm text-muted">This course has no lesson yet.</p>;
    }
    return (
      <div className="pb-2">
        {!single && chooseAll(targets, targets.length === 1 ? 'The one lesson' : `All ${targets.length} lessons`)}
        {(state.course.sections ?? []).map((section, at) => {
          const isOnlyOne = section.title === null && state.course.sections?.length === 1;
          const name = section.title ?? 'Before the first section';
          return (
            <div key={at}>
              {!isOnlyOne &&
                (single ? (
                  <p dir="auto" className="px-3 pt-3 pb-1 text-sm font-bold wrap-break-word text-muted">
                    {name}
                  </p>
                ) : (
                  chooseAll(
                    section.lessons,
                    <>
                      <span dir="auto">{name}</span> ({countOf(section.lessons.length, 'lesson')})
                    </>,
                    'sticky top-0 z-10 mt-1 rounded-none bg-surface hover:bg-surface',
                  )
                ))}
              <ul aria-label={isOnlyOne ? 'Lessons' : name}>{section.lessons.map((lesson) => row(lesson, true))}</ul>
            </div>
          );
        })}
      </div>
    );
  };

  const courseRow = (course: ProgramTargetCourse) => {
    const isOpen = openCourse === course.cuid;
    return (
      <li key={course.cuid}>
        <button
          type="button"
          data-row
          data-course={course.cuid}
          id={`${id}-course-${course.cuid}`}
          aria-expanded={isOpen}
          className="flex min-h-11 w-full cursor-pointer items-center gap-3 rounded-lg px-3 py-2.5 text-left hover:bg-overlay/5 focus-visible:-outline-offset-2"
          onClick={() => {
            setOpenCourse(isOpen ? null : course.cuid);
            if (!isOpen && courses.get(course.cuid)?.status !== 'ready') {
              load(course.cuid);
            }
          }}
        >
          <FaChevronDown
            aria-hidden="true"
            className={cn('mx-1.5 size-3 shrink-0 transition-transform motion-reduce:transition-none', !isOpen && '-rotate-90')}
          />
          <span className="grid min-w-0 grow grid-cols-1 gap-x-3 @lg:grid-cols-[minmax(0,1fr)_auto] @lg:items-baseline">
            <span className="min-w-0 font-bold wrap-break-word">
              {course.emoji !== '' && <span aria-hidden="true">{course.emoji} </span>}
              <span dir="auto">{course.name}</span>
            </span>{' '}
            <span className="text-sm text-muted">Course, {countOf(course.lessons_count, 'lesson')}</span>
          </span>
        </button>
        {isOpen && lessons(course.cuid)}
      </li>
    );
  };

  const hasText = text.trim() !== '';
  const heading = 'px-3 pt-3 pb-1 text-xs font-bold tracking-wide text-muted uppercase md:text-xs';
  const status =
    address !== null
      ? 'A web address'
      : loading || error !== null
        ? ''
        : total === 0
          ? 'Nothing found'
          : hasText
            ? countOf(total, 'result')
            : '';

  const results = () => {
    if (address !== null) {
      return (
        <div className="mx-2 flex flex-col gap-3 rounded-lg border border-border-strong p-4">
          <p className="font-bold wrap-anywhere">{address}</p>
          {single ? (
            <p className="text-sm">A step with a page cannot become a web address. Remove the step, then add the address.</p>
          ) : (
            <div>
              <InputLabel htmlFor={`${id}-link`}>Title of this step</InputLabel>
              <TextInput
                id={`${id}-link`}
                data-row
                dir="auto"
                wrapperClassName="mt-1"
                value={linkTitle}
                aria-describedby={`${id}-link-help`}
                onChange={(event) => setLinkTitle(event.target.value)}
              />
              <p id={`${id}-link-help`} className="mt-1 text-xs text-muted">
                For example: The notes of a gardener. The link opens in a new tab.
              </p>
            </div>
          )}
        </div>
      );
    }
    if (error !== null) {
      return (
        <div className="flex flex-col items-center gap-3 px-3 py-8 text-center">
          <p role="alert">{error}</p>
          {canRetry && (
            <Button
              data-row
              variant="secondary"
              className="h-11 sm:h-10"
              onClick={() => {
                search.current?.focus();
                retry();
              }}
            >
              Try again
            </Button>
          )}
        </div>
      );
    }
    // Nothing was found for the text of before: that says nothing of this text
    if (found === null || (loading && total === 0)) {
      return (
        <div className="flex justify-center py-8">
          <Spinner label="Loading the courses and the pages" />
        </div>
      );
    }
    if (total === 0) {
      return (
        <div className="px-3 py-8 text-center">
          <p className="font-bold">{hasText ? 'Nothing found' : 'There is no course and no page that you can open yet'}</p>
          <p className="mt-1 text-sm text-muted">
            {hasText
              ? 'The search reads the titles of the courses, the lessons and the pages that you can open.'
              : 'Write one first, or paste a web address above.'}
          </p>
        </div>
      );
    }
    return (
      <>
        {found.courses.length > 0 && (
          <section aria-labelledby={`${id}-courses`}>
            <h3 id={`${id}-courses`} className={heading}>
              Courses
            </h3>
            <ul className="flex flex-col">{found.courses.map(courseRow)}</ul>
          </section>
        )}
        {found.pages.length > 0 && (
          <section aria-labelledby={`${id}-pages`}>
            <h3 id={`${id}-pages`} className={heading}>
              {hasText ? 'Pages and lessons' : 'Pages'}
            </h3>
            <ul className="flex flex-col">{found.pages.map((target) => row(target))}</ul>
          </section>
        )}
        {(total >= MAX_PROGRAM_TARGETS || found.courses.length >= MAX_PROGRAM_TARGET_COURSES) && (
          <p className="px-3 py-2 text-sm text-muted">
            {hasText ? 'Type more words to see the others.' : 'Type a title to find the others.'}
          </p>
        )}
      </>
    );
  };

  const limit = `A program holds ${MAX_STEPS_PER_PROGRAM} steps: choose ${tooMany} fewer.`;
  return (
    <Dialog
      open={open}
      onClose={onClose}
      onAfterClose={() => {
        startAgain();
        onAfterClose();
      }}
      size="lg"
      title={single ? 'Choose another page' : 'Add steps'}
      description={
        single ? (
          <>
            In the place of: <span dir="auto">{replacing}</span>
          </>
        ) : undefined
      }
      footer={
        single ? (
          <DialogCloseButton className="h-11 sm:h-10">Cancel</DialogCloseButton>
        ) : (
          <>
            <div className="flex gap-2">
              <DialogCloseButton variant="ghost" className="h-11 sm:h-10">
                Cancel
              </DialogCloseButton>
              <Button
                variant={many === 0 ? 'secondary' : 'primary'}
                className="h-11 max-sm:grow sm:h-10"
                aria-disabled={many === 0 || tooMany > 0 || undefined}
                aria-describedby={`${id}-chosen`}
                onClick={addChosen}
              >
                {many === 0 ? 'Add steps' : `Add ${countOf(many, 'step')}`}
              </Button>
            </div>
            <div className="flex min-h-6 items-center gap-3 text-sm sm:order-first sm:mr-auto">
              <p id={`${id}-chosen`} role="status" className={cn(tooMany > 0 && 'font-bold text-danger-text')}>
                {tooMany > 0 ? limit : many > 0 ? `${many} chosen` : 'Nothing chosen yet'}
              </p>
              {picks.length > 0 && (
                <button
                  type="button"
                  className="-my-2 min-h-11 shrink-0 cursor-pointer px-1 text-secondary-text underline underline-offset-2 sm:my-0 sm:min-h-6"
                  onClick={() => {
                    onChoose([]);
                    search.current?.focus();
                  }}
                >
                  Clear <span className="sr-only">the choice</span>
                </button>
              )}
            </div>
          </>
        )
      }
    >
      <div className="flex flex-col gap-3">
        <div>
          <InputLabel htmlFor={`${id}-search`}>{single ? 'Search' : 'Search, or paste a web address'}</InputLabel>
          <TextInput
            ref={search}
            id={`${id}-search`}
            data-autofocus
            dir="auto"
            autoComplete="off"
            wrapperClassName="mt-1"
            icon={<FaMagnifyingGlass />}
            value={text}
            onChange={(event) => setText(event.target.value)}
            onKeyDown={onSearchKeys}
          />
          <p role="status" className="sr-only">
            {status}
          </p>
        </div>
        <div
          ref={list}
          aria-busy={loading}
          onKeyDown={onListKeys}
          className="@container -mx-2 px-1 [@media(min-height:36rem)]:h-[min(27rem,calc(100dvh-16.5rem))] [@media(min-height:36rem)]:overflow-y-auto"
        >
          {canBeAddress && (
            <button
              type="button"
              data-row
              data-address
              className="flex min-h-11 w-full cursor-pointer items-center gap-3 rounded-lg px-3 py-2.5 text-left hover:bg-overlay/5 focus-visible:-outline-offset-2"
              onClick={() => {
                setSaidAddress(text);
                focusAfterRender(() => document.getElementById(`${id}-link`));
              }}
            >
              <FaPlus aria-hidden="true" className="mx-1.5 size-3 shrink-0" />
              <span className="min-w-0 wrap-anywhere">Add the web address {text.trim()}</span>
            </button>
          )}
          {results()}
        </div>
      </div>
    </Dialog>
  );
}
