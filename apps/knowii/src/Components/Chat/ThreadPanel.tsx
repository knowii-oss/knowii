import type { ChatMessage, PresenceMember } from '@knowii/common';
import { TypingIndicator } from '@/Components/Presence/TypingIndicator';
import { ThreadFollowControl } from '@/Components/Notifications/ThreadFollowControl';
import { Drawer, Spinner } from '@/Components/ui';
import { ChatComposer } from './ChatComposer';
import { ChatEditComposer } from './ChatEditComposer';
import type { ChatMessageItemProps } from './ChatMessageItem';
import { ChatMessageItem } from './ChatMessageItem';
import { useStickToBottom } from './use-stick-to-bottom';

export interface ThreadPanelProps {
  open: boolean;
  onClose: () => void;
  communityCuid: string;
  // A member of the community of a chat space follows, mutes or stops following a thread (#1497). Absent: no control
  follow?: { spaceCuid: string } | undefined;
  parent: ChatMessage | null;
  replies: ChatMessage[] | null;
  canWrite: boolean;
  /**
   * The reply field is in the page, out of view while the member may not write: it keeps its text
   */
  hasField: boolean;
  onReply: (body: string) => Promise<boolean>;
  /**
   * The shared props of the message items (edit, delete, reactions)
   */
  item: Omit<ChatMessageItemProps, 'message' | 'editing' | 'onOpenThread'>;
  /**
   * The message of the thread that the member edits (#1582): its form takes the place of the reply field
   */
  edited: ChatMessage | null;
  editedText: string;
  onSaveEdit: (message: ChatMessage, body: string) => Promise<boolean>;
  onCancelEdit: (message: ChatMessage) => void;
  onEditTextChange: (message: ChatMessage, text: string) => void;
  /**
   * The field of the thread went away with the focus. The same function at each render
   */
  onFocusLost: () => void;
  // Typing indicators of the thread (#1187)
  typists?: PresenceMember[];
  onTypingChange?: ((typing: boolean) => void) | undefined;
}

/**
 * The thread of a message in a side panel (#1185): the first message, its replies, and a field to reply. Escape closes
 * it (Drawer). One level: replies have no thread.
 */
export function ThreadPanel({
  open,
  onClose,
  communityCuid,
  follow,
  parent,
  replies,
  canWrite,
  hasField,
  onReply,
  item,
  edited,
  editedText,
  onSaveEdit,
  onCancelEdit,
  onEditTextChange,
  onFocusLost,
  typists = [],
  onTypingChange,
}: ThreadPanelProps) {
  // The newest reply at the bottom, in view, unless the member reads older ones
  const { attachList, onScroll, stick } = useStickToBottom(replies, edited ? `thread-message-${edited.cuid}` : null);

  return (
    <Drawer open={open} onClose={onClose} side="right" title="Thread" closeLabel="Close the thread" className="sm:max-w-md">
      {parent === null ? (
        <Spinner label="Loading the thread" />
      ) : (
        <div className="flex h-full flex-col gap-3">
          <ChatMessageItem {...item} idPrefix="thread-message" message={parent} editing={edited?.cuid === parent.cuid} />
          {follow && !parent.deleted_at && (
            <ThreadFollowControl
              key={parent.cuid}
              communityCuid={communityCuid}
              spaceCuid={follow.spaceCuid}
              kind="message"
              cuid={parent.cuid}
            />
          )}
          <p className="border-b border-border pb-2 text-xs text-muted">
            {parent.reply_count === 1 ? '1 reply' : `${parent.reply_count} replies`}
          </p>
          <div
            id="thread-replies"
            ref={attachList}
            role="log"
            aria-label="Replies"
            aria-live="polite"
            // The keyboard scrolls it, also when no reply has a button
            tabIndex={0}
            onScroll={onScroll}
            className="min-h-0 grow overflow-y-auto"
          >
            <ol className="flex flex-col gap-1">
              {replies === null ? (
                <li>
                  <Spinner label="Loading the replies" />
                </li>
              ) : (
                replies.map((reply) => (
                  <li key={reply.cuid}>
                    <ChatMessageItem {...item} idPrefix="thread-message" message={reply} editing={edited?.cuid === reply.cuid} />
                  </li>
                ))
              )}
            </ol>
          </div>
          <TypingIndicator typists={typists} />
          {edited && (
            <ChatEditComposer
              key={edited.cuid}
              message={edited}
              text={editedText}
              communityCuid={communityCuid}
              onSave={onSaveEdit}
              onCancel={onCancelEdit}
              onTextChange={onEditTextChange}
              onFocusLost={onFocusLost}
            />
          )}
          {hasField && !parent.deleted_at && (
            <ChatComposer
              // It keeps its text during an edit
              hidden={!canWrite || edited !== null}
              id="thread-composer"
              communityCuid={communityCuid}
              label="Reply in the thread"
              onSend={(body) => {
                // One's own reply shows, wherever the member was reading
                stick(true);
                return onReply(body);
              }}
              autoFocus
              onTypingChange={onTypingChange}
              onFocusLost={onFocusLost}
            />
          )}
        </div>
      )}
    </Drawer>
  );
}
