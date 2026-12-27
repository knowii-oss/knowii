import { useLayoutEffect, useRef } from 'react';
import { Link } from '@inertiajs/react';
import type { Community, Program, ProgramStep } from '@knowii/common';
import { PAGE_URL, PROGRAM_URL } from '@knowii/common';
import { FaChevronDown, FaCircleCheck } from 'react-icons/fa6';
import type { StepOutlineItem } from '@/Components/ui';
import { cn, StepOutline, useAccountTimeZone } from '@/Components/ui';
import { closedWords, eventState, hasStages, isStageDone, numberOf, pathOf, shownSteps, stepHref, stepPlace } from './program-steps';
import { dayText, PROGRAM_WORDS, timeText } from './program-words';
import { ProgramProgressBar } from './ProgramProgressBar';
import type { ProgramBeside } from './use-program-beside';

export interface ProgramOutlineProps {
  community: Pick<Community, 'slug'>;
  /**
   * The program that the person follows, with its path
   */
  program: Program;
  /**
   * The step whose page this is
   */
  step: ProgramStep;
  /**
   * column: beside the page. disclosure: one bar under the title of the page, closed at first. A long list scrolls by itself in
   * both
   */
  layout: 'column' | 'disclosure';
  /**
   * The lessons under the open course (#1865)
   */
  course?: ProgramBeside['course'];
}

/**
 * A fold that opens comes into view, in the list and in the window, as much of it as there is room for. The fold of the current
 * step is open from the start, and the list shows that step already
 */
function showFold({ target: fold }: Event) {
  if (fold instanceof HTMLDetailsElement && fold.open && !fold.querySelector('[aria-current]')) {
    fold.scrollIntoView({ block: 'nearest' });
  }
}

/**
 * The event of a fold does not go up: the list hears it on its way down
 */
function hearFolds(rows: HTMLDivElement) {
  rows.addEventListener('toggle', showFold, true);
  return () => rows.removeEventListener('toggle', showFold, true);
}

/**
 * The program beside the page of a step (#1866, design 6.3): where the person is, what they did, and a way to every other step.
 * Nothing here marks a step
 */
export function ProgramOutline({ community, program, step, layout, course }: ProgramOutlineProps) {
  const list = useRef<HTMLDivElement>(null);
  // A long list opens with the current step in its middle. Only the list scrolls, not the page
  const showCurrent = () => {
    const box = list.current?.getBoundingClientRect();
    const row = list.current?.querySelector('[aria-current="page"]')?.getBoundingClientRect();
    if (list.current && box && row) {
      list.current.scrollTop += row.top - box.top - (box.height - row.height) / 2;
    }
  };
  useLayoutEffect(() => {
    if (layout === 'column') {
      showCurrent();
    }
  }, [layout, step.cuid]);

  const place = placeOf(program, step, course);
  const progress = <ProgramProgressBar done={program.progress?.done ?? 0} total={program.counts.steps} />;
  const title = (className: string) => (
    <Link
      href={route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug })}
      className={cn(
        'touch-target max-w-full self-start rounded text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary',
        className,
      )}
    >
      <span dir="auto" className="min-w-0 wrap-break-word">
        {program.title}
      </span>
    </Link>
  );
  const emoji = program.emoji !== '' && (
    <span aria-hidden="true" className="text-2xl leading-none">
      {program.emoji}
    </span>
  );

  return layout === 'column' ? (
    <nav aria-label={PROGRAM_WORDS.outline} className="sticky top-4 flex max-h-[calc(100dvh-2rem)] w-80 shrink-0 flex-col gap-3">
      <div className="flex items-start gap-3">
        {emoji}
        <div className="flex min-w-0 flex-col">
          <p className="leading-snug font-bold">{place}</p>
          {title('text-sm')}
        </div>
      </div>
      {progress}
      <div ref={list} className="min-h-0 overflow-y-auto">
        <OutlineRows community={community} program={program} step={step} course={course} />
      </div>
    </nav>
  ) : (
    <nav aria-label={PROGRAM_WORDS.outline} className="@container">
      <details
        className="group overflow-hidden rounded-xl border border-border bg-surface"
        onToggle={(event) => {
          // React gives the event of the fold in the list here too
          if (event.target === event.currentTarget && event.currentTarget.open) {
            showCurrent();
          }
        }}
      >
        <summary className="flex min-h-14 cursor-pointer list-none items-center gap-3 rounded-xl px-4 py-2 select-none hover:bg-overlay/5 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary [&::-webkit-details-marker]:hidden">
          {emoji}
          {/* The title is a link in the open bar, so it does not stay here too */}
          <span className="flex min-w-0 grow flex-col @md:flex-row @md:items-baseline @md:gap-2">
            <span className="shrink-0 leading-snug font-bold">
              {place}
              <span className="sr-only group-open:hidden @md:not-sr-only">:</span>
            </span>{' '}
            <span dir="auto" className="truncate text-sm text-muted group-open:hidden @md:text-base">
              {program.title}
            </span>
          </span>
          <FaChevronDown
            aria-hidden="true"
            className="size-3 shrink-0 text-muted transition-transform group-open:rotate-180 motion-reduce:transition-none"
          />
        </summary>
        <div className="flex flex-col gap-2 px-4 pb-4">
          {title('')}
          {progress}
        </div>
        <div ref={list} className="max-h-[60dvh] overflow-y-auto border-t border-border">
          <OutlineRows community={community} program={program} step={step} course={course} flush />
        </div>
      </details>
    </nav>
  );
}

/**
 * "Step 4 of 12", and in a course "Step 4 of 12, lesson 3 of 8"
 */
export function placeOf(program: Program, step: ProgramStep, course: ProgramBeside['course']): string {
  const at = course ? course.lessons.findIndex((lesson) => lesson.cuid === course.current) : -1;
  return [stepPlace(program, step), ...(course && at >= 0 ? [PROGRAM_WORDS.lessonOf(at + 1, course.lessons.length)] : [])].join(', ');
}

/**
 * The rows of the path, with the lessons under the open course (#1865), in the outline and in the bar of a space. With several
 * stages, each one is a fold, and the one of this step is open
 */
export function OutlineRows({
  community,
  program,
  step,
  course,
  flush = false,
}: Omit<ProgramOutlineProps, 'layout'> & { flush?: boolean }) {
  const zone = useAccountTimeZone();
  const rowsOf = (steps: ProgramStep[], isFlush: boolean) => {
    const itemsOf = (required: boolean) =>
      steps
        .filter((other) => other.required === required)
        .map((other) => ({
          ...outlineItem(community, program, other, zone),
          ...(other.cuid === step.cuid && course ? { parts: lessonsOf(community, program, other, course) } : {}),
        }));
    return <StepOutline items={itemsOf(true)} optionalItems={itemsOf(false)} currentId={step.cuid} flush={isFlush} />;
  };
  return (
    <div ref={hearFolds}>
      {hasStages(program) ? (
        <ol className={cn('flex flex-col divide-y divide-border bg-surface', !flush && 'overflow-hidden rounded-lg border border-border')}>
          {(program.stages ?? []).map((stage, index) => (
            <li key={stage.cuid}>
              <details open={stage.steps.some((other) => other.cuid === step.cuid)} className="group/stage">
                <summary className="flex min-h-11 cursor-pointer list-none items-center gap-3 py-2 pr-4 pl-3 text-sm select-none hover:bg-overlay/5 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary [&::-webkit-details-marker]:hidden">
                  <span aria-hidden="true" className="flex w-7 shrink-0 justify-center">
                    {isStageDone(stage) ? (
                      <FaCircleCheck className="size-6 text-success" />
                    ) : (
                      <span className="flex size-6 items-center justify-center rounded-md bg-overlay/10 text-xs font-extrabold">
                        {index + 1}
                      </span>
                    )}
                  </span>
                  <span className="min-w-0 grow font-bold wrap-break-word">
                    <span className="sr-only">{PROGRAM_WORDS.stage(index + 1)}:</span> <span dir="auto">{stage.title}</span>
                  </span>{' '}
                  <span className="shrink-0 text-xs text-muted">{PROGRAM_WORDS.doneOf(stage.counts.done, stage.counts.steps)}</span>
                  <FaChevronDown
                    aria-hidden="true"
                    className="size-3 shrink-0 text-muted transition-transform group-open/stage:rotate-180 motion-reduce:transition-none"
                  />
                </summary>
                <div className="border-t border-border">{rowsOf(shownSteps(stage.steps), true)}</div>
              </details>
            </li>
          ))}
        </ol>
      ) : (
        rowsOf(pathOf(program), flush)
      )}
    </div>
  );
}

const lessonsOf = (
  community: ProgramOutlineProps['community'],
  program: Program,
  { target }: ProgramStep,
  { lessons, completed, current }: NonNullable<ProgramBeside['course']>,
): StepOutlineItem['parts'] =>
  target?.type === 'course'
    ? lessons.map((lesson) => ({
        id: lesson.cuid,
        title: lesson.title,
        href: route(PAGE_URL, { communitySlug: community.slug, spaceSlug: target.slug, pageSlug: lesson.slug, program: program.slug }),
        done: completed.includes(lesson.cuid),
        isCurrent: lesson.cuid === current,
      }))
    : undefined;

/**
 * One short word about the step: the day of an event to come, the lessons of a course, else the time
 */
function shortAbout(step: ProgramStep, zone: string | null): string | undefined {
  if (step.event?.state === 'draft') {
    return PROGRAM_WORDS.states.draft;
  }
  const state = eventState(step);
  if (step.event && state !== null && state !== 'replay') {
    return { 'to come': dayText(step.event.starts_at, zone), now: 'Now', over: 'Over', cancelled: PROGRAM_WORDS.cancelled }[state];
  }
  if (step.course && step.course.done > 0 && !step.done) {
    return `${step.course.done} of ${step.course.lessons}`;
  }
  return step.minutes === null ? undefined : timeText(step.minutes);
}

function outlineItem(
  community: ProgramOutlineProps['community'],
  program: Program,
  step: ProgramStep,
  zone: string | null,
): StepOutlineItem {
  const href = stepHref(community, step, program);
  const words = closedWords(program);
  return {
    id: step.cuid,
    // A closed step without words of the managers has its type only
    title: step.title ?? words.step(step.type),
    number: numberOf(program, step),
    about: shortAbout(step, zone),
    href,
    external: step.type === 'link',
    closedNote: href === undefined && step.title !== null ? words.note : undefined,
    done: step.done,
  };
}
