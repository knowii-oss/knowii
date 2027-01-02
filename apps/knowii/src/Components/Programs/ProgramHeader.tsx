import type { Cohort, Community, Program } from '@knowii/common';
import { EDIT_PROGRAM_URL, PROGRAMS_URL } from '@knowii/common';
import { FaCircleInfo } from 'react-icons/fa6';
import { Badge, buttonClasses, cn, LinkButton } from '@/Components/ui';
import { CohortNow, ownCohortOf } from './CohortNow';
import { CohortOffer } from './CohortCards';
import { cohortHref } from './cohort-href';
import { COHORT_HOST_WORDS } from './cohort-host-words';
import { PROGRAM_STATE_BADGES } from './program-state-badges';
import { firstOpenStep, goneStepsOf, isOverFor, pathOf, stepHost, stagesWithResults } from './program-steps';
import { PROGRAM_WORDS, timeText } from './program-words';
import { BeforeStart, ProgramAction } from './ProgramAction';
import type { ProgramFollow } from './use-program-progress';
import { OutsideAction, WayIn } from './WayIn';

/**
 * A longer title takes a smaller size, so that the one action stays on the first screen of a phone
 */
const LONG_TITLE = 60;

export interface ProgramHeaderProps {
  community: Pick<Community, 'slug'>;
  program: Program;
  /**
   * The id of the title, which names the page
   */
  titleId: string;
  /**
   * `h2` in the editor, which has its own title
   */
  titleAs?: 'h1' | 'h2';
  /**
   * What the person does with the program (#1864). Without it, the page is only to read: the editor shows the start all the same
   */
  follow?: ProgramFollow | undefined;
  /** In the order of the page (#2063): the action is a part of the one that the person is in */
  cohorts?: Cohort[];
}

/**
 * The top of the page of a program (#1862, design 6.2): what the person has at the end, how long it takes and what to open
 * first, in this order. The rest of the text comes after the action. On a phone, the title comes before the line of the team
 * (#1873).
 */
export function ProgramHeader({ community, program, titleId, titleAs: Title = 'h1', follow, cohorts = [] }: ProgramHeaderProps) {
  const cohort = ownCohortOf(cohorts);
  const closed = program.counts.closed ?? 0;
  const isCompleted = Boolean(program.progress?.completed_at);
  const isStarted = Boolean(program.progress?.started_at);
  // Nobody new starts it: nothing on the page asks for it
  const isOver = isOverFor(program);
  // A cohort that they can enter comes before a start alone
  const comesFirst = !isStarted && cohort === undefined;
  const firstToEnter = comesFirst ? cohorts.find(({ mine }) => mine.can_enter) : undefined;
  const action = isOver ? (
    <LinkButton
      href={route(PROGRAMS_URL, { communitySlug: community.slug })}
      variant="secondary"
      className="touch-target w-full @md:w-auto @md:self-start"
    >
      {PROGRAM_WORDS.otherPrograms}
    </LinkButton>
  ) : program.way_in ? (
    <OutsideAction community={community} program={program} wayIn={program.way_in} />
  ) : isStarted || program.can_start === true ? (
    <div data-program-action="">
      {follow ? (
        <ProgramAction community={community} program={program} follow={follow} cohort={cohort} isBeside={firstToEnter !== undefined} />
      ) : (
        <BeforeStart community={community} program={program} />
      )}
    </div>
  ) : (
    <FirstAction community={community} program={program} />
  );
  const offers = cohorts.map(
    (one) =>
      one !== cohort && (
        <CohortOffer key={one.cuid} community={community} program={program} cohort={one} isMain={one === firstToEnter && !program.way_in} />
      ),
  );
  return (
    <header className="flex flex-col gap-6">
      <TeamLine community={community} program={program} />
      <div className="flex flex-col gap-4 max-md:order-first">
        <div className="flex flex-col gap-x-4 gap-y-3 @xl:flex-row @xl:items-start">
          {program.emoji !== '' && (
            <span aria-hidden="true" className="hidden text-4xl leading-none @xl:block @xl:text-5xl">
              {program.emoji}
            </span>
          )}
          <Title
            id={titleId}
            className={cn(
              'min-w-0 font-extrabold tracking-tight wrap-break-word',
              program.title.length > LONG_TITLE
                ? 'text-2xl leading-tight md:text-3xl md:leading-tight lg:text-3xl lg:leading-tight'
                : 'text-3xl leading-tight md:text-4xl md:leading-tight lg:text-4xl lg:leading-tight',
            )}
          >
            {/* In a narrow place, the emoji is a part of the first line */}
            {program.emoji !== '' && (
              <span aria-hidden="true" className="@xl:hidden">
                {program.emoji}{' '}
              </span>
            )}
            <span dir="auto">{program.title}</span>
          </Title>
        </div>
        {program.outcome && (
          <p className="text-xl leading-snug wrap-break-word">
            <span className="font-bold">
              {isCompleted && stagesWithResults(program).length === 0 ? PROGRAM_WORDS.outcomeReached : PROGRAM_WORDS.outcomeLabel}
            </span>{' '}
            <span dir="auto">{program.outcome}</span>
          </p>
        )}
        <div className="flex flex-col gap-0.5">
          <p className="font-bold">{PROGRAM_WORDS.facts(program.counts)}</p>
          {program.way_in ? (
            <p className="text-muted">{openWords(program)}</p>
          ) : (
            closed > 0 && !isOver && <p className="text-muted">{PROGRAM_WORDS.closedSteps(closed)}</p>
          )}
        </div>
      </div>
      {program.archived && (
        <p className="-mb-2 flex items-start gap-2 font-bold">
          <FaCircleInfo aria-hidden="true" className="mt-1 size-4 shrink-0 text-muted" />
          {PROGRAM_WORDS.archivedNote}
        </p>
      )}
      {comesFirst && offers}
      <CohortNow cohort={cohort} isCompleted={isCompleted}>
        {action}
        {/* Who is in it and runs it (#2064): the server gives the state to them only */}
        {cohort?.state !== undefined && (
          <LinkButton variant="secondary" className="self-start" href={cohortHref(community, program, cohort)}>
            {COHORT_HOST_WORDS.manage}
          </LinkButton>
        )}
      </CohortNow>
      {!comesFirst && offers}
      {program.description && !isCompleted && (
        <p dir="auto" className="wrap-break-word whitespace-pre-line">
          {program.description}
        </p>
      )}
    </header>
  );
}

/**
 * What a person whom the door does not let in can open already. The numbers are those of the facts above it
 */
function openWords(program: Program): string {
  const { steps: total, closed = 0 } = program.counts;
  if (closed < total) {
    return PROGRAM_WORDS.canOpenSome(total - closed, total);
  }
  const optional = pathOf(program).filter((step) => !step.required && step.can_open).length;
  return optional > 0 ? PROGRAM_WORDS.canOpenOptional(optional) : PROGRAM_WORDS.notOpenProgram;
}

/**
 * For the people who write the programs only: who sees the program, what they have to repair, and the way to the editor
 */
function TeamLine({ community, program }: Omit<ProgramHeaderProps, 'titleId'>) {
  if (program.state === undefined) {
    return null;
  }
  const gone = goneStepsOf(program);
  return (
    <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
      <p className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
        <Badge {...PROGRAM_STATE_BADGES[program.state]} />
        {program.state === 'draft' && <span>{PROGRAM_WORDS.draftNote}</span>}
        {program.state === 'archived' && <span>{PROGRAM_WORDS.archivedTeamNote}</span>}
        {gone > 0 && <span>{PROGRAM_WORDS.goneSteps(gone)}</span>}
      </p>
      <LinkButton
        href={route(EDIT_PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug })}
        variant="secondary"
        size="sm"
        className="touch-target"
      >
        {gone > 0 ? PROGRAM_WORDS.repair : PROGRAM_WORDS.edit}
      </LinkButton>
    </div>
  );
}

const actionSize = 'w-full @md:w-auto';

/**
 * The one action of the page: the first step that is open. Without one, the way to a closed step
 */
function FirstAction({ community, program }: Pick<ProgramHeaderProps, 'community' | 'program'>) {
  const first = firstOpenStep(community, program);
  if (first === null) {
    return (program.counts.closed ?? 0) > 0 ? <WayIn community={community} program={program} /> : null;
  }
  const { step, href } = first;
  const isOnlyStep = program.counts.steps === 1;
  const words = isOnlyStep ? PROGRAM_WORDS.openTheStep : PROGRAM_WORDS.openFirstStep;
  return (
    <div className="flex flex-col items-start gap-2">
      {step.type === 'link' ? (
        <a href={href} target="_blank" rel="noopener noreferrer" className={cn(buttonClasses({ size: 'lg' }), actionSize)}>
          {words} <span className="sr-only">(opens in a new tab)</span>
        </a>
      ) : (
        <LinkButton href={href} size="lg" className={actionSize}>
          {words}
        </LinkButton>
      )}
      {/* With one step, its row comes right below and says the same */}
      {!isOnlyStep && (
        <p className="max-w-full text-sm wrap-break-word text-muted">
          <span dir="auto">{step.title}</span>
          {[stepHost(step), step.minutes === null ? null : timeText(step.minutes)].filter(Boolean).map((fact) => `, ${fact}`)}
        </p>
      )}
    </div>
  );
}
