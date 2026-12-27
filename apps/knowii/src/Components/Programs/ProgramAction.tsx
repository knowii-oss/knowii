import { useId } from 'react';
import type { Community, Program } from '@knowii/common';
import { PROGRAMS_URL } from '@knowii/common';
import { FaCircleCheck } from 'react-icons/fa6';
import { Button, LinkButton } from '@/Components/ui';
import { ContinueButton, NextLine } from './ContinueButton';
import { NextEvent } from './NextEvent';
import { NextPrograms } from './NextPrograms';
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
}

const actionSize = 'w-full @md:w-auto';

/**
 * The one action of the page for the person (#1864, design 6.2): start, continue, or what comes after the end
 */
export function ProgramAction({ community, program, follow }: ProgramActionProps) {
  const progress = program.progress;
  const next = nextStepOf(program);
  const total = program.counts.steps;
  const done = progress?.done ?? 0;
  const isOpen = hasOpenStep(program);
  if (!progress?.started_at) {
    return <BeforeStart community={community} program={program} follow={follow} />;
  }

  const comesNext = program.next_programs ?? [];
  const nextPrograms = comesNext.length > 0 && <NextPrograms community={community} programs={comesNext} className="mt-2" />;
  const otherPrograms = (
    <LinkButton
      href={route(PROGRAMS_URL, { communitySlug: community.slug })}
      variant={comesNext.length > 0 ? 'ghost' : 'secondary'}
      className={comesNext.length > 0 ? 'touch-target -ml-4' : `${actionSize} touch-target`}
    >
      {PROGRAM_WORDS.otherPrograms}
    </LinkButton>
  );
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
        {!go && otherPrograms}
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
            <ProgramProgressBar done={done} total={total} />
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
      <ProgramProgressBar done={done} total={total} />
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
  return (
    stages.length > 0 && (
      <fieldset className="flex min-w-0 flex-col">
        <legend className="mb-1 font-bold">{PROGRAM_WORDS.outcomeReached}</legend>
        {stages.map((stage) => (
          <ResultMark key={stage.cuid} stage={stage} follow={follow} words="result" className="py-2 md:min-h-0 md:py-1" />
        ))}
        <p className="mt-1 text-sm text-muted">{PROGRAM_WORDS.onlyYouSeeThis}</p>
      </fieldset>
    )
  );
}

/**
 * Before the start: the button, what the person did already, how long the first step takes, and who sees the progress. When no
 * step is open, there is nothing to start: the way in, or nothing without a step. The editor shows it without `follow`, and the button then does nothing
 */
export function BeforeStart({ community, program, follow }: Omit<ProgramActionProps, 'follow'> & { follow?: ProgramFollow | undefined }) {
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
        className={actionSize}
        loading={follow?.starting}
        aria-describedby={follow ? undefined : noteId}
        onClick={() => void follow?.start()}
      >
        {PROGRAM_WORDS.start}
      </Button>
      {!follow && (
        <span id={noteId} hidden>
          {PROGRAM_WORDS.startInView}
        </span>
      )}
      {done > 0 && <p className="font-bold">{PROGRAM_WORDS.didAlready(done, total)}</p>}
      <p className="text-sm text-muted">
        {minutes !== null && `${PROGRAM_WORDS.firstStepTakes(minutes, done > 0)} `}
        {PROGRAM_WORDS.onlyYou}
      </p>
    </div>
  );
}
