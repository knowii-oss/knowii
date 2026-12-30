import { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import type { ChatMessage, Conversation } from '@knowii/common';
import { conversationPresenceChannel, conversationTitle, knowiiApiClient, MESSAGES_URL, useAppData } from '@knowii/common';
import { FaBan, FaEllipsis } from 'react-icons/fa6';
import { ChatRoom } from '@/Components/Chat/ChatRoom';
import { conversationChatBackend } from '@/Components/Chat/chat-backend';
import { Button, ConfirmDialog, DropdownMenu, DropdownMenuItem, dropdownMenuItemClasses, sentence } from '@/Components/ui';

export interface ConversationViewProps {
  communityCuid: string;
  communitySlug: string;
  conversation: Conversation;
  // WARNING: aligned with ConversationController.php
  messages: { items: ChatMessage[]; has_more: boolean; first_unread_cuid: string | null };
  currentUserCuid: string;
  canSend: boolean;
  // One-to-one conversations: whether the current member blocked the other one
  blockedByMe: boolean;
  directMessagesEnabled: boolean;
  showsOnlineStatus: boolean;
}

// Hidden members see no typing indicators in conversations: there is no list to read
const noMembers = () => Promise.resolve({ ok: true as const, message: '', data: [] });

/**
 * One conversation of direct messages (#1186): its members, its messages as a chat room without threads, typing
 * indicators (#1187), Block or Unblock for a one-to-one conversation, and "Leave conversation" in the menu of a group
 * (ADR 0028), after a question that says what happens.
 */
export function ConversationView(props: ConversationViewProps) {
  const { conversation, currentUserCuid } = props;
  const { showToast } = useAppData();
  const [busy, setBusy] = useState(false);
  const [confirmingLeave, setConfirmingLeave] = useState(false);
  const backend = useMemo(() => conversationChatBackend(props.communityCuid, conversation.cuid), [props.communityCuid, conversation.cuid]);
  const title = conversationTitle(conversation, currentUserCuid);
  const other = conversation.is_direct
    ? (conversation.participants ?? []).find((participant) => participant.cuid !== currentUserCuid)
    : undefined;

  const readOnlyReason = props.blockedByMe
    ? sentence`You blocked ${other?.name ?? 'this member'}. Unblock them to write again.`
    : !props.directMessagesEnabled
      ? 'Direct messages are turned off in this community. You can still read this conversation.'
      : 'You cannot send messages in this conversation.';

  const toggleBlock = async () => {
    if (!other) {
      return;
    }
    setBusy(true);
    const result = props.blockedByMe
      ? await knowiiApiClient.users.blocks.unblock(other.cuid)
      : await knowiiApiClient.users.blocks.block(other.cuid);
    setBusy(false);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    showToast({
      severity: 'success',
      summary: props.blockedByMe ? sentence`${other.name} is unblocked` : sentence`${other.name} is blocked`,
    });
    router.reload({ only: ['permissions', 'blockedByMe'] });
  };

  const leave = async () => {
    const result = await knowiiApiClient.communities.conversations.leave(props.communityCuid, conversation.cuid);
    if (!result.ok) {
      return result.message;
    }
    setConfirmingLeave(false);
    showToast({ severity: 'success', summary: 'You left the conversation' });
    // The conversation is no longer the member's: the list of the others
    router.visit(route(MESSAGES_URL, { communitySlug: props.communitySlug }));
    return undefined;
  };

  return (
    <section aria-labelledby="conversation-title" className="fill-screen-part flex flex-col gap-3 max-md:gap-2">
      <header className="flex flex-wrap items-center justify-between gap-2 border-b border-border pb-3 max-md:pb-1">
        <div className="min-w-0">
          {/* The title holds names: a long one is shortened at its end, in its own direction of writing */}
          <h2 id="conversation-title" dir="auto" className="truncate text-lg font-extrabold">
            {title}
          </h2>
          {!conversation.is_direct && (
            <p className="text-xs text-muted">{(conversation.participants ?? []).length} members, you included</p>
          )}
        </div>
        {other && (
          <Button
            variant="ghost"
            size="sm"
            // The name of the member can be long: the button breaks it, and stays in the width of the screen. The icon keeps
            // its size, and the target is 44 px high on a small screen
            className="h-auto min-h-11 max-w-full shrink py-1 text-left whitespace-normal wrap-anywhere md:min-h-8"
            onClick={() => void toggleBlock()}
            loading={busy}
          >
            <FaBan aria-hidden="true" className="shrink-0" />
            {props.blockedByMe ? sentence`Unblock ${other.name}` : sentence`Block ${other.name}`}
          </Button>
        )}
        {!conversation.is_direct && (
          <span data-slot="conversation-menu" className="flex">
            <DropdownMenu
              label="Conversation actions"
              trigger={<FaEllipsis aria-hidden="true" className="size-4" />}
              triggerClassName="size-11 justify-center rounded-lg bg-overlay/10 hover:bg-overlay/15 focus-visible:outline-2 focus-visible:outline-primary md:size-10"
            >
              <DropdownMenuItem>
                <button type="button" className={dropdownMenuItemClasses} onClick={() => setConfirmingLeave(true)}>
                  Leave conversation
                </button>
              </DropdownMenuItem>
            </DropdownMenu>
          </span>
        )}
      </header>
      <ConfirmDialog
        open={confirmingLeave}
        onClose={() => setConfirmingLeave(false)}
        title="Leave this conversation?"
        description={
          // The last person: nobody could read it after the leave, so the conversation goes with its messages (ADR 0028).
          // Nobody joins a group, so a page that shows one person is right. A page that shows more can be older than the
          // conversation (the others can all have left meanwhile, and the server then deletes it): its words are true in
          // both cases
          (conversation.participants ?? []).length <= 1
            ? 'You are the last person in this conversation. If you leave, it is deleted with all its messages.'
            : 'You will no longer read it or get its messages, and nobody can add you back. The others read that you left. Your messages stay. If the others all left already, the conversation is deleted with all its messages.'
        }
        cancelLabel="Stay"
        confirmLabel="Leave conversation"
        onConfirm={leave}
      />
      <ChatRoom
        key={conversation.cuid}
        communityCuid={props.communityCuid}
        communitySlug={props.communitySlug}
        label={`Conversation with ${title}`}
        composerLabel={`Message ${title}`}
        // The page and the dialog of a new conversation say it (`WHO_READS_MESSAGES`)
        readers={null}
        backend={backend}
        live={{ type: 'conversation', conversationCuid: conversation.cuid }}
        initialMessages={props.messages.items}
        hasMore={props.messages.has_more}
        firstUnreadCuid={props.messages.first_unread_cuid}
        currentUserCuid={currentUserCuid}
        canWrite={props.canSend}
        canReact={props.canSend}
        // A member edits a direct message only while they may still write in the conversation
        canEditOwn={props.canSend}
        participants={conversation.participants ?? []}
        readOnlyReason={readOnlyReason}
        presence={{
          channel: conversationPresenceChannel(conversation.cuid),
          // The channel is for the people who may write now: the server refuses the others
          visible: props.showsOnlineStatus && props.canSend,
          fetchMembers: noMembers,
          showHereNow: false,
        }}
      />
    </section>
  );
}
