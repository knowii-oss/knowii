import { useEffect, useMemo, useState } from 'react';
import type { ChatMessage, SessionMessages } from '@knowii/common';
import { ChatRoom } from '@/Components/Chat/ChatRoom';
import { sessionChatBackend } from '@/Components/Chat/chat-backend';
import { Button, Spinner, useAccountTimeZone } from '@/Components/ui';
import type { ChatIds } from './RoomChat';
import { NOBODY } from './RoomChat';
import { ROOM_WORDS, doorTime, roomTime } from './room-words';

export interface SessionLogProps {
  ids: ChatIds;
  meCuid: string;
  /**
   * The message of a link, with its thread. Null: from the first message on
   */
  goTo: { cuid: string; threadCuid: string | null } | null;
  /**
   * The messages are in the page
   */
  onThere: () => void;
}

/**
 * What people wrote in the live sessions of an event (#1935), in the order of time. A file of its own, with the chat: it comes when a
 * person opens the section
 */
export function SessionLog({ ids, meCuid, goTo, onThere }: SessionLogProps) {
  const zone = useAccountTimeZone();
  const { communityCuid, spaceCuid, eventCuid, communitySlug } = ids;
  const backend = useMemo(() => sessionChatBackend({ communityCuid, spaceCuid, eventCuid }), [communityCuid, spaceCuid, eventCuid]);
  const [first, setFirst] = useState<SessionMessages | 'failed' | null>(null);
  const [tries, setTries] = useState(0);
  const start = goTo?.threadCuid ?? goTo?.cuid ?? 'first';
  useEffect(() => {
    let isGone = false;
    void backend.listOn?.({ start }).then((result) => {
      if (!isGone) {
        setFirst(result.ok ? result.data : 'failed');
      }
    });
    return () => {
      isGone = true;
    };
  }, [backend, start, tries]);
  const isThere = first !== null;
  useEffect(() => {
    if (isThere) {
      onThere();
    }
  }, [isThere, onThere]);

  if (first === null) {
    return <Spinner label="Loading the messages" />;
  }
  if (first === 'failed') {
    return (
      <div role="alert" className="flex items-center gap-2">
        The messages did not load.
        <Button
          variant="secondary"
          size="sm"
          onClick={() => {
            setFirst(null);
            setTries((count) => count + 1);
          }}
        >
          Try again
        </Button>
      </div>
    );
  }
  const partOf = ({ session }: ChatMessage) => (session ? ROOM_WORDS.sessionOf(doorTime(session.opened_at, zone, new Date())) : null);
  return (
    <div className="flex h-[min(80dvh,40rem)] flex-col">
      <ChatRoom
        isPast
        isQuiet
        {...{ communityCuid, communitySlug, backend, goTo, partOf }}
        label={ROOM_WORDS.chat}
        composerLabel={ROOM_WORDS.writeInChat}
        live={{ type: 'session', communityCuid, eventCuid, sessionCuid: '' }}
        initialMessages={first.messages}
        hasMore={first.hasMore}
        hasNewer={first.hasNewer}
        firstUnreadCuid={null}
        timeOf={(date) => roomTime(date, zone)}
        currentUserCuid={meCuid}
        canWrite={false}
        canReact={false}
        canEditOwn={false}
        readers={null}
        presence={NOBODY}
      />
    </div>
  );
}
