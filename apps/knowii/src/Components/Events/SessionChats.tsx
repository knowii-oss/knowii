import { Suspense, lazy, useCallback, useEffect, useRef, useState } from 'react';
import { HttpStatus, knowiiApiClient } from '@knowii/common';
import { FaChevronDown } from 'react-icons/fa6';
import { messageInAddress } from '@/Components/Notifications/notification-link';
import type { ChatIds } from '@/Components/Rooms/RoomChat';
import type { SessionLogProps } from '@/Components/Rooms/SessionLog';
import { ErrorBoundary, Spinner, cn } from '@/Components/ui';
import { EVENT_WORDS } from './event-words';

const SessionLog = lazy(async () => ({ default: (await import('@/Components/Rooms/SessionLog')).SessionLog }));
const TITLE_ID = 'session-chats-title';
const BUTTON_ID = 'session-chats-button';

export interface SessionChatsProps {
  ids: ChatIds;
  meCuid: string;
  /**
   * How many messages the reader reads (`chat_count`)
   */
  count: number;
  /**
   * This tab is in the room, which shows the same messages and follows the same links
   */
  isInRoom: boolean;
  /**
   * How many times the person asked for it from another place of the page
   */
  asks: number;
}

/**
 * The chat of the live sessions on the page of an event (#1935): a closed section with its number. The messages, and the code that shows
 * them, come when it opens: with a press, from the block of the session that is over, or with a link to a message.
 *
 * A message that is deleted and one that the reader may not read get the same sentence: it does not say which of the two it is
 */
export function SessionChats({ ids, meCuid, count, isInRoom, asks }: SessionChatsProps) {
  const [isOpen, setIsOpen] = useState(false);
  const [goTo, setGoTo] = useState<SessionLogProps['goTo']>(null);
  const [isGone, setIsGone] = useState(false);
  const { communityCuid, spaceCuid, eventCuid } = ids;

  const latest = useRef(isInRoom);
  useEffect(() => {
    latest.current = isInRoom;
  });
  useEffect(() => {
    const follow = async () => {
      const cuid = messageInAddress();
      if (latest.current || cuid === null) {
        return;
      }
      const result = await knowiiApiClient.communities.events.chat.get({ communityCuid, spaceCuid, eventCuid }, cuid);
      if (messageInAddress() !== cuid) {
        return;
      }
      if (result.ok && !result.data.deleted_at) {
        setIsGone(false);
        setGoTo({ cuid, threadCuid: result.data.parent_cuid });
        setIsOpen(true);
      } else if (result.ok || result.status === HttpStatus.NOT_FOUND) {
        setIsGone(true);
      }
    };
    void follow();
    // A line of the notifications panel
    const onLink = () => void follow();
    window.addEventListener('hashchange', onLink);
    return () => window.removeEventListener('hashchange', onLink);
  }, [communityCuid, spaceCuid, eventCuid]);
  useEffect(() => {
    if (isGone) {
      document.getElementById(TITLE_ID)?.scrollIntoView({ block: 'center' });
    }
  }, [isGone]);

  const [asksBefore, setAsksBefore] = useState(asks);
  if (asks !== asksBefore) {
    setAsksBefore(asks);
    setGoTo(null);
    setIsOpen(true);
  }
  const comesToTop = useRef(false);
  const toTop = () => document.getElementById(TITLE_ID)?.scrollIntoView({ block: 'start' });
  useEffect(() => {
    if (asks > 0) {
      comesToTop.current = true;
      document.getElementById(BUTTON_ID)?.focus({ preventScroll: true });
      toTop();
    }
  }, [asks]);
  const onThere = useCallback(() => {
    // The page is long enough only now
    if (comesToTop.current) {
      comesToTop.current = false;
      toTop();
    }
  }, []);

  if (isInRoom || (count === 0 && !isGone)) {
    return null;
  }
  return (
    <section aria-labelledby={TITLE_ID} className="mt-6 flex flex-col gap-3 border-t border-border pt-4">
      <h2 id={TITLE_ID} className="scroll-mt-4 text-lg font-extrabold">
        {count === 0 ? (
          EVENT_WORDS.chatOfSessions
        ) : (
          <button
            id={BUTTON_ID}
            type="button"
            aria-expanded={isOpen}
            aria-controls="session-chats"
            onClick={() => {
              setGoTo(null);
              setIsOpen(!isOpen);
            }}
            className="flex min-h-11 w-full cursor-pointer items-center justify-between gap-3 rounded-lg text-left hover:bg-overlay/5"
          >
            {EVENT_WORDS.chatOfSessions} ({count})
            <FaChevronDown
              aria-hidden="true"
              className={cn('shrink-0 text-muted transition-transform motion-reduce:transition-none', isOpen && 'rotate-180')}
            />
          </button>
        )}
      </h2>
      <p role="status" className="empty:sr-only">
        {isGone && EVENT_WORDS.messageGone}
      </p>
      <div id="session-chats" hidden={!isOpen} className="flex flex-col">
        {isOpen && (
          <ErrorBoundary variant="block" label={EVENT_WORDS.chatOfSessions}>
            <Suspense fallback={<Spinner label="Loading the messages" />}>
              {/* Another link starts it again at its message */}
              <SessionLog key={goTo?.cuid ?? ''} {...{ ids, meCuid, goTo, onThere }} />
            </Suspense>
          </ErrorBoundary>
        )}
      </div>
    </section>
  );
}
