import { useId, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import type { Community, RunningProgram } from '@knowii/common';
import { knowiiApiClient, PROGRAM_URL, useAppData } from '@knowii/common';
import { Button, useFocusAfterRender } from '@/Components/ui';
import { pageTitle } from '@/page-title';
import { ContinueButton, NextLine } from './ContinueButton';
import { isOutdated, leftProgram, leftToast, markRefusalToast, showRefusal } from './mark-refusal';
import { EventLine } from './NextEvent';
import { eventState, hrefOfTarget } from './program-steps';
import { PROGRAM_WORDS } from './program-words';
import { ProgramProgressBar } from './ProgramProgressBar';

export interface RunningProgramCardProps {
  community: Pick<Community, 'cuid' | 'slug'>;
  /**
   * The program that the member used last and did not complete. Its next step is an event to come when nothing else is left to
   * do now. Null: no card
   */
  program: RunningProgram | null;
}

/**
 * The program that a member goes on with, on the community home (#1864): what comes next, and one press to open it. After a web
 * address, one more press marks it as done, so the card goes on to the next step. Between two live events, it says the day of the
 * next one (#1865)
 */
export function RunningProgramCard({ community, program }: RunningProgramCardProps) {
  // Here, because the card of the program goes away with its last step
  const focusAfterRender = useFocusAfterRender();
  const focusNext = () =>
    focusAfterRender(() =>
      // The button went away with the focus: what comes next takes it, on the card or, without one, at the start of the page
      document.activeElement === document.body
        ? (document.querySelector<HTMLElement>('[data-running-program] a[data-continue]') ?? pageTitle())
        : null,
    );
  return program === null ? null : <TheCard key={program.cuid} community={community} program={program} onMarked={focusNext} />;
}

function TheCard({
  community,
  program,
  onMarked,
}: {
  community: RunningProgramCardProps['community'];
  program: RunningProgram;
  onMarked: () => void;
}) {
  const id = useId();
  const { showToast } = useAppData();
  // The step to a web address that the person opened from here: its page is in another tab, and nothing says that they did it
  const [opened, setOpened] = useState<string | null>(null);
  const [marking, setMarking] = useState(false);
  const { next } = program;
  const waits = eventState(next) === 'to come';
  const mark = async () => {
    setMarking(true);
    const result = await knowiiApiClient.communities.programs.markStep(community.cuid, program.cuid, next.cuid);
    if (!result.ok) {
      const left = await leftProgram(community.cuid, program.cuid, result);
      if (left !== null) {
        showToast(leftToast(community, left));
      } else {
        void showRefusal(showToast, result, markRefusalToast(result, PROGRAM_WORDS.notMarked(PROGRAM_WORDS.thisStep(null)), next));
        if (!isOutdated(result)) {
          setMarking(false);
          return;
        }
      }
    } else if (result.data.progress?.completed_at) {
      showToast({ severity: 'success', summary: PROGRAM_WORDS.completed });
    }
    router.reload({
      only: ['runningProgram'],
      onFinish: () => {
        setMarking(false);
        onMarked();
      },
    });
  };
  return (
    <section data-running-program="" aria-labelledby={id} className="@container flex rounded-xl border border-border bg-surface p-5">
      <div className="flex min-w-0 grow flex-col gap-4">
        <div className="flex flex-col gap-1">
          <h2 id={id} className="mb-1 text-lg leading-tight font-extrabold wrap-break-word md:text-lg">
            <Link
              href={route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug })}
              className="-my-2.5 inline-flex min-h-11 max-w-full items-center gap-2 rounded hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
            >
              {program.emoji !== '' && (
                <span aria-hidden="true" className="text-xl">
                  {program.emoji}
                </span>
              )}
              <span dir="auto" className="min-w-0">
                {program.title}
              </span>
            </Link>
          </h2>
          {waits ? (
            <EventLine step={next} href={next.target ? hrefOfTarget(community, next.target, { program: program.slug }) : undefined} />
          ) : (
            <NextLine step={next} />
          )}
        </div>
        <div className="flex flex-col gap-4 @xl:flex-row @xl:items-center @xl:justify-between">
          <ProgramProgressBar done={program.done} total={program.steps} />
          {!waits && <ContinueButton community={community} program={program} next={next} onOpenLink={(step) => setOpened(step.cuid)} />}
        </div>
        <div role="status" className="empty:hidden">
          {opened === next.cuid && (
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-border pt-4">
              <p className="font-bold">{PROGRAM_WORDS.didIt}</p>
              <Button variant="secondary" className="touch-target" loading={marking} onClick={() => void mark()}>
                {PROGRAM_WORDS.markAsDone}
              </Button>
            </div>
          )}
        </div>
      </div>
    </section>
  );
}
