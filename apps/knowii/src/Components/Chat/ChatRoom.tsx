import type { ReactNode } from 'react';
import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import type { Author, ApiResult, ChatMessage, ContentRemovalInput, PresenceMember, ReactionSummary } from '@knowii/common';
import { CONVERSATION_EVENTS, SESSION_CHAT_EVENTS, useAppData, usePresence, useSocket, useSocketHeardAgain } from '@knowii/common';
import { FaArrowDown } from 'react-icons/fa6';
import { contentMenuButton } from '@/Components/Content/ContentMenu';
import { DeleteContentDialog } from '@/Components/Moderation/DeleteContentDialog';
import type { RemovalErrors } from '@/Components/Moderation/removal-errors';
import { removalErrorsOf } from '@/Components/Moderation/removal-errors';
import { HereNowButton } from '@/Components/Presence/HereNowButton';
import { messageInAddress } from '@/Components/Notifications/notification-link';
import type { FollowSpace } from '@/Components/Notifications/thread-follow-words';
import { useTabVisible } from '@/Components/Notifications/use-tab-visible';
import { TypingIndicator } from '@/Components/Presence/TypingIndicator';
import {
  Button,
  cn,
  EmptyState,
  LoadMoreButton,
  useCoarsePointer,
  useDiscardQuestion,
  useFocusAfterRender,
  useMediaQuery,
} from '@/Components/ui';
import { focusInView } from '@/Components/ui/use-focus-after-render';
import { RETURN_DELAY_MS } from '@/Components/ui/use-return-focus';
import type { ChatComposerProps } from './ChatComposer';
import { ChatComposer } from './ChatComposer';
import { ChatEditComposer } from './ChatEditComposer';
import { LostEdit } from './UnsentWords';
import { ChatMessageItem } from './ChatMessageItem';
import { ThreadPanel } from './ThreadPanel';
import type { ChatBackend } from './chat-backend';
import type { Feed, NewestMessages, NewMessagesLine } from './message-list';
import {
  catchUp,
  caughtUpText,
  leavingCount,
  newMessagesLine,
  newMessagesText,
  OLDER_NOT_SHOWN_TEXT,
  ReceivedMessages,
  withLiveMessage,
  withOlder,
  withReactions,
} from './message-list';
import { THREAD_COLUMN_QUERY } from './thread-column';
import type { Readers } from '@/Components/Spaces/readers';
import { chatPlaceholder } from '@/Components/Spaces/readers-words';
import type { TypedText } from '@/typed-texts';
import { textsOf } from '@/typed-texts';
import { MessageReads } from './message-reads';
import { Finger } from './finger';
import { answerInTime, useMissedMessages } from './use-missed-messages';
import { useOpenThread } from './use-open-thread';
import { ROOM_HEIGHT, useRoomTop } from './use-room-top';
import { isOutOfView, useStickToBottom } from './use-stick-to-bottom';
import { threadInAddress, useThreadAddress } from './use-thread-address';

// The live channel of the room: the channel of the chat space, of the conversation (#1186), or of the open session of an event (#1935)
export type ChatRoomLive =
  | { type: 'space'; communityCuid: string; spaceCuid: string }
  | { type: 'conversation'; conversationCuid: string }
  | { type: 'session'; communityCuid: string; eventCuid: string; sessionCuid: string };

const LIVE_EVENTS = {
  space: () => [...SPACE_MESSAGE_EVENTS],
  conversation: () => [...CONVERSATION_EVENTS],
  session: () => [...SESSION_CHAT_EVENTS],
} as const;
// Where the typed words are. The ones of a session stay with its event: they are still there when the session is over
const cuidOfLive = (live: ChatRoomLive): string =>
  live.type === 'space' ? live.spaceCuid : live.type === 'session' ? live.eventCuid : live.conversationCuid;

export interface ChatRoomProps {
  communityCuid: string;
  communitySlug: string;
  // The name of the room for screen readers ("Chat of General") and the label of the message field ("Message General")
  label: string;
  composerLabel: string;
  backend: ChatBackend;
  live: ChatRoomLive;
  /**
   * It fills the panel of a live room (#1935). A thread takes the place of the messages, and not a place in the address. Why a message was
   * not sent stands beside its words, and names lead nowhere: the way to a profile leads out of the session
   */
  isPanel?: boolean;
  /**
   * What people wrote in the sessions of an event, on its page (#1935): to read only, from the first message on, and nothing comes live
   */
  isPast?: boolean;
  /**
   * The words of the part of the log that a message is of: a line stands before the first message of each part
   */
  partOf?: (message: ChatMessage) => string | null;
  /**
   * New messages come without a word of a screen reader: people speak at the same time
   */
  isQuiet?: boolean;
  /**
   * The line over the first unread message, with their number
   */
  newLine?: NewMessagesLine | null;
  /**
   * The hour of a message, in place of "2 minutes ago"
   */
  timeOf?: (date: Date) => string;
  /**
   * The message of a link, with its thread: the reader starts there
   */
  goTo?: { cuid: string; threadCuid: string | null } | null;
  /**
   * In a panel: the thread that is open first, and each time that another one opens or the open one closes
   */
  startThreadCuid?: string | null;
  onThread?: (cuid: string | null) => void;
  /**
   * In a panel: whether an image or a video waits in a field. It goes with the field, and the words do not
   */
  onHolds?: (holds: boolean) => void;
  /**
   * What came live while the first messages were on their way
   */
  cameBefore?: { current: string[] };
  /**
   * The newest message that the reader has
   */
  onNewest?: (cuid: string) => void;
  /**
   * The server did not take a message: the page around it asks again what is open
   */
  onRefused?: () => void;
  initialMessages: ChatMessage[];
  hasMore: boolean;
  hasNewer?: boolean;
  // The first message after the last one the member read: the "new messages" line goes before it
  firstUnreadCuid: string | null;
  currentUserCuid: string | null;
  canWrite: boolean;
  canReact: boolean;
  // False in a conversation where the member may no longer write: no "Edit" on their own messages. A chat space leaves it out
  canEditOwn?: boolean | undefined;
  // Who can read the messages of a chat space now (`readersOf`). Null: the page says it (a conversation of direct messages)
  readers: Readers | null;
  // The people of a conversation of direct messages, for the report of a message (#1394). Absent in a chat space
  participants?: Author[] | undefined;
  // A member of the community of a chat space can follow, mute or stop following a thread (#1497)
  follow?: FollowSpace | undefined;
  audience?: ChatComposerProps['audience'];
  // Why the member cannot write, shown instead of the field (a block, direct messages turned off)
  readOnlyReason?: ReactNode;
  /**
   * Presence (#1187): the presence channel of the room (null: none), the list for hidden members, and whether to show
   * who is here (chat spaces) or only who types (conversations)
   */
  presence: {
    channel: string | null;
    visible: boolean;
    fetchMembers: () => Promise<ApiResult<PresenceMember[]>>;
    showHereNow: boolean;
  };
}

const SPACE_MESSAGE_EVENTS = [
  'space.message.created',
  'space.message.updated',
  'space.message.deleted',
  'space.reactions.changed',
] as const;

// Pages of older messages that a link from a notification may load to reach its message (#1484)
const JUMP_MAX_PAGES = 10;
const NO_FRAME = { current: null };
// "Load more messages" looks past so many messages that are gone from the server
const MOST_GONE = 10;
const JUMP_IN_THREAD_DELAY_MS = 300;
// How long the log is not live when older messages come: a screen reader looks at the change a little after it
const QUIET_MS = 1000;

type Place = 'room' | 'thread';

// The answers that say that this reader has no such message: nothing is missing
const GONE_STATUSES = [403, 404, 422];

// A deleted message names nobody and is never unread. The message of a closed account names nobody too, and can be unread
const newestOfOthers = (list: ChatMessage[], currentUserCuid: string | null) =>
  list.findLast((message) => !message.deleted_at && message.author?.cuid !== currentUserCuid);

const messageElement = (cuid: string, place: Place) =>
  document.getElementById(`${place === 'thread' ? 'thread-message' : 'message'}-${cuid}`);

const listOf = (place: Place, log: HTMLElement | null) => (place === 'thread' ? document.getElementById('thread-messages') : log);

/**
 * The messages after one, the nearest first, then the ones before it, the nearest first
 */
const neighboursOf = (messages: ChatMessage[], cuid: string): string[] => {
  const index = messages.findIndex((message) => message.cuid === cuid);
  return index === -1 ? [] : [...messages.slice(index + 1), ...messages.slice(0, index).reverse()].map((message) => message.cuid);
};

const olderLoadedText = (count: number) => (count === 1 ? '1 older message loaded' : `${count} older messages loaded`);

/**
 * A chat room: messages in order, newest at the bottom, older ones on demand, threads when the backend has them (a column
 * beside the room on a large screen, else a drawer; the address of the page names the open one), live through the channel of the room (identifiers only, the message loads through the API), and unread
 * markers. After a lost connection, it reads the messages that it missed (#1849). Members see who is here and who is
 * typing (#1187). Chat spaces (#1185) and conversations (#1186) use it.
 */
export function ChatRoom(props: ChatRoomProps) {
  const { backend, currentUserCuid, isPanel = false, isPast = false } = props;
  const isPage = !isPanel && !isPast;
  const { showToast } = useAppData();
  const [feed, setFeed] = useState<Feed>({ messages: props.initialMessages, hasMore: props.hasMore, hasNewer: props.hasNewer === true });
  const { messages, hasMore, hasNewer } = feed;
  // The feed of this moment, also before it renders: an answer that joins its messages to the feed leaves no gap
  const feedNow = useRef(feed);
  const changeFeed = useCallback((change: (current: Feed) => Feed) => {
    feedNow.current = change(feedNow.current);
    setFeed(feedNow.current);
  }, []);
  const olderRef = useRef<HTMLDivElement>(null);
  const [loadingOlder, setLoadingOlder] = useState(false);
  // "20 older messages loaded", or how many came while the connection was lost, for a screen reader. The log is not live
  // while they come: it would read all of them
  const [cameText, setCameText] = useState('');
  const [quiet, setQuiet] = useState(false);
  // What the member typed and did not send, in the room and in each thread: no field that goes away takes it along
  const texts = textsOf(currentUserCuid, {
    communityCuid: props.communityCuid,
    communitySlug: props.communitySlug,
    cuid: cuidOfLive(props.live),
    spaceCuid: props.live.type === 'space' ? props.live.spaceCuid : null,
  });
  // The message that the member edits, and where: the first message of a thread is in the room and in the thread. A panel closes and
  // comes back with its room: the edit that was open comes back too
  const [editing, setEditing] = useState<{ cuid: string; place: Place } | null>(() => {
    const left = isPanel ? messages.findLast((message) => !message.deleted_at && texts.edit(message.cuid)?.changed()) : undefined;
    return left ? { cuid: left.cuid, place: 'room' } : null;
  });
  // The message field stays in the page, out of view, when the member may no longer write: it keeps its text (a block that
  // the member takes back)
  const [hasField, setHasField] = useState(props.canWrite);
  if (props.canWrite && !hasField) {
    setHasField(true);
  }
  // The texts are outside the state of the page: the room renders again when the member discards one
  const [, setDiscarded] = useState(0);
  const [toDelete, setToDelete] = useState<ChatMessage | null>(null);
  // The author who reads why the team deletes their message (#1394). The name stays in the dialog while it closes
  const [toldAuthor, setToldAuthor] = useState<string | null>(null);
  const [deleting, setDeleting] = useState(false);
  // Finds the element that gets the focus once the delete dialog is closed (#1585)
  const focusAfterDeletion = useRef<(() => HTMLElement | null) | null>(null);
  const [deleteFrom, setDeleteFrom] = useState<Place>('room');
  const latest = useRef({ editing, threadCuid: null as string | null, threadLoaded: false, threadHolds: false });
  const findMessage = useCallback((cuid: string) => feedNow.current.messages.find((message) => message.cuid === cuid) ?? null, []);
  const [startThread] = useState(() => (isPanel && !props.goTo ? (props.startThreadCuid ?? null) : null));
  const {
    thread,
    show: showThread,
    receive: receiveInThread,
    react: reactInThread,
  } = useOpenThread(backend.thread, findMessage, isPage ? threadInAddress : () => startThread);
  const threadCuid = thread?.cuid ?? null;
  // In the place of the messages, a thread behaves as a column: the page around it stays usable
  const hasPlaceForColumn = useMediaQuery(THREAD_COLUMN_QUERY) || !isPage;
  const [asColumn, setAsColumn] = useState(hasPlaceForColumn);
  // A message in edit that left the log, after a very long time without a connection: its form stays
  const [editedOutsideFeed, setEditedOutsideFeed] = useState<ChatMessage | null>(null);
  // An image or a video that waits in the reply field of the thread, or in the edit: it goes when the field goes away, and the text
  // does not
  const [held, setHeld] = useState({ room: false, reply: false, edit: false });
  // The form goes away when the message is deleted, when its thread closes, or when the member may no longer edit
  const editable =
    editing?.place === 'thread'
      ? [...(thread?.message ? [thread.message] : []), ...(thread?.replies ?? [])]
      : [...messages, ...(editedOutsideFeed ? [editedOutsideFeed] : [])];
  // Except while an image or a video waits in it, which would go with the form: its words stay after it (`lostEditIn`)
  const editedMessage = editing && editable.find((message) => message.cuid === editing.cuid && (!message.deleted_at || held.edit));
  const editedText = editing && texts.edit(editing.cuid);
  const edited = editedMessage && editedText && props.canEditOwn !== false ? { message: editedMessage, text: editedText } : null;
  if (editing && !edited) {
    setEditing(null);
  }
  const editedInRoom = editing?.place === 'room' ? edited : null;
  const editedInThread = editing?.place === 'thread' ? edited : null;
  const onHold = (field: 'room' | 'reply' | 'edit', holds: boolean) => setHeld((now) => ({ ...now, [field]: holds }));
  const holdsSomething = held.room || held.reply || held.edit;
  const { onHolds, onThread } = props;
  useEffect(() => {
    onHolds?.(holdsSomething);
    return () => onHolds?.(false);
  }, [holdsSomething, onHolds]);
  useEffect(() => onThread?.(threadCuid), [threadCuid, onThread]);
  const threadHolds = held.reply || (held.edit && editing?.place === 'thread');
  // The fields start again in the other place, a drawer or a column: the thread waits with it until no image does
  if (asColumn !== hasPlaceForColumn && !threadHolds) {
    setAsColumn(hasPlaceForColumn);
  }
  // The newest message at the bottom: the log goes there on load and when a message comes, and stays there when its height
  // changes, unless the member reads older ones (#1582)
  const {
    listRef: logRef,
    attachList: attachLog,
    onScroll: onLogScroll,
    stick,
    reveal,
    keepPlace,
    isAtEnd: isReaderAtEnd,
    takeReachedBottom,
  } = useStickToBottom(messages, editedInRoom ? `message-${editedInRoom.message.cuid}` : null);
  // A link from a notification (#1484): `?thread={cuid}#message-{cuid}`. The message gets the focus once it is in the page.
  const [jump, setJump] = useState<{ cuid: string; inThread: boolean } | null>(null);
  const handledJump = useRef<typeof jump>(null);
  const focusAfterRender = useFocusAfterRender();
  const coarsePointer = useCoarsePointer();
  // The field that had the focus is gone, and nothing else took the focus (another person deleted the message in edit, the
  // right to write ended): the message field of the same place gets it, else the messages. After a save or a "Cancel",
  // stopEditing chose the element already: its effect runs before this one
  const focusLostIn = useRef<Place | null>(null);
  const fieldOrList = useCallback(
    (place: Place): HTMLElement | null => {
      const field = document.getElementById(place === 'thread' ? 'thread-composer' : 'chat-composer');
      return field && !field.closest('[hidden]') ? field : listOf(place, logRef.current);
    },
    [logRef],
  );
  useEffect(() => {
    const place = focusLostIn.current;
    focusLostIn.current = null;
    // A browser leaves the focus for a moment in a field that is hidden now
    const focused = document.activeElement !== document.body && !document.activeElement?.closest('[hidden]');
    if (place === null || focused) {
      return;
    }
    const target = fieldOrList(place);
    target?.focus({ preventScroll: true });
    if (target instanceof HTMLTextAreaElement) {
      // The member goes on after their text: the field can be a new one, for a drawer that is a column now
      target.setSelectionRange(target.value.length, target.value.length);
    }
  });
  const onFocusLostInRoom = useCallback(() => {
    focusLostIn.current = 'room';
  }, []);
  const onFocusLostInThread = useCallback(() => {
    focusLostIn.current = 'thread';
  }, []);

  const presence = usePresence({
    channel: currentUserCuid ? props.presence.channel : null,
    visible: props.presence.visible,
    fetchMembers: props.presence.fetchMembers,
    currentUserCuid,
    // A thread is the cuid of its first message: only the threads of the messages of this page, and the open one
    acceptsScope: (scope) => scope === latest.current.threadCuid || feedNow.current.messages.some((message) => message.cuid === scope),
  });
  const { notifyTyping, stopTyping } = presence;
  const onTypingChange = useCallback(
    (scope: string, typing: boolean) => (typing ? notifyTyping(scope) : stopTyping(scope)),
    [notifyTyping, stopTyping],
  );

  // The newest message with no missed message under it (ReadTarget): the room shows everything up to it, without a gap. A live
  // message, or a live change of the newest one, moves it while the room misses nothing: the last loss has its read, and
  // every live message before it is there. An own message does not: it can be sent during a loss that the page did not notice
  // yet
  const joint = useRef(props.initialMessages.at(-1)?.cuid ?? null);
  // A loss is a lost connection, or a live message that did not load
  const drops = useRef({ heard: 0, read: 0 });
  // The live messages that load, in the order in which they came
  const coming = useRef<{ cuid: string; isSure: boolean; isThere: boolean }[]>([]);
  const [repliesComing, setRepliesComing] = useState(0);
  // The joint while a message can miss after it. False: the room shows everything
  const [wholeUpTo, setWholeUpTo] = useState<string | null | false>(false);
  const noteWhole = useCallback(
    () => setWholeUpTo(drops.current.heard !== drops.current.read || coming.current.length > 0 ? joint.current : false),
    [],
  );

  // Remember what the member read (unread markers, the mentions): the newest message, and the newest reply of the open thread.
  // Only what is on screen: a hidden tab waits until the member comes back (design 6.1). The marker says that everything
  // before it is read too: it goes only as far as the room shows everything. An own message moves nothing: it is never
  // unread, and it can be sent during a loss that the page did not notice yet
  const tabVisible = useTabVisible();
  const wholeMessages = wholeUpTo === false ? messages : messages.slice(0, messages.findIndex((message) => message.cuid === wholeUpTo) + 1);
  const lastCuid = newestOfOthers(wholeMessages, currentUserCuid)?.cuid;
  const lastReplyCuid = thread?.isWhole && repliesComing === 0 ? newestOfOthers(thread.replies ?? [], currentUserCuid)?.cuid : undefined;
  // Each message once. A mark that failed goes again at the next occasion, never by itself: a new message, the member who
  // comes back to the tab, or the return of the connection
  const markedAsRead = useRef(new Set<string>());
  const [returns, setReturns] = useState(0);
  const newestCuid = messages.at(-1)?.cuid;
  const newestReplyCuid = thread?.replies?.at(-1)?.cuid;
  useEffect(() => {
    if (!tabVisible || !currentUserCuid) {
      return;
    }
    for (const cuid of [lastCuid, lastReplyCuid]) {
      if (cuid && !markedAsRead.current.has(cuid)) {
        markedAsRead.current.add(cuid);
        void backend.markAsRead(cuid).then((result) => {
          if (!result.ok) {
            markedAsRead.current.delete(cuid);
          }
        });
      }
    }
  }, [tabVisible, returns, newestCuid, newestReplyCuid, lastCuid, lastReplyCuid, currentUserCuid, backend]);

  useEffect(() => {
    latest.current = { editing, threadCuid, threadLoaded: thread !== null && thread.replies !== null, threadHolds };
  });

  // The member left the thread (another one, or none): they do not type there any more
  useEffect(() => (threadCuid === null ? undefined : () => onTypingChange(threadCuid, false)), [threadCuid, onTypingChange]);

  // What came since the last read of the missed messages started: the answer of the server can be older
  const [received] = useState(() => new ReceivedMessages());

  const applyMessage = useCallback(
    (message: ChatMessage) => {
      receiveInThread(message);
      if (message.parent_cuid) {
        return;
      }
      received.add(message);
      setEditedOutsideFeed((current) => (current?.cuid === message.cuid ? message : current));
      changeFeed((current) => withLiveMessage(current, message));
    },
    [changeFeed, receiveInThread, received, setEditedOutsideFeed],
  );

  // The live update of an own reaction does not come back to this page
  const applyReactions = useCallback(
    (message: ChatMessage, reactions: ReactionSummary) => {
      reactInThread(message.cuid, reactions);
      if (message.parent_cuid) {
        return;
      }
      received.react(message.cuid, reactions);
      changeFeed((current) => ({ ...current, messages: withReactions(current.messages, message.cuid, reactions) }));
    },
    [changeFeed, reactInThread, received],
  );

  const reads = useMemo(() => new MessageReads(backend), [backend]);
  const [finger] = useState(() => new Finger());
  // The replies that come together, with one read of their thread
  const replyReads = useMemo(() => {
    const { get, thread: readThread } = backend;
    if (threadCuid === null || !readThread) {
      return null;
    }
    const list = async () => {
      const result = await readThread(threadCuid);
      return result.ok ? { ...result, data: { messages: result.data.replies, hasMore: false } } : result;
    };
    return new MessageReads({ get, list });
  }, [backend, threadCuid]);
  const reload = useCallback(
    async (cuid: string, isReply = false) => {
      // In a room, many people write at the same time. The newest page has no reply
      const ofRoom = isReply ? replyReads : reads;
      const result = await (isPanel && ofRoom ? ofRoom.read(cuid) : answerInTime(backend.get(cuid)));
      if (result.ok) {
        await finger.whenUp();
        applyMessage(result.data);
      }
      return result;
    },
    [applyMessage, backend, finger, isPanel, reads, replyReads],
  );

  // The messages of the time without a connection (#1849)
  const [caughtUpLine, setCaughtUpLine] = useState<NewMessagesLine | null>(null);
  const [olderNotShown, setOlderNotShown] = useState(false);
  const failureRef = useRef<HTMLDivElement>(null);
  // The drop that the running read is for
  const readOf = useRef(0);
  const startCatchUp = useCallback(() => {
    received.clear();
    readOf.current = drops.current.heard;
    // Empty first: the same words twice are not said twice
    setCameText('');
    return { oldest: feedNow.current.messages[0]?.cuid ?? null, joint: joint.current };
  }, [received]);
  const applyNewest = useCallback(
    (newest: NewestMessages) => {
      const shown = feedNow.current;
      const result = catchUp(shown, newest, received);
      joint.current = newest.messages.at(-1)?.cuid ?? null;
      drops.current.read = readOf.current;
      const inEdit = latest.current.editing?.place === 'room' ? latest.current.editing.cuid : null;
      if (inEdit !== null && !result.feed.messages.some((message) => message.cuid === inEdit)) {
        const left = shown.messages.find((message) => message.cuid === inEdit);
        setEditedOutsideFeed((current) => left ?? current);
        void reload(inEdit);
      }
      // A read without news leaves the visit of the bottom for the next one: the line did not change
      const hasNews = newMessagesLine(null, result, currentUserCuid, true) !== null;
      const reachedBottom = hasNews && takeReachedBottom();
      keepPlace();
      setQuiet(true);
      setCameText(caughtUpText(result, currentUserCuid));
      setCaughtUpLine((line) => newMessagesLine(line, result, currentUserCuid, reachedBottom));
      if (result.isCut) {
        setOlderNotShown(true);
      }
      changeFeed(() => result.feed);
      noteWhole();
    },
    [changeFeed, currentUserCuid, keepPlace, noteWhole, received, reload, setEditedOutsideFeed, takeReachedBottom],
  );
  const missed = useMissedMessages(backend.list, startCatchUp, applyNewest);
  const missesSome = () => {
    drops.current.heard += 1;
    noteWhole();
    missed.read();
  };

  // A new message, or a change of one
  const comesLive = async (cuid: string, isNew: boolean) => {
    const entry = { cuid, isSure: drops.current.heard === drops.current.read, isThere: false };
    coming.current.push(entry);
    noteWhole();
    const result = await reload(cuid);
    entry.isThere = true;
    entry.isSure &&= result.ok;
    const isShown = feedNow.current.messages.some((message) => message.cuid === cuid);
    if (isNew && !isShown && !result.ok && !GONE_STATUSES.includes(result.status)) {
      // What came after it stands over a message that is not there
      coming.current.slice(coming.current.indexOf(entry)).forEach((later) => (later.isSure = false));
      missesSome();
    }
    while (coming.current[0]?.isThere) {
      const first = coming.current.shift();
      const cuids = feedNow.current.messages.map((message) => message.cuid);
      if (first?.isSure && cuids.indexOf(first.cuid) > cuids.indexOf(joint.current ?? '')) {
        joint.current = first.cuid;
      }
    }
    noteWhole();
  };

  // A reply that is new, or that changed: the open thread shows it
  const replyComesLive = async (cuid: string, parentCuid: string, isNew: boolean) => {
    setRepliesComing((count) => count + 1);
    const result = await reload(cuid, true);
    if (isNew && !result.ok && !GONE_STATUSES.includes(result.status) && latest.current.threadCuid === parentCuid) {
      void showThread(parentCuid);
    }
    setRepliesComing((count) => count - 1);
  };

  // useSocket keys the subscription on the channel name: a new object at each render is fine
  const live = props.live;
  useSocket({
    channel: live as { type: 'space'; communityCuid: string; spaceCuid: string },
    enabled: !isPast,
    event: LIVE_EVENTS[live.type]() as unknown as (typeof SPACE_MESSAGE_EVENTS)[number][],
    callback: (event, payload) => {
      const data = payload as { message_cuid?: string | null; parent_cuid?: string | null };
      if (!data.message_cuid) {
        return;
      }
      const isNew = event.endsWith('.message.created');
      if (data.parent_cuid) {
        void replyComesLive(data.message_cuid, data.parent_cuid, isNew);
        // A reply changes the count of its thread
        void reload(data.parent_cuid);
      } else {
        void comesLive(data.message_cuid, isNew);
      }
    },
  });

  useSocketHeardAgain(
    live as { type: 'space'; communityCuid: string; spaceCuid: string },
    () => {
      setReturns((count) => count + 1);
      missesSome();
      // A column can stay open for long. The answer of a thread that still loads can be older than this moment
      if (thread !== null && (thread.replies !== null || thread.problem === null)) {
        void showThread(thread.cuid);
      }
    },
    currentUserCuid !== null && !isPast,
  );
  // "Try again" goes away with the failure: the messages take its focus, or the message field in an empty room
  const hadFailure = useRef(false);
  useLayoutEffect(() => {
    if (hadFailure.current && !missed.failed && document.activeElement === document.body) {
      (logRef.current ?? document.getElementById('chat-composer'))?.focus({ preventScroll: true });
    }
    hadFailure.current = missed.failed && failureRef.current?.contains(document.activeElement) === true;
  });

  // The button that opened the thread
  const opener = useRef<HTMLElement | null>(null);
  // A thread takes the focus once, when the member presses its button
  const [focusRequest, setFocusRequest] = useState(0);
  const threadWantsFocus = useRef(false);
  const takesFocus = useCallback(() => {
    const wants = threadWantsFocus.current;
    threadWantsFocus.current = false;
    return wants;
  }, []);
  // The message whose thread opens as a column: the log gets narrower, and the message stays in view
  const pressedMessage = useRef<string | null>(null);
  useLayoutEffect(() => {
    if (pressedMessage.current !== null && asColumn) {
      reveal(`message-${pressedMessage.current}`);
    }
    pressedMessage.current = null;
  }, [threadCuid, asColumn, reveal]);
  // The window gets wider with the thread open: the drawer that goes away gives the focus back to the button that opened it, a
  // moment later. The member was in the thread, and stays there. After the effect that gives the reply field its focus back
  const wasInDrawer = useRef(false);
  useEffect(() => {
    const leavesDrawer = wasInDrawer.current && asColumn && threadCuid !== null;
    wasInDrawer.current = !asColumn && threadCuid !== null;
    if (!leavesDrawer) {
      return undefined;
    }
    const inThread = document.activeElement?.closest('[data-thread-column]') ? document.activeElement.id : 'thread-title';
    const timer = setTimeout(() => document.getElementById(inThread)?.focus());
    return () => clearTimeout(timer);
  }, [asColumn, threadCuid]);
  const returnTimer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
  useEffect(() => () => clearTimeout(returnTimer.current), []);

  /**
   * Closes the thread. The focus that was in it goes to the button that opened it, else to its message, else to the
   * messages: never to a place that the member scrolled away from. A focus in the room stays there
   */
  const leaveThread = useCallback(() => {
    const cuid = latest.current.threadCuid;
    const button = opener.current;
    opener.current = null;
    void showThread(null);
    const origin = () => {
      const log = logRef.current;
      const inView = [button, document.getElementById(`message-${cuid}`)].find(
        (element) => element && log?.contains(element) && !isOutOfView(log, element),
      );
      return inView ?? log ?? document.getElementById('chat-composer');
    };
    const active = document.activeElement;
    if (active?.closest('[data-thread-column]') || (asColumn && active === document.body)) {
      focusAfterRender(origin);
    } else if (!asColumn) {
      // The drawer gives the focus back itself, after its transition. It cannot when the page loaded with the thread open
      clearTimeout(returnTimer.current);
      returnTimer.current = setTimeout(() => {
        const element = document.activeElement === document.body ? origin() : null;
        if (element) {
          focusInView(element);
        }
      }, RETURN_DELAY_MS + 50);
    }
  }, [asColumn, focusAfterRender, logRef, showThread]);

  // The address names a thread, a message, or both (`?thread={cuid}#message-{cuid}`): open the thread, and go to the message.
  // Older messages load until it is there
  const { thread: fetchThread, list: listMessages } = backend;
  const { goTo } = props;
  // The page before the oldest message, when that message is still the oldest one: the log can change while the page loads.
  // The messages that the member reads stay in place. Says whether the page joined the log
  const addOlder = useCallback(
    (oldestCuid: string, page: Feed): boolean => {
      if (feedNow.current.messages[0]?.cuid !== oldestCuid) {
        return false;
      }
      setOlderNotShown(false);
      // The place of now, also when a scroll during the load ended near the bottom of a short log
      stick(false);
      keepPlace();
      changeFeed((current) => ({ ...current, messages: withOlder(page.messages, current.messages), hasMore: page.hasMore }));
      return true;
    },
    [changeFeed, keepPlace, stick],
  );
  // "Back" and a line of the notifications too: the thread does not go with an image that waits in it
  const keepThread = useRef<(isClosed: boolean) => void>(() => undefined);
  const followAddress = useCallback(
    async (isLink: boolean) => {
      const cuid = goTo?.cuid ?? (isLink ? messageInAddress() : null);
      const namedThread = goTo ? goTo.threadCuid : fetchThread ? threadInAddress() : null;
      if (latest.current.threadHolds && namedThread !== latest.current.threadCuid) {
        keepThread.current(namedThread === null);
        return;
      }
      if (namedThread !== null) {
        if (cuid === null && latest.current.threadCuid === namedThread && latest.current.threadLoaded) {
          return;
        }
        if ((await showThread(namedThread)) && cuid !== null) {
          setJump({ cuid, inThread: true });
        }
        return;
      }
      if (latest.current.threadCuid !== null) {
        leaveThread();
      }
      if (cuid === null) {
        return;
      }
      let loaded = 0;
      for (let page = 0; page < JUMP_MAX_PAGES && feedNow.current.hasMore; page++) {
        const known = feedNow.current.messages;
        const oldest = known[0];
        if (!oldest || known.some((message) => message.cuid === cuid)) {
          break;
        }
        const result = await listMessages(oldest.cuid);
        if (!result.ok) {
          break;
        }
        if (addOlder(oldest.cuid, result.data)) {
          setQuiet(true);
          loaded += result.data.messages.length;
        }
      }
      if (loaded > 0) {
        setCameText(olderLoadedText(loaded));
      }
      setJump({ cuid, inThread: false });
    },
    [addOlder, fetchThread, goTo, leaveThread, listMessages, showThread],
  );
  const writeThreadInAddress = useThreadAddress((isLink) => void followAddress(isLink), isPage);
  // Once, for the address that the page opened with
  const followed = useRef(false);
  useEffect(() => {
    if ((isPage || goTo) && !followed.current) {
      followed.current = true;
      void followAddress(true);
    } else if (startThread !== null && !followed.current) {
      followed.current = true;
      void showThread(startThread);
    }
  }, [followAddress, goTo, isPage, showThread, startThread]);

  // The log is live again a moment after the last older messages
  useEffect(() => {
    if (!quiet) {
      return undefined;
    }
    const timer = setTimeout(() => setQuiet(false), QUIET_MS);
    return () => clearTimeout(timer);
  }, [quiet, messages]);

  useEffect(() => {
    if (!jump || handledJump.current === jump) {
      return;
    }
    const delay = jump.inThread ? JUMP_IN_THREAD_DELAY_MS : 0;
    const timer = setTimeout(() => {
      const element = document.getElementById(`${jump.inThread ? 'thread-message' : 'message'}-${jump.cuid}`);
      if (element) {
        handledJump.current = jump;
        if (!jump.inThread) {
          stick(false);
        }
        element.scrollIntoView({ block: 'center' });
        element.focus({ preventScroll: true });
      }
    }, delay);
    return () => clearTimeout(timer);
  }, [jump, messages, thread, stick]);

  const loadOlder = async () => {
    const oldest = messages[0];
    if (!oldest) {
      return;
    }
    setLoadingOlder(true);
    // Empty first: the same words twice are not said twice
    setCameText('');
    stick(false);
    const result = await backend.list(oldest.cuid);
    setLoadingOlder(false);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    if (!addOlder(oldest.cuid, result.data)) {
      return;
    }
    setQuiet(true);
    setCameText(olderLoadedText(result.data.messages.length));
    // The button goes with the last page: the log takes its focus
    if (!result.data.hasMore && olderRef.current?.contains(document.activeElement)) {
      focusAfterRender(() => logRef.current);
    }
  };

  // In the order of time, for a person who reads from the start on
  const newerRef = useRef<HTMLDivElement>(null);
  const [loadingNewer, setLoadingNewer] = useState(false);
  const loadNewer = async () => {
    const after = messages.at(-1)?.cuid;
    if (after === undefined || !backend.listOn) {
      return;
    }
    setLoadingNewer(true);
    setCameText('');
    let result = await backend.listOn({ after });
    // The last message can be gone from the server since it came: then the one before it says where to go on
    for (const { cuid } of messages.slice(-MOST_GONE, -1).toReversed()) {
      if (!result.ok || result.data.messages.length > 0) {
        break;
      }
      result = await backend.listOn({ after: cuid });
    }
    setLoadingNewer(false);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    const came = result.data.messages.filter(({ cuid }) => findMessage(cuid) === null);
    // They come under what the reader sees. The button is at the end of the list, and a list whose reader is there would go to its new end
    stick(false);
    keepPlace();
    changeFeed((current) => {
      const all = [...current.messages, ...came];
      // As in the room: the first ones of a long evening leave, and "Load older messages" brings them again
      const left = leavingCount(all, (cuid) => document.getElementById(`message-${cuid}`)?.contains(document.activeElement) === true);
      return { messages: all.slice(left), hasMore: current.hasMore || left > 0, hasNewer: result.data.hasNewer };
    });
    setCameText(came.length === 1 ? '1 more message loaded' : `${came.length} more messages loaded`);
    // The button is under the new messages now, or gone: the first one of them takes its focus, and the reader goes on there
    if (newerRef.current?.contains(document.activeElement)) {
      focusAfterRender(() => (came[0] ? document.getElementById(`message-${came[0].cuid}`) : logRef.current));
    }
  };

  // One word for a screen reader. Empty first: the same word twice is not said twice. In a room only: a page has its messages of the
  // application
  const say = (text: string) => {
    if (isPanel) {
      setCameText('');
      setTimeout(() => setCameText(text));
    }
  };
  // Why the last message or reply was not sent, beside its words: a live room has no place for a message of the application
  const [problem, setProblem] = useState<{ threadCuid: string | null; text: string } | null>(null);
  const send = async (body: string, parentCuid?: string) => {
    if (!parentCuid) {
      stick(true);
    }
    setProblem(null);
    const result = await backend.create(body, texts.field(parentCuid ?? null).key, parentCuid);
    if (!result.ok) {
      if (result.savedCuid !== undefined) {
        // The first words are saved: the member sees them beside the ones that stay in the field (#1981)
        void reload(result.savedCuid, parentCuid !== undefined);
      }
      if (isPage) {
        showToast({ severity: 'error', summary: result.message });
      } else {
        setProblem({ threadCuid: parentCuid ?? null, text: result.message });
        props.onRefused?.();
      }
      return false;
    }
    say('Sent');
    applyMessage(result.data);
    if (parentCuid) {
      void reload(parentCuid);
    }
    return true;
  };

  const save = async (message: ChatMessage, body: string) => {
    const text = texts.edit(message.cuid);
    const result = await backend.update(message.cuid, body);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return false;
    }
    applyMessage(result.data);
    say('Saved');
    if (text && text.get() !== body) {
      // The member typed on during the save: the text stays, and so does the form
      return false;
    }
    stopEditing(message, true, text);
    return true;
  };

  const startEditing = (message: ChatMessage, place: Place) => {
    // The text of the edit that is open comes back, an image that waits in it does not. After the menu gave the focus back
    if (held.edit && editing && (editing.cuid !== message.cuid || editing.place !== place)) {
      focusAfterRender(() => document.getElementById(`edit-${editing.cuid}`));
      return;
    }
    texts.startEdit(message.cuid, message.body ?? '');
    setEditing({ cuid: message.cuid, place });
  };

  // The focus once the edit field is gone. In the thread panel (#1624): on the saved message, or back on the button
  // of its menu after Cancel or Escape. In the room: back in the message field (keyboard flow of #1185, the Up arrow edits). With
  // a finger, or without a message field: on the message, so that the keyboard of a phone does not open again (#1582).
  const stopEditing = (message: ChatMessage, saved: boolean, text: TypedText | null) => {
    texts.endEdit(message.cuid, text);
    // A save ends its own edit only: the member can be in the edit of another message, or somewhere else after "Cancel"
    if (latest.current.editing !== editing) {
      return;
    }
    const inThread = editing?.place === 'thread';
    setEditing(null);
    // The member went on to the other field of the page during the save (the room and a thread are side by side)
    if (document.activeElement !== document.body && !document.activeElement?.closest('[data-edits-message]')) {
      return;
    }
    focusAfterRender(() => {
      if (!inThread) {
        const field = coarsePointer ? null : document.getElementById('chat-composer');
        return field ?? document.getElementById(`message-${message.cuid}`);
      }
      const item = document.getElementById(`thread-message-${message.cuid}`);
      return saved ? item : contentMenuButton(item);
    });
  };

  const messagesOf = (place: Place) =>
    place === 'thread' ? [...(thread?.message ? [thread.message] : []), ...(thread?.replies ?? [])] : messages;
  // The words of an edit stay when its message is deleted, also while the member is elsewhere: to read and to copy
  const lostEditIn = (place: Place) => {
    const list = place === 'thread' ? messagesOf('thread') : messages.filter((message) => message.cuid !== threadCuid);
    const lost = list.find((message) => message.deleted_at && message.cuid !== edited?.message.cuid && texts.edit(message.cuid)?.changed());
    const text = lost ? texts.edit(lost.cuid) : null;
    return lost && text ? { cuid: lost.cuid, text } : null;
  };
  const discardEdit = (cuid: string, text: TypedText, place: Place) => {
    texts.endEdit(cuid, text);
    setDiscarded((count) => count + 1);
    focusAfterRender(() => fieldOrList(place));
  };
  const lostInRoom = lostEditIn('room');
  const lostInThread = lostEditIn('thread');

  // Another person deleted the message of the question at the same moment: there is nothing to ask any more
  const deletedElsewhere =
    toDelete !== null && !deleting && messagesOf(deleteFrom).some((message) => message.cuid === toDelete.cuid && message.deleted_at);

  // The "Delete" button goes with the text: the next message gets the focus, else the one before, else the message field.
  // With a finger, the messages: the keyboard of a phone stays closed (#1582)
  const besideDeleted = (cuid: string) => {
    const neighbours = neighboursOf(messagesOf(deleteFrom), cuid);
    return () =>
      neighbours.map((neighbour) => messageElement(neighbour, deleteFrom)).find((element) => element !== null) ??
      (coarsePointer ? listOf(deleteFrom, logRef.current) : fieldOrList(deleteFrom));
  };

  const confirmDelete = async (reason: ContentRemovalInput | null): Promise<RemovalErrors | void> => {
    if (!toDelete) {
      return;
    }
    setDeleting(true);
    const result = await backend.remove(toDelete.cuid, reason);
    if (!result.ok) {
      const errors = removalErrorsOf(result.errors);
      // The message can be gone already: then the question closes (deletedElsewhere)
      const now = errors ? null : await reload(toDelete.cuid);
      setDeleting(false);
      if (errors) {
        return errors;
      }
      if (!now?.ok || !now.data.deleted_at) {
        showToast({ severity: 'error', summary: result.message });
      }
      return;
    }
    setDeleting(false);
    const deleted = toDelete;
    focusAfterDeletion.current = besideDeleted(deleted.cuid);
    setToDelete(null);
    showToast({ severity: 'success', summary: 'Message deleted' });
    void reload(deleted.cuid);
    if (deleted.parent_cuid) {
      void reload(deleted.parent_cuid);
    }
  };

  const afterDeletionDialog = () => {
    if (deletedElsewhere) {
      focusAfterDeletion.current = besideDeleted(toDelete.cuid);
      setToDelete(null);
      showToast({ severity: 'info', summary: 'This message was deleted already' });
    }
    const find = focusAfterDeletion.current;
    focusAfterDeletion.current = null;
    if (find) {
      // After the unmount of the dialog: Headless UI then gives the focus to the last element it knew, in a microtask
      window.setTimeout(() => focusAfterRender(find), 0);
    }
  };

  const focusWhatWaits = () =>
    focusAfterRender(() => document.getElementById(editedInThread ? `edit-${editedInThread.message.cuid}` : 'thread-composer'));

  const openThread = (message: ChatMessage, button: HTMLElement) => {
    // Another thread takes the place of the open one, with the image that waits in it
    if (threadHolds && message.cuid !== threadCuid) {
      focusWhatWaits();
      return;
    }
    opener.current = button;
    threadWantsFocus.current = true;
    setFocusRequest((count) => count + 1);
    if (message.cuid !== threadCuid || thread?.problem) {
      pressedMessage.current = message.cuid;
      void showThread(message.cuid);
      writeThreadInAddress(message.cuid);
    }
  };

  const { leave: closeThread, question: threadQuestion } = useDiscardQuestion(threadHolds, () => {
    leaveThread();
    writeThreadInAddress(null);
  });
  useEffect(() => {
    keepThread.current = (isClosed) => {
      // The address names the thread again
      writeThreadInAddress(threadCuid);
      if (isClosed) {
        closeThread();
      } else {
        focusWhatWaits();
      }
    };
  });

  // Up arrow in the empty field: edit the last own message
  const editLast = () => {
    const last = [...messages].reverse().find((message) => !message.deleted_at && message.author?.cuid === currentUserCuid);
    if (last) {
      startEditing(last, 'room');
    }
  };

  const item = {
    communitySlug: props.communitySlug,
    reactionTargetFor: backend.reactionTarget,
    currentUserCuid,
    canReact: props.canReact,
    canEditOwn: props.canEditOwn,
    onReacted: (message: ChatMessage, reactions: ReactionSummary) => {
      applyReactions(message, reactions);
      say('Your reaction is saved');
    },
    participants: props.participants,
    timeOf: props.timeOf,
    arePlainNames: isPanel,
  };

  const askDeletion = (message: ChatMessage, place: Place) => {
    setDeleteFrom(place);
    setToldAuthor(message.author !== null && message.author.cuid !== currentUserCuid ? message.author.name : null);
    setToDelete(message);
  };

  const frameRef = useRef<HTMLDivElement>(null);
  useRoomTop(isPage ? frameRef : NO_FRAME);

  // Many new messages: the reader starts at the first one, not at the last one
  const startAt = useCallback(
    (row: Element | null | undefined) => {
      const go = () => {
        const log = logRef.current;
        const above = log && row?.isConnected ? row.getBoundingClientRect().top - log.getBoundingClientRect().top : 0;
        if (log && above < 0) {
          stick(false);
          log.scrollTop += above;
        }
      };
      go();
      // The field gets its height a moment later, and the end of the log goes up with it
      setTimeout(go, 150);
    },
    [logRef, stick],
  );
  const hasStarted = useRef(false);
  useEffect(() => {
    const log = logRef.current;
    if (hasStarted.current || isPage || !log) {
      return;
    }
    hasStarted.current = true;
    if (props.goTo) {
      return;
    }
    if (isPast) {
      stick(false);
      log.scrollTop = 0;
      return;
    }
    startAt(props.firstUnreadCuid === null ? null : document.getElementById(`message-${props.firstUnreadCuid}`)?.parentElement);
  });

  // What others wrote while the person was in a thread, or looked at another tab
  const isAwayFromLog = isPanel && (threadCuid !== null || !tabVisible);
  const [away, setAway] = useState<{ after: string | null; left: number } | null>(null);
  const [awayLine, setAwayLine] = useState<NewMessagesLine | null>(null);
  const cameWhileAway =
    away === null
      ? []
      : messages.slice(messages.findIndex((one) => one.cuid === away.after) + 1).filter((one) => one.author?.cuid !== currentUserCuid);
  const awayCount = cameWhileAway.length + (away?.left ?? 0);
  if (isAwayFromLog && away === null) {
    setAway({ after: newestCuid ?? null, left: 0 });
  } else if (!isAwayFromLog && away !== null) {
    setAway(null);
    if (cameWhileAway[0]) {
      setAwayLine({ cuid: cameWhileAway[0].cuid, count: awayCount, atLeast: false });
    }
  }
  useEffect(() => {
    if (awayLine !== null) {
      startAt(document.getElementById(`message-${awayLine.cuid}`)?.parentElement);
    }
  }, [awayLine, startAt]);
  const editedCuid = editing?.cuid;
  useEffect(() => {
    if (!isPanel) {
      return undefined;
    }
    const timer = setTimeout(() => {
      const isInUse = (cuid: string) =>
        cuid === editedCuid || document.getElementById(`message-${cuid}`)?.contains(document.activeElement) === true;
      const count = isReaderAtEnd() ? leavingCount(messages, isInUse) : 0;
      if (count > 0) {
        const left = cameWhileAway.filter((one) => messages.indexOf(one) < count).length;
        setAway((now) => now && { ...now, left: now.left + left });
        changeFeed((current) => ({ messages: current.messages.slice(count), hasMore: true }));
      }
    });
    return () => clearTimeout(timer);
  });
  // How many messages of others came under what the reader sees. Null: they are at the bottom
  const [below, setBelow] = useState<number | null>(null);
  const lookBelow = useCallback(() => {
    const log = logRef.current;
    if (!log || !isPanel) {
      return;
    }
    const isAtEnd = log.scrollHeight - log.scrollTop - log.clientHeight < 80;
    const end = log.getBoundingClientRect().bottom;
    setBelow(isAtEnd ? null : [...log.querySelectorAll('article[id]')].filter((one) => one.getBoundingClientRect().top > end - 24).length);
  }, [isPanel, logRef]);
  useEffect(() => {
    const frame = requestAnimationFrame(lookBelow);
    return () => cancelAnimationFrame(frame);
  }, [messages, threadCuid, lookBelow]);
  const { onNewest, cameBefore } = props;
  useEffect(() => {
    if (newestCuid !== undefined) {
      onNewest?.(newestCuid);
    }
  }, [newestCuid, onNewest]);
  useEffect(() => {
    // Once, when it hears the channel itself
    cameBefore?.current.splice(0).forEach((cuid) => void (findMessage(cuid) ?? comesLive(cuid, true)));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  const goToNewest = () => {
    const log = logRef.current;
    stick(true);
    if (log) {
      log.scrollTop = log.scrollHeight;
    }
    setBelow(null);
    focusAfterRender(() => (coarsePointer || !props.canWrite ? log : document.getElementById('chat-composer')));
  };

  const newLine = caughtUpLine ?? awayLine ?? props.newLine;
  const newLineCuid = newLine?.cuid ?? props.firstUnreadCuid;
  const newLineText = newLine ? newMessagesText(newLine) : 'New messages';
  const parts = props.partOf ? messages.map(props.partOf) : null;
  // Of the messages (null), or of this thread
  const problemIn = (inThread: string | null) =>
    problem?.threadCuid === inThread && (
      <p role="alert" className="shrink-0 rounded-lg border border-danger bg-danger/10 px-3 py-2 text-sm">
        <strong>Not sent.</strong> {problem.text} Your words are still in the box.
      </p>
    );

  return (
    <div
      ref={frameRef}
      onPointerDownCapture={isPanel ? finger.down : undefined}
      className={isPage ? 'fill-screen-part lg:flex lg:gap-6' : 'flex min-h-0 grow flex-col'}
    >
      <section
        aria-label={isPanel ? undefined : props.label}
        // On a small screen, the room takes the height that the page leaves (#1582), with a minimum: under it, the page
        // scrolls. In a low window (the keyboard of a phone is open, a large zoom) the page scrolls in any case, so the minimum
        // is larger, and never more than the window: the message field shows with the last messages above it
        className={cn(
          !isPage && cn('flex min-h-0 min-w-0 grow basis-0 flex-col gap-2', threadCuid !== null && 'hidden'),
          isPage && [
            'flex min-w-0 flex-col gap-3 lg:grow lg:basis-0',
            ROOM_HEIGHT,
            // The page of a chat space is wide, for the column of a thread: the messages keep a width that reads well
            backend.thread && 'max-w-3xl',
            'max-md:h-auto max-md:min-h-68 max-md:grow max-md:basis-0 max-md:gap-2 max-md:chat-end:min-h-48',
            'max-md:[@media(height<30rem)]:min-h-[min(20rem,100dvh)]',
          ],
        )}
      >
        {props.presence.showHereNow && props.presence.channel !== null && presence.members.length > 0 && (
          <HereNowButton communitySlug={props.communitySlug} members={presence.members} />
        )}
        {messages.length === 0 ? (
          <EmptyState
            icon="💬"
            title="No messages yet"
            description={props.canWrite ? 'Write the first message.' : 'Messages will show here.'}
            // It gives its room to a tall composer, like the list of messages does
            className="min-h-0 overflow-hidden max-md:grow max-md:justify-center"
          />
        ) : (
          <div
            ref={attachLog}
            role="log"
            aria-label="Messages"
            // Older or missed messages are not read one by one: cameText says how many came
            aria-live={quiet || props.isQuiet ? 'off' : 'polite'}
            tabIndex={0}
            onFocus={(event) => {
              // With the keyboard: the message of the button is in view, and not the button alone
              if (!isPage && event.target.matches('button:focus-visible')) {
                event.target.closest('article')?.scrollIntoView({ block: 'nearest' });
              }
            }}
            onScroll={() => {
              onLogScroll();
              lookBelow();
            }}
            className={cn('min-h-0 grow basis-0 overflow-y-auto', !isPanel && 'rounded-lg border border-border bg-well p-2')}
          >
            {hasMore && (
              // Not a message: a screen reader does not say its changes ("Loading") as news of the log
              <div ref={olderRef} aria-live="off">
                {olderNotShown && <p className="pt-1 text-center text-sm text-muted">{OLDER_NOT_SHOWN_TEXT}</p>}
                <LoadMoreButton size="sm" onClick={() => void loadOlder()} loading={loadingOlder} className="py-1">
                  Load older messages
                </LoadMoreButton>
              </div>
            )}
            <ol>
              {messages.map((message, at) => (
                <li key={message.cuid}>
                  {parts?.[at] && parts[at] !== parts[at - 1] && (
                    <h3 className="mt-3 mb-1 border-b border-border px-2 pb-1 text-sm font-bold text-muted">{parts[at]}</h3>
                  )}
                  {message.cuid === newLineCuid && (
                    <p
                      role="separator"
                      aria-label={newLineText}
                      className="my-2 flex items-center gap-2 text-xs font-bold text-secondary-text"
                    >
                      <span aria-hidden="true" className="h-px grow bg-secondary" />
                      {newLineText}
                      <span aria-hidden="true" className="h-px grow bg-secondary" />
                    </p>
                  )}
                  <ChatMessageItem
                    {...item}
                    message={message}
                    editing={editedInRoom?.message.cuid === message.cuid}
                    onEdit={(m) => startEditing(m, 'room')}
                    onDelete={(m) => askDeletion(m, 'room')}
                    onOpenThread={backend.thread ? openThread : undefined}
                  />
                </li>
              ))}
            </ol>
            {hasNewer && (
              <div ref={newerRef} aria-live="off">
                <LoadMoreButton size="sm" onClick={() => void loadNewer()} loading={loadingNewer} className="py-1">
                  Load more messages
                </LoadMoreButton>
              </div>
            )}
          </div>
        )}

        {!isPage && newLineCuid !== null && messages.some((one) => one.cuid === newLineCuid) && (
          // From the field back to the news with one key. It shows with the focus
          <button
            type="button"
            onClick={() => {
              const first = document.getElementById(`message-${newLineCuid}`);
              stick(false);
              first?.parentElement?.scrollIntoView({ block: 'start' });
              first?.focus({ preventScroll: true });
            }}
            className="sr-only shrink-0 cursor-pointer rounded-lg text-sm font-bold underline underline-offset-2 focus:not-sr-only focus:py-1"
          >
            Go to the first new message
          </button>
        )}
        {below !== null && (
          // Between the log and the field: it covers no message, and the field does not move when it comes and goes. A low
          // window has no room for a row: small, over the end of the log
          <div className="flex shrink-0 justify-center [@media(height<30rem)]:relative [@media(height<30rem)]:h-0">
            <button
              type="button"
              onClick={goToNewest}
              className="flex h-11 cursor-pointer [@media(height<30rem)]:absolute [@media(height<30rem)]:right-1 [@media(height<30rem)]:bottom-1 items-center gap-2 rounded-full border border-border bg-primary px-4 text-sm font-bold whitespace-nowrap text-background md:h-8"
            >
              <FaArrowDown aria-hidden="true" />
              {below === 0 ? (
                <span className="[@media(height<30rem)]:sr-only">To the newest</span>
              ) : (
                <span>
                  {below}
                  <span className="[@media(height<30rem)]:sr-only">
                    {' '}
                    more <span className="large-text:sr-only">{below === 1 ? 'message' : 'messages'}</span>
                  </span>
                </span>
              )}
            </button>
          </div>
        )}
        <p role="status" className="sr-only">
          {cameText}
        </p>
        {isPage && <TypingIndicator typists={presence.typists('')} />}
        {missed.failed && (
          <div ref={failureRef} className="flex flex-wrap items-center gap-2 text-sm text-danger-text">
            <p role="alert">{missed.retrying ? 'Loading the newest messages.' : 'The newest messages did not load.'}</p>
            <Button variant="secondary" size="sm" loading={missed.retrying} onClick={missed.retry}>
              Try again
            </Button>
          </div>
        )}
        {!props.canWrite && props.readOnlyReason && (
          <p className="rounded-lg border border-border bg-well p-3 text-sm wrap-anywhere text-muted">{props.readOnlyReason}</p>
        )}
        {lostInRoom && (
          <LostEdit key={lostInRoom.cuid} {...lostInRoom} onDiscard={() => discardEdit(lostInRoom.cuid, lostInRoom.text, 'room')} />
        )}
        {editedInRoom && (
          <ChatEditComposer
            key={editedInRoom.message.cuid}
            message={editedInRoom.message}
            text={editedInRoom.text}
            communityCuid={props.communityCuid}
            readers={props.readers}
            onSave={save}
            onCancel={(message) => stopEditing(message, false, texts.edit(message.cuid))}
            onFocusLost={onFocusLostInRoom}
            onHold={(holds) => onHold('edit', holds)}
          />
        )}
        {problemIn(null)}
        {hasField && (
          <ChatComposer
            // It keeps its text during an edit
            hidden={!props.canWrite || editedInRoom !== null}
            id="chat-composer"
            communityCuid={props.communityCuid}
            label={props.composerLabel}
            placeholder={chatPlaceholder(props.readers)}
            readers={props.readers}
            text={texts.field(null)}
            onSend={(body) => send(body)}
            onEditLast={editLast}
            onTypingChange={(typing) => onTypingChange('', typing)}
            onFocusLost={onFocusLostInRoom}
            onHold={isPanel ? (holds) => onHold('room', holds) : undefined}
            audience={props.audience}
          />
        )}
      </section>

      <ThreadPanel
        asColumn={asColumn}
        inPlace={!isPage}
        newInRoom={awayCount}
        replyProblem={threadCuid !== null && problemIn(threadCuid)}
        isQuiet={props.isQuiet}
        thread={thread}
        onClose={closeThread}
        onRetry={() => threadCuid !== null && void showThread(threadCuid)}
        focusRequest={focusRequest}
        takesFocus={takesFocus}
        communityCuid={props.communityCuid}
        readers={props.readers}
        follow={props.follow}
        canWrite={props.canWrite}
        hasField={hasField}
        replyText={texts.field(threadCuid)}
        audience={props.audience}
        onReply={(body) => (threadCuid !== null ? send(body, threadCuid) : Promise.resolve(false))}
        item={{
          ...item,
          onEdit: (message) => startEditing(message, 'thread'),
          onDelete: (message) => askDeletion(message, 'thread'),
        }}
        edited={editedInThread}
        lostEdit={
          lostInThread && (
            <LostEdit
              key={lostInThread.cuid}
              {...lostInThread}
              onDiscard={() => discardEdit(lostInThread.cuid, lostInThread.text, 'thread')}
            />
          )
        }
        onSaveEdit={save}
        onCancelEdit={(message) => stopEditing(message, false, texts.edit(message.cuid))}
        onFocusLost={onFocusLostInThread}
        onHold={onHold}
        replyHolds={held.reply}
        typists={threadCuid !== null ? presence.typists(threadCuid) : []}
        onTypingChange={isPage ? (typing) => threadCuid !== null && onTypingChange(threadCuid, typing) : undefined}
      />

      {threadQuestion}

      <DeleteContentDialog
        open={toDelete !== null && !deletedElsewhere}
        onClose={() => setToDelete(null)}
        onAfterClose={afterDeletionDialog}
        title="Delete this message?"
        description="The text of the message is deleted. A marker stays in its place. This cannot be undone."
        authorName={toldAuthor}
        busy={deleting}
        onDelete={confirmDelete}
      />
    </div>
  );
}
