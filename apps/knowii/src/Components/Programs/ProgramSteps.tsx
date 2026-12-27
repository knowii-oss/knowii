import { useId, useLayoutEffect, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import type { Community, LockedSpace, Program, ProgramStage, ProgramStep } from '@knowii/common';
import { PROGRAMS_URL, useAppData } from '@knowii/common';
import { FaCircleCheck } from 'react-icons/fa6';
import type { StepListItem } from '@/Components/ui';
import { FREE_PREVIEW_WORDS } from '@/Components/SpacePages/free-preview-words';
import { StepList, useAccountTimeZone, useFocusAfterRender } from '@/Components/ui';
import { KnowAlready } from './KnowAlready';
import {
  canMark,
  closedRuns,
  eventState,
  firstWayIn,
  hasOpenStep,
  isCounted,
  isFreeText,
  isTried,
  lockedSpaceHref,
  nextEventOf,
  shownSteps,
  stepHref,
  stepListItem,
} from './program-steps';
import { PROGRAM_WORDS } from './program-words';
import type { ProgramFollow } from './use-program-progress';

export interface ProgramStepsProps {
  community: Pick<Community, 'slug'>;
  /**
   * The one stage of the program: it shows no title and no result, because the outcome of the program says them
   */
  stage: ProgramStage;
  /**
   * The program of the stage, with the progress of the person (#1864). Without a start, the list is only to read
   */
  program: Program;
  follow?: ProgramFollow | undefined;
}

/**
 * Where the focus goes in a row whose check went away: the link, or the row of a closed step
 */
function restOfRow({ cuid }: ProgramStep): HTMLElement | null {
  const row = document.getElementById(`step-${cuid}`);
  const link = row?.querySelector('a');
  if (row && !link) {
    row.tabIndex = -1;
  }
  return link ?? row;
}

/**
 * The rows of the steps, with what the person did and the marks that are on their way. `mine`: the person started the program.
 * A person who tries it (#1881) marks a step on its page, and takes their mark back here too
 */
export function useStepItems(community: ProgramStepsProps['community'], program: Program, follow: ProgramFollow | undefined) {
  const { progress } = program;
  const zone = useAccountTimeZone();
  const mine = progress?.started_at ? follow : undefined;
  const tried = isTried(program) ? follow : undefined;
  const focusAfterRender = useFocusAfterRender();
  const isDone = (step: ProgramStep) => (mine ?? tried)?.pending[step.cuid] ?? step.done;

  const itemOf = (step: ProgramStep): StepListItem => {
    const item = stepListItem(community, step, program, { zone });
    if (!mine) {
      // Before a start, and after a leave, the list is to read: it shows what the person did, without a control
      const done = isDone(step);
      return {
        ...item,
        done,
        label: isTried(program) && isFreeText(step) ? FREE_PREVIEW_WORDS.label : undefined,
        onMark:
          tried && done && step.type !== 'course'
            ? () => {
                void tried.mark(step, false);
                focusAfterRender(() => restOfRow(step));
              }
            : undefined,
      };
    }
    const done = isDone(step);
    const fresh = step.course?.new_lessons ?? 0;
    return {
      ...item,
      done,
      isNext: step.cuid === progress?.next_step && !done,
      isNew: step.is_new,
      newLabel: fresh > 0 ? PROGRAM_WORDS.newLessons(fresh) : undefined,
      // An event to come and a course have no control: the day and the lessons do it (#1865). A closed step that is done has
      // one: the person can still take their own mark back
      onMark: step.type !== 'course' && (done || (step.can_open && canMark(step))) ? (wanted) => void mine.mark(step, wanted) : undefined,
      onOpen: step.type === 'link' ? () => mine.openedLink(step) : undefined,
      hint: done ? undefined : hintOf(step, mine.opened),
    };
  };
  // What "I know this already" marks
  const leftOf = (steps: ProgramStep[]) =>
    steps.filter(
      (step) => isCounted(step) && !step.done && stepHref(community, step) !== undefined && (step.type === 'course' || canMark(step)),
    );
  return { mine, isDone, itemOf, leftOf };
}

/**
 * The path of a program (#1862, design 6.2): its text, its required steps with their numbers, and the optional ones folded.
 * For a person who started, each number marks its step
 */
export function ProgramSteps({ community, stage, program, follow }: ProgramStepsProps) {
  const id = useId();
  const steps = shownSteps(stage.steps);
  const { mine, isDone, itemOf, leftOf } = useStepItems(community, program, follow);
  const items = (required: boolean) => closedRuns(steps.filter((step) => step.required === required).map(itemOf));
  const didNothing = mine !== undefined && hasOpenStep(program) && mine.opened === null && !steps.some(isDone);

  return (
    <section aria-labelledby={id} className="flex flex-col gap-3">
      <div className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-6 gap-y-1">
        <h2 id={id} tabIndex={-1} data-program-steps="" className="text-xl font-extrabold md:text-xl">
          {PROGRAM_WORDS.steps}
        </h2>
        {mine && <KnowAlready left={leftOf(steps)} stageCuid={stage.cuid} follow={mine} />}
        {stage.text && (
          <p dir="auto" className="col-span-2 wrap-break-word whitespace-pre-line">
            {stage.text}
          </p>
        )}
        {didNothing && <p className="col-span-2 text-muted">{PROGRAM_WORDS.pressTheNumber}</p>}
      </div>
      <StepList items={items(true)} optionalItems={items(false)} aria-labelledby={id} />
      {mine && (
        <EndLine
          ended={mine.ended}
          community={community}
          outcome={program.outcome}
          wayIn={firstWayIn(program)}
          waitsForAnEvent={nextEventOf(program) !== null}
        />
      )}
    </section>
  );
}

const isInWindow = (element: Element | null): boolean => {
  const place = element?.getBoundingClientRect();
  return place !== undefined && place.top >= 0 && place.top + LINE_HEIGHT <= window.innerHeight;
};

/**
 * What to do with the circle of a step that waits for the person: they opened its web address, or its event is over
 */
const hintOf = (step: ProgramStep, opened: string | null): string | undefined =>
  opened === step.cuid
    ? PROGRAM_WORDS.pressThisNumber
    : step.can_open && eventState(step) === 'over'
      ? PROGRAM_WORDS.wereYouThere
      : undefined;

/**
 * The height of the first line, which says the end
 */
const LINE_HEIGHT = 32;

/**
 * What the last mark in this list ended. The window says it one time: the action at the top when the person sees it, else one
 * line at the place of the last row, else a message too. A screen reader always gets the line. The page never scrolls by
 * itself, and the focus stays on the number that they pressed
 */
export function EndLine({
  ended,
  community,
  outcome,
  wayIn,
  waitsForAnEvent,
}: {
  ended: ProgramFollow['ended'];
  community: Pick<Community, 'slug'>;
  outcome: string | null;
  wayIn: LockedSpace | null;
  waitsForAnEvent: boolean;
}) {
  const { showToast } = useAppData();
  const line = useRef<HTMLParagraphElement>(null);
  const words =
    ended === null
      ? null
      : ended === 'program'
        ? PROGRAM_WORDS.completed
        : waitsForAnEvent
          ? PROGRAM_WORDS.nothingNow
          : PROGRAM_WORDS.nothingOpen;
  const [isSaidAbove, setSaidAbove] = useState(false);
  // Before the browser paints: the line never shows for a moment
  useLayoutEffect(() => {
    const place = line.current;
    if (words === null || !place) {
      return;
    }
    const isAbove = isInWindow(place.ownerDocument.querySelector('[data-program-action]'));
    setSaidAbove(isAbove);
    if (!isAbove && !isInWindow(place)) {
      showToast({ severity: 'success', summary: words });
    }
  }, [words, showToast]);
  const link = isSaidAbove
    ? null
    : ended === 'program'
      ? { href: route(PROGRAMS_URL, { communitySlug: community.slug }), text: PROGRAM_WORDS.otherPrograms }
      : ended === 'open' && wayIn !== null
        ? { href: lockedSpaceHref(community, wayIn), text: PROGRAM_WORDS.wayIn }
        : null;
  return (
    <div className="flex flex-col px-4">
      {/* There before its words: a screen reader speaks only what comes into a region that it knows */}
      <p ref={line} role="status" className={isSaidAbove ? 'sr-only' : 'flex items-start gap-3 py-2 empty:hidden'}>
        {words !== null && (
          <>
            <FaCircleCheck aria-hidden="true" className="size-7 shrink-0 text-success" />
            <span className="min-w-0 pt-0.5 wrap-break-word">
              <span className="font-bold">{words}</span>
              {ended === 'program' && outcome && (
                <>
                  {' '}
                  {PROGRAM_WORDS.outcomeReached} <span dir="auto">{outcome}</span>
                </>
              )}
            </span>
          </>
        )}
      </p>
      {link && (
        <Link
          href={link.href}
          className="ml-10 flex min-h-11 items-center self-start rounded text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary md:min-h-8"
        >
          {link.text}
        </Link>
      )}
    </div>
  );
}
