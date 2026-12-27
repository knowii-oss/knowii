import { useRef } from 'react';
import type { Author, ChatMessage, ReactionSummary, ReactionTarget } from '@knowii/common';
import { FaPen, FaRegFaceSmile, FaReply } from 'react-icons/fa6';
import { ContentMenu } from '@/Components/Content/ContentMenu';
import { MemberIdentity, UNDER_NAME } from '@/Components/Members/MemberIdentity';
import type { ReactionBarHandle } from '@/Components/Reactions/ReactionBar';
import { ReactionBar } from '@/Components/Reactions/ReactionBar';
import { useIsVisitor } from '@/Components/Reader/Reader';
import { Badge, Button, cn, MarkdownContent, RelativeTime } from '@/Components/ui';

export interface ChatMessageItemProps {
  communitySlug: string;
  message: ChatMessage;
  // The reaction endpoint of a message: in a chat space or in a conversation (#1186)
  reactionTargetFor: (messageCuid: string) => ReactionTarget;
  currentUserCuid: string | null;
  canReact: boolean;
  /**
   * Whether the member may edit their own messages here. False in a conversation where they may no longer write (a
   * block, direct messages turned off): the server refuses the edit, the delete of an own message stays.
   */
  canEditOwn?: boolean | undefined;
  /**
   * The people of the conversation of a direct message, for its report (#1394). Absent in a chat space
   */
  participants?: Author[] | undefined;
  /**
   * The member edits this message: the form is in the place of the message field (ChatEditComposer, #1582), and the message
   * says "Editing"
   */
  editing: boolean;
  onEdit: (message: ChatMessage) => void;
  onDelete: (message: ChatMessage) => void;
  /**
   * The member reacted, or took a reaction back
   */
  onReacted?: ((message: ChatMessage, reactions: ReactionSummary) => void) | undefined;
  /**
   * Open the thread of the message. Absent for the replies (one level). `opener` is the button: the focus comes back to it
   */
  onOpenThread?: ((message: ChatMessage, opener: HTMLElement) => void) | undefined;
  /**
   * Prefix of the id of the message in the page (`message-{cuid}`): the target of a link from a notification (#1484). The
   * thread panel shows the same messages again, so it gives another prefix.
   */
  idPrefix?: string;
}

/**
 * A message of a chat (#1185): author, time and text, one row with "Reply" and the reactions, and the menu of the other actions
 * (#1584). A deleted message is a marker. A line that says that a member left a group conversation has no actions.
 */
export function ChatMessageItem(props: ChatMessageItemProps) {
  const { message, currentUserCuid } = props;
  const isVisitor = useIsVisitor();
  const reactionBar = useRef<ReactionBarHandle>(null);
  const own = message.author !== null && message.author.cuid === currentUserCuid;

  // A line of a conversation that says what happened (ADR 0028): no actions, no reactions
  if (message.notice === 'left') {
    return (
      <p className="px-2 py-2 text-center text-sm wrap-anywhere text-muted italic">
        <span dir="auto">{message.author?.name ?? 'Deleted member'}</span> left the conversation.
      </p>
    );
  }

  if (message.deleted_at) {
    return (
      <article aria-label="Deleted message" className="flex flex-col gap-1 px-2 py-2 text-sm text-muted italic">
        This message was deleted.
        {props.onOpenThread && message.reply_count > 0 && <ThreadSummary {...props} />}
      </article>
    );
  }

  const authorName = message.author?.name ?? 'Deleted member';

  return (
    <article
      id={`${props.idPrefix ?? 'message'}-${message.cuid}`}
      // The target of a link from a notification gets the focus, and its outline stays until the focus leaves (#1484)
      tabIndex={-1}
      aria-label={`Message by ${authorName}`}
      className="group/item flex scroll-mt-24 flex-col rounded-lg px-2 py-1 outline-none focus:outline-2 focus:outline-solid focus:outline-primary focus-within:bg-overlay/5 hover:bg-overlay/5"
    >
      <header className="flex min-h-11 items-center justify-between gap-2 md:min-h-8">
        <MemberIdentity
          author={message.author}
          communitySlug={props.communitySlug}
          badge={props.editing && <Badge variant="info">Editing</Badge>}
        >
          <RelativeTime date={message.created_at} />
          {message.edited_at && 'edited'}
        </MemberIdentity>
        {!props.editing && (
          <ContentMenu
            label={`More actions for the message by ${authorName}`}
            actions={[
              !isVisitor &&
                (message.reactions?.length ?? 0) > 0 && {
                  label: 'See who reacted',
                  icon: <FaRegFaceSmile />,
                  onSelect: () => reactionBar.current?.showWhoReacted(),
                },
              own && props.canEditOwn !== false && { label: 'Edit', icon: <FaPen />, onSelect: () => props.onEdit(message) },
            ]}
            // The author, or a moderator who ranks above the author (#1394): the server says it per message
            onDelete={(message.can_delete ?? own) ? () => props.onDelete(message) : undefined}
            report={
              props.participants
                ? {
                    kind: 'direct_message',
                    cuid: message.cuid,
                    author: message.author,
                    onlyTwoPeople: props.participants.every(
                      (person) => person.cuid === currentUserCuid || person.cuid === message.author?.cuid,
                    ),
                  }
                : { kind: 'chat_message', cuid: message.cuid, author: message.author }
            }
          />
        )}
      </header>
      <div data-slot="under-name" className={cn('flex min-w-0 flex-col', UNDER_NAME)}>
        <MarkdownContent html={message.body_html ?? ''} className="break-words prose-p:my-1" />
        <ReactionBar
          ref={reactionBar}
          target={props.reactionTargetFor(message.cuid)}
          initialReactions={message.reactions}
          canReact={props.canReact}
          onChanged={(reactions) => props.onReacted?.(message, reactions)}
          itemLabel={`the message by ${authorName}`}
        >
          {props.onOpenThread && (
            <Button
              variant="ghost"
              size="sm"
              className="-ms-3 max-md:h-11"
              aria-label={`Reply to ${authorName} in a thread`}
              onClick={(event) => props.onOpenThread?.(message, event.currentTarget)}
            >
              <FaReply aria-hidden="true" className="text-muted" />
              Reply
            </Button>
          )}
        </ReactionBar>
        {props.onOpenThread && message.reply_count > 0 && <ThreadSummary {...props} />}
      </div>
    </article>
  );
}

function ThreadSummary({ message, onOpenThread }: ChatMessageItemProps) {
  return (
    <button
      type="button"
      onClick={(event) => onOpenThread?.(message, event.currentTarget)}
      className="touch-target w-fit cursor-pointer gap-1 rounded text-sm font-bold text-secondary-text hover:underline"
    >
      {message.reply_count === 1 ? '1 reply' : `${message.reply_count} replies`}
      {message.last_reply_at && (
        <span className="font-normal text-muted">
          {' '}
          · last <RelativeTime date={message.last_reply_at} />
        </span>
      )}
    </button>
  );
}
