import type { KeyboardEvent, MouseEvent, ReactNode } from 'react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { ChatMessage, EventIds } from '@knowii/common';
import { HttpStatus, SESSION_CHAT_EVENTS, useSocket, useSocketHeard } from '@knowii/common';
import { FaVolumeHigh, FaXmark } from 'react-icons/fa6';
import { ChatRoom } from '@/Components/Chat/ChatRoom';
import { sessionChatBackend } from '@/Components/Chat/chat-backend';
import type { Feed, NewMessagesLine } from '@/Components/Chat/message-list';
import { MessageReads } from '@/Components/Chat/message-reads';
import { messageInAddress } from '@/Components/Notifications/notification-link';
import { useTabVisible } from '@/Components/Notifications/use-tab-visible';
import {
  Button,
  Drawer,
  Select,
  Spinner,
  Switch,
  cn,
  useAccountTimeZone,
  useCoarsePointer,
  useDiscardQuestion,
  useMediaQuery,
} from '@/Components/ui';
import { ROOM_WORDS, roomTime } from './room-words';

export interface ChatIds extends EventIds {
  communitySlug: string;
}

/**
 * Beside the pictures in a wide window, also a phone on its side, and under them in an upright one: the person sees who speaks, or the
 * shared screen, while they read. A rem is the text size of the reader: a phone with large text has no room for both, and it opens over them
 */
const BESIDE_QUERY = '(orientation: landscape) and (min-width: 41rem)';
const BELOW_QUERY = '(orientation: portrait) and (min-height: 38rem)';
export type ChatPlace = 'beside' | 'below' | 'over';
const CLOSE_ID = 'room-chat-close';
const COMPOSER_ID = 'chat-composer';
const ALOUD_KEY = 'room-chat-aloud';
const SOUND_KEY = 'room-chat-sound';
const SHARING_SOUND_KEY = 'room-chat-sound-sharing';

export interface RoomChatState {
  isOpen: boolean;
  open: () => void;
  close: () => void;
  place: ChatPlace;
  /**
   * What came while the chat was closed, and the last three of it, the newest at the end
   */
  newCount: number;
  /**
   * How many came while the chat was open and in view, since the person is in the room
   */
  seenCount: number;
  newest: readonly string[];
  sound: { isOn: boolean; set: (isOn: boolean) => void };
  /**
   * Where the line "3 new messages" stands, since the last opening
   */
  line: NewMessagesLine | null;
  /**
   * The message of the link that the person came with
   */
  goTo: { cuid: string; threadCuid: string | null } | null;
  /**
   * How many links the person followed: the messages start again at each one
   */
  links: number;
  /**
   * The chat shows this message: what comes after it is new
   */
  knows: (cuid: string) => void;
  /**
   * The open thread: it stays when the chat goes to another place
   */
  threadCuid: string | null;
  showsThread: (cuid: string | null) => void;
  /**
   * An image or a video waits in a field: the chat stays in its place, and `question` comes before it closes
   */
  holds: (holds: boolean) => void;
  question: ReactNode;
}

interface UseRoomChatOptions {
  ids: ChatIds;
  sessionCuid: string | null;
  meCuid: string;
  isSharing: boolean;
  /**
   * The newest message when the person pressed "Join". Null: there was none. Undefined: no answer
   */
  before: Promise<string | null | undefined> | null;
  /**
   * A link names a message that is deleted, or that this person may not read
   */
  onGone: () => void;
}

/**
 * Whether the chat of the open session is there, and what came while it was not (#1935). The page counts, the server does not: nothing of
 * a session is unread afterwards
 */
export function useRoomChat({ ids, sessionCuid, meCuid, isSharing, before, onGone }: UseRoomChatOptions): RoomChatState {
  const { communityCuid, spaceCuid, eventCuid } = ids;
  const backend = useMemo(() => sessionChatBackend({ communityCuid, spaceCuid, eventCuid }), [communityCuid, spaceCuid, eventCuid]);
  const [fresh, setFresh] = useState<readonly { cuid: string; isReply: boolean }[]>([]);
  const isBeside = useMediaQuery(BESIDE_QUERY);
  const isBelow = useMediaQuery(BELOW_QUERY);
  const wanted: ChatPlace = isBeside ? 'beside' : isBelow ? 'below' : 'over';
  const [{ place, width }, setPlace] = useState({ place: wanted, width: window.innerWidth });
  const [isHolding, setIsHolding] = useState(false);
  // Not while the person writes in a window of the same width: the keyboard of a phone makes it low, and the field must not go away then. A
  // phone that turns has another width
  if (place !== wanted && !isHolding && (width !== window.innerWidth || !document.activeElement?.closest('[data-room-chat]'))) {
    setPlace({ place: wanted, width: window.innerWidth });
  }
  const [isOpen, setIsOpen] = useState(false);
  const isSeen = useTabVisible();
  // The person is back, and the chat is open: they see it
  if (isOpen && isSeen && fresh.length > 0) {
    setFresh([]);
  }
  const [line, setLine] = useState<RoomChatState['line']>(null);
  const [seenCount, setSeenCount] = useState(0);
  // The page knows everything up to here: from a read of the list, or from the open chat. Not from a live message, which can come after a
  // missed one. Null: there was nothing yet. Undefined: no read worked, and nothing says what is new
  const newestKnown = useRef<string | null | undefined>(undefined);
  const knows = useCallback((cuid: string) => void (newestKnown.current = cuid), []);
  const channel = { type: 'session', communityCuid, eventCuid, sessionCuid: sessionCuid ?? '' } as const;
  // In the room, from the first moment to the last: an open chat hears the same channel, so nothing is lost while it opens and closes
  useSocket({
    channel,
    enabled: sessionCuid !== null,
    event: [...SESSION_CHAT_EVENTS],
    callback: (name, { message_cuid: cuid, parent_cuid: parentCuid }) => {
      if (name === 'session.message.created') {
        if (!isOpen || !isSeen) {
          // A read of the list can be faster than the channel
          setFresh((before) => (before.some((one) => one.cuid === cuid) ? before : [...before, { cuid, isReply: parentCuid !== null }]));
        } else {
          setSeenCount((count) => count + 1);
        }
      } else if (name === 'session.message.deleted') {
        setFresh((before) => before.filter((one) => one.cuid !== cuid));
      }
    },
  });
  // What was there before this person came is not new. What came after it is, also before the channel was ready, and while the connection
  // was lost
  const firstRead = useRef<Promise<void> | null>(null);
  const readNewest = async (countsNew: boolean) => {
    await firstRead.current;
    const from = newestKnown.current;
    const page = await backend.list();
    if (!page.ok) {
      return;
    }
    const { messages } = page.data;
    const missed = (from === undefined ? [] : messages)
      .slice(messages.findIndex((one) => one.cuid === from) + 1)
      .filter((one) => !one.deleted_at && one.author?.cuid !== meCuid);
    newestKnown.current = messages.at(-1)?.cuid ?? newestKnown.current ?? null;
    if (countsNew && !isOpen) {
      setFresh((before) => [
        ...before,
        ...missed.flatMap(({ cuid }) => (before.some((one) => one.cuid === cuid) ? [] : { cuid, isReply: false })),
      ]);
    }
  };
  useSocketHeard(channel, () => void readNewest(true), sessionCuid !== null);
  const [goTo, setGoTo] = useState<RoomChatState['goTo']>(null);
  const [links, setLinks] = useState(0);
  const [threadCuid, setThreadCuid] = useState<string | null>(null);
  const threadBefore = useRef<string | null>(null);
  const showsThread = useCallback((cuid: string | null) => {
    const before = threadBefore.current;
    threadBefore.current = cuid;
    setThreadCuid(cuid);
    // The person went on from the message of the link: a phone that turns does not bring them back to it
    setGoTo((now) => (cuid === before || (cuid !== null && cuid === now?.threadCuid) ? now : null));
  }, []);
  // What happens after the question about an image or a video that waits
  const goesOn = useRef<() => void>(() => undefined);
  const { leave, question } = useDiscardQuestion(isHolding, () => goesOn.current());
  const latestLeave = useRef(leave);
  useEffect(() => {
    latestLeave.current = leave;
  });
  const close = () => {
    goesOn.current = () => {
      setThreadCuid(null);
      setIsOpen(false);
    };
    leave();
  };
  // A line of the notifications or an email names a message of this session: the chat opens there. The page said already that the message
  // of the address is gone, when the person came with it
  const follow = async (says: boolean) => {
    const cuid = messageInAddress();
    if (cuid === null) {
      return;
    }
    const result = await backend.get(cuid);
    if (result.ok && !result.data.deleted_at && result.data.session?.cuid === sessionCuid) {
      const { parent_cuid: ofThread } = result.data;
      goesOn.current = () => {
        setGoTo({ cuid, threadCuid: ofThread });
        setLinks((count) => count + 1);
        setIsOpen(true);
      };
      latestLeave.current();
    } else if (says && (result.ok ? result.data.deleted_at : result.status === HttpStatus.NOT_FOUND)) {
      onGone();
    }
  };
  const hasStarted = useRef(false);
  useEffect(() => {
    if (sessionCuid === null || hasStarted.current) {
      return;
    }
    hasStarted.current = true;
    firstRead.current = before === null ? readNewest(false) : before.then((cuid) => void (newestKnown.current = cuid));
    void follow(false);
  });
  const latestFollow = useRef(follow);
  useEffect(() => {
    latestFollow.current = follow;
  });
  useEffect(() => {
    const onLink = () => void latestFollow.current(true);
    window.addEventListener('hashchange', onLink);
    return () => window.removeEventListener('hashchange', onLink);
  }, []);
  const open = useCallback(() => {
    const messages = fresh.filter((one) => !one.isReply);
    setLine(messages[0] ? { cuid: messages[0].cuid, count: messages.length, atLeast: false } : null);
    setFresh([]);
    setGoTo(null);
    setIsOpen(true);
  }, [fresh]);
  // A person who shares a screen looks at another window: on, until they turn it off. For the others: off, until they turn it on
  const [sounds, setSounds] = useState(() => ({ sharing: remembers(SHARING_SOUND_KEY) !== 'no', other: remembers(SOUND_KEY) === 'yes' }));
  const kind = isSharing ? 'sharing' : 'other';
  const isSoundOn = sounds[kind];
  const setSound = (isOn: boolean) => {
    setSounds({ ...sounds, [kind]: isOn });
    remember(isSharing ? SHARING_SOUND_KEY : SOUND_KEY, isOn ? 'yes' : 'no');
  };
  const heard = useRef(0);
  useEffect(() => {
    if (fresh.length > heard.current && isSoundOn) {
      playSound();
    }
    heard.current = fresh.length;
  }, [fresh.length, isSoundOn]);
  // The tab says it too, for a person who looks at another one
  const { length } = fresh;
  useEffect(() => {
    if (length === 0) {
      return undefined;
    }
    const { title } = document;
    document.title = `(${length > 9 ? '9+' : length}) ${title}`;
    return () => {
      document.title = title;
    };
  }, [length]);
  return {
    isOpen,
    open,
    close,
    place,
    newCount: length,
    seenCount,
    newest: fresh.slice(-3).map((one) => one.cuid),
    line,
    goTo,
    links,
    knows,
    threadCuid,
    showsThread,
    holds: setIsHolding,
    question,
    sound: { isOn: isSoundOn, set: setSound },
  };
}

function remembers(key: string): string | null {
  try {
    return localStorage.getItem(key);
  } catch {
    return null;
  }
}
function remember(key: string, value: string): void {
  try {
    localStorage.setItem(key, value);
  } catch {
    // For this time only
  }
}

/**
 * What a screen reader says by itself: the voices of the session come first, so the number, now and then, is what a person gets who
 * chose nothing
 */
export type Aloud = 'number' | 'each' | 'nothing';
const ALOUD: readonly Aloud[] = ['number', 'each', 'nothing'];
const SAYS_EVERY_MS = 30_000;
const SAYS_AFTER_MS = 2000;
export function useAloud(): [Aloud, (next: Aloud) => void] {
  const [aloud, setAloud] = useState<Aloud>(() => ALOUD.find((one) => one === remembers(ALOUD_KEY)) ?? 'number');
  return [
    aloud,
    (next) => {
      setAloud(next);
      remember(ALOUD_KEY, next);
    },
  ];
}

/**
 * "3 new messages in the chat", at most two times in a minute. While the chat is open too: `count` is null then, and `seenCount` goes on
 */
export function NewMessagesAloud({ count: waiting, seenCount, aloud }: { count: number | null; seenCount: number; aloud: Aloud }) {
  const [said, setSaid] = useState('');
  const last = useRef(0);
  // When the ones that wait are said. The next ones do not move it: else nobody hears anything while many people write
  const due = useRef<number | null>(null);
  // Of the ones that came into the open chat: said already, or read before
  const [isSaid, setIsSaid] = useState(seenCount);
  if (waiting !== null && isSaid !== seenCount) {
    setIsSaid(seenCount);
  }
  const count = waiting ?? seenCount - isSaid;
  const [wasOpen, setWasOpen] = useState(waiting === null);
  if (wasOpen !== (waiting === null)) {
    setWasOpen(waiting === null);
    setSaid('');
  }
  // Read, or not wanted: the words of before do not come back with the next message
  if (said !== '' && (waiting === 0 || aloud === 'nothing')) {
    setSaid('');
  }
  useEffect(() => {
    if (count === 0 || aloud === 'nothing') {
      due.current = null;
      return undefined;
    }
    // Three that come together are said together
    due.current ??= Math.max(Date.now() + SAYS_AFTER_MS, last.current + SAYS_EVERY_MS);
    const timer = setTimeout(
      () => {
        last.current = Date.now();
        due.current = null;
        // The same words twice are not said twice, and an open chat can have the same number again
        setSaid('');
        setTimeout(() => setSaid(ROOM_WORDS.newInChat(count)), 100);
        if (waiting === null) {
          setIsSaid(seenCount);
        }
      },
      Math.max(0, due.current - Date.now()),
    );
    return () => clearTimeout(timer);
  }, [count, aloud, seenCount, waiting]);
  return (
    <p role="status" className="sr-only">
      {said}
    </p>
  );
}

/**
 * A name, a mention and a link open in a new tab: this page is the room, and leaving it ends the session for this person
 */
const opensOutside = (event: MouseEvent<HTMLElement>): void => {
  const link = event.target instanceof Element ? event.target.closest<HTMLAnchorElement>('a[href]') : null;
  if (link && !link.closest('.image-gallery') && event.button === 0) {
    event.preventDefault();
    event.stopPropagation();
    window.open(link.href, '_blank', 'noopener');
  }
};

interface RoomChatProps {
  ids: ChatIds;
  sessionCuid: string;
  meCuid: string;
  chat: RoomChatState;
  /**
   * The microphone: over the pictures, the bar of the room is behind the chat
   */
  microphone: ReactNode;
  /**
   * Who speaks, where the chat takes the place of the picture or of the name
   */
  speaker: string | null;
  isWholeScreenShown: boolean;
  aloud: Aloud;
  /**
   * The connection to the room is lost. Over the pictures, the chat hides the words of the room
   */
  isAway: boolean;
  onRefused: () => void;
}

function Messages({ ids, sessionCuid, meCuid, chat, aloud, isWholeScreenShown, onRefused }: Omit<RoomChatProps, 'microphone' | 'speaker'>) {
  const [first, setFirst] = useState<Feed | 'failed' | null>(null);
  const [tries, setTries] = useState(0);
  const isTouch = useCoarsePointer();
  const zone = useAccountTimeZone();
  const { communityCuid, spaceCuid, eventCuid, communitySlug } = ids;
  const backend = useMemo(() => sessionChatBackend({ communityCuid, spaceCuid, eventCuid }), [communityCuid, spaceCuid, eventCuid]);
  const { goTo, knows, threadCuid, showsThread, holds } = chat;
  const cameBefore = useRef<string[]>([]);
  useSocket({
    channel: { type: 'session', communityCuid, eventCuid, sessionCuid },
    event: ['session.message.created'],
    enabled: first === null || first === 'failed',
    callback: (_, { message_cuid: cuid, parent_cuid: parentCuid }) => {
      if (parentCuid === null) {
        cameBefore.current.push(cuid);
      }
    },
  });
  // The line stays where it was when the chat opened
  const [line] = useState(chat.line);
  useEffect(() => {
    let isGone = false;
    void backend.list().then((result) => {
      if (!isGone) {
        setFirst(result.ok ? result.data : 'failed');
      }
    });
    return () => {
      isGone = true;
    };
  }, [backend, tries]);

  // A person with a keyboard opens it to write. With a finger, the keyboard of the phone stays closed
  const isThere = first !== null && first !== 'failed';
  useEffect(() => {
    if (!isThere || isTouch || goTo) {
      return;
    }
    const { activeElement } = document;
    if (
      activeElement === null ||
      activeElement === document.body ||
      activeElement.id === CLOSE_ID ||
      !activeElement.closest('[data-room-chat]')
    ) {
      const field = document.getElementById(COMPOSER_ID);
      field?.focus({ preventScroll: true });
      if (field instanceof HTMLTextAreaElement) {
        // Behind the words that wait there
        field.setSelectionRange(field.value.length, field.value.length);
      }
    }
  }, [isThere, isTouch, goTo]);

  if (first === 'failed') {
    return (
      <div role="alert" className="flex flex-col items-start gap-2 p-4">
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
  if (first === null) {
    return <Spinner label="Loading the messages" />;
  }
  // More came than one page has: the line stands over the first one that is there, and the older ones are above it
  const [oldest] = first.messages;
  const isAbove = line !== null && first.hasMore && !first.messages.some((one) => one.cuid === line.cuid);
  const newLine = isAbove && oldest ? { ...line, cuid: oldest.cuid } : line;
  return (
    <div className="flex min-h-0 grow flex-col gap-2 p-2" onClickCapture={opensOutside}>
      {isWholeScreenShown && <p className="shrink-0 rounded-lg bg-warning/15 px-3 py-1.5 text-sm">{ROOM_WORDS.chatIsShown}</p>}
      <ChatRoom
        isPanel
        communityCuid={communityCuid}
        communitySlug={communitySlug}
        label={ROOM_WORDS.chat}
        composerLabel={ROOM_WORDS.writeInChat}
        backend={backend}
        live={{ type: 'session', communityCuid, eventCuid, sessionCuid }}
        initialMessages={first.messages}
        hasMore={first.hasMore}
        firstUnreadCuid={newLine?.cuid ?? null}
        newLine={newLine}
        isQuiet={aloud !== 'each'}
        {...{ goTo, cameBefore, onRefused }}
        startThreadCuid={threadCuid}
        onThread={showsThread}
        onHolds={holds}
        onNewest={knows}
        timeOf={(date) => roomTime(date, zone)}
        currentUserCuid={meCuid}
        canWrite
        canReact
        readers={null}
        presence={NOBODY}
      />
    </div>
  );
}

export const NOBODY = {
  channel: null,
  visible: false,
  fetchMembers: () => Promise.resolve({ ok: true as const, data: [], message: '' }),
  showHereNow: false,
};

/**
 * The chat of a live session (#1935): beside the pictures where there is room for both, else over them
 */
export function RoomChat({ microphone, speaker, ...props }: RoomChatProps) {
  const { chat } = props;
  const isTouch = useCoarsePointer();
  useEffect(() => {
    if (chat.isOpen && chat.place !== 'over' && isTouch) {
      document.getElementById(CLOSE_ID)?.focus({ preventScroll: true });
    }
  }, [chat.isOpen, chat.place, isTouch]);

  if (chat.place === 'over') {
    return (
      <Drawer
        side="right"
        open={chat.isOpen}
        onClose={chat.close}
        title={ROOM_WORDS.chat}
        closeLabel={ROOM_WORDS.closeChat}
        action={microphone}
        isBare
      >
        <div data-room-chat="" className="flex min-h-0 grow flex-col">
          {props.isAway && <p className="bg-warning/15 px-4 py-1.5 text-sm font-bold">{ROOM_WORDS.again}</p>}
          {speaker !== null && (
            <div className="border-b border-border px-4 py-1">
              <Speaker name={speaker} />
            </div>
          )}
          <Messages key={chat.links} {...props} />
          {chat.question}
        </div>
      </Drawer>
    );
  }
  if (!chat.isOpen) {
    return null;
  }
  const onKeyDown = (event: KeyboardEvent<HTMLElement>) => {
    if (event.key === 'Escape' && !event.defaultPrevented && event.currentTarget.contains(event.target as Node)) {
      event.preventDefault();
      chat.close();
    }
  };
  return (
    // As high as the room that is left, whatever it holds
    <div
      className={cn(
        'relative',
        chat.place === 'beside' ? 'w-72 shrink-0 lg:w-88 [@media(width>=100rem)]:w-104' : 'min-h-40 grow [@media(height>=30rem)]:min-h-64',
      )}
    >
      <section
        aria-labelledby="room-chat-title"
        data-room-chat=""
        onKeyDown={onKeyDown}
        className="absolute inset-0 flex flex-col overflow-hidden rounded-xl border border-border bg-surface"
      >
        <div className="flex items-center justify-between gap-2 border-b border-border py-1 pr-1 pl-4">
          <div className="flex min-w-0 flex-col">
            <h2 id="room-chat-title" className="text-base leading-5 font-extrabold">
              {ROOM_WORDS.chat}
            </h2>
            {speaker === null ? (
              <p className="text-xs leading-4 text-muted large-text:hidden [@media(height<30rem)]:hidden">{ROOM_WORDS.chatStays}</p>
            ) : (
              <Speaker name={speaker} />
            )}
          </div>
          <button
            id={CLOSE_ID}
            type="button"
            onClick={chat.close}
            aria-label={ROOM_WORDS.closeChat}
            className="flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-lg text-muted hover:bg-overlay/10 hover:text-primary"
          >
            <FaXmark aria-hidden="true" className="size-5" />
          </button>
        </div>
        <Messages key={chat.links} {...props} />
        {chat.question}
      </section>
    </div>
  );
}

// A screen reader hears who speaks
const Speaker = ({ name }: { name: string }) => (
  <span aria-hidden="true" className="flex min-w-0 items-center gap-1.5 text-xs leading-4 font-bold">
    <FaVolumeHigh className="shrink-0 text-success" />
    <span dir="auto" className="truncate">
      {name}
    </span>
  </span>
);

const SOUND_GAP_MS = 8000;
let lastSound = 0;

/**
 * Two soft tones, for the ears of this person only: the microphone and the shared screen do not send them
 */
function playSound(): void {
  if (Date.now() - lastSound < SOUND_GAP_MS) {
    return;
  }
  lastSound = Date.now();
  const context = new AudioContext();
  [660, 880].forEach((frequency, at) => {
    const tone = context.createOscillator();
    const volume = context.createGain();
    const start = context.currentTime + at * 0.14;
    tone.frequency.value = frequency;
    volume.gain.setValueAtTime(0, start);
    volume.gain.linearRampToValueAtTime(0.06, start + 0.02);
    volume.gain.exponentialRampToValueAtTime(0.0001, start + 0.3);
    tone.connect(volume).connect(context.destination);
    tone.start(start);
    tone.stop(start + 0.32);
  });
  setTimeout(() => void context.close(), 900);
}

/**
 * The newest messages in the card "You share your screen": this person looks at what they show, and the number on a button is too small.
 * Three, so that a question does not go away with the next "Thank you"
 */
export function NewestMessages({ ids, chat }: { ids: ChatIds; chat: RoomChatState }) {
  const zone = useAccountTimeZone();
  const { communityCuid, spaceCuid, eventCuid } = ids;
  const { newest, newCount } = chat;
  const [loaded, setLoaded] = useState<ReadonlyMap<string, ChatMessage>>(new Map());
  const asked = useRef(new Set<string>());
  const reads = useMemo(
    () => new MessageReads(sessionChatBackend({ communityCuid, spaceCuid, eventCuid })),
    [communityCuid, spaceCuid, eventCuid],
  );
  useEffect(() => {
    newest.forEach((cuid) => {
      if (asked.current.has(cuid)) {
        return;
      }
      asked.current.add(cuid);
      void reads.read(cuid).then((result) => {
        if (result.ok) {
          setLoaded((before) => new Map(before).set(cuid, result.data));
        }
      });
    });
  }, [newest, reads]);
  const shown = chat.isOpen ? [] : newest.flatMap((cuid) => loaded.get(cuid) ?? []);

  return (
    <div className="mt-3 flex w-full max-w-md flex-col items-center gap-3 [@media(width>=100rem)]:max-w-2xl [@media(width>=100rem)]:text-xl">
      {shown.length > 0 && (
        <section
          aria-labelledby="room-newest"
          className="flex w-full flex-col gap-2 rounded-xl border-2 border-primary bg-surface p-3 text-left"
        >
          <h3 id="room-newest" className="font-extrabold">
            {ROOM_WORDS.newInChat(newCount)}
          </h3>
          <ul className="flex flex-col gap-1.5">
            {shown.map((message) => (
              <li key={message.cuid} className="line-clamp-2 wrap-anywhere">
                <strong dir="auto">{message.author?.name ?? 'Deleted member'}</strong>{' '}
                <span className="text-[0.8em] text-muted">{roomTime(message.created_at, zone)}</span> <span dir="auto">{message.body}</span>
              </li>
            ))}
          </ul>
          <Button size="sm" variant="secondary" className="self-start max-sm:h-11" onClick={chat.open}>
            {ROOM_WORDS.openChat}
          </Button>
        </section>
      )}
      <SoundSwitch chat={chat} />
    </div>
  );
}

const SoundSwitch = ({ chat }: { chat: RoomChatState }) => (
  <Switch label={ROOM_WORDS.chatSound} checked={chat.sound.isOn} onChange={chat.sound.set} />
);

/**
 * In "More": how the chat calls a person
 */
export function ChatSettings({ chat, aloud, onAloud }: { chat: RoomChatState; aloud: Aloud; onAloud: (next: Aloud) => void }) {
  return (
    <section aria-labelledby="room-chat-settings" className="flex flex-col gap-3 border-t border-border pt-4">
      <h3 id="room-chat-settings" className="font-bold">
        {ROOM_WORDS.chat}
      </h3>
      <SoundSwitch chat={chat} />
      <div>
        <label htmlFor="room-chat-aloud" className="mb-1 block text-sm font-bold">
          {ROOM_WORDS.aloud}
        </label>
        <Select
          id="room-chat-aloud"
          options={ALOUD.map((value) => ({ value, label: ROOM_WORDS.aloudChoices[value] }))}
          value={aloud}
          onChange={(next) => onAloud(next ?? 'number')}
        />
      </div>
    </section>
  );
}
