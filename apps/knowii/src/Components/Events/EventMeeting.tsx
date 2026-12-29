import type { SpaceEvent } from '@knowii/common';
import { safeHttpUrl } from '@knowii/common';
import { FaArrowUpRightFromSquare, FaLocationDot } from 'react-icons/fa6';
import { SignInPrompt, useIsVisitor } from '@/Components/Reader/Reader';
import { buttonClasses } from '@/Components/ui';
import { canStillJoin, isOver } from './event-state';
import { EVENT_WORDS } from './event-words';

export interface EventMeetingProps {
  event: Pick<SpaceEvent, 'can_view_location' | 'meeting_url' | 'has_room' | 'place' | 'can_answer' | 'state' | 'is_past' | 'ends_at'>;
  /**
   * The reader is a member of the community (a signed-in person who is not one reads a public space like a visitor)
   */
  isMember: boolean;
  now: Date;
  /**
   * The live room has a block of its own on this page (EventRoom): only the place is left here
   */
  hasRoomBlock?: boolean;
}

/**
 * Where the event happens (#1514, design 3.7 and 6.2 point 4). The server decides who gets the meeting address and the
 * place (`can_view_location`): this component hides nothing, it shows what it received.
 *
 * With them: "Join the meeting" (only an absolute http or https address becomes a link; it opens in a new tab and says
 * so), the place as text, or "Meeting address to come" when both are empty. The link stays for a cancelled event, in
 * the quiet look, and until 2 hours after the end of every event, because a session can run late (#1937). Then only the place is left,
 * and without a place the block goes. An event in a live room says so while it can happen, where no block of the room does (#1933). Without them: a visitor reads who the address is for and gets "Sign in"; a
 * signed-in person who is not a member reads the sentence alone; a member reads that it is for the members who answer
 * Yes (#1515), or who answered Yes when the event takes no answers any more. A member who answers Yes gets the address
 * with the next event that the page receives: nothing is computed here.
 */
export function EventMeeting({ event, isMember, now, hasRoomBlock = false }: EventMeetingProps) {
  const isVisitor = useIsVisitor();
  const canJoin = canStillJoin(event, now);
  const url = canJoin ? safeHttpUrl(event.meeting_url) : null;
  const canHappen = event.state !== 'cancelled' && !isOver(event, now);
  const place = event.place?.trim() ?? '';
  const forYes = event.has_room
    ? event.can_answer
      ? EVENT_WORDS.roomForYes
      : EVENT_WORDS.roomForYesClosed
    : event.can_answer
      ? EVENT_WORDS.meetingForYes
      : EVENT_WORDS.meetingForYesClosed;
  const saysRoom = event.has_room === true && canHappen && !hasRoomBlock;
  if (event.can_view_location && place === '' && !(event.has_room ? saysRoom : canJoin)) {
    return null;
  }

  return (
    <section
      aria-labelledby="event-meeting-title"
      className="flex flex-col items-start gap-3 rounded-xl border border-border bg-surface p-4"
    >
      <h2 id="event-meeting-title" className="text-lg font-extrabold">
        {EVENT_WORDS.meeting}
      </h2>
      {event.can_view_location ? (
        <>
          {url && (
            <a
              href={url}
              target="_blank"
              rel="noopener noreferrer"
              className={buttonClasses({ variant: canHappen ? 'primary' : 'secondary' })}
            >
              <FaArrowUpRightFromSquare aria-hidden="true" />
              {EVENT_WORDS.joinMeeting} <span className="sr-only">({EVENT_WORDS.opensInNewTab})</span>
            </a>
          )}
          {saysRoom && <p>{EVENT_WORDS.meetingInRoom}</p>}
          {place !== '' && (
            <p className="flex items-start gap-2 wrap-anywhere">
              <FaLocationDot aria-hidden="true" className="mt-1 shrink-0 text-muted" />
              <span>
                <span className="sr-only">{EVENT_WORDS.place}:</span> <span dir="auto">{place}</span>
              </span>
            </p>
          )}
          {!url && !event.has_room && place === '' && <p className="text-muted">{EVENT_WORDS.meetingToCome}</p>}
        </>
      ) : isVisitor ? (
        <>
          <p>{EVENT_WORDS.meetingForMembers}</p>
          <SignInPrompt>{EVENT_WORDS.signIn}</SignInPrompt>
        </>
      ) : (
        <p>{isMember ? forYes : EVENT_WORDS.meetingForMembers}</p>
      )}
    </section>
  );
}
