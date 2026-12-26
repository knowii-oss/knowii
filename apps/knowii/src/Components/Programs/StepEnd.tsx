import type { MouseEvent, ReactNode } from 'react';
import { useRef } from 'react';
import { Link } from '@inertiajs/react';
import type { Community, NavigationSpaceGroup, Program, ProgramStage, ProgramStep } from '@knowii/common';
import { COMMUNITY_ABOUT_URL, PROGRAMS_URL } from '@knowii/common';
import {
  FaArrowLeft,
  FaArrowRight,
  FaArrowUpRightFromSquare,
  FaCheck,
  FaCircleCheck,
  FaLock,
  FaTriangleExclamation,
} from 'react-icons/fa6';
import { Button, buttonClasses, cn, LinkButton, Spinner, useAccountTimeZone } from '@/Components/ui';
import { NextEvent } from './NextEvent';
import type { WayOn as WayOnSteps } from './program-steps';
import {
  aboutOf,
  canMark,
  endOf,
  endOfStage,
  eventState,
  lockedSpaceHref,
  numberOf as numberIn,
  requiredLeft,
  stepHref,
  stepNumber,
  stepPlace,
  wayOn,
  wayOut,
} from './program-steps';
import { dayText, hourText, PROGRAM_WORDS } from './program-words';
import { ResultMark } from './ResultMark';
import type { ProgramBeside } from './use-program-beside';
import type { ProgramFollow } from './use-program-progress';
import type { StepWay } from './use-step-way';
import { useStepWay } from './use-step-way';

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

export const quietLink =
  'touch-target gap-2 rounded text-muted underline-offset-2 hover:text-primary hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';

const OutsideWords = () => <span className="sr-only">(opens in a new tab)</span>;

/**
 * The end of the page of a step (#1866, design 6.3): one large button to the next step, which also marks this one as done. Then
 * what it goes past, the mark alone and the step before. After a web address opened from here, it is the end of that step
 * (`useStepWay`).
 *
 * When the last step that is left is done here, this page shows the end of the program, wherever the step is in the path. Until
 * a quiz is passed, its button is the main one, and "Next:" is quiet and marks nothing.
 *
 * An event has a mark of its own, from its start on (#1865): "Next" says nothing about it. The marks: `useMarks`.
 */
export function StepEnd({ community, spaceGroups, beside, quiz = null }: StepEndProps) {
  const { program, step, follow } = beside;
  const box = useRef<HTMLElement>(null);
  const stepWay = useStepWay(beside, box);
  const { here, opened, isAtTheEnd, isEndHere, isDone, refusals, wanted, ask } = stepWay;
  const { previous } = wayOut(program, step);
  // The person says that they were there: "Next" does not (#1865)
  const byHand = here === step && step.type === 'event';
  // At the end, and after a refusal, a button above does it
  const hasMark = !(isEndHere && here === step) && !refusals.includes(step) && !(byHand && !isDone(step));
  const saysDone = hasMark && isDone(step);

  return (
    <section ref={box} aria-label={PROGRAM_WORDS.goOn} className="@container mt-4 flex flex-col gap-4 border-t border-border pt-6">
      {/* There before its words: a screen reader speaks only what comes into a region that it knows */}
      <div role="status" className="flex flex-col gap-1 empty:sr-only">
        {opened && <OpenedWords program={program} step={opened} isDone={isDone(opened)} />}
      </div>
      <div role="status" className="empty:sr-only">
        {isAtTheEnd && !isEndHere && <EndWords community={community} program={program} />}
      </div>
      <WayOn community={community} spaceGroups={spaceGroups} program={program} step={step} follow={follow} stepWay={stepWay} quiz={quiz} />

      <div className="flex flex-wrap items-center gap-y-1">
        {/* One button that keeps its place and its focus when the step changes state */}
        <div className={cn('flex items-center', hasMark && 'mr-6')}>
          <p role="status" className={cn(saysDone && 'mr-2 flex items-center gap-2 font-bold')}>
            {saysDone && (
              <>
                <FaCircleCheck aria-hidden="true" className="shrink-0 text-success" />
                {PROGRAM_WORDS.isDone(nameOf(program, step))}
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
              onClick={(event) => event.detail <= 1 && ask(step.cuid, !isDone(step))}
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

const nameOf = (program: Program, step: ProgramStep) => PROGRAM_WORDS.thisStep(numberIn(program, step));

/**
 * The web address that is open in another tab: its place, its title, and what to do after it. For a region that is there before
 * these words
 */
export const OpenedWords = ({ program, step, isDone }: { program: Program; step: ProgramStep; isDone: boolean }) => (
  <>
    <p className="text-sm text-muted">{PROGRAM_WORDS.inOtherTab(stepPlace(program, step))}</p>
    <p dir="auto" className="text-lg leading-snug font-bold wrap-break-word">
      {step.title}
    </p>
    {!isDone && <p>{PROGRAM_WORDS.goOnFromHere}</p>}
  </>
);

/**
 * The way on from the step that the end is about: the one large button, or the mark of the last step and the end of the program.
 * Then what the server refused, and the closed steps that the way goes past
 */
export function WayOn({
  community,
  spaceGroups,
  program,
  step,
  follow,
  stepWay: { here, opened, way, isAtTheEnd, isEndHere, isFinished, isOnlyLeft, isDone, refusals, wanted, goingOn, goOn, ask, openOutside },
  quiz = null,
  stageClassName = '',
}: Pick<StepEndProps, 'community' | 'spaceGroups' | 'quiz'> &
  Pick<ProgramBeside, 'program' | 'step' | 'follow'> & { stepWay: StepWay; stageClassName?: string }) {
  const zone = useAccountTimeZone();
  const { next, passed, left, goesOn } = way;
  const isBack = next === null;
  // Also after a mark by hand: the quiz stays the first thing to do in this lesson
  const quizWords = quiz !== null && opened === null ? PROGRAM_WORDS.quiz[quiz] : null;
  const byHand = opened === null && step.type === 'event';
  const waitsForHand = byHand && !isDone(step) && canMark(step) && eventState(step) !== 'over';
  const marksHere = quizWords === null && !byHand && !isDone(here) && !refusals.includes(here);
  const goLabel = isBack ? PROGRAM_WORDS.goBack : PROGRAM_WORDS.nextLabel;
  // The way never leads to this page, but a web address of the same stage does not end the stage while this page is still to do
  const stageEnd = endOfStage(program, here, isFinished || isOnlyLeft(here) ? null : wayOut(program, here).goesOn);

  return (
    <>
      {/* Not for a web address before this page: this page is still to do */}
      {isEndHere && !(opened && wayOn(program, opened).next?.cuid === step.cuid) && (
        <p className="font-bold">{lastWords(program, { next, passed })}</p>
      )}
      {/* At the end, its button waits for the answer: it is the only control of the mark */}
      {byHand && (!isDone(step) || isEndHere) && (
        <HandMark step={step} isSaving={isDone(step)} isRefused={refusals.includes(step)} onMark={() => ask(step.cuid, true)} />
      )}
      {stageEnd && <StageEnd {...stageEnd} follow={follow} className={stageClassName} />}
      {isAtTheEnd ? (
        isEndHere ? (
          <>
            {quizWords !== null && <p>{quizWords}</p>}
            {!refusals.includes(here) && !byHand && (
              <Button
                size="lg"
                variant={quizWords === null ? 'primary' : 'secondary'}
                data-step-control=""
                className="w-full @md:w-auto @md:self-start"
                loading={isDone(here)}
                leftIcon={<FaCheck aria-hidden="true" />}
                onClick={() => ask(here.cuid, true)}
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
              <span className="font-bold">{lastWords(program, { next, passed })}</span> {PROGRAM_WORDS.stepsLeft(left.length)}
            </p>
          )}
          {goesOn && (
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
              title={goesOn.title}
              about={aboutOf(goesOn, { zone })}
              isOutside={goesOn.type === 'link'}
              quiet={waitsForHand || quizWords !== null}
              href={stepHref(community, goesOn, program) ?? ''}
              space={spaceNameOf(spaceGroups, goesOn, step)}
              waits={goingOn !== null}
              onPress={(event, href) => goOn(event, href, marksHere ? here.cuid : null)}
              onOpenOutside={() => {
                // The mark runs beside the tab that opens
                if (marksHere) {
                  ask(here.cuid, true);
                }
                openOutside(goesOn);
              }}
            />
          )}
        </>
      )}
      {isAtTheEnd && next && (
        <QuietNext title={next.title} isOutside={next.type === 'link'} href={stepHref(community, next, program) ?? ''} />
      )}
      {opened && (
        <a href={stepHref(community, opened)} target="_blank" rel="noopener noreferrer" className={cn(quietLink, 'self-start')}>
          <FaArrowUpRightFromSquare aria-hidden="true" className="size-3" />
          <span>
            {PROGRAM_WORDS.openItAgain} <OutsideWords />
          </span>
        </a>
      )}

      {refusals.map((one) => (
        <div key={one.cuid} className="flex flex-wrap items-center gap-x-4 gap-y-2">
          <p className="flex items-center gap-2">
            <FaTriangleExclamation aria-hidden="true" className="shrink-0 text-warning" />
            {one.done ? PROGRAM_WORDS.stillMarked(nameOf(program, one)) : PROGRAM_WORDS.notMarked(nameOf(program, one))}
          </p>
          <Button
            variant="secondary"
            data-step-control=""
            className="max-md:h-11"
            loading={one.cuid in wanted}
            onClick={() => ask(one.cuid, !one.done)}
          >
            {PROGRAM_WORDS.tryAgain}
          </Button>
        </div>
      ))}
      {!(isAtTheEnd && !isEndHere) && <Passed community={community} program={program} steps={passed} />}
    </>
  );
}

/**
 * The end of a stage (#1865, design 6.3): its result, in the words of the managers, and the word of the person about it. The way
 * on is below and waits for nothing here
 */
export function StageEnd({
  stage,
  number,
  follow,
  className = '',
}: {
  stage: ProgramStage;
  number: number;
  follow: ProgramFollow;
  className?: string;
}) {
  return (
    <section
      aria-label={PROGRAM_WORDS.endOfStage(number)}
      className={cn('flex flex-col gap-3 rounded-xl border border-border bg-surface px-4 pt-4 pb-2 @md:max-w-xl', className)}
    >
      <div className="flex min-w-0 flex-col gap-1 wrap-break-word">
        <p className="text-sm text-muted">
          {PROGRAM_WORDS.endOfStage(number)}: <span dir="auto">{stage.title}</span>
        </p>
        <p className="text-lg leading-snug font-bold" dir="auto">
          {stage.result}
        </p>
      </div>
      <ResultMark stage={stage} follow={follow} />
    </section>
  );
}

export const onlyLeftWords = (program: Program): string => PROGRAM_WORDS.onlyStepLeft(requiredLeft(program).some((step) => !step.can_open));

/**
 * What the end says before the last mark: only this step is left, or this is the last one of the path
 */
export const lastWords = (program: Program, { next, passed }: Pick<WayOnSteps, 'next' | 'passed'>): string =>
  next !== null ? onlyLeftWords(program) : passed.length > 0 ? PROGRAM_WORDS.lastOpenStep : PROGRAM_WORDS.lastStep;

/**
 * The name of the space of a step, when the person changes space to get there
 */
export function spaceNameOf(groups: readonly NavigationSpaceGroup[], step: ProgramStep, from: ProgramStep): string | null {
  const cuid = spaceOf(step);
  // A space and a course have their own name as the title, unless the managers wrote another one
  if (cuid === null || cuid === spaceOf(from)) {
    return null;
  }
  const name = groups.flatMap((group) => group.spaces ?? []).find((space) => space.cuid === cuid)?.name ?? null;
  return name === step.title ? null : name;
}

const spaceOf = ({ target }: ProgramStep): string | null =>
  !target || target.type === 'link' ? null : 'space' in target ? (target.space.cuid ?? null) : target.cuid;

/**
 * The mark of an event (#1865, design 4.1): the person says it, from its start on
 */
function HandMark({ step, isSaving, isRefused, onMark }: { step: ProgramStep; isSaving: boolean; isRefused: boolean; onMark: () => void }) {
  const zone = useAccountTimeZone();
  const state = eventState(step);
  const words =
    !step.event || state === null
      ? null
      : {
          cancelled: PROGRAM_WORDS.eventCancelled,
          'to come': PROGRAM_WORDS.markFrom(dayText(step.event.starts_at, zone), hourText(step.event.starts_at, zone)),
          now: PROGRAM_WORDS.markEventNow,
          replay: PROGRAM_WORDS.markEvent,
          over: PROGRAM_WORDS.markEventOver,
        }[state];
  return (
    <div className="flex flex-col items-start gap-3">
      {words && <p>{words}</p>}
      {canMark(step) && !isRefused && (
        <Button
          size="lg"
          variant={state === 'over' ? 'secondary' : 'primary'}
          data-step-control=""
          className="w-full @md:w-auto"
          loading={isSaving}
          leftIcon={<FaCheck aria-hidden="true" />}
          onClick={onMark}
        >
          {PROGRAM_WORDS.markAsDone}
        </Button>
      )}
    </div>
  );
}

/**
 * The way on beside the end of the program: to a step that the person did already. It marks nothing
 */
export function QuietNext({ title, isOutside, href }: { title: string | null; isOutside: boolean; href: string }) {
  const words = (
    <span className="min-w-0 wrap-break-word">
      {PROGRAM_WORDS.nextLabel} <span dir="auto">{title}</span>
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
export function NextButton({
  label,
  title,
  about,
  isOutside,
  quiet = false,
  href,
  space,
  waits,
  onPress,
  onOpenOutside,
}: {
  label: string;
  title: string | null;
  about: string;
  isOutside: boolean;
  /**
   * Another button of the page is the main one
   */
  quiet?: boolean;
  href: string;
  space: string | null;
  waits: boolean;
  onPress: (event: MouseEvent, href: string) => void;
  /**
   * For a web address: it opens in another tab, from the link itself
   */
  onOpenOutside?: () => void;
}) {
  const className = cn(
    buttonClasses(quiet ? { variant: 'secondary' } : {}),
    'h-auto min-h-16 w-full justify-between gap-4 rounded-xl px-5 py-3 text-left whitespace-normal @md:w-auto @md:max-w-xl @md:min-w-96 @md:self-start',
  );
  const words = (end: ReactNode) => (
    <>
      <span className="flex min-w-0 flex-col leading-snug">
        <span className="text-sm">{label}</span>{' '}
        <span dir="auto" className="text-lg leading-snug wrap-break-word">
          {title}
        </span>{' '}
        <span className="text-sm font-normal wrap-break-word">
          {about}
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
        onAuxClick={(event) => event.button === 1 && onOpenOutside?.()}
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
export function Passed({ community, program, steps }: { community: StepEndProps['community']; program: Program; steps: ProgramStep[] }) {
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
 * Nothing is left to do: the program is complete, or everything that is open for the person is done
 */
export function EndWords({ community, program }: { community: StepEndProps['community']; program: Program }) {
  const all = requiredLeft(program);
  const closed = all.filter((step) => !step.can_open);
  // Only an event to come is left: its day is what the person must know (#1865)
  const waits = endOf(program) === 'nothingNow';
  return (
    // The result of a quiz leads here (`EndLink`)
    <div
      data-program-end=""
      tabIndex={-1}
      className="flex scroll-mt-24 items-start gap-3 rounded focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-primary"
    >
      <FaCircleCheck aria-hidden="true" className="size-7 shrink-0 text-success" />
      <div className="flex min-w-0 flex-col gap-1 pt-0.5">
        <p className="text-lg leading-tight font-bold">{PROGRAM_WORDS[endOf(program)]}</p>
        {waits && <NextEvent community={community} program={program} />}
        {closed.length > 0 ? (
          <p className="text-muted">
            {PROGRAM_WORDS.stepsDone(program.progress?.done ?? 0, program.counts.steps)}.{' '}
            {PROGRAM_WORDS.notOpenYet(closed.map((step) => stepNumber(program, step)))}
          </p>
        ) : (
          all.length === 0 &&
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

/**
 * The end of the program in one line, for a place of the page from where the person does not see it: the result of a quiz. Not in
 * a live region: the end itself is in one, so a screen reader says it one time
 */
export function EndLink({ program }: { program: Program }) {
  return (
    <p>
      <span className="font-bold">{PROGRAM_WORDS[endOf(program)]}</span>{' '}
      <button
        type="button"
        className="touch-target cursor-pointer rounded text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
        onClick={() => document.querySelector<HTMLElement>('[data-program-end]')?.focus()}
      >
        {PROGRAM_WORDS.toTheEnd}
      </button>
    </p>
  );
}

export function EndAction({ community, program }: { community: StepEndProps['community']; program: Program }) {
  const closed = requiredLeft(program).filter((step) => !step.can_open);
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
