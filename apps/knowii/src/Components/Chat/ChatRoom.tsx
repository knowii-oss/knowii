import { useCallback, useEffect, useRef, useState } from 'react';
import type { Author, ApiResult, ChatMessage, ContentRemovalInput, PresenceMember } from '@knowii/common';
import { CONVERSATION_EVENTS, useAppData, usePresence, useSocket } from '@knowii/common';
import { DeleteContentDialog } from '@/Components/Moderation/DeleteContentDialog';
import type { RemovalErrors } from '@/Components/Moderation/removal-errors';
import { removalErrorsOf } from '@/Components/Moderation/removal-errors';
import { HereNowButton } from '@/Components/Presence/HereNowButton';
import { TypingIndicator } from '@/Components/Presence/TypingIndicator';
import { cn, EmptyState, LoadMoreButton, useCoarsePointer, useFocusAfterRender } from '@/Components/ui';
import { ChatComposer } from './ChatComposer';
import { ChatEditComposer } from './ChatEditComposer';
import { ChatMessageItem } from './ChatMessageItem';
import { ThreadPanel } from './ThreadPanel';
import type { ChatBackend } from './chat-backend';
import { useStickToBottom } from './use-stick-to-bottom';

// The live channel of the room: the channel of the chat space, or of the conversation (#1186)
export type ChatRoomLive = { type: 'space'; communityCuid: string; spaceCuid: string } | { type: 'conversation'; conversationCuid: string };

export interface ChatRoomProps {
  communityCuid: string;
  communitySlug: string;
  // The name of the room for screen readers ("Chat of General") and the label of the message field ("Message General")
  label: string;
  composerLabel: string;
  backend: ChatBackend;
  live: ChatRoomLive;
  initialMessages: ChatMessage[];
  hasMore: boolean;
  // The first message after the last one the member read: the "new messages" line goes before it
  firstUnreadCuid: string | null;
  currentUserCuid: string | null;
  canWrite: boolean;
  canReact: boolean;
  // False in a conversation where the member may no longer write: no "Edit" on their own messages. A chat space leaves it out
  canEditOwn?: boolean | undefined;
  // The people of a conversation of direct messages, for the report of a message (#1394). Absent in a chat space
  participants?: Author[] | undefined;
  // A member of the community of a chat space can follow, mute or stop following a thread (#1497)
  follow?: { spaceCuid: string } | undefined;
  // Why the member cannot write, shown instead of the field (a block, direct messages turned off)
  readOnlyReason?: string | undefined;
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
const JUMP_IN_THREAD_DELAY_MS = 300;
const MESSAGE_HASH = '#message-';
// WARNING: aligned with THREAD_QUERY_PARAM in Notifications/notification-link.ts
const THREAD_QUERY_PARAM = 'thread';

type Place = 'room' | 'thread';

const sortByTime = (messages: ChatMessage[]) =>
  [...messages].sort((a, b) => new Date(a.created_at).getTime() - new Date(b.created_at).getTime());

/**
 * A chat room: messages in order, newest at the bottom, older ones on demand, threads in a side panel when the backend
 * has them, live through the channel of the room (identifiers only, the message loads through the API), and unread
 * markers. Members see who is here and who is typing (#1187). Chat spaces (#1185) and conversations (#1186) use it.
 */
export function ChatRoom(props: ChatRoomProps) {
  const { backend, currentUserCuid } = props;
  const { showToast } = useAppData();
  const [messages, setMessages] = useState<ChatMessage[]>(props.initialMessages);
  const [hasMore, setHasMore] = useState(props.hasMore);
  const olderRef = useRef<HTMLDivElement>(null);
  const [loadingOlder, setLoadingOlder] = useState(false);
  // The message that the member edits, and where: the first message of a thread is in the room and in the thread
  const [editing, setEditing] = useState<{ cuid: string; place: Place; text: string } | null>(null);
  // The texts of the edits that are not saved: the form can go away without a "Cancel", and the next edit starts with them
  const editTexts = useRef(new Map<string, string>());
  // The message field stays in the page, out of view, when the member may no longer write: it keeps its text (a block that
  // the member takes back)
  const [hasField, setHasField] = useState(props.canWrite);
  if (props.canWrite && !hasField) {
    setHasField(true);
  }
  const [toDelete, setToDelete] = useState<ChatMessage | null>(null);
  // The author who reads why the team deletes their message (#1394). The name stays in the dialog while it closes
  const [toldAuthor, setToldAuthor] = useState<string | null>(null);
  const [deleting, setDeleting] = useState(false);
  const [threadOf, setThreadOf] = useState<ChatMessage | null>(null);
  const [replies, setReplies] = useState<ChatMessage[] | null>(null);
  // The form goes away when the message is deleted, when its thread closes, or when the member may no longer edit
  const editable = editing?.place === 'thread' ? [...(threadOf ? [threadOf] : []), ...(replies ?? [])] : messages;
  const edited =
    (editing && props.canEditOwn !== false && editable.find((message) => message.cuid === editing.cuid && !message.deleted_at)) || null;
  if (editing && !edited) {
    setEditing(null);
  }
  const editedInRoom = editing?.place === 'room' ? edited : null;
  const editedInThread = editing?.place === 'thread' ? edited : null;
  // The newest message at the bottom: the log goes there on load and when a message comes, and stays there when its height
  // changes, unless the member reads older ones (#1582)
  const {
    listRef: logRef,
    attachList: attachLog,
    onScroll: onLogScroll,
    stick,
  } = useStickToBottom(messages, editedInRoom ? `message-${editedInRoom.cuid}` : null);
  // A link from a notification (#1484): `?thread={cuid}#message-{cuid}`. The message gets the focus once it is in the page.
  const [jump, setJump] = useState<{ cuid: string; inThread: boolean } | null>(null);
  const handledJump = useRef<typeof jump>(null);
  const focusAfterRender = useFocusAfterRender();
  const coarsePointer = useCoarsePointer();
  // The field that had the focus is gone, and nothing else took the focus (another person deleted the message in edit, the
  // right to write ended): the message field of the same place gets it, else the messages. After a save or a "Cancel",
  // stopEditing chose the element already: its effect runs before this one
  const focusLostIn = useRef<Place | null>(null);
  useEffect(() => {
    const place = focusLostIn.current;
    focusLostIn.current = null;
    // A browser leaves the focus for a moment in a field that is hidden now
    const focused = document.activeElement !== document.body && !document.activeElement?.closest('[hidden]');
    if (place === null || focused) {
      return;
    }
    const field = document.getElementById(place === 'thread' ? 'thread-composer' : 'chat-composer');
    const list = place === 'thread' ? document.getElementById('thread-replies') : logRef.current;
    (field && !field.closest('[hidden]') ? field : list)?.focus({ preventScroll: true });
  });
  const onFocusLostInRoom = useCallback(() => {
    focusLostIn.current = 'room';
  }, []);
  const onFocusLostInThread = useCallback(() => {
    focusLostIn.current = 'thread';
  }, []);
  const latest = useRef({ messages, hasMore, editing });

  const presence = usePresence({
    channel: currentUserCuid ? props.presence.channel : null,
    visible: props.presence.visible,
    fetchMembers: props.presence.fetchMembers,
    currentUserCuid,
    // A thread is the cuid of its first message: only the threads of the messages of this page
    acceptsScope: (scope) => latest.current.messages.some((message) => message.cuid === scope),
  });
  const { notifyTyping, stopTyping } = presence;
  const onTypingChange = useCallback(
    (scope: string, typing: boolean) => (typing ? notifyTyping(scope) : stopTyping(scope)),
    [notifyTyping, stopTyping],
  );

  // Remember what the member read (unread markers)
  const lastCuid = messages.at(-1)?.cuid;
  useEffect(() => {
    if (lastCuid && currentUserCuid) {
      void backend.markAsRead(lastCuid);
    }
  }, [lastCuid, currentUserCuid, backend]);

  useEffect(() => {
    latest.current = { messages, hasMore, editing };
  });

  const upsert = useCallback((list: ChatMessage[], message: ChatMessage) => {
    const exists = list.some((item) => item.cuid === message.cuid);
    return sortByTime(exists ? list.map((item) => (item.cuid === message.cuid ? message : item)) : [...list, message]);
  }, []);

  const applyMessage = useCallback(
    (message: ChatMessage) => {
      if (message.parent_cuid) {
        setReplies((current) => (current && threadOf?.cuid === message.parent_cuid ? upsert(current, message) : current));
      } else {
        setMessages((current) => upsert(current, message));
        setThreadOf((current) => (current?.cuid === message.cuid ? message : current));
      }
    },
    [threadOf?.cuid, upsert],
  );

  const reload = useCallback(
    async (cuid: string) => {
      const result = await backend.get(cuid);
      if (result.ok) {
        applyMessage(result.data);
      }
    },
    [applyMessage, backend],
  );

  // useSocket keys the subscription on the channel name: a new object at each render is fine
  const live = props.live;
  useSocket({
    channel: live as { type: 'space'; communityCuid: string; spaceCuid: string },
    event: (live.type === 'space'
      ? [...SPACE_MESSAGE_EVENTS]
      : [...CONVERSATION_EVENTS]) as unknown as (typeof SPACE_MESSAGE_EVENTS)[number][],
    callback: (_event, payload) => {
      const data = payload as { message_cuid?: string | null; parent_cuid?: string | null };
      if (!data.message_cuid) {
        return;
      }
      void reload(data.message_cuid);
      // A reply changes the count of its thread
      if (data.parent_cuid) {
        void reload(data.parent_cuid);
      }
    },
  });

  // The address names a message (`?thread={cuid}#message-{cuid}`): open its thread, or load older messages until it is there
  const { thread: openThreadOf, list: listMessages } = backend;
  useEffect(() => {
    const followLink = async () => {
      if (!window.location.hash.startsWith(MESSAGE_HASH)) {
        return;
      }
      const cuid = decodeURIComponent(window.location.hash.slice(MESSAGE_HASH.length));
      const thread = new URLSearchParams(window.location.search).get(THREAD_QUERY_PARAM);
      if (thread && openThreadOf) {
        const result = await openThreadOf(thread);
        if (result.ok) {
          setThreadOf(result.data.message);
          setReplies(result.data.replies);
          setJump({ cuid, inThread: true });
        }
        return;
      }
      let known = latest.current.messages;
      let more = latest.current.hasMore;
      for (let page = 0; page < JUMP_MAX_PAGES && more; page++) {
        const shown = known;
        const oldest = shown[0];
        if (!oldest || shown.some((message) => message.cuid === cuid)) {
          break;
        }
        const result = await listMessages(oldest.cuid);
        if (!result.ok) {
          break;
        }
        known = sortByTime([...result.data.messages.filter((item) => !shown.some((message) => message.cuid === item.cuid)), ...shown]);
        more = result.data.hasMore;
        setMessages(known);
        setHasMore(more);
      }
      setJump({ cuid, inThread: false });
    };
    const onHashChange = () => void followLink();
    void followLink();
    window.addEventListener('hashchange', onHashChange);
    return () => window.removeEventListener('hashchange', onHashChange);
  }, [listMessages, openThreadOf]);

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
  }, [jump, messages, replies, stick]);

  const loadOlder = async () => {
    const oldest = messages[0];
    if (!oldest) {
      return;
    }
    setLoadingOlder(true);
    stick(false);
    const result = await backend.list(oldest.cuid);
    setLoadingOlder(false);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    // The place of now: the member can scroll while the messages load
    const log = logRef.current;
    const before = log ? log.scrollHeight - log.scrollTop : 0;
    setMessages((current) =>
      sortByTime([...result.data.messages.filter((item) => !current.some((shown) => shown.cuid === item.cuid)), ...current]),
    );
    setHasMore(result.data.hasMore);
    // Keep the messages that the member was reading in place. The button goes with the last page: the log takes its focus
    const buttonGoes = !result.data.hasMore && olderRef.current?.contains(document.activeElement);
    requestAnimationFrame(() => {
      if (log) {
        log.scrollTop = log.scrollHeight - before;
        if (buttonGoes) {
          log.focus({ preventScroll: true });
        }
      }
    });
  };

  const send = async (body: string, parentCuid?: string) => {
    stick(true);
    const result = await backend.create(body, parentCuid);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return false;
    }
    applyMessage(result.data);
    if (parentCuid) {
      void reload(parentCuid);
    }
    return true;
  };

  const save = async (message: ChatMessage, body: string) => {
    const result = await backend.update(message.cuid, body);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return false;
    }
    applyMessage(result.data);
    if ((editTexts.current.get(message.cuid) ?? body) !== body) {
      // The member typed on during the save: the text stays, and so does the form
      return false;
    }
    stopEditing(message, true);
    return true;
  };

  const startEditing = (message: ChatMessage, place: Place) =>
    setEditing({ cuid: message.cuid, place, text: editTexts.current.get(message.cuid) ?? message.body ?? '' });
  const keepEditText = (message: ChatMessage, text: string) => editTexts.current.set(message.cuid, text);

  // The focus once the edit field is gone. In the thread panel (#1624): on the saved message, or back on its "Edit"
  // button after Cancel or Escape. In the room: back in the message field (keyboard flow of #1185, the Up arrow edits). With
  // a finger, or without a message field: on the message, so that the keyboard of a phone does not open again (#1582).
  const stopEditing = (message: ChatMessage, saved: boolean) => {
    editTexts.current.delete(message.cuid);
    // A save ends its own edit only: the member can be in the edit of another message, or somewhere else after "Cancel"
    if (latest.current.editing !== editing) {
      return;
    }
    const inThread = editing?.place === 'thread';
    setEditing(null);
    focusAfterRender(() => {
      if (!inThread) {
        const field = coarsePointer ? null : document.getElementById('chat-composer');
        return field ?? document.getElementById(`message-${message.cuid}`);
      }
      const item = document.getElementById(`thread-message-${message.cuid}`);
      return saved ? item : item?.querySelector<HTMLElement>('[data-opens="edit"]');
    });
  };

  const confirmDelete = async (reason: ContentRemovalInput | null): Promise<RemovalErrors | void> => {
    if (!toDelete) {
      return;
    }
    setDeleting(true);
    const result = await backend.remove(toDelete.cuid, reason);
    setDeleting(false);
    if (!result.ok) {
      const errors = removalErrorsOf(result.errors);
      if (errors) {
        return errors;
      }
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    const deleted = toDelete;
    setToDelete(null);
    void reload(deleted.cuid);
    if (deleted.parent_cuid) {
      void reload(deleted.parent_cuid);
    }
  };

  const openThread = async (message: ChatMessage) => {
    if (!backend.thread) {
      return;
    }
    setThreadOf(message);
    setReplies(null);
    const result = await backend.thread(message.cuid);
    if (result.ok) {
      setThreadOf(result.data.message);
      setReplies(result.data.replies);
    } else {
      showToast({ severity: 'error', summary: result.message });
    }
  };

  // Up arrow in the empty field: edit the last own message
  const editLast = () => {
    const last = [...messages].reverse().find((message) => !message.deleted_at && message.author?.cuid === currentUserCuid);
    if (last) {
      startEditing(last, 'room');
    }
  };

  const item = {
    reactionTargetFor: backend.reactionTarget,
    currentUserCuid,
    canReact: props.canReact,
    canEditOwn: props.canEditOwn,
    participants: props.participants,
    onDelete: (message: ChatMessage) => {
      setToldAuthor(message.author !== null && message.author.cuid !== currentUserCuid ? message.author.name : null);
      setToDelete(message);
    },
  };

  return (
    <section
      aria-label={props.label}
      // On a small screen, the room takes the height that the page leaves (#1582), with a minimum: under it, the page
      // scrolls. In a low window (the keyboard of a phone is open, a large zoom) the page scrolls in any case, so the minimum
      // is larger, and never more than the window: the message field shows with the last messages above it
      className={cn(
        'flex h-[70vh] min-h-96 flex-col gap-3',
        'max-md:h-auto max-md:min-h-68 max-md:grow max-md:basis-0 max-md:gap-2',
        'max-md:[@media(height<30rem)]:min-h-[min(20rem,100dvh)]',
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
          aria-live="polite"
          tabIndex={0}
          onScroll={onLogScroll}
          className="min-h-0 grow basis-0 overflow-y-auto rounded-lg border border-border bg-well p-2"
        >
          {hasMore && (
            // Not a message: a screen reader does not say its changes ("Loading") as news of the log
            <div ref={olderRef} aria-live="off">
              <LoadMoreButton size="sm" onClick={() => void loadOlder()} loading={loadingOlder} className="py-1">
                Load older messages
              </LoadMoreButton>
            </div>
          )}
          <ol>
            {messages.map((message) => (
              <li key={message.cuid}>
                {message.cuid === props.firstUnreadCuid && (
                  <p
                    role="separator"
                    aria-label="New messages"
                    className="my-2 flex items-center gap-2 text-xs font-bold text-secondary-text"
                  >
                    <span aria-hidden="true" className="h-px grow bg-secondary" />
                    New messages
                    <span aria-hidden="true" className="h-px grow bg-secondary" />
                  </p>
                )}
                <ChatMessageItem
                  {...item}
                  message={message}
                  editing={editedInRoom?.cuid === message.cuid}
                  onEdit={(m) => startEditing(m, 'room')}
                  onOpenThread={backend.thread ? (m) => void openThread(m) : undefined}
                />
              </li>
            ))}
          </ol>
        </div>
      )}

      <TypingIndicator typists={presence.typists('')} />
      {!props.canWrite && props.readOnlyReason && (
        <p className="rounded-lg border border-border bg-well p-3 text-sm text-muted">{props.readOnlyReason}</p>
      )}
      {editedInRoom && (
        <ChatEditComposer
          key={editedInRoom.cuid}
          message={editedInRoom}
          text={editing?.text ?? ''}
          communityCuid={props.communityCuid}
          onSave={save}
          onCancel={(message) => stopEditing(message, false)}
          onTextChange={keepEditText}
          onFocusLost={onFocusLostInRoom}
        />
      )}
      {hasField && (
        <ChatComposer
          // It keeps its text during an edit
          hidden={!props.canWrite || editedInRoom !== null}
          id="chat-composer"
          communityCuid={props.communityCuid}
          label={props.composerLabel}
          placeholder="Write a message"
          onSend={(body) => send(body)}
          onEditLast={editLast}
          onTypingChange={(typing) => onTypingChange('', typing)}
          onFocusLost={onFocusLostInRoom}
        />
      )}

      <ThreadPanel
        open={threadOf !== null}
        onClose={() => {
          setThreadOf(null);
          setReplies(null);
        }}
        communityCuid={props.communityCuid}
        follow={props.follow}
        parent={threadOf}
        replies={replies}
        canWrite={props.canWrite}
        hasField={hasField}
        onReply={(body) => (threadOf ? send(body, threadOf.cuid) : Promise.resolve(false))}
        item={{ ...item, onEdit: (message) => startEditing(message, 'thread') }}
        edited={editedInThread}
        editedText={editing?.text ?? ''}
        onSaveEdit={save}
        onCancelEdit={(message) => stopEditing(message, false)}
        onEditTextChange={keepEditText}
        onFocusLost={onFocusLostInThread}
        typists={threadOf ? presence.typists(threadOf.cuid) : []}
        onTypingChange={(typing) => threadOf && onTypingChange(threadOf.cuid, typing)}
      />

      <DeleteContentDialog
        open={toDelete !== null}
        onClose={() => setToDelete(null)}
        title="Delete this message?"
        description="The text of the message is deleted. A marker stays in its place. This cannot be undone."
        authorName={toldAuthor}
        busy={deleting}
        onDelete={confirmDelete}
      />
    </section>
  );
}
