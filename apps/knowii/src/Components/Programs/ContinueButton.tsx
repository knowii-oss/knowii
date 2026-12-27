import type { MouseEvent } from 'react';
import type { Community, Program, ProgramStep } from '@knowii/common';
import { PROGRAM_CONTINUE_URL } from '@knowii/common';
import { FaArrowUpRightFromSquare } from 'react-icons/fa6';
import { buttonClasses, cn, LinkButton, Spinner, useAccountTimeZone } from '@/Components/ui';
import { aboutOf, stepHref } from './program-steps';
import { PROGRAM_WORDS } from './program-words';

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
  /**
   * Asked at each press: true when "Continue" waits for a change that is on its way, and opens nothing now
   */
  onPress?: (() => boolean) | undefined;
  /**
   * It waits: the button keeps its place and the focus
   */
  waits?: boolean | undefined;
  className?: string | undefined;
  /**
   * "secondary" beside another main action
   */
  variant?: 'primary' | 'secondary';
  /**
   * The title of the program, for a screen reader, when the page has several of these buttons
   */
  of?: string | undefined;
}

/**
 * "Continue" (#1864, design 4.3): an address that the server resolves at the click, so an old page leads to the right step.
 * A web address opens from here at once, in a new tab: the address of "Continue" never leaves the application
 */
export function ContinueButton({
  community,
  program,
  next,
  onOpenLink,
  onPress,
  waits = false,
  className,
  variant = 'primary',
  of,
}: ContinueButtonProps) {
  const size = cn('w-full @md:w-auto', className);
  const href = next.type === 'link' ? stepHref(community, next) : undefined;
  const press = (event: MouseEvent) => {
    if (onPress?.()) {
      event.preventDefault();
    } else if (href !== undefined) {
      onOpenLink?.(next);
    }
  };
  const words = (
    <>
      {waits && <Spinner size="sm" label="Loading" />}
      <span>
        {PROGRAM_WORDS.continue}
        {of !== undefined && <span className="sr-only">{PROGRAM_WORDS.ofProgram(of)}</span>}
      </span>
    </>
  );
  if (href !== undefined) {
    return (
      <a
        href={href}
        target="_blank"
        rel="noopener noreferrer"
        className={cn(buttonClasses({ size: 'lg', variant }), size)}
        data-continue=""
        aria-busy={waits || undefined}
        onClick={press}
      >
        {words}
        <FaArrowUpRightFromSquare aria-hidden="true" className="size-3.5" /> <span className="sr-only">(opens in a new tab)</span>
      </a>
    );
  }
  return (
    <LinkButton
      href={route(PROGRAM_CONTINUE_URL, { communitySlug: community.slug, programSlug: program.slug })}
      size="lg"
      variant={variant}
      className={size}
      data-continue=""
      aria-busy={waits || undefined}
      onClick={press}
    >
      {words}
    </LinkButton>
  );
}

/**
 * What "Continue" opens: "Next: Link two notes, 9 min". A web address has its host before the time
 */
export function NextLine({ step }: { step: ProgramStep }) {
  const zone = useAccountTimeZone();
  // In a course, the lesson that opens: "Continue" leads there
  const lesson = step.target?.type === 'course' ? step.target.lesson?.title : undefined;
  return (
    <p className="max-w-full wrap-break-word">
      <span className="text-muted">{PROGRAM_WORDS.nextLabel}</span>{' '}
      <span dir="auto" className="font-bold">
        {lesson ?? step.title}
      </span>
      <span className="text-muted">
        ,{' '}
        {lesson !== undefined && step.course ? (
          <>
            {<span dir="auto">{step.title}</span>}, {PROGRAM_WORDS.lessonsDone(step.course.done, step.course.lessons)}
          </>
        ) : (
          aboutOf(step, { zone })
        )}
      </span>
    </p>
  );
}
