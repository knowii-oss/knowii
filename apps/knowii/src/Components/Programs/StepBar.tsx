import { useId, useState } from 'react';
import { Link } from '@inertiajs/react';
import type { Community, NavigationSpaceGroup } from '@knowii/common';
import { isolate, PROGRAM_URL } from '@knowii/common';
import { FaArrowRight, FaArrowUpRightFromSquare, FaCheck, FaChevronDown, FaCircleCheck } from 'react-icons/fa6';
import { Button, buttonClasses, cn, Spinner, useAccountTimeZone } from '@/Components/ui';
import { aboutOf, isOver, stepHref, wayOut } from './program-steps';
import { PROGRAM_WORDS } from './program-words';
import { OutlineRows, placeOf } from './ProgramOutline';
import { ProgramProgressBar } from './ProgramProgressBar';
import { EndAction, EndWords, lastWords, Passed, spaceNameOf } from './StepEnd';
import type { ProgramBeside } from './use-program-beside';
import { useMarks } from './use-marks';
import { useProgramEnd } from './use-program-end';

export interface StepBarProps {
  /**
   * The name of the space: a step without words of its own has the same title
   */
  spaceName: string;
  community: Pick<Community, 'slug'>;
  spaceGroups: readonly NavigationSpaceGroup[];
  beside: ProgramBeside;
}

/**
 * A step that is a whole space (#1865, design 6.3): a chat and a discussion have no end, so everything is in one bar above the
 * space, at each width. It says what to do here, in the words of the step, because the title of the page is the name of the space.
 * Under them, it says what the end of every other step says: the closed steps that the way goes past, that only this step is left,
 * and the end of the program after the last mark
 */
export function StepBar({ spaceName, community, spaceGroups, beside: { program, step, follow, course } }: StepBarProps) {
  const id = useId();
  const zone = useAccountTimeZone();
  const [open, setOpen] = useState(false);
  const { goesOn: next, passed, left, ...way } = wayOut(program, step);
  const isBack = way.next === null;
  const nextLabel = isBack ? PROGRAM_WORDS.goBack : PROGRAM_WORDS.nextLabel;
  const nextHref = next && stepHref(community, next, program);
  const { isFinished, isOnlyLeft, settle } = useProgramEnd(program);
  // The same marks as at the end of every other step. A refusal has its message, and the button is still there to press
  const { wanted, goingOn, ask, goOn } = useMarks(async (_step, wish) => {
    const after = await follow.mark(step, wish);
    return after !== null && (settle(program, after) ? 'stay' : true);
  });
  const isEnded = isFinished || isOver(program, step);
  const isLast = isBack || isOnlyLeft(step);
  const done = wanted[step.cuid] ?? step.done;
  const isCourse = step.type === 'course';
  const space = next && spaceNameOf(spaceGroups, next, step);
  const nextClasses = cn(
    buttonClasses({ variant: done && !isCourse && !isEnded ? 'primary' : 'secondary' }),
    'h-11 shrink-0 gap-2 px-3.5 @lg:max-w-48 @3xl:max-w-60',
  );
  // The whole of it is the name of the link at each width, and its tooltip: the button has room for a part of it only
  const nextAbout = next && [aboutOf(next, { zone }), ...(space ? [PROGRAM_WORDS.inSpaceText(space)] : [])].join(', ');
  const nextWords = next && (
    <>
      <span className="sr-only @lg:not-sr-only @lg:truncate">
        {nextLabel} <span dir="auto">{next.title}</span>
        <span className="sr-only">
          , {nextAbout}
          {next.type === 'link' && ' (opens in a new tab)'}
        </span>
      </span>
      {next.type === 'link' ? (
        <FaArrowUpRightFromSquare aria-hidden="true" className="size-3.5 shrink-0" />
      ) : goingOn ? (
        <Spinner size="sm" label="Loading" />
      ) : (
        <FaArrowRight aria-hidden="true" className="shrink-0" />
      )}
    </>
  );
  const nextTitle = next ? `${nextLabel} ${isolate(next.title ?? '')}, ${nextAbout}` : undefined;

  return (
    <nav aria-label={PROGRAM_WORDS.outline} className="@container mb-5 max-md:mb-3">
      <div className="overflow-hidden rounded-xl border border-border bg-surface">
        <div className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2 px-2 py-1.5 @3xl:gap-x-4">
          <button
            type="button"
            aria-expanded={open}
            aria-controls={open ? `${id}-steps` : undefined}
            className="flex min-h-11 min-w-0 cursor-pointer items-center gap-2 rounded-lg px-2 text-left hover:bg-overlay/5 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary"
            onClick={() => setOpen(!open)}
          >
            {done && <FaCircleCheck aria-hidden="true" className="size-5 shrink-0 text-success" />}
            <span className="min-w-0 leading-snug">
              <span className="font-bold @sm:whitespace-nowrap">{placeOf(program, step, course)}</span>
              {done && <span className="sr-only"> (done)</span>}{' '}
              <span className="hidden wrap-break-word @3xl:block" dir="auto">
                {step.title}
              </span>
            </span>
            <FaChevronDown
              aria-hidden="true"
              className={cn('size-3 shrink-0 text-muted transition-transform motion-reduce:transition-none', open && 'rotate-180')}
            />
          </button>
          <div className="flex items-center gap-2">
            {!isCourse && (
              <Button
                variant={done ? 'ghost' : 'primary'}
                className="h-11 shrink-0 px-3.5 @max-md:px-2.5"
                aria-busy={step.cuid in wanted || undefined}
                // The second click of a double click is not an undo
                onClick={(event) => event.detail <= 1 && ask(step.cuid, !done)}
              >
                {!done && <FaCheck aria-hidden="true" className="@max-md:hidden" />}
                {done ? PROGRAM_WORDS.undo : PROGRAM_WORDS.markAsDone}
              </Button>
            )}
            {next &&
              nextHref &&
              (next.type === 'link' ? (
                <a href={nextHref} target="_blank" rel="noopener noreferrer" title={nextTitle} className={nextClasses}>
                  {nextWords}
                </a>
              ) : (
                <Link
                  href={nextHref}
                  rel={isBack ? undefined : 'next'}
                  title={nextTitle}
                  className={nextClasses}
                  aria-busy={goingOn !== null || undefined}
                  // It marks nothing (design 4.1), and waits for a mark that is on its way
                  onClick={(event) => goOn(event, nextHref, null)}
                >
                  {nextWords}
                </Link>
              ))}
          </div>
          {/* On a phone, what to do has the whole width. It leaves when the keyboard of a chat is open */}
          {step.title !== spaceName && (
            <p dir="auto" className="col-span-2 px-2 pb-1.5 wrap-break-word @3xl:hidden [@media(max-height:28rem)]:hidden">
              {step.title}
            </p>
          )}
        </div>
        {/* There before its words: a screen reader speaks only what comes into a region that it knows. As the words of the step,
            the end leaves when the keyboard of a chat is open */}
        <div role="status" className="empty:sr-only [@media(max-height:28rem)]:hidden">
          {isEnded && (
            <div className="px-4 pt-1 pb-3">
              <EndWords community={community} program={program} />
            </div>
          )}
        </div>
        {(isLast || isEnded || passed.length > 0) && (
          <div className="flex flex-col gap-2 px-4 pb-3 [@media(max-height:28rem)]:hidden">
            {isEnded ? (
              <EndAction community={community} program={program} />
            ) : (
              <>
                {isLast && (
                  <p>
                    <span className="font-bold">{lastWords(program, { next: way.next, passed })}</span>
                    {isBack && next && ` ${PROGRAM_WORDS.stepsLeft(left.length)}`}
                  </p>
                )}
                <Passed community={community} program={program} steps={passed} />
              </>
            )}
          </div>
        )}
        {open && (
          <div id={`${id}-steps`} className="border-t border-border">
            <div className="flex flex-col gap-2 px-4 py-3">
              <Link
                href={route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug })}
                className="touch-target max-w-full gap-2 self-start rounded text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
              >
                {program.emoji !== '' && <span aria-hidden="true">{program.emoji}</span>}
                <span dir="auto" className="min-w-0 wrap-break-word">
                  {program.title}
                </span>
              </Link>
              <ProgramProgressBar done={program.progress?.done ?? 0} total={program.counts.steps} />
            </div>
            <div className="max-h-[50dvh] overflow-y-auto border-t border-border">
              <OutlineRows community={community} program={program} step={step} course={course} flush />
            </div>
          </div>
        )}
      </div>
    </nav>
  );
}
