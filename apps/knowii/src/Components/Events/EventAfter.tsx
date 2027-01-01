import type { EventReplay as EventReplayData, SpaceEvent, UserRecording } from '@knowii/common';
import { formatShortStart, knowiiApiClient, toDate, useAppData } from '@knowii/common';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { FaPen } from 'react-icons/fa6';
import { ErrorBoundary, focusInView, focusWentAway, LinkButton, MarkdownContent, useAccountTimeZone } from '@/Components/ui';
import { EVENT_WORDS } from './event-words';
import { EventReplay } from './EventReplay';
import { ReplayMedia } from './ReplayMedia';
import { TakeMeOut } from './TakeMeOut';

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

const titleClasses = 'scroll-mt-24 text-lg font-extrabold focus-visible:outline-2 focus-visible:outline-primary';

/**
 * The section "After the event": the replay, the notes, and what the team does with both. The server decides who gets what:
 * `replay` is null for a visitor, and `replay.team` is null for a reader who does not run the event. A cancelled event has no such
 * section: only the people who run it find its replay here. Whoever is in the replay, or was, finds "Take me out" under it (`replay.mine`, #1941).
 */
export function EventAfter({ communityCuid, spaceCuid, event, canUpdate, editHref, isFirst, now, onChanged }: EventAfterProps) {
  const section = useRef<HTMLElement>(null);
  // The section moves in the page. React gives the focus back to the control that had it, and the page stays where it was: the
  // control comes in view again
  const place = useRef(isFirst);
  useLayoutEffect(() => {
    if (place.current === isFirst) {
      return;
    }
    place.current = isFirst;
    const active = document.activeElement;
    if (active instanceof HTMLElement && section.current?.contains(active) === true) {
      focusInView(active);
    }
  }, [isFirst]);
  const { replay } = event;
  const ids = [communityCuid, spaceCuid, event.cuid] as const;
  const zone = useAccountTimeZone();
  const isOver = toDate(event.ends_at).getTime() <= now.getTime();
  // The film of a recording comes when it comes (#1940): also before the planned end, and when the event was cancelled after its session.
  // The people who run the event find it here then, and nothing else of the section
  const team = replay?.team ?? null;
  const hasFilm = team !== null && (team.source === 'recording' || (team.source === null && team.is_recorded));
  // Somebody waits for an answer (#1941): it is given here whatever happened with the event meanwhile
  const isAsked = (team?.requests ?? []).length > 0;
  // A link of a cancelled event is only shown. A film can be downloaded and deleted there too (EventReplay)
  const isOfCancelled = isOver && event.state === 'cancelled' && team?.state === 'ready' && !hasFilm && !isAsked;
  // The block of the people who run the event (EventReplay) says its changes itself
  const isTeamBlock = team !== null && ((isOver && event.state === 'published') || hasFilm || isAsked);
  // Whoever took themselves out does not see it for one moment more: the page brings the state of now a moment later
  const [leftOf, setLeftOf] = useState<EventReplayData | null>(null);
  const media = isOfCancelled
    ? team
    : isOver && event.state === 'published' && !isTeamBlock && replay?.state === 'published' && replay !== leftOf
      ? replay
      : null;

  // What a person watches can go away under their hands: it was taken back or deleted, or the event was cancelled. The title of the
  // section takes the focus then, or the one of the page when the section went away too. Without the focus in it, nothing moves
  const { showToast } = useAppData();
  const title = useRef<HTMLHeadingElement>(null);
  const focused = useRef<Element | null>(null);
  const state = replay?.state;
  const address = media === null ? null : (media.film?.url ?? media.url);
  const addressBefore = useRef(address);
  useEffect(() => {
    if (addressBefore.current === address) {
      return;
    }
    addressBefore.current = address;
    if (isTeamBlock || focused.current === null || focused.current.isConnected || !focusWentAway()) {
      return;
    }
    const heading = title.current ?? document.getElementById('event-title');
    if (heading !== null) {
      focusInView(heading);
    }
    const gone = state === 'again' ? EVENT_WORDS.replayAgain : EVENT_WORDS.replayGone;
    showToast({ severity: 'info', summary: address === null ? gone : EVENT_WORDS.replayIsAnother });
  }, [address, isTeamBlock, showToast, state]);
  // The replay that was made again comes back by itself: a screen reader says it
  const [isBack, setIsBack] = useState(false);
  const stateBefore = useRef(state);
  useEffect(() => {
    if (stateBefore.current !== state) {
      setIsBack(stateBefore.current === 'again' && state === 'published');
      stateBefore.current = state;
    }
  }, [state]);
  // Before the end of the event, the block of the team goes away with its recording: the title of the page takes the focus that was in it
  const hadBlock = useRef(isTeamBlock);
  useEffect(() => {
    const isGone = hadBlock.current && !isTeamBlock;
    hadBlock.current = isTeamBlock;
    const heading = document.getElementById('event-title');
    if (isGone && focused.current?.isConnected === false && focusWentAway() && heading !== null) {
      focusInView(heading);
    }
  }, [isTeamBlock]);
  const watched = media !== null && (
    <div
      onFocus={(focus) => {
        focused.current = focus.target;
      }}
    >
      <ReplayMedia ids={ids} media={media} title={event.title} onChanged={onChanged} />
    </div>
  );

  // A question that is open stays, with what is true now, when the replay goes away from the members under it: a person who is about to
  // press must not think that it is done. The words after such a press stay too, until the replay changes again
  const [held, setHeld] = useState<{ own: UserRecording; until: EventReplayData['state'] | null } | null>(null);
  const row = replay?.mine ?? null;
  const isHeld = row === null && held !== null && (held.until === null || held.until === state);
  const mine = isHeld ? held.own : row;
  // The words about themselves say that there is none any more
  const isGone = mine?.replay === 'deleted' || (mine?.replay === 'none' && mine.taken_out_at !== null);
  const wasHeld = useRef(false);
  useEffect(() => {
    // The question was closed without a press, and its button is gone
    if (wasHeld.current && mine === null && focusWentAway()) {
      const heading = title.current ?? document.getElementById('event-title');
      if (heading !== null) {
        focusInView(heading);
      }
    }
    wasHeld.current = isHeld;
  }, [isHeld, mine]);
  const takeMeOut = mine !== null && (
    <TakeMeOut
      own={mine}
      look={async () => {
        const now = await knowiiApiClient.communities.events.replay.get(...ids);
        return now.ok ? now.data.mine : null;
      }}
      onAsking={(isOpen) => {
        if (isOpen) {
          // The members have no replay when this row is the one that shows
          setHeld({ own: { ...mine, replay: 'not_published' }, until: null });
        } else {
          setHeld((before) => (before?.until === null ? null : before));
        }
      }}
      onOut={(out) => {
        setHeld(isHeld ? { own: out, until: replay?.state ?? null } : null);
        setLeftOf(replay);
        onChanged();
      }}
    />
  );

  if (!isOver && !isOfCancelled && !isTeamBlock) {
    return null;
  }
  if (isOfCancelled) {
    return (
      <section aria-labelledby="event-after-title" className="flex flex-col gap-4">
        <h2 ref={title} tabIndex={-1} id="event-after-title" className={titleClasses}>
          {EVENT_WORDS.replay}
        </h2>
        <p className="text-sm">{EVENT_WORDS.replayOfCancelled}</p>
        {watched}
      </section>
    );
  }
  if (isTeamBlock && replay !== null && (!isOver || event.state !== 'published')) {
    const notYet =
      event.state === 'published'
        ? EVENT_WORDS.replayPublishFrom(formatShortStart(event.ends_at, zone, now))
        : event.state === 'cancelled'
          ? isAsked
            ? EVENT_WORDS.replayCancelled
            : EVENT_WORDS.replayUntilRestored
          : EVENT_WORDS.replayPublishNever;
    return (
      <section
        ref={section}
        aria-labelledby="event-after-title"
        className="flex flex-col gap-4"
        onFocus={(focus) => {
          focused.current = focus.target;
        }}
      >
        <h2 ref={title} tabIndex={-1} id="event-after-title" className={titleClasses}>
          {EVENT_WORDS.replayBeforeEnd}
        </h2>
        <EventReplay
          ids={ids}
          title={event.title}
          replay={replay}
          team={team}
          onChanged={onChanged}
          notYet={notYet}
          isBefore={event.state === 'published'}
        />
        {takeMeOut}
      </section>
    );
  }
  if (event.state !== 'published') {
    return null;
  }
  const hasNotes = (event.notes_html ?? '') !== '';
  if (replay?.team == null && mine === null && (replay === null || replay.state === 'absent') && !hasNotes && !canUpdate) {
    return null;
  }

  return (
    <section ref={section} aria-labelledby="event-after-title" className="flex flex-col gap-4">
      <h2 ref={title} tabIndex={-1} id="event-after-title" className={titleClasses}>
        {EVENT_WORDS.afterEvent}
      </h2>
      {replay?.team != null ? (
        <EventReplay ids={ids} title={event.title} replay={replay} team={replay.team} onChanged={onChanged} />
      ) : (
        <>
          {watched}
          {replay?.state === 'again' && <p className="text-muted">{EVENT_WORDS.replayAgain}</p>}
          {/* Whoever is out, or whose replay is deleted, reads about this replay below, and not that one is planned */}
          {replay?.state === 'planned' && !isGone && (mine === null || mine.taken_out_at === null) && (
            <p className="text-muted">{EVENT_WORDS.replayPlanned}</p>
          )}
          {replay?.state === 'unavailable' && !isGone && <p className="text-muted">{EVENT_WORDS.replayUnavailable}</p>}
          <p role="status" className="sr-only">
            {isBack ? EVENT_WORDS.replayIsBack : null}
          </p>
        </>
      )}
      {takeMeOut}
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
