import type { Community, Program } from '@knowii/common';
import { COMMUNITY_ABOUT_URL, EDIT_PROGRAM_URL } from '@knowii/common';
import type { BadgeVariant } from '@/Components/ui';
import { Badge, buttonClasses, cn, LinkButton } from '@/Components/ui';
import { firstOpenStep, firstWayIn, goneStepsOf, lockedSpaceHref, stepHost } from './program-steps';
import { PROGRAM_WORDS, timeText } from './program-words';
import { ProgramAction } from './ProgramAction';
import type { ProgramFollow } from './use-program-progress';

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
   * What the person does with the program (#1864). Without it, or when they cannot start it, the page is only to read
   */
  follow?: ProgramFollow | undefined;
}

/**
 * The top of the page of a program (#1862, design 6.2): what the person has at the end, how long it takes and what to open
 * first, in this order. The rest of the text comes after the action. On a phone, the title comes before the line of the team
 * (#1873).
 */
export function ProgramHeader({ community, program, titleId, follow }: ProgramHeaderProps) {
  const closed = program.counts.closed ?? 0;
  const isCompleted = Boolean(program.progress?.completed_at);
  const followsIt = follow !== undefined && (program.can_start === true || Boolean(program.progress?.started_at));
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
          <h1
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
          </h1>
        </div>
        {program.outcome && (
          <p className="text-xl leading-snug wrap-break-word">
            <span className="font-bold">{isCompleted ? PROGRAM_WORDS.outcomeReached : PROGRAM_WORDS.outcomeLabel}</span>{' '}
            <span dir="auto">{program.outcome}</span>
          </p>
        )}
        <div className="flex flex-col gap-0.5">
          <p className="font-bold">{PROGRAM_WORDS.facts(program.counts)}</p>
          {closed > 0 && <p className="text-muted">{PROGRAM_WORDS.closedSteps(closed)}</p>}
        </div>
      </div>
      {followsIt ? (
        <div data-program-action="">
          <ProgramAction community={community} program={program} follow={follow} />
        </div>
      ) : (
        <FirstAction community={community} program={program} />
      )}
      {program.description && !isCompleted && (
        <p dir="auto" className="wrap-break-word whitespace-pre-line">
          {program.description}
        </p>
      )}
    </header>
  );
}

const STATE_VARIANTS: Record<NonNullable<Program['state']>, BadgeVariant> = { draft: 'warning', published: 'success', archived: 'neutral' };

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
        <Badge variant={STATE_VARIANTS[program.state]}>{PROGRAM_WORDS.states[program.state]}</Badge>
        {program.state === 'draft' && <span>{PROGRAM_WORDS.draftNote}</span>}
        {gone > 0 && <span>{PROGRAM_WORDS.goneSteps(gone)}</span>}
      </p>
      <LinkButton
        href={route(EDIT_PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug })}
        variant="secondary"
        size="sm"
        className="h-11 sm:h-8"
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

/**
 * No step is open: the page of the first space that says how to get in, else the people to ask
 */
function WayIn({ community, program }: Pick<ProgramHeaderProps, 'community' | 'program'>) {
  const space = firstWayIn(program);
  return space === null ? (
    <LinkButton href={route(COMMUNITY_ABOUT_URL, { communitySlug: community.slug })} size="lg" className={actionSize}>
      {PROGRAM_WORDS.askTheTeam}
    </LinkButton>
  ) : (
    <div className="flex flex-col items-start gap-2">
      <LinkButton href={lockedSpaceHref(community, space)} size="lg" className={actionSize}>
        {PROGRAM_WORDS.wayIn}
      </LinkButton>
      <p className="max-w-full text-sm wrap-break-word text-muted">{PROGRAM_WORDS.forTheSpace(space.name)}</p>
    </div>
  );
}
