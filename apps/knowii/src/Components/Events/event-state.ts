import { useEffect, useState } from 'react';
import type { DateInput, SpaceEvent } from '@knowii/common';
import { toDate } from '@knowii/common';

/**
 * "Happening now" (design 6.1 point 3): a published event whose start is reached and whose end is not. A draft and a
 * cancelled event never happen. The live room says it better than the plan (#1935): an open one is happening, early and late too, and after
 * a session that ended early nothing happens. No room is open after the last moment to join, also on a page that is older than that.
 */
export function isHappeningNow(
  event: Pick<SpaceEvent, 'state' | 'is_happening'> & { starts_at: DateInput; ends_at: DateInput },
  now: Date,
): boolean {
  if (event.state !== 'published' || event.is_happening === false) {
    return false;
  }
  return (
    (event.is_happening === true && canStillJoin(event, now)) ||
    (toDate(event.starts_at).getTime() <= now.getTime() && now.getTime() < toDate(event.ends_at).getTime())
  );
}

/**
 * Whether the end of an event is reached, on the server or on a page that is open since before it
 */
export function isOver(event: Pick<SpaceEvent, 'is_past'> & { ends_at: DateInput }, now: Date): boolean {
  return event.is_past || toDate(event.ends_at).getTime() <= now.getTime();
}

// A session can run late: people join it until so many hours after its planned end. WARNING: aligned with
// RoomSessions::CLOSES_HOURS_AFTER
const JOIN_HOURS_AFTER = 2;

/**
 * Whether people can still join the meeting of an event (#1937)
 */
export function canStillJoin(event: { ends_at: DateInput }, now: Date): boolean {
  return now.getTime() < toDate(event.ends_at).getTime() + JOIN_HOURS_AFTER * 3_600_000;
}

/**
 * Whether the start of an event is still to come: only then may a published event go back to draft
 */
export function startsInTheFuture(event: { starts_at: DateInput }, now: Date): boolean {
  return toDate(event.starts_at).getTime() > now.getTime();
}

/**
 * The order of the list "Upcoming" (design 6.1 points 3 and 5): the drafts first, then the next start first.
 * WARNING: aligned with Event::scopeUpcoming
 */
export function compareUpcoming(left: SpaceEvent, right: SpaceEvent): number {
  const drafts = Number(right.state === 'draft') - Number(left.state === 'draft');
  return drafts !== 0 ? drafts : toDate(left.starts_at).getTime() - toDate(right.starts_at).getTime();
}

/**
 * The order of the list "Past": the newest start first. WARNING: aligned with Event::scopePast
 */
export function comparePast(left: SpaceEvent, right: SpaceEvent): number {
  return toDate(right.starts_at).getTime() - toDate(left.starts_at).getTime();
}

/**
 * The present, renewed each minute: "Happening now" shows and goes without a reload of the page
 */
export function useNow(intervalMs = 60_000): Date {
  const [now, setNow] = useState(() => new Date());
  useEffect(() => {
    const timer = setInterval(() => setNow(new Date()), intervalMs);
    return () => clearInterval(timer);
  }, [intervalMs]);
  return now;
}
