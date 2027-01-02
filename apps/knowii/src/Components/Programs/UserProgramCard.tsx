import { useEffect, useId, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import type { Cohort, ProgramStep, UserProgram } from '@knowii/common';
import { HttpStatus, knowiiApiClient, PROGRAM_URL, useAppData } from '@knowii/common';
import { FaCircleCheck, FaCircleInfo } from 'react-icons/fa6';
import { Button, Checkbox, cn, ConfirmDialog, focusInView, useFocusAfterRender } from '@/Components/ui';
import { pageTitle } from '@/page-title';
import { COHORT_WORDS } from './cohort-words';
import { ContinueButton, NextLine } from './ContinueButton';
import { isOutdated, leftProgram, leftToast, markRefusalToast, showRefusal } from './mark-refusal';
import { EventLine } from './NextEvent';
import { eventState, hrefOfTarget } from './program-steps';
import { dayText, PROGRAM_WORDS } from './program-words';
import { ProgramProgressBar } from './ProgramProgressBar';

export type HereProgram = Extract<UserProgram, { is_here: true }>;

export interface UserProgramCardProps {
  program: UserProgram;
  /**
   * The props of the page that hold the programs: they load again after a mark
   */
  reloads: string[];
  /**
   * The person is in several communities: the card says which one
   */
  showCommunity?: boolean;
  /**
   * The card with the main action of the page
   */
  isFirst?: boolean;
  level?: 2 | 3;
  /** The cohort of the person in this program (#2063): one line more, and no count until it is over */
  cohort?: Cohort | undefined;
}

const card = '@container flex rounded-xl border border-border bg-surface p-5';

/**
 * A program that the person started (#1868, design 6.4), on the community home, on the dashboard and in "Your programs": what comes
 * next, and one press to open it
 */
export function UserProgramCard({ program, ...rest }: UserProgramCardProps) {
  return program.is_here ? <Here program={program} {...rest} /> : <Gone program={program} {...rest} />;
}

export const CommunityLine = ({ name }: { name: string }) => (
  <p className="text-sm wrap-break-word text-muted">
    <span className="sr-only">In </span>
    <span dir="auto">{name}</span>
  </p>
);

function Here({
  program,
  reloads,
  showCommunity = false,
  isFirst = false,
  level = 2,
  cohort,
}: Omit<UserProgramCardProps, 'program'> & { program: HereProgram }) {
  const id = useId();
  const showsBar = program.completed_at === null && (cohort === undefined || cohort.phase === 'ended');
  const { showToast } = useAppData();
  const focusAfterRender = useFocusAfterRender();
  const [opened, setOpened] = useState<string | null>(null);
  const [marking, setMarking] = useState(false);
  const cardRef = useRef<HTMLElement>(null);
  // A mark can complete the program, and its card then leaves the place
  const isLeavingRef = useFocusWhenItGoes();
  const Title = level === 2 ? 'h2' : 'h3';
  const { community, next, completed_at: completedAt, new_steps: fresh } = program;
  const waits = next !== null && eventState(next) === 'to come';
  const mark = async (step: ProgramStep) => {
    setMarking(true);
    const result = await knowiiApiClient.communities.programs.markStep(community.cuid, program.cuid, step.cuid);
    if (!result.ok) {
      const left = await leftProgram(community.cuid, program.cuid, result);
      if (left !== null) {
        showToast(leftToast(community, left));
      } else {
        void showRefusal(showToast, result, markRefusalToast(result, PROGRAM_WORDS.notMarked(PROGRAM_WORDS.thisStep(null)), step));
        if (!isOutdated(result)) {
          setMarking(false);
          return;
        }
      }
    } else if (result.data.progress?.completed_at) {
      showToast({ severity: 'success', summary: PROGRAM_WORDS.completed });
    }
    isLeavingRef.current = true;
    router.reload({
      only: reloads,
      onFinish: () => {
        setMarking(false);
        focusAfterRender(() => {
          isLeavingRef.current = false;
          return document.activeElement === document.body
            ? (cardRef.current?.querySelector<HTMLElement>('a[data-continue]') ?? pageTitle())
            : null;
        });
      },
    });
  };
  return (
    <section ref={cardRef} aria-labelledby={id} className={card}>
      <div className={cn('flex min-w-0 grow flex-col', completedAt === null ? 'justify-between gap-4' : 'gap-3')}>
        <div className="flex flex-col gap-1">
          <Title id={id} className="text-lg leading-tight font-extrabold wrap-break-word md:text-lg">
            <Link
              href={route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug })}
              className="-my-2.5 inline-flex min-h-11 max-w-full items-center py-2.5 gap-2 rounded hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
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
          </Title>
          {showCommunity && <CommunityLine name={community.name} />}
          {cohort && <p className="text-muted wrap-anywhere">{COHORT_WORDS.line(cohort)}</p>}
          {program.archived && (
            <p className="mt-1 flex items-start gap-2 text-sm">
              <FaCircleInfo aria-hidden="true" className="mt-0.5 size-4 shrink-0 text-muted" />
              {PROGRAM_WORDS.archivedNote}
            </p>
          )}
          {completedAt !== null && (
            <p className="mt-1 flex items-start gap-2">
              <FaCircleCheck aria-hidden="true" className="mt-1 size-4 shrink-0 text-success" />
              <span>
                {PROGRAM_WORDS.completedShort(completedAt)}
                {fresh > 0 && `. ${PROGRAM_WORDS.newSteps(fresh)}`}
              </span>
            </p>
          )}
          {next === null
            ? completedAt === null && <p className="mt-1">{program.done > 0 ? PROGRAM_WORDS.nothingOpen : PROGRAM_WORDS.noStepOpen}</p>
            : (completedAt === null || fresh > 0) &&
              (waits ? (
                <EventLine step={next} href={next.target ? hrefOfTarget(community, next.target, { program: program.slug }) : undefined} />
              ) : (
                <NextLine step={next} />
              ))}
        </div>
        {(completedAt === null || fresh > 0) && (
          <div className="flex flex-col gap-4 @xl:flex-row @xl:items-center @xl:justify-between">
            {showsBar ? <ProgramProgressBar done={program.done} total={program.steps} /> : <span />}
            {next !== null && !waits && (
              <ContinueButton
                community={community}
                program={program}
                next={next}
                variant={isFirst ? 'primary' : 'secondary'}
                of={isFirst ? undefined : program.title}
                onOpenLink={(step) => setOpened(step.cuid)}
              />
            )}
          </div>
        )}
        <div role="status" className="empty:hidden">
          {next !== null && opened === next.cuid && (
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-border pt-4">
              <p className="font-bold">{PROGRAM_WORDS.didIt}</p>
              <Button variant="secondary" className="touch-target" loading={marking} onClick={() => void mark(next)}>
                {PROGRAM_WORDS.markAsDone}
              </Button>
            </div>
          )}
        </div>
      </div>
    </section>
  );
}

/**
 * After an action that takes the card away, the title of the page gets the focus. Set the ref before the page loads again
 */
function useFocusWhenItGoes() {
  const isLeavingRef = useRef(false);
  useEffect(
    () => () => {
      const title = isLeavingRef.current && document.activeElement === document.body ? pageTitle() : null;
      if (title) {
        focusInView(title);
      }
    },
    [],
  );
  return isLeavingRef;
}

/**
 * The managers took the program back to draft: the person learns no word of its content, and can take it off their list
 */
function Gone({
  program,
  reloads,
  showCommunity = false,
}: Omit<UserProgramCardProps, 'program'> & { program: Extract<UserProgram, { is_here: false }> }) {
  const id = useId();
  const { showToast } = useAppData();
  const [asking, setAsking] = useState(false);
  const [forget, setForget] = useState(false);
  const isLeavingRef = useFocusWhenItGoes();
  const startedOn = dayText(program.started_at);
  return (
    <section aria-label={PROGRAM_WORDS.programGone} className={card}>
      <div className="flex min-w-0 grow flex-wrap items-center justify-between gap-x-6 gap-y-3">
        <div className="flex min-w-0 flex-col gap-1">
          <p id={id} className="font-bold">
            {PROGRAM_WORDS.programGone}
          </p>
          {showCommunity && <CommunityLine name={program.community.name} />}
          <p className="text-sm text-muted">{PROGRAM_WORDS.startedOn(startedOn)}</p>
        </div>
        <Button variant="secondary" className="touch-target" aria-describedby={id} onClick={() => setAsking(true)}>
          {PROGRAM_WORDS.leaveShort}
        </Button>
      </div>
      <ConfirmDialog
        open={asking}
        onClose={() => setAsking(false)}
        title={PROGRAM_WORDS.leaveGoneTitle(startedOn)}
        description={PROGRAM_WORDS.leaveGoneText}
        confirmLabel={PROGRAM_WORDS.leaveConfirm}
        confirmVariant="primary"
        onConfirm={async () => {
          const result = await knowiiApiClient.communities.programs.leave(program.community.cuid, program.cuid, forget);
          // The managers deleted the program meanwhile: nothing is left to leave, and the list of now does not have it
          const isDeleted = !result.ok && result.status === HttpStatus.NOT_FOUND;
          if (!result.ok && !isDeleted) {
            return result.message;
          }
          setAsking(false);
          isLeavingRef.current = true;
          showToast(
            isDeleted
              ? { severity: 'info', summary: PROGRAM_WORDS.goneFromYours }
              : { severity: 'success', summary: PROGRAM_WORDS.youLeft },
          );
          router.reload({ only: reloads });
          return undefined;
        }}
      >
        <label className="flex cursor-pointer items-start gap-3">
          <Checkbox checked={forget} onChange={(event) => setForget(event.target.checked)} />
          <span>{PROGRAM_WORDS.forget}</span>
        </label>
      </ConfirmDialog>
    </section>
  );
}
