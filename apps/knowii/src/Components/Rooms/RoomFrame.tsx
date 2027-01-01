import type { KeyboardEvent } from 'react';
import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { Dialog, DialogPanel, DialogTitle } from '@headlessui/react';
import type { Author, DateInput } from '@knowii/common';
import { FaArrowLeft } from 'react-icons/fa6';
import { Button } from '@/Components/ui';
import { sessionChatBackend } from '@/Components/Chat/chat-backend';
import { Door } from './Door';
import { Room } from './Room';
import type { ChatIds } from './RoomChat';
import type { RoomSession } from './room-session';
import { ROOM_WORDS } from './room-words';
import { useWayBack } from './use-way-back';

export interface RoomFrameProps {
  session: RoomSession;
  title: string;
  /**
   * The start in a short line
   */
  when: string;
  endsAt: DateInput;
  me: Author;
  hostName: string | null;
  /**
   * Of the people who can record, the host reads the reminder first
   */
  hostCuid?: string | null;
  chatIds: ChatIds;
}

// Null: there is no message yet. Undefined: the read did not work
const newestMessage = async (ids: ChatIds): Promise<string | null | undefined> => {
  const page = await sessionChatBackend(ids).list();
  return page.ok ? (page.data.messages.at(-1)?.cuid ?? null) : undefined;
};

/**
 * The door, then the live room, over the whole page of the event (#1933). The page behind it is inert, so no press leads out of the room
 * by mistake. "Back" of the browser closes the door, and asks first in the room
 */
export function RoomFrame({ session, title, when, endsAt, me, hostName, hostCuid = null, chatIds }: RoomFrameProps) {
  const { step, connection } = useSyncExternalStore(session.subscribe, session.getState);
  const heading = useRef<HTMLHeadingElement>(null);
  const [backPresses, setBackPresses] = useState(0);
  const isIn = step === 'in' && connection !== null;

  // What is in the chat at the press of "Join": what comes after it is new to this person, also while they go in
  const [chatBefore, setChatBefore] = useState<ReturnType<typeof newestMessage> | null>(null);
  const [stepBefore, setStepBefore] = useState(step);
  if (step !== stepBefore) {
    setStepBefore(step);
    if (step === 'joining') {
      setChatBefore(newestMessage(chatIds));
    }
  }

  useWayBack(step !== 'page', () => (isIn ? setBackPresses((count) => count + 1) : session.toPage()));

  useEffect(() => {
    if (!isIn) {
      return;
    }
    // The title of the room takes the focus when the door goes
    document.getElementById('room-title')?.focus();
    const ask = (event: BeforeUnloadEvent) => event.preventDefault();
    window.addEventListener('beforeunload', ask);
    return () => window.removeEventListener('beforeunload', ask);
  }, [isIn]);

  // Escape closes nothing in the room, but Headless UI takes the focus away before it asks. The windows of the room are children of it in
  // React only, not in the document: Escape still closes them
  const keepsFocus = (event: KeyboardEvent<HTMLElement>) => {
    if (isIn && event.key === 'Escape' && event.target instanceof Node && event.currentTarget.contains(event.target)) {
      event.preventDefault();
    }
  };

  if (step === 'page') {
    return null;
  }
  return (
    <Dialog open onClose={() => (isIn ? undefined : session.toPage())} initialFocus={heading} className="relative z-50">
      <DialogPanel onKeyDown={keepsFocus} className="fixed inset-0 flex h-dvh flex-col bg-background text-primary">
        {isIn ? (
          <Room {...{ session, connection, title, endsAt, me, hostCuid, backPresses, chatIds, chatBefore }} />
        ) : (
          <div className="grow overflow-y-auto overscroll-contain">
            <div className="mx-auto flex w-full max-w-5xl items-center gap-2 px-2 pt-2 md:px-4 md:pt-4">
              <Button
                variant="ghost"
                size="sm"
                className="max-md:size-11 max-md:px-0"
                leftIcon={<FaArrowLeft aria-hidden="true" />}
                onClick={session.toPage}
              >
                <span className="max-md:sr-only">{ROOM_WORDS.back}</span>
              </Button>
              <div className="min-w-0 grow">
                <DialogTitle
                  as="h2"
                  ref={heading}
                  tabIndex={-1}
                  dir="auto"
                  className="rounded-sm text-lg leading-6 font-extrabold wrap-anywhere focus-visible:outline-2 focus-visible:outline-primary md:text-2xl md:leading-8"
                >
                  <span className="sr-only">{ROOM_WORDS.door}: </span>
                  {title}
                </DialogTitle>
                <p className="mt-1 text-sm text-muted">{when}</p>
              </div>
            </div>
            <Door {...{ session, me, hostName, endsAt }} />
          </div>
        )}
      </DialogPanel>
    </Dialog>
  );
}
