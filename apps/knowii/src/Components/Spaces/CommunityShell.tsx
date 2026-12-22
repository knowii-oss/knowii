import type { ReactNode } from 'react';
import { useCallback, useMemo, useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import type { Community, NavigationSpace, NavigationSpaceGroup } from '@knowii/common';
import {
  communityOnlineChannel,
  knowiiApiClient,
  MEMBERS_URL,
  MESSAGES_URL,
  MODERATION_CASES_URL,
  SPACE_URL,
  usePresence,
  useSocket,
  useSocketReconnected,
  useSocketRefused,
  useTypedPage,
} from '@knowii/common';
import { FaBars, FaEnvelope, FaFlag, FaUsers } from 'react-icons/fa6';
import { Button, cn, CountBadge, Drawer, isCurrentUrl } from '@/Components/ui';
import { OnlineMembers } from '@/Components/Presence/OnlineMembers';
import { MODERATION_WORDS } from '@/Components/Moderation/moderation-words';
import { ReportDialogProvider } from '@/Components/Reports/ReportDialogProvider';
import { SpaceNavigation } from './SpaceNavigation';

export interface CommunityShellProps {
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  activeSpaceCuid?: string | undefined;
  /**
   * wide (default): the content uses the full width next to the navigation (grids, settings). readable: about 75
   * characters per line, for posts, comments and profiles (#1264).
   */
  contentWidth?: 'wide' | 'readable';
  children: ReactNode;
}

/**
 * Community pages: the space navigation in a sidebar (desktop) or a drawer (mobile), next to the content.
 * The navigation reloads when the space tree of the community changes (SpaceTreeChanged event), when the live connection
 * comes back after it ended, and when the channel of the open space is refused. Members see who is
 * online under it (#1187), and get two links above the spaces: their messages (#1186) and the member directory (#148).
 * The people who decide on reports get a third one, "Reports", with the count of the open reports that they may decide
 * on (#1394, reports design 6.4 point 1); the count follows the live updates of their queue. A visitor (nobody signed in, #1387) gets a static page: no channel, no presence, and none of the two links.
 */
export function CommunityShell({ community, spaceGroups, activeSpaceCuid, contentWidth = 'wide', children }: CommunityShellProps) {
  const [drawerOpen, setDrawerOpen] = useState(false);
  const user = useTypedPage().props.auth.user;
  const isMember = community.is_member === true && !!user;
  // The globe of the public spaces (#1579): for a member only. A space of a personal community is for its owner only, also
  // when its row says public
  const markPublicSpaces = isMember && community.visibility !== 'personal';
  const showsOnlineStatus = user?.show_online_status !== false;
  const pageUrl = usePage().url;
  const messagesHref = route(MESSAGES_URL, { communitySlug: community.slug });
  const onMessagesPage = isCurrentUrl(messagesHref, pageUrl, 'prefix');
  // The member directory (#148). The page of one member is another address ("/member/..."): the link is not marked there
  const membersHref = route(MEMBERS_URL, { communitySlug: community.slug });
  const onMembersPage = isCurrentUrl(membersHref, pageUrl);
  // The queue of the team (#1394): for the people who read it only, the server gives the count to them alone. A personal
  // community has nobody to report
  const showsReports = isMember && community.open_moderation_cases !== undefined && community.visibility !== 'personal';
  const reportsHref = route(MODERATION_CASES_URL, { communitySlug: community.slug });
  // The queue and the page of each case
  const onReportsPage = isCurrentUrl(reportsHref, pageUrl, 'prefix');
  // A direct message arrived or went: the unread count of the navigation follows (#1186). The messages page reloads it itself
  const userChannel = useMemo(() => ({ type: 'user' as const, userCuid: user?.cuid ?? '' }), [user?.cuid]);
  useSocket({
    channel: userChannel,
    event: ['conversation.message.created', 'conversation.message.deleted'],
    callback: () => {
      if (isMember && !onMessagesPage) {
        router.reload({ only: ['community'] });
      }
    },
    // A visitor opens no connection at all (#1387)
    enabled: !!user,
  });
  // The queue of the person changed in this community (#1394, design 8.3): the count of "Reports" loads again
  useSocket({
    channel: userChannel,
    event: 'moderation_cases.changed',
    callback: (_event, payload) => {
      if (payload.community_cuid === community.cuid) {
        router.reload({ only: ['community'] });
      }
    },
    enabled: showsReports,
  });
  // The links of a member above the spaces: the messages, then the member directory. A personal community has one
  // member: it gets no directory link
  const memberLinks = isMember ? (
    <div className="flex flex-col gap-1">
      <MemberAreaLink
        href={messagesHref}
        active={onMessagesPage}
        icon={<FaEnvelope aria-hidden="true" className="w-5 shrink-0" />}
        label="Messages"
        onNavigate={() => setDrawerOpen(false)}
      >
        <CountBadge count={community.unread_direct_messages ?? 0} label="unread" />
      </MemberAreaLink>
      {community.visibility !== 'personal' && (
        <MemberAreaLink
          href={membersHref}
          active={onMembersPage}
          icon={<FaUsers aria-hidden="true" className="w-5 shrink-0" />}
          label="Members"
          onNavigate={() => setDrawerOpen(false)}
        />
      )}
      {showsReports && (
        <MemberAreaLink
          href={reportsHref}
          active={onReportsPage}
          icon={<FaFlag aria-hidden="true" className="w-5 shrink-0" />}
          label={MODERATION_WORDS.menuLabel}
          onNavigate={() => setDrawerOpen(false)}
        >
          <CountBadge count={community.open_moderation_cases ?? 0} label={MODERATION_WORDS.menuCountLabel} />
        </MemberAreaLink>
      )}
    </div>
  ) : null;

  const fetchOnlineMembers = useCallback(() => knowiiApiClient.communities.onlineMembers(community.cuid), [community.cuid]);
  const online = usePresence({
    channel: isMember ? communityOnlineChannel(community.cuid) : null,
    visible: showsOnlineStatus,
    fetchMembers: fetchOnlineMembers,
    currentUserCuid: user?.cuid ?? null,
  });

  const channel = useMemo(() => ({ type: 'community' as const, communityCuid: community.cuid }), [community.cuid]);
  // The navigation changed, or the current space (renamed, moved, other visibility): load both again (#1180, #1128).
  // Inertia ignores a prop that the page does not have.
  const reloadSpaceTree = useCallback(() => {
    router.reload({ only: ['spaceGroups', 'space'] });
  }, []);

  useSocket({
    channel,
    event: 'community.space_tree.changed',
    callback: reloadSpaceTree,
    enabled: !!user,
  });

  // The access of the member may have changed while no event could come: the server ends the live connection of an
  // account whose access shrinks (ADR 0075), and the channel of the open space can then be refused. The shell loads the
  // community, the navigation and the space again, once per burst: the server answers with the lock page, the refusal
  // or the space as it is now
  const reloading = useRef(false);
  const reloadShell = useCallback(() => {
    if (reloading.current) {
      return;
    }
    reloading.current = true;
    router.reload({
      only: ['community', 'spaceGroups', 'space'],
      onFinish: () => {
        reloading.current = false;
      },
    });
  }, []);
  useSocketReconnected(reloadShell, !!user);
  const spaceChannel = useMemo(
    () => ({ type: 'space' as const, communityCuid: community.cuid, spaceCuid: activeSpaceCuid ?? '' }),
    [community.cuid, activeSpaceCuid],
  );
  useSocketRefused(spaceChannel, reloadShell, !!user && !!activeSpaceCuid);

  // The community was renamed or changed: the breadcrumb and the titles follow (#1128)
  useSocket({
    channel,
    event: 'community.updated',
    callback: () => router.reload({ only: ['community'] }),
    enabled: !!user,
  });

  const getSpaceHref = useCallback(
    (space: NavigationSpace) => route(SPACE_URL, { communitySlug: community.slug, spaceSlug: space.slug }),
    [community.slug],
  );

  return (
    <ReportDialogProvider community={community}>
      <div className="flex flex-col gap-6 md:flex-row">
        <aside aria-label={`${community.name} spaces`} className="hidden w-60 shrink-0 md:block">
          <div className="sticky top-4 flex flex-col gap-6">
            {memberLinks}
            <SpaceNavigation
              spaceGroups={spaceGroups}
              activeSpaceCuid={activeSpaceCuid}
              getSpaceHref={getSpaceHref}
              markPublicSpaces={markPublicSpaces}
            />
            {isMember && (
              <OnlineMembers
                communitySlug={community.slug}
                members={online.members}
                hidden={!showsOnlineStatus}
                headingId="online-now-sidebar"
              />
            )}
          </div>
        </aside>

        <div className="md:hidden">
          <Button variant="secondary" size="sm" onClick={() => setDrawerOpen(true)}>
            <FaBars aria-hidden="true" />
            Spaces
          </Button>
          <Drawer open={drawerOpen} onClose={() => setDrawerOpen(false)} title={community.name}>
            {memberLinks && <div className="mb-5">{memberLinks}</div>}
            <SpaceNavigation
              spaceGroups={spaceGroups}
              activeSpaceCuid={activeSpaceCuid}
              getSpaceHref={getSpaceHref}
              markPublicSpaces={markPublicSpaces}
              onNavigate={() => setDrawerOpen(false)}
              // The drawer is a raised surface: the ring of the new content dot takes its color
              surface="surface"
            />
            {isMember && (
              <OnlineMembers
                communitySlug={community.slug}
                members={online.members}
                hidden={!showsOnlineStatus}
                headingId="online-now-drawer"
                className="mt-6"
              />
            )}
          </Drawer>
        </div>

        {/* A container: the layouts inside adapt to the width left by the navigation, not to the window (#1264) */}
        <div className="@container min-w-0 grow">
          {contentWidth === 'readable' ? <div className="readable-width">{children}</div> : children}
        </div>
      </div>
    </ReportDialogProvider>
  );
}

interface MemberAreaLinkProps {
  href: string;
  /**
   * The page of the link is open: the link gets `aria-current="page"` and the look of the open item
   */
  active: boolean;
  icon: ReactNode;
  label: string;
  onNavigate: () => void;
  /**
   * What follows the label, at the end of the row: the count of the unread messages
   */
  children?: ReactNode;
}

/**
 * A link of a member above the spaces, with one look for all of them: the direct messages (#1186), with what the member
 * did not read, and the member directory (#148). The open one is marked by a bold text and a fill, never by a color alone.
 */
function MemberAreaLink({ href, active, icon, label, onNavigate, children }: MemberAreaLinkProps) {
  return (
    <Link
      href={href}
      onClick={onNavigate}
      {...(active ? { 'aria-current': 'page' as const } : {})}
      className={cn(
        // 44 px of height on small screens, like the entries of the spaces (Front-end rule 9). Not the utility touch-target:
        // it sets inline-flex, which would fight flex here
        'flex min-h-11 items-center gap-2 rounded-lg px-2 py-1.5 text-sm transition-colors md:min-h-0',
        'hover:bg-overlay/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary',
        active ? 'bg-overlay/15 font-bold text-primary' : 'text-primary/90',
      )}
    >
      {icon}
      <span className="grow">{label}</span>
      {children}
    </Link>
  );
}
