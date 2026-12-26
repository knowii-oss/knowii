import type { Community, Program } from '@knowii/common';
import { PROGRAMS_URL } from '@knowii/common';
import { FaCircleCheck } from 'react-icons/fa6';
import { Button, LinkButton } from '@/Components/ui';
import { ContinueButton, NextLine } from './ContinueButton';
import { firstWayIn, lockedSpaceHref, nextStepOf } from './program-steps';
import { PROGRAM_WORDS } from './program-words';
import { ProgramProgressBar } from './ProgramProgressBar';
import type { ProgramFollow } from './use-program-progress';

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
  if (!progress?.started_at) {
    return <Start next={next?.minutes ?? null} done={done} total={total} follow={follow} />;
  }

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
    return (
      <div className="flex flex-col items-start gap-4">
        <div className="flex items-start gap-3">
          <FaCircleCheck aria-hidden="true" className="mt-0.5 size-6 shrink-0 text-success" />
          <div className="flex min-w-0 flex-col gap-1">
            <p className="text-lg leading-tight font-bold">{PROGRAM_WORDS.completedOn(progress.completed_at)}</p>
            {fresh > 0 && <p>{PROGRAM_WORDS.newSteps(fresh)}</p>}
          </div>
        </div>
        {go ?? (
          <LinkButton
            href={route(PROGRAMS_URL, { communitySlug: community.slug })}
            variant="secondary"
            className={`${actionSize} max-md:h-11`}
          >
            {PROGRAM_WORDS.otherPrograms}
          </LinkButton>
        )}
      </div>
    );
  }
  if (!go) {
    const space = firstWayIn(program);
    return (
      <div className="flex flex-col items-start gap-4">
        <div className="flex w-full flex-col gap-3">
          <p className="text-lg leading-tight font-bold">{PROGRAM_WORDS.nothingOpen}</p>
          <ProgramProgressBar done={done} total={total} />
        </div>
        {space && (
          <div className="flex w-full flex-col items-start gap-2">
            <LinkButton href={lockedSpaceHref(community, space)} size="lg" className={actionSize}>
              {PROGRAM_WORDS.wayIn}
            </LinkButton>
            <p className="max-w-full text-sm wrap-break-word text-muted">{PROGRAM_WORDS.forTheSpace(space.name)}</p>
          </div>
        )}
      </div>
    );
  }
  return (
    <div className="flex flex-col items-start gap-4">
      {go}
      <ProgramProgressBar done={done} total={total} />
    </div>
  );
}

/**
 * Before the start: the button, what the person did already, how long the first step takes, and who sees the progress
 */
function Start({ next, done, total, follow }: { next: number | null; done: number; total: number; follow: ProgramFollow }) {
  return (
    <div className="flex flex-col items-start gap-2">
      <Button size="lg" className={actionSize} loading={follow.starting} onClick={() => void follow.start()}>
        {PROGRAM_WORDS.start}
      </Button>
      {done > 0 && <p className="font-bold">{PROGRAM_WORDS.didAlready(done, total)}</p>}
      <p className="text-sm text-muted">
        {next !== null && `${PROGRAM_WORDS.firstStepTakes(next, done > 0)} `}
        {PROGRAM_WORDS.onlyYou}
      </p>
    </div>
  );
}
