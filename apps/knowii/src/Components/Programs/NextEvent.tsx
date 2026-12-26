import { Link } from '@inertiajs/react';
import type { Community, Program, ProgramStep } from '@knowii/common';
import { FaRegCalendar } from 'react-icons/fa6';
import { useAccountTimeZone } from '@/Components/ui';
import { eventState, nextEventOf, stepHref } from './program-steps';
import { dayText, hourText, PROGRAM_WORDS } from './program-words';

/**
 * The event of the program that comes first in time (#1865, design 6.2): a date does not wait until its step is the next one
 */
export function NextEvent({ community, program }: { community: Pick<Community, 'slug'>; program: Program }) {
  const step = nextEventOf(program);
  return step && <EventLine step={step} href={stepHref(community, step, program)} />;
}

/**
 * "On 14 January, 18:00: First live session"
 */
export function EventLine({ step, href }: { step: ProgramStep; href: string | undefined }) {
  const zone = useAccountTimeZone();
  if (!step.event || href === undefined) {
    return null;
  }
  const { starts_at, ends_at } = step.event;
  return (
    <p className="flex max-w-full items-start gap-2">
      <FaRegCalendar aria-hidden="true" className="mt-1 size-4 shrink-0 text-muted" />
      <span className="min-w-0 wrap-break-word">
        {eventState(step) === 'now'
          ? `${PROGRAM_WORDS.nowUntil(hourText(ends_at, zone))}:`
          : PROGRAM_WORDS.onDay(dayText(starts_at, zone), hourText(starts_at, zone))}{' '}
        <Link
          href={href}
          className="rounded font-bold text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
        >
          <span dir="auto">{step.title}</span>
        </Link>
      </span>
    </p>
  );
}
