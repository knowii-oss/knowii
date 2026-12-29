import type { KeyboardEvent, ReactNode } from 'react';
import { useEffect, useSyncExternalStore } from 'react';
import { FaXmark } from 'react-icons/fa6';
import type { ChatMessage, PresenceMember } from '@knowii/common';
import { useCopy } from '@/use-copy';
import { UNDER_NAME } from '@/Components/Members/MemberIdentity';
import { TypingIndicator } from '@/Components/Presence/TypingIndicator';
import type { FollowSpace } from '@/Components/Notifications/thread-follow-words';
import { ThreadFollowControl } from '@/Components/Notifications/ThreadFollowControl';
import { Button, cn, Drawer, EmptyState, Spinner, Textarea, useCoarsePointer } from '@/Components/ui';
import { ChatComposer } from './ChatComposer';
import { ChatEditComposer } from './ChatEditComposer';
import type { ChatMessageItemProps } from './ChatMessageItem';
import { ChatMessageItem } from './ChatMessageItem';
import type { TypedText } from '@/typed-texts';
import type { OpenThread } from './use-open-thread';
import { ROOM_HEIGHT } from './use-room-top';
import { useStickToBottom } from './use-stick-to-bottom';

const TITLE_ID = 'thread-title';
const CLOSE_ID = 'thread-close';
const CLOSE_LABEL = 'Close the thread';

/**
 * Gives the focus to a part of the thread, and brings the whole column in view, with its buttons: a focus alone does not
 * scroll to a field when a part of it shows. In a window that is lower than the column, the element. One scroll: the page
 * scrolls smoothly, and a second one stops the first
 */
function focusInThread(element: HTMLElement | null): void {
  element?.focus({ preventScroll: true });
  const column = element?.closest('[data-thread-column]');
  (column && column.clientHeight <= window.innerHeight ? column : element)?.scrollIntoView({ block: 'nearest' });
}

interface ThreadContentProps {
  /**
   * A column beside the room (a large screen), else a drawer over it
   */
  asColumn: boolean;
  thread: OpenThread;
  onClose: () => void;
  onRetry: () => void;
  /**
   * Changes when the member presses the button of a thread: the focus then goes into the thread, once. `takesFocus` says
   * whether it still has to go there. A thread that the address opens leaves the focus where it is
   */
  focusRequest: number;
  takesFocus: () => boolean;
  communityCuid: string;
  // A member of the community of a chat space follows, mutes or stops following a thread (#1497). Absent: no control
  follow?: FollowSpace | undefined;
  canWrite: boolean;
  /**
   * The reply field is in the page, out of view while the member may not write
   */
  hasField: boolean;
  /**
   * The text of the reply field of this thread
   */
  replyText: TypedText;
  onReply: (body: string) => Promise<boolean>;
  /**
   * The shared props of the message items (edit, delete, reactions)
   */
  item: Omit<ChatMessageItemProps, 'message' | 'editing' | 'onOpenThread'>;
  /**
   * The message of the thread that the member edits (#1582), with its text: its form takes the place of the reply field
   */
  edited: { message: ChatMessage; text: TypedText } | null;
  onSaveEdit: (message: ChatMessage, body: string) => Promise<boolean>;
  onCancelEdit: (message: ChatMessage) => void;
  /**
   * The field of the thread went away with the focus. The same function at each render
   */
  onFocusLost: () => void;
  /**
   * An image or a video waits in the reply field, or in the edit
   */
  onHold: (field: 'reply' | 'edit', holds: boolean) => void;
  // Typing indicators of the thread (#1187)
  typists?: PresenceMember[];
  onTypingChange?: ((typing: boolean) => void) | undefined;
}

export type ThreadPanelProps = Omit<ThreadContentProps, 'thread'> & { thread: OpenThread | null };

/**
 * The thread of a message (#1185): the first message, its replies, and a field to reply. One level: replies have no thread.
 * On a large screen it is a column beside the room, and the member still reads and writes there (#1582). Else it is a drawer
 * over the room. Both show the same content, and Escape closes both.
 */
export function ThreadPanel({ thread, ...props }: ThreadPanelProps) {
  // The key: another thread starts at its own newest reply, with its own text
  const content = thread && <ThreadContent key={thread.cuid} thread={thread} {...props} />;

  if (props.asColumn) {
    return content && <ThreadColumn onClose={props.onClose}>{content}</ThreadColumn>;
  }
  return (
    <Drawer open={thread !== null} onClose={props.onClose} side="right" title="Thread" closeLabel={CLOSE_LABEL} className="sm:max-w-md">
      {content}
    </Drawer>
  );
}

/**
 * What the member typed for a thread where nobody can reply any more: it stays, to read and to copy
 */
function UnsentReply({ text }: { text: TypedText }) {
  const copyText = useCopy();
  const value = useSyncExternalStore(text.subscribe, text.get);
  if (value.trim() === '') {
    return null;
  }

  const copy = () =>
    copyText(value, { copied: 'Reply copied', failed: 'Could not copy the reply', detail: 'Select the text, then copy it.' });

  return (
    <div className="flex shrink-0 flex-col gap-2">
      <label htmlFor="thread-unsent-reply" className="text-sm">
        Your reply was not sent. You can copy it.
      </label>
      <Textarea
        id="thread-unsent-reply"
        readOnly
        rows={2}
        className="min-h-16"
        value={value}
        onFocus={(event) => event.currentTarget.select()}
      />
      <Button variant="secondary" size="sm" className="touch-target self-start" onClick={() => void copy()}>
        Copy the reply
      </Button>
    </div>
  );
}

function ThreadColumn({ onClose, children }: { onClose: () => void; children: ReactNode }) {
  // Escape closes the column when the focus is in it and nothing inside used the key (an edit, a list of mentions). React
  // also brings here the keys of a menu or of the image viewer, which are outside this element in the page: not for the column
  const onKeyDown = (event: KeyboardEvent<HTMLElement>) => {
    if (event.key === 'Escape' && !event.defaultPrevented && event.currentTarget.contains(event.target as Node)) {
      event.preventDefault();
      onClose();
    }
  };

  return (
    <section
      aria-labelledby={TITLE_ID}
      data-thread-column=""
      onKeyDown={onKeyDown}
      className={cn(ROOM_HEIGHT, 'flex w-96 shrink-0 flex-col rounded-lg border border-border bg-surface')}
    >
      <div className="flex items-center justify-between gap-4 border-b border-border py-1 pr-1 pl-4">
        <h2 id={TITLE_ID} tabIndex={-1} className="text-base font-extrabold md:text-base">
          Thread
        </h2>
        <button
          id={CLOSE_ID}
          type="button"
          onClick={onClose}
          aria-label={CLOSE_LABEL}
          className="flex size-10 shrink-0 cursor-pointer items-center justify-center rounded-lg text-muted transition-colors hover:bg-overlay/10 hover:text-primary pointer-coarse:size-11"
        >
          <FaXmark aria-hidden="true" className="size-5" />
        </button>
      </div>
      <div className="flex min-h-0 grow flex-col px-4 py-3">{children}</div>
    </section>
  );
}

function ThreadContent({
  asColumn,
  thread,
  onClose,
  onRetry,
  focusRequest,
  takesFocus,
  communityCuid,
  follow,
  canWrite,
  hasField,
  replyText,
  onReply,
  item,
  edited,
  onSaveEdit,
  onCancelEdit,
  onFocusLost,
  onHold,
  typists = [],
  onTypingChange,
}: ThreadContentProps) {
  const { message: parent, replies, problem } = thread;
  const coarsePointer = useCoarsePointer();
  // The newest reply at the bottom, in view, unless the member reads older ones
  const { attachList, onScroll, stick } = useStickToBottom(replies, edited ? `thread-message-${edited.message.cuid}` : null);

  // The reply field, for a member who came to write. With a finger, the button that closes the thread: the thread is there to
  // be read, and the keyboard stays closed. Without a field, the title. A drawer takes the focus itself in these two cases
  useEffect(() => {
    if (!takesFocus()) {
      return;
    }
    const field = document.getElementById('thread-composer');
    if (field instanceof HTMLTextAreaElement && !field.closest('[hidden]') && !coarsePointer) {
      focusInThread(field);
      field.setSelectionRange(field.value.length, field.value.length);
    } else if (asColumn) {
      focusInThread(document.getElementById(coarsePointer ? CLOSE_ID : TITLE_ID));
    }
  }, [focusRequest, takesFocus, asColumn, coarsePointer]);

  if (problem === 'gone') {
    return (
      <div role="alert">
        <EmptyState
          title="This thread is not available"
          description="It was deleted, or you may not read it."
          action={
            <Button variant="secondary" size="sm" onClick={onClose}>
              Back to the chat
            </Button>
          }
        />
      </div>
    );
  }

  const failed = problem === 'failed' && (
    <div role="alert" className="flex flex-wrap items-center gap-2 py-2 text-sm text-danger-text">
      The thread did not load.
      <Button variant="secondary" size="sm" onClick={onRetry}>
        Try again
      </Button>
    </div>
  );

  if (parent === null) {
    return failed || <Spinner label="Loading the thread" />;
  }

  return (
    <div className="flex h-full min-h-0 flex-col gap-3 [@media(height<30rem)]:gap-1">
      {/* The first message scrolls with the replies: a long one, or a low window, leaves them their room (#1582) */}
      <div
        id="thread-messages"
        ref={attachList}
        role="group"
        aria-label="First message and replies"
        // The keyboard scrolls it, also when no reply has a button
        tabIndex={0}
        onScroll={onScroll}
        className="min-h-0 grow basis-0 overflow-y-auto"
      >
        {/* One element: the scroll follows the height of all that it holds, also of a part that comes later */}
        <div className="flex flex-col gap-3">
          <ChatMessageItem {...item} idPrefix="thread-message" message={parent} editing={edited?.message.cuid === parent.cuid} />
          {follow && !parent.deleted_at && (
            // Under the name, as the text of the message
            <div className="px-2">
              <ThreadFollowControl
                communityCuid={communityCuid}
                space={follow}
                kind="message"
                cuid={parent.cuid}
                // The messages of the room do not all have the state: the answer of the server for the thread has it
                follow={
                  thread.isWhole && parent.follow_state !== undefined
                    ? { state: parent.follow_state, reason: parent.follow_reason ?? null }
                    : undefined
                }
                className={UNDER_NAME}
              />
            </div>
          )}
          {/* Under the name too, with a line over the whole width */}
          <div className="border-b border-border px-2 pb-2">
            <p className={cn('text-xs text-muted', UNDER_NAME)}>{parent.reply_count === 1 ? '1 reply' : `${parent.reply_count} replies`}</p>
          </div>
          {failed}
          {replies === null ? (
            !failed && <Spinner label="Loading the replies" />
          ) : (
            // It comes with the replies in it: a screen reader says the ones that come later only
            <div role="log" aria-label="Replies" aria-live="polite">
              <ol className="flex flex-col gap-1">
                {replies.map((reply) => (
                  <li key={reply.cuid}>
                    <ChatMessageItem {...item} idPrefix="thread-message" message={reply} editing={edited?.message.cuid === reply.cuid} />
                  </li>
                ))}
              </ol>
            </div>
          )}
        </div>
      </div>
      <TypingIndicator typists={typists} />
      {parent.deleted_at && (
        <p className="rounded-lg border border-border bg-well p-3 text-sm text-muted">
          The first message was deleted. Nobody can reply in this thread.
        </p>
      )}
      {parent.deleted_at && <UnsentReply text={replyText} />}
      {edited && (
        <ChatEditComposer
          key={edited.message.cuid}
          message={edited.message}
          text={edited.text}
          communityCuid={communityCuid}
          onSave={onSaveEdit}
          onCancel={onCancelEdit}
          onFocusLost={onFocusLost}
          onHold={(holds) => onHold('edit', holds)}
        />
      )}
      {hasField && !parent.deleted_at && (
        <ChatComposer
          // It keeps its text during an edit
          hidden={!canWrite || edited !== null}
          id="thread-composer"
          communityCuid={communityCuid}
          label="Reply in the thread"
          // One row of the field, also at 320 px
          placeholder="Reply"
          text={replyText}
          onSend={(body) => {
            // One's own reply shows, wherever the member was reading
            stick(true);
            return onReply(body);
          }}
          onTypingChange={onTypingChange}
          onFocusLost={onFocusLost}
          onHold={(holds) => onHold('reply', holds)}
        />
      )}
    </div>
  );
}
