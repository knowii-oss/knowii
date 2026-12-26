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
import { isComplete, lockedSpaceHref, openLeft, pathOf, stepHost, stepHref, stepNumber, stepPlace, wayOn } from './program-steps';
import { PROGRAM_WORDS } from './program-words';
import type { ProgramBeside } from './use-program-beside';

export interface StepEndProps {
  community: Pick<Community, 'slug'>;
  /**
   * The spaces of the navigation: the name of the space that comes next
   */
  spaceGroups: readonly NavigationSpaceGroup[];
  beside: ProgramBeside;
  /**
   * What the person still has to do in the quiz of this lesson. Null: nothing, or there is no quiz
   */
  quiz?: keyof typeof PROGRAM_WORDS.quiz | null;
}

/**
 * By the cuid of a step: done, or not done
 */
type Wishes = Readonly<Record<string, boolean>>;

const without = (all: Wishes, cuid: string): Wishes => Object.fromEntries(Object.entries(all).filter(([other]) => other !== cuid));

const quietLink =
  'touch-target gap-2 rounded text-muted underline-offset-2 hover:text-primary hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';

const OutsideWords = () => <span className="sr-only">(opens in a new tab)</span>;

/**
 * The programs with a step left on the page that is open. Such a page reads its program again after a change that began on another
 * page, so it shows the end by itself
 */
const openWithToDo = new Set<string>();

/**
 * The end of the page of a step (#1866, design 6.3): one large button to the next step, which also marks this one as done. Then
 * what it goes past, the mark alone and the step before.
 *
 * A step to a web address has no page here. Its page opens in another tab, from this end, and this end then becomes the one of
 * that step. To open it marks nothing.
 *
 * When the last step that is left is done here, this page shows the end of the program, wherever the step is in the path. Until
 * a quiz is passed, its button is the main one, and "Next:" is quiet and marks nothing.
 *
 * One mark at a time: a press that comes while one runs waits for its answer. For each step the last wish of the person wins,
 * and the page goes on only when nothing was refused.
 */
export function StepEnd({ community, spaceGroups, beside: { program, step, follow }, quiz = null }: StepEndProps) {
  const { showToast } = useAppData();
  const [openedCuid, setOpenedCuid] = useState<string | null>(null);
  // What the person asked for a step, until the answer: the page shows it at once
  const [wanted, setWanted] = useState<Wishes>({});
  // What the server refused. The way on is open without the mark
  const [refused, setRefused] = useState<Wishes>({});
  // The page goes on after the marks that run. The words of the button stay
  const [goingOn, setGoingOn] = useState<{ marks: boolean } | null>(null);
  const waiting = useRef(new Map<string, { step: ProgramStep; done: boolean }>());
  const isRunning = useRef(false);
  const goal = useRef<string | null>(null);
  // The visit of the next page, while it loads
  const leaving = useRef<{ cancel: () => void } | null>(null);
  // The program of the last answer, for the wishes that come between two renders
  const stored = useRef(program);
  useEffect(() => {
    stored.current = program;
  }, [program]);
  const mounted = useRef(true);
  const box = useRef<HTMLElement>(null);
  const focusAfterRender = useFocusAfterRender();
  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);

  // The way on from a step, or back to the first one that is left. Never to this same page
  const wayFrom = (one: ProgramStep) => {
    const way = wayOn(program, one);
    return { ...way, goesOn: way.next ?? way.left.find((other) => other.cuid !== step.cuid) ?? null };
  };
  const path = pathOf(program);
  const opened = path.find((other) => other.cuid === openedCuid);
  const toDo = openLeft(program);
  const isOnlyLeft = (one: ProgramStep) => toDo.length === 1 && toDo[0]?.cuid === one.cuid;
  // Not on each page that the person reads again after the end: only where a step was left before
  const [hadToDo, setHadToDo] = useState(toDo.length > 0);
  if (toDo.length > 0 && !hadToDo) {
    setHadToDo(true);
  }
  const isFinished = hadToDo && toDo.length === 0;
  const hasToDo = toDo.length > 0;
  useEffect(() => {
    if (!hasToDo) {
      return undefined;
    }
    openWithToDo.add(program.cuid);
    return () => {
      openWithToDo.delete(program.cuid);
    };
  }, [hasToDo, program.cuid]);
  // After the web address, this step can be the only one that is left
  const here = opened === undefined || (opened.done && !step.done && (wayFrom(opened).goesOn === null || isOnlyLeft(step))) ? step : opened;
  const { next, passed, left, goesOn } = wayFrom(here);
  const { previous } = wayOn(program, step);
  const isBack = next === null;
  const isDone = (one: ProgramStep) => wanted[one.cuid] ?? one.done;
  const numberOf = (one: ProgramStep) => PROGRAM_WORDS.thisStep(one.required ? stepNumber(program, one) : null);
  // Not when the step got there in another way
  const refusals = path.filter(({ cuid, done }) => cuid in refused && refused[cuid] !== done);
  // Also after a mark by hand: the quiz stays the first thing to do in this lesson
  const quizWords = quiz !== null && here === step ? PROGRAM_WORDS.quiz[quiz] : null;
  const marksHere = quizWords === null && !isDone(here) && !refusals.includes(here);

  // The control that had the focus went away with its state: the next one of this place takes it
  const keepFocus = (selector = '[data-next-step], [data-step-control]') =>
    focusAfterRender(() => (document.activeElement === document.body ? box.current?.querySelector<HTMLElement>(selector) : null));

  const run = async () => {
    if (isRunning.current) {
      return;
    }
    isRunning.current = true;
    for (let [wish] = waiting.current.values(); wish !== undefined; [wish] = waiting.current.values()) {
      const { step: one, done } = wish;
      waiting.current.delete(one.cuid);
      const before = stored.current;
      const isStored = pathOf(before).some((other) => other.cuid === one.cuid && other.done === done);
      const after = isStored ? before : await follow.mark(one, done);
      stored.current = after ?? before;
      // A newer wish for this step takes the place of this answer
      if (!waiting.current.has(one.cuid)) {
        if (after === null) {
          goal.current = null;
        }
        if (mounted.current) {
          setWanted((all) => without(all, one.cuid));
          setRefused((all) => (after === null ? { ...all, [one.cuid]: done } : without(all, one.cuid)));
          keepFocus(after === null ? '[data-step-control]' : undefined);
        }
      }
      if (after !== null && openLeft(after).length === 0 && openLeft(before).length > 0) {
        // The page shows the end, or the step of this program that the person opened meanwhile. Else a message says it
        goal.current = null;
        if (!mounted.current && !openWithToDo.has(program.cuid)) {
          showToast({ severity: 'success', summary: isComplete(after) ? PROGRAM_WORDS.completed : PROGRAM_WORDS.nothingOpen });
        }
      }
    }
    isRunning.current = false;
    const href = goal.current;
    goal.current = null;
    // The person can go somewhere else before the answer
    if (!mounted.current) {
      return;
    }
    if (href === null) {
      setGoingOn(null);
    } else {
      router.visit(href, {
        onCancelToken: (token) => {
          leaving.current = token;
        },
        onFinish: () => {
          leaving.current = null;
          if (mounted.current) {
            setGoingOn(null);
          }
        },
      });
    }
  };
  const ask = (one: ProgramStep, done: boolean) => {
    if (!done) {
      // The person stays with this step
      goal.current = null;
      leaving.current?.cancel();
      setGoingOn(null);
      setOpenedCuid(null);
    }
    waiting.current.set(one.cuid, { step: one, done });
    setWanted((all) => ({ ...all, [one.cuid]: done }));
    void run();
  };

  const goOn = (event: MouseEvent, href: string) => {
    if (goingOn) {
      event.preventDefault();
      return;
    }
    if (!marksHere && !isRunning.current) {
      return;
    }
    // With a key or the middle button, the next step opens in another tab, and this page stays
    if (!(event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0)) {
      event.preventDefault();
      goal.current = href;
      setGoingOn({ marks: marksHere });
    }
    if (marksHere) {
      ask(here, true);
    }
  };
  // The link itself opens the tab, so no browser stops it. The mark runs beside it
  const openOutside = (one: ProgramStep) => {
    if (marksHere) {
      ask(here, true);
    }
    setOpenedCuid(one.cuid);
    keepFocus();
  };

  const goLabel = isBack ? PROGRAM_WORDS.goBack : PROGRAM_WORDS.nextLabel;
  const nextButton = goesOn && (
    <NextButton
      label={
        (goingOn?.marks ?? marksHere)
          ? isBack
            ? PROGRAM_WORDS.doneBack
            : PROGRAM_WORDS.doneNext
          : quizWords === null
            ? goLabel
            : `${quizWords} ${goLabel}`
      }
      quiet={quizWords !== null}
      step={goesOn}
      href={stepHref(community, goesOn, program) ?? ''}
      space={spaceNameOf(spaceGroups, goesOn, step)}
      waits={goingOn !== null}
      onPress={goOn}
      onOpenOutside={() => openOutside(goesOn)}
    />
  );
  const isAtTheEnd = goesOn === null || isFinished || isOnlyLeft(here);
  // Until the answer: the end says only what is stored. An optional step does not keep the program from its end
  const isEndHere = isAtTheEnd && !isFinished && !here.done && !(here === step && requiredLeft(program).length === 0);
  // At the end, and after a refusal, a button above does it
  const hasMark = !(isEndHere && here === step) && !refusals.includes(step);
  const saysDone = hasMark && isDone(step);

  return (
    <section ref={box} aria-label={PROGRAM_WORDS.goOn} className="@container mt-4 flex flex-col gap-4 border-t border-border pt-6">
      {/* There before its words: a screen reader speaks only what comes into a region that it knows */}
      <div role="status" className="flex flex-col gap-1 empty:sr-only">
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
      <div role="status" className="empty:sr-only">
        {isAtTheEnd && !isEndHere && <EndWords program={program} />}
      </div>
      {isAtTheEnd ? (
        isEndHere ? (
          <>
            <p className="font-bold">
              {!isBack
                ? PROGRAM_WORDS.onlyStepLeft(requiredLeft(program).length > 1)
                : passed.length > 0
                  ? PROGRAM_WORDS.lastOpenStep
                  : PROGRAM_WORDS.lastStep}
            </p>
            {quizWords !== null && <p>{quizWords}</p>}
            {!refusals.includes(here) && (
              <Button
                size="lg"
                variant={quizWords === null ? 'primary' : 'secondary'}
                data-step-control=""
                className="w-full @md:w-auto @md:self-start"
                loading={isDone(here)}
                leftIcon={<FaCheck aria-hidden="true" />}
                onClick={() => ask(here, true)}
              >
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
      {isAtTheEnd && next && <QuietNext step={next} href={stepHref(community, next, program) ?? ''} />}
      {here !== step && (
        <a href={stepHref(community, here)} target="_blank" rel="noopener noreferrer" className={cn(quietLink, 'self-start')}>
          <FaArrowUpRightFromSquare aria-hidden="true" className="size-3" />
          <span>
            {PROGRAM_WORDS.openAgain} <OutsideWords />
          </span>
        </a>
      )}

      {refusals.map((one) => (
        <div key={one.cuid} className="flex flex-wrap items-center gap-x-4 gap-y-2">
          <p className="flex items-center gap-2">
            <FaTriangleExclamation aria-hidden="true" className="shrink-0 text-warning" />
            {one.done ? PROGRAM_WORDS.stillMarked(numberOf(one)) : PROGRAM_WORDS.notMarked(numberOf(one))}
          </p>
          <Button
            variant="secondary"
            data-step-control=""
            className="max-md:h-11"
            loading={one.cuid in wanted}
            onClick={() => ask(one, !one.done)}
          >
            {PROGRAM_WORDS.tryAgain}
          </Button>
        </div>
      ))}
      {!(isAtTheEnd && !isEndHere) && <Passed community={community} program={program} steps={passed} />}

      <div className="flex flex-wrap items-center gap-y-1">
        {/* One button that keeps its place and its focus when the step changes state */}
        <div className={cn('flex items-center', hasMark && 'mr-6')}>
          <p role="status" className={cn(saysDone && 'mr-2 flex items-center gap-2 font-bold')}>
            {saysDone && (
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
              aria-busy={step.cuid in wanted || undefined}
              // The second click of a double click is not an undo
              onClick={(event) => event.detail <= 1 && ask(step, !isDone(step))}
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
 * The way on beside the end of the program: to a step that the person did already. It marks nothing
 */
function QuietNext({ step, href }: { step: ProgramStep; href: string }) {
  const isOutside = step.type === 'link';
  const words = (
    <span className="min-w-0 wrap-break-word">
      {PROGRAM_WORDS.nextLabel} <span dir="auto">{step.title}</span>
      {isOutside && (
        <>
          {' '}
          <OutsideWords />
        </>
      )}
    </span>
  );
  const className = cn(quietLink, 'max-w-full self-start');
  return isOutside ? (
    <a href={href} target="_blank" rel="noopener noreferrer" className={className}>
      {words}
      <FaArrowUpRightFromSquare aria-hidden="true" className="size-3 shrink-0" />
    </a>
  ) : (
    <Link href={href} rel="next" className={className}>
      {words}
      <FaArrowRight aria-hidden="true" className="size-3 shrink-0" />
    </Link>
  );
}

/**
 * The one large action: what it does to this step, where it goes, how long that takes and in which other space
 */
function NextButton({
  label,
  step,
  quiet = false,
  href,
  space,
  waits,
  onPress,
  onOpenOutside,
}: {
  label: string;
  step: ProgramStep;
  /**
   * Another button of the page is the main one
   */
  quiet?: boolean;
  href: string;
  space: string | null;
  waits: boolean;
  onPress: (event: MouseEvent, href: string) => void;
  onOpenOutside: () => void;
}) {
  const isOutside = step.type === 'link';
  const className = cn(
    buttonClasses(quiet ? { variant: 'secondary' } : {}),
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

/**
 * The required steps that are not done. At the end of the path, they are the closed ones
 */
const requiredLeft = (program: Program): ProgramStep[] => pathOf(program).filter((step) => step.required && !step.done);

/**
 * Nothing is left to do: the program is complete, or everything that is open for the person is done
 */
function EndWords({ program }: { program: Program }) {
  const closed = requiredLeft(program);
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
  const closed = requiredLeft(program);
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
