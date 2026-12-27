import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import type { Community, Program, ProgramWayIn } from '@knowii/common';
import { COMMUNITY_ABOUT_URL, safeHttpUrl } from '@knowii/common';
import { FaArrowUpRightFromSquare } from 'react-icons/fa6';
import { buttonClasses, cn, LinkButton } from '@/Components/ui';
import { firstOpenStep, firstWayIn, isCounted, lockedSpaceHref, pathOf, stepHref } from './program-steps';
import { PROGRAM_WORDS, timeText } from './program-words';
import { startAtTitle } from './use-program-beside';

export interface WayInProps {
  community: Pick<Community, 'slug'>;
  program: Program;
}

const actionSize = 'w-full @md:w-auto';

/**
 * No step is open: the page of the first space that says how to get in, else the people to ask
 */
export function WayIn({ community, program }: WayInProps) {
  const space = firstWayIn(program);
  return space === null ? (
    <LinkButton href={route(COMMUNITY_ABOUT_URL, { communitySlug: community.slug })} size="lg" className={actionSize}>
      {PROGRAM_WORDS.askTheTeam}
    </LinkButton>
  ) : (
    <div className="flex w-full flex-col items-start gap-2">
      <LinkButton href={lockedSpaceHref(community, space)} size="lg" className={actionSize}>
        {PROGRAM_WORDS.wayIn}
      </LinkButton>
      <p className="max-w-full text-sm wrap-break-word text-muted">{PROGRAM_WORDS.forTheSpace(space.name)}</p>
    </div>
  );
}

type Look = 'primary' | 'secondary' | 'link';
// A text of the managers can be long: the button grows to more lines
const wraps = 'h-auto min-h-12 shrink py-2.5 whitespace-normal wrap-anywhere text-center';

// Beside another action that is the main one
const quietLook =
  'touch-target max-w-full gap-2 self-start rounded text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';

/**
 * The way to get access that the server gives (#1867): the offer of the managers, a space that shows locked, or the team
 */
export function GetAccess({ community, wayIn, look }: { community: WayInProps['community']; wayIn: ProgramWayIn; look: Look }) {
  if (wayIn.type === 'offer') {
    const href = safeHttpUrl(wayIn.url);
    return (
      href !== null && (
        <a
          href={href}
          target="_blank"
          rel="noopener noreferrer"
          className={look === 'link' ? quietLook : cn(buttonClasses({ size: 'lg', variant: look }), actionSize, wraps)}
        >
          <span dir="auto" className="min-w-0">
            {wayIn.name}
          </span>
          <FaArrowUpRightFromSquare aria-hidden="true" className="size-3.5 shrink-0" />{' '}
          <span className="sr-only">(opens in a new tab)</span>
        </a>
      )
    );
  }
  const [href, words] =
    wayIn.type === 'locked_space'
      ? [lockedSpaceHref(community, wayIn.space), PROGRAM_WORDS.wayIn]
      : [route(COMMUNITY_ABOUT_URL, { communitySlug: community.slug }), PROGRAM_WORDS.askTheTeam];
  return look === 'link' ? (
    <Link href={href} className={quietLook}>
      {words}
    </Link>
  ) : (
    <LinkButton href={href} size="lg" variant={look} className={actionSize}>
      {words}
    </LinkButton>
  );
}

/**
 * The actions of a person whom the door does not let in (#1867, design of the free preview, 9.3): the first lesson or page that
 * they can open, and beside it the way to get access. There is one primary button at any time
 */
export function OutsideAction({ community, program, wayIn }: WayInProps & { wayIn: ProgramWayIn }) {
  const steps = pathOf(program).filter(isCounted);
  const texts = steps.filter((step) => step.can_open && (step.type === 'lesson' || step.type === 'page'));
  const left = texts.find((step) => !step.done);
  // An optional step is the one to open only when no required one is
  const other =
    left ??
    (texts.length === 0
      ? (firstOpenStep(community, program)?.step ??
        pathOf(program).find((step) => !step.required && step.can_open && step.counts !== false))
      : undefined);
  const href = other && stepHref(community, other, program);
  const didAll = texts.length > 0 && left === undefined;
  if (!other || href === undefined) {
    return (
      <div className="flex flex-col items-start gap-3">
        {didAll && <p className="font-bold">{PROGRAM_WORDS.didFree(texts.map(({ type }) => (type === 'lesson' ? type : 'page')))}</p>}
        <div className="flex w-full flex-col items-start gap-2">
          <GetAccess community={community} wayIn={wayIn} look="primary" />
          {wayIn.type === 'locked_space' && <Under>{PROGRAM_WORDS.forTheSpace(wayIn.space.name)}</Under>}
        </div>
      </div>
    );
  }
  const words =
    left && (left.type === 'lesson' || left.type === 'page')
      ? PROGRAM_WORDS.tryStep(
          left.type,
          left === steps[0],
          texts.some(({ done }) => done),
        )
      : PROGRAM_WORDS.openFirstStep;
  return (
    // The two buttons are one row, and the lines are under it. In a narrow place, the line of the step is between them
    <div className="flex flex-col items-start gap-x-3 gap-y-2 @md:flex-row @md:flex-wrap">
      {other.type === 'link' ? (
        <a href={href} target="_blank" rel="noopener noreferrer" className={cn(buttonClasses({ size: 'lg' }), actionSize)}>
          {words} <span className="sr-only">(opens in a new tab)</span>
        </a>
      ) : (
        <LinkButton href={href} size="lg" className={actionSize} onClick={() => startAtTitle(href)}>
          {words}
        </LinkButton>
      )}
      <Under className="@md:order-1 @md:w-full">
        <span dir="auto">{other.title}</span>
        {other.minutes !== null && `, ${timeText(other.minutes)}`}
      </Under>
      <div className="mt-3 flex w-full max-w-full min-w-0 @md:mt-0 @md:w-auto">
        <GetAccess community={community} wayIn={wayIn} look="secondary" />
      </div>
      {wayIn.type === 'locked_space' && <Under className="@md:order-1 @md:w-full">{PROGRAM_WORDS.forTheSpace(wayIn.space.name)}</Under>}
    </div>
  );
}

export const Under = ({ children, className }: { children: ReactNode; className?: string }) => (
  <p className={cn('max-w-full text-sm wrap-break-word text-muted', className)}>{children}</p>
);
