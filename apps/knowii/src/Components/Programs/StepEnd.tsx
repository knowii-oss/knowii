import type { MouseEvent, ReactNode } from 'react';
import { useEffect, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import type { Community, NavigationSpaceGroup, Program, ProgramStep } from '@knowii/common';
import { COMMUNITY_ABOUT_URL, PROGRAMS_URL, useAppData } from '@knowii/common';
import {
  FaArrowLeft,
  FaArrowRight,
  FaArrowUpRightFromSquare,
  FaCheck,
  FaCircleCheck,
  FaLock,
  FaTriangleExclamation,
} from 'react-icons/fa6';
import { Button, buttonClasses, cn, LinkButton, Spinner, useFocusAfterRender } from '@/Components/ui';
import { lockedSpaceHref, shownSteps, stepHost, stepHref, stepNumber, stepPlace, wayOn } from './program-steps';
import { PROGRAM_WORDS } from './program-words';
import type { ProgramBeside } from './use-program-beside';

export interface StepEndProps {
  community: Pick<Community, 'slug'>;
  /**
   * The spaces of the navigation: the name of the space that comes next
   */
  spaceGroups: readonly NavigationSpaceGroup[];
  beside: ProgramBeside;
}

const isComplete = (program: Program): boolean => Boolean(program.progress?.completed_at);

const quietLink =
  'touch-target gap-2 rounded text-muted underline-offset-2 hover:text-primary hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';

const OutsideWords = () => <span className="sr-only">(opens in a new tab)</span>;

/**
 * The end of the page of a step (#1866, design 6.3): one large button to the next step, which also marks this one as done. Then
 * what it goes past, the mark alone and the step before.
 *
 * A step to a web address has no page here. Its page opens in another tab, from this end, and this end then becomes the one of
 * that step. To open it marks nothing.
 */
export function StepEnd({ community, spaceGroups, beside: { program, step, follow } }: StepEndProps) {
  const { showToast } = useAppData();
  const [openedCuid, setOpenedCuid] = useState<string | null>(null);
  // The steps whose mark did not work: the way on is open without it
  const [unmarked, setUnmarked] = useState<readonly string[]>([]);
  const [goingOn, setGoingOn] = useState(false);
  const mounted = useRef(true);
  const box = useRef<HTMLElement>(null);
  const focusAfterRender = useFocusAfterRender();
  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);

  const path = (program.stages ?? []).flatMap((stage) => shownSteps(stage.steps));
  const here = path.find((other) => other.cuid === openedCuid) ?? step;
  const { next, passed, left } = wayOn(program, here);
  const { previous } = wayOn(program, step);
  const goesOn = next ?? left[0] ?? null;
  const isBack = next === null;
  const isDone = (one: ProgramStep) => follow.pending[one.cuid] ?? one.done;
  const numberOf = (one: ProgramStep) => PROGRAM_WORDS.thisStep(one.required ? stepNumber(program, one) : null);
  const notMarked = path.filter((one) => unmarked.includes(one.cuid) && !one.done);
  const marksHere = !isDone(here) && !unmarked.includes(here.cuid);

  // The control that had the focus went away with its state: the next one of this place takes it
  const keepFocus = (selector = '[data-next-step], [data-step-control]') =>
    focusAfterRender(() => (document.activeElement === document.body ? box.current?.querySelector<HTMLElement>(selector) : null));

  const mark = async (one: ProgramStep, done: boolean): Promise<boolean> => {
    const after = await follow.mark(one, done);
    if (mounted.current) {
      const isRefused = after === null && done;
      setUnmarked((all) => [...all.filter((cuid) => cuid !== one.cuid), ...(isRefused ? [one.cuid] : [])]);
      keepFocus(isRefused ? '[data-step-control]' : undefined);
    }
    // The end of the path says it on the page. Anywhere else, the person did the last step that was left
    if (after !== null && isComplete(after) && !isComplete(program) && wayOn(after, one).next !== null) {
      showToast({ severity: 'success', summary: PROGRAM_WORDS.completed });
    }
    return after !== null;
  };

  const goOn = (event: MouseEvent, href: string) => {
    if (goingOn) {
      event.preventDefault();
      return;
    }
    if (!marksHere) {
      return;
    }
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) {
      // The next step opens in another tab, and this page stays
      void mark(here, true);
      return;
    }
    event.preventDefault();
    setGoingOn(true);
    void mark(here, true).then((isMarked) => {
      // The person can go somewhere else before the answer
      if (!mounted.current) {
        return;
      }
      if (!isMarked) {
        setGoingOn(false);
        return;
      }
      router.visit(href, { onFinish: () => mounted.current && setGoingOn(false) });
    });
  };
  // The link itself opens the tab, so no browser stops it. The mark runs beside it
  const openOutside = (one: ProgramStep) => {
    if (marksHere) {
      void mark(here, true);
    }
    setOpenedCuid(one.cuid);
    keepFocus();
  };

  const nextButton = goesOn && (
    <NextButton
      label={
        // The words stay while the page goes on
        marksHere || goingOn
          ? isBack
            ? PROGRAM_WORDS.doneBack
            : PROGRAM_WORDS.doneNext
          : isBack
            ? PROGRAM_WORDS.goBack
            : PROGRAM_WORDS.nextLabel
      }
      step={goesOn}
      href={stepHref(community, goesOn, program) ?? ''}
      space={spaceNameOf(spaceGroups, goesOn, step)}
      waits={goingOn}
      onPress={goOn}
      onOpenOutside={() => openOutside(goesOn)}
    />
  );
  const isAtTheEnd = goesOn === null;
  const isEndHere = isAtTheEnd && !isDone(here);
  // At the end, and after a mark that did not work, a button above does it
  const hasMark = isDone(step) || !((isEndHere && here === step) || unmarked.includes(step.cuid));

  return (
    <section ref={box} aria-label={PROGRAM_WORDS.goOn} className="@container mt-4 flex flex-col gap-4 border-t border-border pt-6">
      {/* There before its words: a screen reader speaks only what comes into a region that it knows */}
      <div role="status" className="flex flex-col gap-1 empty:hidden">
        {here !== step && (
          <>
            <p className="text-sm text-muted">{PROGRAM_WORDS.inOtherTab(stepPlace(program, here))}</p>
            <p dir="auto" className="text-lg leading-snug font-bold wrap-break-word">
              {here.title}
            </p>
            {!isDone(here) && <p>{PROGRAM_WORDS.goOnFromHere}</p>}
          </>
        )}
      </div>
      <div role="status" className="empty:hidden">
        {isAtTheEnd && !isEndHere && <EndWords program={program} />}
      </div>
      {isAtTheEnd ? (
        isEndHere ? (
          <>
            <p className="font-bold">{passed.length > 0 ? PROGRAM_WORDS.lastOpenStep : PROGRAM_WORDS.lastStep}</p>
            {!unmarked.includes(here.cuid) && (
              <Button size="lg" data-step-control="" className="w-full @md:w-auto @md:self-start" onClick={() => void mark(here, true)}>
                <FaCheck aria-hidden="true" />
                {PROGRAM_WORDS.markAsDone}
              </Button>
            )}
          </>
        ) : (
          <EndAction community={community} program={program} />
        )
      ) : (
        <>
          {isBack && (
            <p>
              <span className="font-bold">{passed.length > 0 ? PROGRAM_WORDS.lastOpenStep : PROGRAM_WORDS.lastStep}</span>{' '}
              {PROGRAM_WORDS.stepsLeft(left.length)}
            </p>
          )}
          {nextButton}
        </>
      )}
      {here !== step && (
        <a href={stepHref(community, here)} target="_blank" rel="noopener noreferrer" className={cn(quietLink, 'self-start')}>
          <FaArrowUpRightFromSquare aria-hidden="true" className="size-3" />
          <span>
            {PROGRAM_WORDS.openAgain} <OutsideWords />
          </span>
        </a>
      )}

      {notMarked.map((one) => (
        <div key={one.cuid} className="flex flex-wrap items-center gap-x-4 gap-y-2">
          <p className="flex items-center gap-2">
            <FaTriangleExclamation aria-hidden="true" className="shrink-0 text-warning" />
            {PROGRAM_WORDS.notMarked(numberOf(one))}
          </p>
          <Button
            variant="secondary"
            data-step-control=""
            className="max-md:h-11"
            loading={follow.pending[one.cuid] === true && !goingOn}
            onClick={() => void mark(one, true)}
          >
            {PROGRAM_WORDS.tryAgain}
          </Button>
        </div>
      ))}
      {!(isAtTheEnd && !isEndHere) && <Passed community={community} program={program} steps={passed} />}

      <div className="flex flex-wrap items-center gap-y-1">
        {/* One button that keeps its place and its focus when the step changes state */}
        <div className={cn('flex items-center', hasMark && 'mr-6')}>
          <p role="status" className={cn(isDone(step) && 'mr-2 flex items-center gap-2 font-bold')}>
            {isDone(step) && (
              <>
                <FaCircleCheck aria-hidden="true" className="shrink-0 text-success" />
                {PROGRAM_WORDS.isDone(numberOf(step))}
              </>
            )}
          </p>
          {hasMark && (
            <Button
              variant={isDone(step) ? 'ghost' : 'secondary'}
              size={isDone(step) ? 'sm' : 'md'}
              data-step-control=""
              className="max-md:h-11"
              aria-busy={step.cuid in follow.pending || undefined}
              onClick={() => void mark(step, !isDone(step))}
            >
              {!isDone(step) && <FaCheck aria-hidden="true" />}
              {isDone(step) ? PROGRAM_WORDS.undo : PROGRAM_WORDS.markAsDone}
            </Button>
          )}
        </div>
        {previous && (
          <Link href={stepHref(community, previous, program) ?? ''} rel="prev" className={cn(quietLink, 'min-w-0 md:min-h-10')}>
            <FaArrowLeft aria-hidden="true" className="size-3 shrink-0" />
            <span className="min-w-0 wrap-break-word">
              {PROGRAM_WORDS.previous}
              <span className="sr-only @md:not-sr-only">
                : <span dir="auto">{previous.title}</span>
              </span>
            </span>
          </Link>
        )}
      </div>
    </section>
  );
}

/**
 * The name of the space of a step, when the person changes space to get there
 */
function spaceNameOf(groups: readonly NavigationSpaceGroup[], step: ProgramStep, from: ProgramStep): string | null {
  if (step.target?.type !== 'page' || (from.target?.type === 'page' && from.target.space.cuid === step.target.space.cuid)) {
    return null;
  }
  const { cuid } = step.target.space;
  return groups.flatMap((group) => group.spaces ?? []).find((space) => space.cuid === cuid)?.name ?? null;
}

/**
 * The one large action: what it does to this step, where it goes, how long that takes and in which other space
 */
function NextButton({
  label,
  step,
  href,
  space,
  waits,
  onPress,
  onOpenOutside,
}: {
  label: string;
  step: ProgramStep;
  href: string;
  space: string | null;
  waits: boolean;
  onPress: (event: MouseEvent, href: string) => void;
  onOpenOutside: () => void;
}) {
  const isOutside = step.type === 'link';
  const className = cn(
    buttonClasses(),
    'h-auto min-h-16 w-full justify-between gap-4 rounded-xl px-5 py-3 text-left whitespace-normal @md:w-auto @md:max-w-xl @md:min-w-96 @md:self-start',
  );
  const words = (end: ReactNode) => (
    <>
      <span className="flex min-w-0 flex-col leading-snug">
        <span className="text-sm">{label}</span>{' '}
        <span dir="auto" className="text-lg leading-snug wrap-break-word">
          {step.title}
        </span>{' '}
        <span className="text-sm font-normal wrap-break-word">
          {PROGRAM_WORDS.aboutStep(step.type, step.minutes, stepHost(step))}
          {space !== null && <>, {PROGRAM_WORDS.inSpace(space)}</>}
          {isOutside && `, ${PROGRAM_WORDS.inNewTab}`}
        </span>
      </span>
      <span className="shrink-0 text-xl">{end}</span>
    </>
  );
  // A press of the middle button is not a click: the browser opens the address in another tab
  if (isOutside) {
    return (
      <a
        href={href}
        target="_blank"
        rel="noopener noreferrer"
        data-next-step=""
        className={className}
        onClick={onOpenOutside}
        onAuxClick={(event) => event.button === 1 && onOpenOutside()}
      >
        {words(<FaArrowUpRightFromSquare aria-hidden="true" className="size-4" />)}
      </a>
    );
  }
  return (
    <Link
      href={href}
      rel="next"
      data-next-step=""
      className={className}
      aria-busy={waits || undefined}
      onClick={(event) => onPress(event, href)}
      onAuxClick={(event) => event.button === 1 && onPress(event, href)}
    >
      {words(waits ? <Spinner size="sm" label="Loading" /> : <FaArrowRight aria-hidden="true" />)}
    </Link>
  );
}

/**
 * The closed steps that the way goes past, by their numbers, and how to get into the first one that says it
 */
function Passed({ community, program, steps }: { community: StepEndProps['community']; program: Program; steps: ProgramStep[] }) {
  if (steps.length === 0) {
    return null;
  }
  const space = steps.find((step) => step.locked_space)?.locked_space;
  return (
    <div className="flex items-start gap-2 text-sm text-muted">
      <FaLock aria-hidden="true" className="mt-1 size-3 shrink-0" />
      <p className="flex min-w-0 flex-wrap items-center gap-x-2">
        <span>{PROGRAM_WORDS.notOpenYet(steps.map((step) => stepNumber(program, step)))}</span>
        {space && (
          <Link
            href={lockedSpaceHref(community, space)}
            className="touch-target rounded text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
          >
            <WayInWords space={space.name} />
          </Link>
        )}
      </p>
    </div>
  );
}

const WayInWords = ({ space }: { space: string }) => (
  <span>
    {PROGRAM_WORDS.wayIn}
    <span className="sr-only">
      : <span dir="auto">{space}</span>
    </span>
  </span>
);

const closedLeft = ({ stages = [] }: Program): ProgramStep[] =>
  stages.flatMap((stage) => shownSteps(stage.steps)).filter((step) => step.required && !step.done);

/**
 * Nothing is left to do: the program is complete, or everything that is open for the person is done
 */
function EndWords({ program }: { program: Program }) {
  const closed = closedLeft(program);
  return (
    <div className="flex items-start gap-3">
      <FaCircleCheck aria-hidden="true" className="size-7 shrink-0 text-success" />
      <div className="flex min-w-0 flex-col gap-1 pt-0.5">
        <p className="text-lg leading-tight font-bold">{closed.length === 0 ? PROGRAM_WORDS.completed : PROGRAM_WORDS.nothingOpen}</p>
        {closed.length > 0 ? (
          <p className="text-muted">
            {PROGRAM_WORDS.stepsDone(program.progress?.done ?? 0, program.counts.steps)}.{' '}
            {PROGRAM_WORDS.notOpenYet(closed.map((step) => stepNumber(program, step)))}
          </p>
        ) : (
          program.outcome && (
            <p className="wrap-break-word">
              {PROGRAM_WORDS.outcomeReached} <span dir="auto">{program.outcome}</span>
            </p>
          )
        )}
      </div>
    </div>
  );
}

function EndAction({ community, program }: { community: StepEndProps['community']; program: Program }) {
  const closed = closedLeft(program);
  const space = closed.find((step) => step.locked_space)?.locked_space;
  const className = 'w-full max-md:h-11 @md:w-auto @md:self-start';
  if (closed.length === 0) {
    return (
      <LinkButton href={route(PROGRAMS_URL, { communitySlug: community.slug })} variant="secondary" className={className}>
        {PROGRAM_WORDS.otherPrograms}
      </LinkButton>
    );
  }
  return (
    <LinkButton
      href={space ? lockedSpaceHref(community, space) : route(COMMUNITY_ABOUT_URL, { communitySlug: community.slug })}
      size="lg"
      className={cn(className, 'max-md:h-12')}
    >
      {space ? <WayInWords space={space.name} /> : PROGRAM_WORDS.askTheTeam}
    </LinkButton>
  );
}
