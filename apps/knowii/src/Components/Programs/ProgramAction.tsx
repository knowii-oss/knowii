import { useId } from 'react';
import type { Cohort, Community, Program } from '@knowii/common';
import { FaCircleCheck } from 'react-icons/fa6';
import { Button } from '@/Components/ui';
import { COHORT_WORDS } from './cohort-words';
import { ContinueButton, NextLine } from './ContinueButton';
import { NextEvent } from './NextEvent';
import { NextPrograms } from './NextPrograms';
import { OtherPrograms } from './OtherPrograms';
import { ResultMark } from './ResultMark';
import { firstWayIn, hasOpenStep, nextEventOf, nextStepOf, stagesWithResults } from './program-steps';
import { PROGRAM_WORDS } from './program-words';
import { ProgramProgressBar } from './ProgramProgressBar';
import type { ProgramFollow } from './use-program-progress';
import { WayIn } from './WayIn';

export interface ProgramActionProps {
  community: Pick<Community, 'slug'>;
  program: Program;
  follow: ProgramFollow;
  /** The cohort that the person is in (#2063). Until it is over, no count stands beside "Week 3 of 6": it is a mark after a pause */
  cohort?: Cohort | undefined;
  /** A cohort that the person can enter is the main action: the start comes beside it */
  isBeside?: boolean | undefined;
}

const actionSize = 'w-full @md:w-auto';

/**
 * The one action of the page for the person (#1864, design 6.2): start, continue, or what comes after the end
 */
export function ProgramAction({ community, program, follow, cohort, isBeside }: ProgramActionProps) {
  const progress = program.progress;
  const next = nextStepOf(program);
  const total = program.counts.steps;
  const done = progress?.done ?? 0;
  const isOpen = hasOpenStep(program);
  if (!progress?.started_at) {
    return <BeforeStart community={community} program={program} follow={follow} cohort={cohort} isBeside={isBeside} />;
  }
  const bar = (cohort === undefined || cohort.phase === 'ended') && <ProgramProgressBar done={done} total={total} />;

  const comesNext = program.next_programs ?? [];
  const nextPrograms = comesNext.length > 0 && <NextPrograms community={community} programs={comesNext} className="mt-2" />;
  const go = next && (
    <div className="flex w-full flex-col items-start gap-2">
      <ContinueButton
        community={community}
        program={program}
        next={next}
        onOpenLink={follow.openedLink}
        onPress={follow.goOn}
        waits={follow.goingOn}
      />
      <NextLine step={next} />
    </div>
  );
  if (progress.completed_at) {
    const fresh = progress.new_steps ?? 0;
    const left = total - done;
    // "3 steps are left. 1 step is new since then.": the first number has the new ones too
    const news = [...(left > fresh ? [PROGRAM_WORDS.stillLeft(left)] : []), ...(fresh > 0 ? [PROGRAM_WORDS.newSteps(fresh)] : [])];
    return (
      <div className="flex flex-col items-start gap-4">
        <div className="flex items-start gap-3">
          <FaCircleCheck aria-hidden="true" className="mt-0.5 size-6 shrink-0 text-success" />
          <div className="flex min-w-0 flex-col gap-1">
            <p className="text-lg leading-tight font-bold">{PROGRAM_WORDS.completedOn(progress.completed_at)}</p>
            {news.length > 0 && <p>{news.join(' ')}</p>}
          </div>
        </div>
        <Results program={program} follow={follow} />
        {go}
        {nextPrograms}
        {!go && <OtherPrograms community={community} program={program} className={actionSize} />}
      </div>
    );
  }
  if (!go) {
    return (
      <div className="flex flex-col items-start gap-4">
        {(isOpen || done > 0) && (
          <div className="flex w-full flex-col gap-3">
            {done > 0 && (
              <p className="text-lg leading-tight font-bold">
                {nextEventOf(program) === null ? PROGRAM_WORDS.nothingOpen : PROGRAM_WORDS.nothingNow}
              </p>
            )}
            <NextEvent community={community} program={program} />
            {bar}
          </div>
        )}
        {(!isOpen || firstWayIn(program)) && <WayIn community={community} program={program} />}
        {done > 0 && nextPrograms}
      </div>
    );
  }
  return (
    <div className="flex flex-col items-start gap-4">
      {go}
      {bar}
      {nextEventOf(program)?.cuid !== next?.cuid && <NextEvent community={community} program={program} />}
    </div>
  );
}

/**
 * What the person has now (#1865): the results of the stages, each with their own mark. One that they do not have yet is still
 * to mark
 */
function Results({ program, follow }: Pick<ProgramActionProps, 'program' | 'follow'>) {
  const stages = stagesWithResults(program);
  // A box that is empty is a question, not something that the person has
  const hasAll = stages.every((stage) => follow.pending[stage.cuid] ?? stage.has_result);
  return (
    stages.length > 0 && (
      <fieldset className="flex min-w-0 flex-col">
        <legend className="mb-1 font-bold">{hasAll ? PROGRAM_WORDS.outcomeReached : PROGRAM_WORDS.whatDoYouHave}</legend>
        {stages.map((stage) => (
          <ResultMark key={stage.cuid} stage={stage} follow={follow} words="result" className="py-2 md:min-h-0 md:py-1" />
        ))}
        <p className="mt-1 text-sm text-muted">{PROGRAM_WORDS.onlyYouSeeThis}</p>
      </fieldset>
    )
  );
}

type BeforeStartProps = Omit<ProgramActionProps, 'follow'> & { follow?: ProgramFollow | undefined };

/**
 * Before the start: the button, what the person did already, how long the first step takes, and who sees the progress. When no
 * step is open, there is nothing to start: the way in, or nothing without a step. The editor shows it without `follow`, and the button then does nothing
 */
export function BeforeStart({ community, program, follow, cohort, isBeside = false }: BeforeStartProps) {
  const noteId = useId();
  const total = program.counts.steps;
  const done = program.progress?.done ?? 0;
  const minutes = nextStepOf(program)?.minutes ?? null;
  if (!hasOpenStep(program)) {
    return total > 0 ? <WayIn community={community} program={program} /> : null;
  }
  return (
    <div className="flex flex-col items-start gap-2">
      <Button
        size="lg"
        variant={isBeside ? 'secondary' : 'primary'}
        className={actionSize}
        loading={follow?.starting}
        aria-describedby={follow ? undefined : noteId}
        onClick={() => void follow?.start()}
      >
        {isBeside ? COHORT_WORDS.startAlone : PROGRAM_WORDS.start}
      </Button>
      {!follow && (
        <span id={noteId} hidden>
          {PROGRAM_WORDS.startInView}
        </span>
      )}
      {done > 0 && <p className="font-bold">{PROGRAM_WORDS.didAlready(done, total)}</p>}
      <p className="text-sm text-muted">
        {minutes !== null && `${PROGRAM_WORDS.firstStepTakes(minutes, done > 0)} `}
        {cohort ? COHORT_WORDS.seen(cohort) : PROGRAM_WORDS.onlyYou}
      </p>
    </div>
  );
}
