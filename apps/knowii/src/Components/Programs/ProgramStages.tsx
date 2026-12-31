import type { ReactNode } from 'react';
import { useId, useState } from 'react';
import type { Community, Program, ProgramStage } from '@knowii/common';
import { FaChevronDown, FaCircleCheck } from 'react-icons/fa6';
import { cn, currentItemClasses, StepList } from '@/Components/ui';
import { KnowAlready } from './KnowAlready';
import {
  closedRuns,
  firstWayIn,
  hasOpenStep,
  isComplete,
  isStageDone,
  nextEventOf,
  nextStepOf,
  shownSteps,
  stageOf,
  takesResult,
} from './program-steps';
import { PROGRAM_WORDS } from './program-words';
import { EndLine, useStepItems } from './ProgramSteps';
import { ResultMark } from './ResultMark';
import type { ProgramFollow } from './use-program-progress';

export interface ProgramStagesProps {
  community: Pick<Community, 'slug'>;
  program: Program;
  follow?: ProgramFollow | undefined;
}

/**
 * The path of a program with several stages (#1865, design 6.2). Each stage says what the person has at its end. Before a start,
 * every stage is open. Then the stage to work on is, and the others are one line with their result, so the whole way fits on a
 * screen
 */
export function ProgramStages({ community, program, follow }: ProgramStagesProps) {
  const id = useId();
  const stages = program.stages ?? [];
  const isStarted = Boolean(program.progress?.started_at);
  const next = nextStepOf(program);
  const current = next && stageOf(program, next)?.stage.cuid;
  // A stage that was open stays open: it does not close under the hands of the person who just did its last step
  const [folds, setFolds] = useState<Readonly<Record<string, boolean>>>(() =>
    isStarted ? {} : Object.fromEntries(stages.map((stage) => [stage.cuid, true])),
  );
  if (current && folds[current] === undefined) {
    setFolds({ ...folds, [current]: true });
  }
  const { mine, isDone, itemOf, leftOf } = useStepItems(community, program, follow);
  const didNothing =
    mine !== undefined && hasOpenStep(program) && mine.opened === null && !stages.some((stage) => stage.steps.some(isDone));

  return (
    <section aria-labelledby={id} className="flex flex-col gap-3">
      <h2 id={id} tabIndex={-1} data-program-steps="" className="text-xl font-extrabold md:text-xl">
        {PROGRAM_WORDS.steps}
      </h2>
      {didNothing && <p className="text-muted">{PROGRAM_WORDS.pressTheNumber}</p>}
      <ol className="flex flex-col gap-4">
        {stages.map((stage, index) => (
          <StageRow
            key={stage.cuid}
            stage={stage}
            number={index + 1}
            open={folds[stage.cuid] ?? false}
            isCurrent={stage.cuid === current}
            follow={mine}
            isEnded={isComplete(program)}
            onToggle={(open) => setFolds((all) => ({ ...all, [stage.cuid]: open }))}
          >
            {(titleId) => {
              const steps = shownSteps(stage.steps);
              return (
                <>
                  <div className="flex flex-col items-start gap-1 px-4 not-empty:pb-3">
                    {stage.text && (
                      <p dir="auto" className="w-full wrap-break-word whitespace-pre-line">
                        {stage.text}
                      </p>
                    )}
                    {mine && <KnowAlready left={leftOf(steps)} stageCuid={stage.cuid} stageTitle={stage.title} follow={mine} />}
                  </div>
                  <div className="border-t border-border">
                    <StepList
                      flush
                      aria-labelledby={titleId}
                      items={closedRuns(steps.filter((step) => step.required).map(itemOf))}
                      optionalItems={closedRuns(steps.filter((step) => !step.required).map(itemOf))}
                    />
                  </div>
                </>
              );
            }}
          </StageRow>
        ))}
      </ol>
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

interface StageRowProps {
  stage: ProgramStage;
  number: number;
  open: boolean;
  isCurrent: boolean;
  /**
   * Undefined: the person did not start, and the stage is to read
   */
  follow: ProgramFollow | undefined;
  /**
   * The program is complete: the results are in one list at the top
   */
  isEnded: boolean;
  onToggle: (open: boolean) => void;
  /**
   * The steps, with the id of the title of the stage
   */
  children: (titleId: string) => ReactNode;
}

function StageRow({ stage, number, open, isCurrent, follow, isEnded, onToggle, children }: StageRowProps) {
  const id = useId();
  const { counts, result } = stage;
  const isDone = isStageDone(stage);
  // A stage that is done folds, but not its question. It stays while the person is here, so they can take their word back
  const [asks, setAsks] = useState(false);
  if (!asks && isDone && !isEnded && !stage.has_result) {
    setAsks(true);
  }
  const resultLabel = !isDone ? PROGRAM_WORDS.willHave : stage.has_result ? PROGRAM_WORDS.outcomeReached : PROGRAM_WORDS.theResult;
  return (
    <li
      // An open stage shows its next step, and that step is the current one: a screen reader hears it one time
      aria-current={isCurrent && !open ? 'step' : undefined}
      className={cn('@container overflow-hidden rounded-xl border bg-surface', isCurrent ? 'border-border-strong' : 'border-border')}
    >
      {/* One bar on the page: an open stage shows its next step, and that step has the bar */}
      <div
        className={cn(
          'relative flex items-start gap-4 px-4 py-4 large-text:gap-2 large-text:px-2',
          isCurrent && !open && currentItemClasses,
          !open && 'transition-colors hover:bg-overlay/5',
        )}
      >
        <span
          aria-hidden="true"
          className={cn('flex size-7 shrink-0 items-center justify-center rounded-lg text-sm font-extrabold', !isDone && 'bg-overlay/10')}
        >
          {isDone ? <FaCircleCheck className="size-7 text-success" /> : number}
        </span>
        <div className="flex min-w-0 grow flex-col gap-1">
          <div className="flex flex-col gap-x-4 @xl:flex-row @xl:items-baseline @xl:justify-between">
            <h3 className="min-w-0 text-lg leading-snug font-extrabold md:text-lg">
              <button
                type="button"
                id={`${id}-title`}
                aria-expanded={open}
                aria-controls={open ? `${id}-steps` : undefined}
                className="max-w-full cursor-pointer rounded text-left wrap-break-word after:absolute after:inset-0 after:content-[''] focus-visible:outline-none focus-visible:after:rounded-xl focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-primary"
                onClick={() => onToggle(!open)}
              >
                <span className="sr-only">{PROGRAM_WORDS.stage(number)}:</span> <span dir="auto">{stage.title}</span>
                {isDone && <span className="sr-only"> (done)</span>}
              </button>
            </h3>
            <p className="shrink-0 text-sm text-muted">
              {counts.done > 0 && !isDone ? PROGRAM_WORDS.doneOf(counts.done, counts.steps) : PROGRAM_WORDS.stageFacts(counts)}
            </p>
          </div>
          {result !== null && (
            <p className="wrap-break-word">
              <span className="text-muted">{resultLabel}</span> <span dir="auto">{result}</span>
            </p>
          )}
        </div>
        <FaChevronDown
          aria-hidden="true"
          className={cn('mt-2 size-3 shrink-0 text-muted transition-transform motion-reduce:transition-none', open && 'rotate-180')}
        />
      </div>
      {open && <div id={`${id}-steps`}>{children(`${id}-title`)}</div>}
      {follow && takesResult(stage) && (open || asks) && (
        <div className="border-t border-border px-4 pt-3 pb-2">
          <ResultMark stage={stage} follow={follow} className="gap-4 pl-0.5" />
        </div>
      )}
    </li>
  );
}
