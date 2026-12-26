import type { KeyboardEvent, ReactNode } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import type { Community, ProgramTarget, ProgramTargetCourse, ProgramTargets } from '@knowii/common';
import { MAX_PROGRAM_TARGET_COURSES, MAX_PROGRAM_TARGETS, MAX_PROGRAM_TARGETS_OF_A_KIND, MAX_STEPS_PER_PROGRAM } from '@knowii/common';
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
  useAccountTimeZone,
  useFocusAfterRender,
} from '@/Components/ui';
import type { CommunityTarget, PickedTarget } from './path-editor';
import { isSurelyAddress, webAddressIn } from './path-editor';
import { placeAt, resourceName, whenOf } from './program-steps';
import { countOf, PROGRAM_WORDS, SPACE_NAMES, timeText } from './program-words';
import { useTargetCourses, useTargetSearch } from './use-program-targets';

export interface StepPickerProps {
  community: Pick<Community, 'cuid' | 'slug'>;
  open: boolean;
  /**
   * The title of the step that gets another target: one choice, and the choice is the answer
   */
  replacing?: string | undefined;
  /**
   * The number of the stage where the steps go, when the program has several (#1865)
   */
  stageNumber?: number | undefined;
  /**
   * The cuids of what is a step already: a target is a step of a program once
   */
  used: ReadonlySet<string>;
  /**
   * The courses with a lesson that is a step already: such a course is not one step too (#1865)
   */
  lessonsUsedOf: ReadonlySet<string>;
  /**
   * How many steps the program can still take
   */
  room: number;
  /**
   * What is chosen stays after another search, and after the window was closed
   */
  chosen: CommunityTarget[];
  onChoose: (chosen: CommunityTarget[]) => void;
  onAdd: (targets: PickedTarget[]) => void;
  onClose: () => void;
  onAfterClose: () => void;
}

const lessonsOf = (course: ProgramTargetCourse): ProgramTarget[] => (course.sections ?? []).flatMap((section) => section.lessons);

const KINDS = { lesson: 'Lesson', page: 'Page', event: 'Event' } as const;

/**
 * What the target is, in one word: "Lesson", "Article", "Chat"
 */
function kindOf(target: ProgramTarget): string {
  switch (target.type) {
    case 'space':
      return target.space_type ? SPACE_NAMES[target.space_type] : 'Space';
    case 'resource':
      return resourceName(target.resource_type);
    default:
      return KINDS[target.type];
  }
}

/**
 * Whether a list holds as much as the server gives at once: there can be more
 */
const isCut = ({ courses, pages, events, resources, spaces }: ProgramTargets): boolean =>
  courses.length + pages.length >= MAX_PROGRAM_TARGETS ||
  courses.length >= MAX_PROGRAM_TARGET_COURSES ||
  [events, resources, spaces].some((found) => found.length >= MAX_PROGRAM_TARGETS_OF_A_KIND);

/**
 * The targets in the order in which they become steps: as they were chosen, and the lessons of one course together, in the
 * order of the course
 */
export function inCourseOrder(chosen: CommunityTarget[], courses: ProgramTargetCourse[]): CommunityTarget[] {
  const position = new Map(courses.flatMap(lessonsOf).map((lesson, at) => [lesson.cuid, at]));
  const groups = new Map<string, CommunityTarget[]>();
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
 * One field that finds everything that can be a step (#1863, #1865): what this person can open in the community, or a web address
 */
export function StepPicker({
  community,
  open,
  replacing,
  used,
  lessonsUsedOf,
  stageNumber,
  room,
  chosen,
  onChoose,
  onAdd,
  onClose,
  onAfterClose,
}: StepPickerProps) {
  const id = useId();
  const zone = useAccountTimeZone();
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
  const total =
    found === null ? 0 : found.courses.length + found.pages.length + found.events.length + found.resources.length + found.spaces.length;
  const address = isOutside ? typed : null;
  const canBeAddress = typed !== null && place === null && !isOutside && !single;
  const { courses, load, clear } = useTargetCourses(community.cuid);

  const link: PickedTarget | null =
    address !== null && linkTitle.trim() !== '' ? { type: 'link', url: address, title: linkTitle.trim() } : null;
  // A target that became a step after it was chosen is not added a second time
  const picks = chosen.filter((target) => !used.has(target.cuid));
  const many = picks.length + (link ? 1 : 0);
  const tooMany = many - room;
  const chosenCuids = new Set(chosen.map((target) => target.cuid));
  const free = (targets: CommunityTarget[]) => targets.filter((target) => !used.has(target.cuid));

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
  const isCourseTaken = (cuid: string) => used.has(cuid) || chosenCuids.has(cuid);
  const toggle = (targets: CommunityTarget[], on: boolean) => {
    // A course is one step, or its lessons are: the last choice wins
    const cuids = new Set(
      targets.flatMap((target) =>
        target.type === 'course'
          ? [target.cuid, ...chosen.flatMap((one) => (one.type === 'lesson' && one.space.cuid === target.cuid ? [one.cuid] : []))]
          : [target.cuid],
      ),
    );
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
                {kindOf(target)}
                {target.type !== 'space' && (
                  <>
                    {' '}
                    in <span dir="auto">{target.space.name}</span>,{' '}
                  </>
                )}
              </>
            )}
            {/* A space has no time of its own */}
            {target.type !== 'space' &&
              (target.event
                ? `${target.event.state === 'draft' ? `${PROGRAM_WORDS.states.draft}, ` : ''}${whenOf(target, { zone })}`
                : target.minutes === null
                  ? 'no time yet'
                  : timeText(target.minutes))}
          </>
        )}
      </span>
    </span>
  );

  const row = (target: ProgramTarget, inCourse = false): ReactNode => {
    // The whole course is a step, or is chosen to be one: its lessons are in it
    const isInTheCourse = target.type === 'lesson' && isCourseTaken(target.space.cuid);
    if (used.has(target.cuid) || isInTheCourse) {
      return (
        <li key={target.cuid} className={cn('flex min-h-11 items-start gap-3 px-3 py-2.5', inCourse && 'pl-10')}>
          {!single && <span className="w-6 shrink-0" />}
          {rowText(target, used.has(target.cuid) || used.has(target.space.cuid), inCourse)}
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
              className="touch-target"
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
        {!single &&
          (isCourseTaken(cuid) ? (
            <p className="py-2 pr-3 pl-10 text-sm text-muted">
              {used.has(cuid)
                ? 'The course is one step of the program: its lessons are in it.'
                : 'You chose the whole course: its lessons are in it.'}
            </p>
          ) : (
            chooseAll(
              targets,
              targets.length === 1 ? 'The one lesson, as a step of its own' : `All ${targets.length} lessons, each as a step`,
              'pl-10',
            )
          ))}
        {(state.course.sections ?? []).map((section, at) => {
          const isOnlyOne = section.title === null && state.course.sections?.length === 1;
          const name = section.title ?? 'Before the first section';
          return (
            <div key={at}>
              {!isOnlyOne &&
                (single || isCourseTaken(cuid) ? (
                  <p dir="auto" className="px-10 pt-3 pb-1 text-sm font-bold wrap-break-word text-muted">
                    {name}
                  </p>
                ) : (
                  chooseAll(
                    section.lessons,
                    <>
                      <span dir="auto">{name}</span> ({countOf(section.lessons.length, 'lesson')})
                    </>,
                    'sticky top-0 z-10 mt-1 rounded-none bg-surface pl-10 hover:bg-surface',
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
    const isUsed = used.has(course.cuid);
    const hasStep = lessonsUsedOf.has(course.cuid);
    const isChosen = chosenCuids.has(course.cuid);
    const about = isUsed
      ? 'In the program'
      : hasStep
        ? 'Some of its lessons are steps already'
        : ['Course', countOf(course.lessons_count, 'lesson'), ...(course.minutes === null ? [] : [timeText(course.minutes)])].join(', ');
    const words = (
      <span className="grid min-w-0 grow grid-cols-1 gap-x-3 @lg:grid-cols-[minmax(0,1fr)_auto] @lg:items-baseline">
        <span className={cn('min-w-0 font-bold wrap-break-word', isUsed && 'font-normal text-muted')}>
          {course.emoji !== '' && <span aria-hidden="true">{course.emoji} </span>}
          <span dir="auto">{course.name}</span>
        </span>{' '}
        <span className="text-sm text-muted">{about}</span>
      </span>
    );
    const canBeStep = !isUsed && !hasStep && course.lessons_count > 0;
    return (
      <li key={course.cuid}>
        <div className={cn('flex items-stretch rounded-lg', isChosen && 'bg-overlay/5')}>
          {/* The whole course is one step: the box. Its lessons, each as a step, are behind "Lessons" */}
          {single && canBeStep ? (
            <button
              type="button"
              data-row
              className="flex min-h-11 grow cursor-pointer items-start gap-3 rounded-lg px-3 py-2.5 text-left hover:bg-overlay/5 focus-visible:-outline-offset-2"
              onClick={() => onAdd([{ ...course, type: 'course' }])}
            >
              {words}
            </button>
          ) : single || !canBeStep ? (
            <div className="flex min-h-11 min-w-0 grow items-start gap-3 px-3 py-2.5">
              {!single && <span className="w-6 shrink-0" />}
              {words}
            </div>
          ) : (
            <label className="flex min-h-11 min-w-0 grow cursor-pointer items-start gap-3 rounded-lg px-3 py-2.5 hover:bg-overlay/5">
              <Checkbox
                data-row
                className="[&>input]:scroll-mt-16 [&>input]:scroll-mb-4"
                checked={isChosen}
                onChange={(event) => toggle([{ ...course, type: 'course' }], event.target.checked)}
              />
              {words}
            </label>
          )}
          <button
            type="button"
            data-row
            data-course={course.cuid}
            id={`${id}-course-${course.cuid}`}
            aria-expanded={isOpen}
            aria-label={`Lessons of ${course.name}`}
            className="flex min-h-11 shrink-0 cursor-pointer items-center gap-2 rounded-lg px-3 text-sm text-secondary-text hover:bg-overlay/5 focus-visible:-outline-offset-2"
            onClick={() => {
              setOpenCourse(isOpen ? null : course.cuid);
              if (!isOpen && courses.get(course.cuid)?.status !== 'ready') {
                load(course.cuid);
              }
            }}
          >
            Lessons
            <FaChevronDown
              aria-hidden="true"
              className={cn('size-3 shrink-0 transition-transform motion-reduce:transition-none', isOpen && 'rotate-180')}
            />
          </button>
        </div>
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
            <p className="text-sm">This step cannot become a web address. Remove the step, then add the address.</p>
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
              className="touch-target"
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
          <Spinner label="Loading what this community has" />
        </div>
      );
    }
    if (total === 0) {
      return (
        <div className="px-3 py-8 text-center">
          <p className="font-bold">{hasText ? 'Nothing found' : 'There is nothing that you can open yet'}</p>
          <p className="mt-1 text-sm text-muted">
            {hasText
              ? 'The search reads the titles of the courses, the lessons, the pages, the events, the resources and the spaces that you can open.'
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
        {(
          [
            ['events', 'Events'],
            ['resources', 'Resources'],
            ['spaces', 'Whole spaces'],
          ] as const
        ).map(
          ([kind, title]) =>
            found[kind].length > 0 && (
              <section key={kind} aria-labelledby={`${id}-${kind}`}>
                <h3 id={`${id}-${kind}`} className={heading}>
                  {title}
                </h3>
                <ul className="flex flex-col">{found[kind].map((target) => row(target))}</ul>
              </section>
            ),
        )}
        {isCut(found) && (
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
      title={single ? 'Choose another target' : stageNumber ? `Add steps to stage ${stageNumber}` : 'Add steps'}
      description={
        single ? (
          <>
            In the place of: <span dir="auto">{replacing}</span>
          </>
        ) : undefined
      }
      footer={
        single ? (
          <DialogCloseButton>Cancel</DialogCloseButton>
        ) : (
          <>
            <div className="flex gap-2">
              <DialogCloseButton variant="ghost">Cancel</DialogCloseButton>
              <Button
                variant={many === 0 ? 'secondary' : 'primary'}
                className="max-sm:grow"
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
