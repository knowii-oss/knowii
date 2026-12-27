import type { ReactNode } from 'react';
import { Fragment, useEffect, useId, useRef } from 'react';
import { Link, router } from '@inertiajs/react';
import type { ProgramStep } from '@knowii/common';
import { PROGRAM_URL } from '@knowii/common';
import { FaArrowLeft, FaCheck, FaCircleCheck, FaTriangleExclamation } from 'react-icons/fa6';
import { Button, cn, useAccountTimeZone, useFocusAfterRender } from '@/Components/ui';
import { NextButton, quietLink, spaceNameOf } from './NextButton';
import { aboutOf, isFreeText, numberOf, pathOf, stepHref, stepNumber, tryWay } from './program-steps';
import { PROGRAM_WORDS } from './program-words';
import type { StepEndProps } from './StepEnd';
import { startAtTitle } from './use-program-beside';
import { useMarks } from './use-marks';
import { GetAccess, Under } from './WayIn';

const textLink =
  'touch-target rounded text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';

/**
 * How many steps one line of the end names. The page of the program has them all
 */
const MOST_NAMED = 3;

/**
 * The end of a free lesson for a person who tries the program (#1881, free-preview.md, 9.5): the way to the next free step, or the
 * end of that way, with how to get access. It is there one time, and no word says what the access opens: a program opens nothing.
 */
export function TryEnd({ community, spaceGroups, beside, quiz = null }: StepEndProps) {
  const { program, step, follow } = beside;
  const zone = useAccountTimeZone();
  const titleId = useId();
  const laterId = useId();
  const box = useRef<HTMLElement>(null);
  const goesOnAfter = useRef(false);
  const focusAfterRender = useFocusAfterRender();
  // The program of the last answer, for a wish that comes between two renders
  const stored = useRef(program);
  useEffect(() => {
    stored.current = program;
  }, [program]);
  const { next, closed, later, passed, previous, left } = tryWay(program, step);
  const programHref = route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug });
  const name = PROGRAM_WORDS.thisStep(numberOf(program, step));
  const hrefOf = (one: ProgramStep) => stepHref(community, one, program) ?? '';

  const save = async (_step: string, done: boolean) => {
    const before = stored.current;
    const wasDone = pathOf(before).find((other) => other.cuid === step.cuid)?.done ?? step.done;
    const after = wasDone === done ? before : await follow.mark(step, done);
    // The press that goes on can come while the mark runs
    const goesOn = goesOnAfter.current && done;
    goesOnAfter.current = false;
    if (after === null) {
      return false;
    }
    stored.current = after;
    if (goesOn && !pathOf(after).some((other) => other.cuid === next?.cuid && isFreeText(other))) {
      // The next step was closed meanwhile: the page of the program says what is open now
      router.visit(programHref);
      return 'stay';
    }
    return true;
  };
  const { wanted, refused, goingOn, ask, goOn } = useMarks(save, () =>
    focusAfterRender(() =>
      document.activeElement === document.body ? box.current?.querySelector<HTMLElement>('[data-step-control]') : null,
    ),
  );
  const isDone = wanted[step.cuid] ?? step.done;
  const wish = refused[step.cuid];
  const isRefused = wish !== undefined && wish !== step.done;
  const quizWords = quiz === null ? null : PROGRAM_WORDS.quiz[quiz];
  const nextMarks = quizWords === null && !isDone && !isRefused;

  const linksTo = (steps: ProgramStep[]): ReactNode =>
    steps.slice(0, MOST_NAMED).map((one, index, named) => (
      <Fragment key={one.cuid}>
        {index > 0 && (index === named.length - 1 && steps.length <= MOST_NAMED ? ' and ' : ', ')}
        <Link href={hrefOf(one)} className={textLink} onClick={() => startAtTitle(hrefOf(one))}>
          {PROGRAM_WORDS.stepInText(stepNumber(program, one))}
        </Link>
      </Fragment>
    ));
  const openToo =
    passed[0] &&
    PROGRAM_WORDS.openToo(
      passed.map((one) => stepNumber(program, one)),
      passed[0].type,
    );

  const passedLine = openToo && (
    <p className="text-sm text-muted">
      {openToo}{' '}
      <Link href={programHref} className={textLink}>
        {PROGRAM_WORDS.openProgram}
      </Link>
    </p>
  );
  // From a required step, only an optional one can be left: the closed step is then not what the person waits for
  const title =
    closed && later.some((one) => one.required || !step.required)
      ? PROGRAM_WORDS.closedNext(stepNumber(program, closed))
      : later.length > 0
        ? PROGRAM_WORDS.lastRequiredFree
        : PROGRAM_WORDS.lastFree;

  const refusal = isRefused && (
    <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
      <p className="flex items-center gap-2">
        <FaTriangleExclamation aria-hidden="true" className="shrink-0 text-warning" />
        {wish ? PROGRAM_WORDS.notMarked(name) : PROGRAM_WORDS.stillMarked(name)}
      </p>
      <Button
        variant="secondary"
        data-step-control=""
        className="max-md:h-11"
        loading={step.cuid in wanted}
        onClick={() => ask(step.cuid, wish)}
      >
        {PROGRAM_WORDS.tryAgain}
      </Button>
    </div>
  );
  const mark = (
    <div className="flex items-center">
      <p role="status" className={cn(isDone && 'mr-2 flex items-center gap-2 font-bold')}>
        {isDone && (
          <>
            <FaCircleCheck aria-hidden="true" className="shrink-0 text-success" />
            {PROGRAM_WORDS.isDone(name)}
          </>
        )}
      </p>
      {/* One button that keeps its place and its focus when the step changes state */}
      {!isRefused && (
        <Button
          variant={isDone ? 'ghost' : 'secondary'}
          size={isDone ? 'sm' : 'md'}
          data-step-control=""
          className="max-md:h-11"
          aria-busy={step.cuid in wanted || undefined}
          // The second click of a double click is not an undo
          onClick={(event) => event.detail <= 1 && ask(step.cuid, !isDone)}
        >
          {!isDone && <FaCheck aria-hidden="true" />}
          {isDone ? PROGRAM_WORDS.undo : PROGRAM_WORDS.markAsDone}
        </Button>
      )}
    </div>
  );

  if (next) {
    const label = (goingOn?.marks ?? nextMarks) ? PROGRAM_WORDS.doneNext : PROGRAM_WORDS.nextLabel;
    return (
      <section ref={box} aria-label={PROGRAM_WORDS.goOn} className="@container mt-4 flex flex-col gap-4 border-t border-border pt-6">
        <NextButton
          label={quizWords === null ? label : `${quizWords} ${label}`}
          title={next.title}
          about={aboutOf(next, { zone })}
          isOutside={false}
          quiet={quizWords !== null}
          href={hrefOf(next)}
          space={spaceNameOf(spaceGroups, next, step)}
          waits={goingOn !== null}
          // Closed meanwhile, and nothing was left to mark: the page of the program says what is open now
          onRefused={() => router.visit(programHref)}
          onPress={(event, href) => {
            // With a key or the middle button, the next step opens in another tab
            const isHere = event.button === 0 && !(event.metaKey || event.ctrlKey || event.shiftKey || event.altKey);
            if (isHere) {
              startAtTitle(href);
            }
            goesOnAfter.current = isHere;
            goOn(event, href, nextMarks ? step.cuid : null);
          }}
        />
        {refusal}
        {passedLine}
        <div className="flex flex-wrap items-center gap-x-6 gap-y-1">
          {mark}
          {previous && (
            <Link
              href={hrefOf(previous)}
              rel="prev"
              className={cn(quietLink, 'min-w-0 md:min-h-10')}
              onClick={() => startAtTitle(hrefOf(previous))}
            >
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
        {program.way_in && <GetAccess community={community} wayIn={program.way_in} look="link" />}
      </section>
    );
  }

  return (
    <section
      ref={box}
      aria-labelledby={titleId}
      className="@container mt-4 flex flex-col gap-5 rounded-xl border border-border-strong bg-surface p-4 md:p-6"
    >
      <div className="flex flex-col gap-1">
        <h2 id={titleId} className="text-xl leading-snug font-extrabold text-balance md:text-xl">
          {title}
        </h2>
        <p>{PROGRAM_WORDS.hasSteps(program.counts.steps)}</p>
        {left.length > 0 && (
          <p>
            {PROGRAM_WORDS.didNot} {linksTo(left)}
            {left.length > MOST_NAMED && ` ${PROGRAM_WORDS.andOthers}`} {PROGRAM_WORDS.yet}
          </p>
        )}
      </div>
      {program.way_in && (
        <div className="flex flex-col items-start gap-2">
          <GetAccess community={community} wayIn={program.way_in} look={quizWords === null ? 'primary' : 'secondary'} />
          {program.way_in.type === 'locked_space' && <Under>{PROGRAM_WORDS.forTheSpace(program.way_in.space.name)}</Under>}
        </div>
      )}
      {later.length > 0 && (
        <div className="flex flex-col gap-1">
          <p id={laterId}>{PROGRAM_WORDS.laterFree(later.length)}</p>
          <ul aria-labelledby={laterId} className="flex flex-col items-start">
            {later.slice(0, MOST_NAMED).map((one) => (
              <li key={one.cuid} className="max-w-full">
                <Link href={hrefOf(one)} className={cn(textLink, 'max-w-full')} onClick={() => startAtTitle(hrefOf(one))}>
                  <span className="min-w-0 wrap-break-word">
                    {PROGRAM_WORDS.aStep(one.required ? stepNumber(program, one) : null)}: <span dir="auto">{one.title}</span>
                  </span>
                </Link>
              </li>
            ))}
          </ul>
        </div>
      )}
      {passedLine}
      {refusal}
      <div className="flex flex-wrap items-center gap-x-6 gap-y-2 border-t border-border pt-4">
        <div className="flex flex-wrap items-center gap-x-4">
          {mark}
          {isDone && <p className="text-muted">{PROGRAM_WORDS.staysDone}</p>}
        </div>
        <Link href={programHref} className={cn(quietLink, 'md:min-h-10')}>
          <FaArrowLeft aria-hidden="true" className="size-3 shrink-0" />
          {PROGRAM_WORDS.backToProgram}
        </Link>
      </div>
    </section>
  );
}
