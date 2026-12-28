import type { SpaceEvent } from '@knowii/common';
import { toDate } from '@knowii/common';
import { useLayoutEffect, useRef } from 'react';
import { FaPen } from 'react-icons/fa6';
import { cn, ErrorBoundary, focusInView, LinkButton, MarkdownContent } from '@/Components/ui';
import { EVENT_WORDS } from './event-words';
import { EventReplay } from './EventReplay';
import { ReplayMedia } from './ReplayMedia';

export interface EventAfterProps {
  communityCuid: string;
  spaceCuid: string;
  event: Pick<SpaceEvent, 'cuid' | 'title' | 'state' | 'ends_at' | 'time_zone' | 'replay' | 'notes' | 'notes_html'>;
  /**
   * The reader changes the event (`permissions.canUpdate`): the link to the form
   */
  canUpdate: boolean;
  editHref: string;
  /**
   * The section stands before the details of the event (Show.tsx). It changes when a person publishes or takes back the replay
   */
  isFirst: boolean;
  now: Date;
  onChanged: () => void;
}

/**
 * The section "After the event": the replay, the notes, and what the team does with both. The server decides who gets what:
 * `replay` is null for a visitor, and `replay.team` is null for a reader who does not run the event. A cancelled event has no such
 * section: only the people who run it find its replay here.
 */
export function EventAfter({ communityCuid, spaceCuid, event, canUpdate, editHref, isFirst, now, onChanged }: EventAfterProps) {
  const section = useRef<HTMLElement>(null);
  const lastFocused = useRef<HTMLElement | null>(null);
  // The section moves in the page, and a control that moves loses the focus: it gets it back, and it stays in view
  const place = useRef(isFirst);
  useLayoutEffect(() => {
    if (place.current === isFirst) {
      return;
    }
    place.current = isFirst;
    const active = document.activeElement;
    if (active === null || active === document.body || section.current?.contains(active) === true) {
      const control = lastFocused.current;
      if (control !== null && section.current?.contains(control) === true) {
        focusInView(control);
      }
    }
  }, [isFirst]);
  const { replay } = event;
  const ids = [communityCuid, spaceCuid, event.cuid] as const;
  if (toDate(event.ends_at).getTime() > now.getTime()) {
    return null;
  }
  if (event.state === 'cancelled' && replay?.team?.state === 'ready') {
    return (
      <section aria-labelledby="event-after-title" className="flex flex-col gap-4 pb-6">
        <h2 id="event-after-title" className="text-lg font-extrabold">
          {EVENT_WORDS.replay}
        </h2>
        <p className="text-sm">{EVENT_WORDS.replayOfCancelled}</p>
        <ReplayMedia ids={ids} media={replay.team} title={event.title} onChanged={onChanged} />
      </section>
    );
  }
  if (event.state !== 'published') {
    return null;
  }
  const hasNotes = (event.notes_html ?? '') !== '';
  if (replay?.team == null && (replay === null || replay.state === 'absent') && !hasNotes && !canUpdate) {
    return null;
  }

  return (
    <section
      ref={section}
      aria-labelledby="event-after-title"
      className={cn('flex flex-col gap-4', !isFirst && 'pb-6')}
      onFocus={(focus) => {
        lastFocused.current = focus.target;
      }}
    >
      <h2 id="event-after-title" className="text-lg font-extrabold">
        {EVENT_WORDS.afterEvent}
      </h2>
      {replay?.team != null ? (
        <EventReplay ids={ids} title={event.title} replay={replay} team={replay.team} onChanged={onChanged} />
      ) : (
        <>
          {replay?.state === 'published' && <ReplayMedia ids={ids} media={replay} title={event.title} onChanged={onChanged} />}
          {replay?.state === 'planned' && <p className="text-muted">{EVENT_WORDS.replayPlanned}</p>}
          {replay?.state === 'unavailable' && <p className="text-muted">{EVENT_WORDS.replayUnavailable}</p>}
        </>
      )}
      {hasNotes && (
        <div className="flex flex-col gap-2">
          <h3 className="text-base font-extrabold">{EVENT_WORDS.notes}</h3>
          <ErrorBoundary variant="block" label="the notes of this event">
            <MarkdownContent html={event.notes_html ?? ''} />
          </ErrorBoundary>
        </div>
      )}
      {canUpdate && (
        <div>
          <LinkButton variant="secondary" className="h-11 md:h-10" href={editHref}>
            <FaPen aria-hidden="true" />
            {hasNotes ? EVENT_WORDS.editNotes : EVENT_WORDS.addNotes}
          </LinkButton>
        </div>
      )}
    </section>
  );
}
