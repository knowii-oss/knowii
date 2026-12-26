import type { Community, Program, ProgramStep } from '@knowii/common';
import { PROGRAM_CONTINUE_URL } from '@knowii/common';
import { FaArrowUpRightFromSquare } from 'react-icons/fa6';
import { buttonClasses, cn, LinkButton } from '@/Components/ui';
import { stepHost, stepHref } from './program-steps';
import { PROGRAM_WORDS, timeText } from './program-words';

export interface ContinueButtonProps {
  community: Pick<Community, 'slug'>;
  program: Pick<Program, 'slug'>;
  /**
   * The next step of the person
   */
  next: ProgramStep;
  /**
   * The person opened a web address: its page is in another tab, and this one stays
   */
  onOpenLink?: ((step: ProgramStep) => void) | undefined;
  className?: string | undefined;
}

/**
 * "Continue" (#1864, design 4.3): an address that the server resolves at the click, so an old page leads to the right step.
 * A web address opens from here at once, in a new tab: the address of "Continue" never leaves the application
 */
export function ContinueButton({ community, program, next, onOpenLink, className }: ContinueButtonProps) {
  const size = cn('w-full @md:w-auto', className);
  const href = next.type === 'link' ? stepHref(community, next) : undefined;
  if (href !== undefined) {
    return (
      <a
        href={href}
        target="_blank"
        rel="noopener noreferrer"
        className={cn(buttonClasses({ size: 'lg' }), size)}
        onClick={() => onOpenLink?.(next)}
      >
        {PROGRAM_WORDS.continue}
        <FaArrowUpRightFromSquare aria-hidden="true" className="size-3.5" /> <span className="sr-only">(opens in a new tab)</span>
      </a>
    );
  }
  return (
    <LinkButton href={route(PROGRAM_CONTINUE_URL, { communitySlug: community.slug, programSlug: program.slug })} size="lg" className={size}>
      {PROGRAM_WORDS.continue}
    </LinkButton>
  );
}

/**
 * What "Continue" opens: "Next: Link two notes, 9 min". A web address has its host before the time
 */
export function NextLine({ step }: { step: ProgramStep }) {
  const facts = [stepHost(step), step.minutes === null ? null : timeText(step.minutes)].filter(Boolean);
  return (
    <p className="max-w-full wrap-break-word">
      <span className="text-muted">{PROGRAM_WORDS.nextLabel}</span>{' '}
      <span dir="auto" className="font-bold">
        {step.title}
      </span>
      {facts.length > 0 && <span className="text-muted">{facts.map((fact) => `, ${fact}`)}</span>}
    </p>
  );
}
