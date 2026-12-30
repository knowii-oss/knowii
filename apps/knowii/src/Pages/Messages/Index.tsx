import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import type { Author, ChatMessage, Community, Conversation, NavigationSpaceGroup } from '@knowii/common';
import {
  COMMUNITY_URL,
  CONVERSATION_URL,
  conversationTitle,
  MESSAGES_URL,
  useSocket,
  useSocketReconnected,
  useTypedPage,
} from '@knowii/common';
import { FaArrowLeft, FaEnvelope, FaPenToSquare } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { FIRST_STEPS_WORDS } from '@/Components/Communities/first-steps-words';
import { ConversationList } from '@/Components/Messages/ConversationList';
import { ConversationView } from '@/Components/Messages/ConversationView';
import { NewConversationDialog } from '@/Components/Messages/NewConversationDialog';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { useSpacedRun } from '@/Components/Spaces/use-spaced-run';
import { cameFromHistory } from '@/history-moves';
import type { BreadcrumbItem } from '@/Components/ui';
import { Button, cn, EmptyState, focusTargetClasses, PageHeading, useFocusAfterEmptyBox } from '@/Components/ui';

// What a message in any conversation changes on this page
const LIST_PROPS = ['conversations', 'community', 'conversation'];
// An open conversation marks its messages as read first
const RELOAD_DELAY_MS = 1500;
/**
 * The minimum time between two reloads that a return of the connection starts
 */
export const LIST_RELOAD_GAP_MS = 10_000;

const WORDS = FIRST_STEPS_WORDS.messages;

const reloadAlone = () =>
  router.reload({ only: ['community', 'conversations'], onHttpException: () => false, onNetworkError: () => false });

interface Props {
  // WARNING: aligned with ConversationController.php
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  conversations: Conversation[];
  conversation: Conversation | null;
  messages: { items: ChatMessage[]; has_more: boolean; first_unread_cuid: string | null } | null;
  permissions: { canStart: boolean; canSend: boolean };
  blockedByMe: boolean;
  /**
   * "Send a message" on a member page (`?to=username`, #1466): the member of this community with that username, found
   * by the server, also when the member hides from the member list. Null without `to`, for the reader and for anyone else
   */
  recipient: Author | null;
}

/**
 * The direct messages of the member in a community (#1186): the conversations next to the open one on large screens,
 * one or the other on phones. "New message" writes to one or more members; `?to=username` opens it for that member.
 */
export default function MessagesPage(props: Props) {
  const { community, conversation } = props;
  const page = useTypedPage();
  const user = page.props.auth.user;
  const currentUserCuid = user?.cuid ?? '';
  // "Send a message" on a member page: ?to=username opens the dialog with that member. The server finds the member, because
  // the member list leaves out the members who hide from it (#1466)
  const canStart = props.permissions.canStart;
  const recipient = canStart ? props.recipient : null;
  const [dialogOpen, setDialogOpen] = useState(recipient !== null);
  // A new key at each opening: the dialog starts empty, or with the member of ?to=
  const [dialogKey, setDialogKey] = useState(0);
  const [initialMembers, setInitialMembers] = useState<Author[]>(recipient === null ? [] : [recipient]);
  const openDialog = (members: Author[]) => {
    setInitialMembers(members);
    setDialogKey((key) => key + 1);
    setDialogOpen(true);
  };

  // A message in any conversation of the member: the list and the unread counts follow. The open conversation marks its
  // messages as read first, so its reload waits a little. The open conversation loads again too: its members change
  // when one of them leaves the group (ADR 0028)
  const reloadList = useCallback(() => router.reload({ only: LIST_PROPS }), []);
  const userChannel = useMemo(() => ({ type: 'user' as const, userCuid: currentUserCuid }), [currentUserCuid]);
  useSocket({
    channel: userChannel,
    event: ['conversation.message.created', 'conversation.message.deleted'],
    callback: (_event, payload) => {
      if (payload.conversation_cuid === conversation?.cuid) {
        setTimeout(reloadList, RELOAD_DELAY_MS);
      } else {
        reloadList();
      }
    },
  });

  // The messages of the time without a connection (#1849), in any conversation: the same reload, with the same wait. When the
  // server refuses the page, CommunityShell answers for it
  const reloadTimer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
  useEffect(() => () => clearTimeout(reloadTimer.current), []);
  const reloadAfterDrop = useSpacedRun(
    useCallback((done: () => void) => {
      reloadTimer.current = setTimeout(
        () => router.reload({ only: LIST_PROPS, onHttpException: () => false, onFinish: done }),
        RELOAD_DELAY_MS,
      );
    }, []),
    LIST_RELOAD_GAP_MS,
  );
  useSocketReconnected(reloadAfterDrop);

  // One conversation shows (on a small screen, without the list): the page fills the screen (#1582)
  const chatIsOpen = conversation !== null && props.messages !== null;
  // Nothing to choose from: one box at every width, with the first action (#1589). The first message of another member takes the
  // box away
  const isEmpty = props.conversations.length === 0 && !chatIsOpen;
  // Nobody to write to, until the first member joins
  const isAlone = community.member_count === 1;
  useSocket({
    channel: { type: 'community', communityCuid: community.cuid },
    event: 'community.members.changed',
    callback: reloadAlone,
    enabled: isAlone,
  });
  useEffect(() => {
    if (isAlone && cameFromHistory()) {
      reloadAlone();
    }
  }, [isAlone]);
  const emptyText = () => {
    if (community.visibility === 'personal') {
      return WORDS.personal;
    }
    if (!canStart) {
      return WORDS.off;
    }
    return isAlone ? WORDS.alone : WORDS.text;
  };
  const listRef = useRef<HTMLElement>(null);
  useFocusAfterEmptyBox(listRef, isEmpty);

  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
      icon: <CommunityIcon visibility={community.visibility} />,
    },
    conversation
      ? { label: 'Messages', href: route(MESSAGES_URL, { communitySlug: community.slug }), icon: <FaEnvelope aria-hidden="true" /> }
      : { label: 'Messages', icon: <FaEnvelope aria-hidden="true" /> },
  ];

  // Two tabs with two conversations: each one says who is in it (#1580)
  const people = conversation && `${conversationTitle(conversation, currentUserCuid)} - `;

  return (
    <AppLayout
      browserPageTitle={`${people ?? ''}Messages - ${community.name}`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
      fillsScreen={chatIsOpen}
    >
      <CommunityShell community={community} spaceGroups={props.spaceGroups} fillsScreen={chatIsOpen}>
        {/* With an open conversation on a small screen, the title and the way back share one line: the messages keep their room */}
        <div className={cn('flex items-center justify-between gap-3', chatIsOpen ? 'mb-1 md:mb-4' : 'mb-4')}>
          <PageHeading dense={chatIsOpen}>Messages</PageHeading>
          {chatIsOpen && (
            <Link
              href={route(MESSAGES_URL, { communitySlug: community.slug })}
              className="touch-target flex items-center gap-2 text-sm text-muted hover:text-primary @3xl:hidden"
            >
              <FaArrowLeft aria-hidden="true" />
              All conversations
            </Link>
          )}
        </div>
        {/* The first message of another person can come while the dialog is open: the focus goes to its conversation then */}
        <div data-focus-place className="contents">
          {isEmpty && (
            <EmptyState
              titleAs="h2"
              icon="✉️"
              title={WORDS.title}
              description={emptyText()}
              action={
                canStart &&
                !isAlone && (
                  <Button onClick={() => openDialog([])}>
                    <FaPenToSquare aria-hidden="true" />
                    {WORDS.button}
                  </Button>
                )
              }
            />
          )}
          {!isEmpty && (
            <div className={cn('grid gap-6 @3xl:grid-cols-[20rem_1fr]', chatIsOpen && 'max-md:grow max-md:basis-0 max-md:grid-rows-[1fr]')}>
              <section
                aria-labelledby="conversations-title"
                className={cn(
                  'flex min-w-0 flex-col gap-3',
                  // Next to an open conversation on a page that fills the screen, a long list scrolls by itself: it has the height of
                  // its row, and does not make the row higher (h-0 min-h-full)
                  chatIsOpen && 'hidden max-md:h-0 max-md:min-h-full max-md:overflow-y-auto @3xl:flex',
                )}
              >
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <h2 id="conversations-title" className="text-lg font-extrabold">
                    Conversations
                  </h2>
                  {canStart && (
                    <Button size="sm" onClick={() => openDialog([])}>
                      <FaPenToSquare aria-hidden="true" />
                      {WORDS.button}
                    </Button>
                  )}
                </div>
                {!canStart && <p className="text-sm text-muted">{WORDS.off}</p>}
                <nav ref={listRef} tabIndex={-1} aria-labelledby="conversations-title" className={focusTargetClasses}>
                  <ConversationList
                    communitySlug={community.slug}
                    conversations={props.conversations}
                    activeCuid={conversation?.cuid ?? null}
                    currentUserCuid={currentUserCuid}
                  />
                </nav>
              </section>

              <div className={cn('min-w-0', chatIsOpen ? 'fill-screen-part' : 'hidden @3xl:block')}>
                {conversation && props.messages ? (
                  <div className="fill-screen-part">
                    <ConversationView
                      communityCuid={community.cuid}
                      communitySlug={community.slug}
                      conversation={conversation}
                      messages={props.messages}
                      currentUserCuid={currentUserCuid}
                      canSend={props.permissions.canSend}
                      blockedByMe={props.blockedByMe}
                      directMessagesEnabled={props.permissions.canStart}
                      showsOnlineStatus={user?.show_online_status !== false}
                    />
                  </div>
                ) : (
                  <EmptyState icon="✉️" title={WORDS.choose} />
                )}
              </div>
            </div>
          )}
        </div>
      </CommunityShell>

      {user && (
        <NewConversationDialog
          key={dialogKey}
          open={dialogOpen}
          communityCuid={community.cuid}
          currentUserCuid={currentUserCuid}
          initialMembers={initialMembers}
          onClose={() => setDialogOpen(false)}
          onStarted={(started) => {
            setDialogOpen(false);
            router.visit(route(CONVERSATION_URL, { communitySlug: community.slug, conversationCuid: started.cuid }));
          }}
        />
      )}
    </AppLayout>
  );
}
