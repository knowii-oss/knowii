import type { ReactNode } from 'react';
import { use, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { router, usePage } from '@inertiajs/react';
import type { Community, FreePreview, NavigationSpace, NavigationSpaceGroup } from '@knowii/common';
import {
  COMMUNITY_URL,
  communityOnlineChannel,
  knowiiApiClient,
  LESSON_COMMENTS_URL,
  isLockedSpace,
  LONG_TOAST_LIFE,
  MEMBERS_URL,
  MESSAGES_URL,
  MODERATION_CASES_URL,
  PROGRAMS_URL,
  SPACE_URL,
  useAppData,
  usePresence,
  useSocket,
  useSocketReconnected,
  useSocketRefused,
  useTypedPage,
} from '@knowii/common';
import { FaBars, FaComments, FaEnvelope, FaFlag, FaRoute, FaUsers } from 'react-icons/fa6';
import { Button, cn, CountBadge, Drawer, isCurrentUrl, NavItem } from '@/Components/ui';
import { TitleBarEndContext } from '@/Layouts/title-bar-end';
import { SPACE_CONTENT_ID } from '@/Components/SkipLink';
import { useContentKey } from '@/Components/content-key';
import { OnlineMembers } from '@/Components/Presence/OnlineMembers';
import { LESSON_QUESTIONS_WORDS } from '@/Components/LessonComments/lesson-questions-words';
import { MODERATION_WORDS } from '@/Components/Moderation/moderation-words';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { FREE_PREVIEW_WORDS } from '@/Components/SpacePages/free-preview-words';
import { ModerationRulesProvider } from '@/Components/Moderation/ModerationRules';
import { ReportDialogProvider } from '@/Components/Reports/ReportDialogProvider';
import { cameFromHistory } from '@/history-moves';
import { forgetFreeLessons } from '@/history-spaces';
import type { RefusedAnswer } from './refused-reload';
import { handleRefusedReload, reloadWorked } from './refused-reload';
import { SpaceNavigation } from './SpaceNavigation';
import { SHELL_RELOAD_GAP_MS, useSpacedRun } from './use-spaced-run';

/**
 * What a page of a community shows and an ended live connection can have left behind. Inertia ignores a prop that the page
 * does not have
 */
const SHELL_PROPS = [
  'community',
  'spaceGroups',
  'space',
  'programs',
  'program',
  // The cohorts of a program, and the one of a page (#2063)
  'cohorts',
  'cohortsOver',
  'cohort',
  'canManage',
  'canMakeCohort',
  'canManageMembers',
  'freePreviews',
  'closed_gates',
  // The form of an event: what a gate closes and what it opens come together
  'rooms',
];

// What `readersOf` reads: a page with the mark "Free preview" and a quiz with a pass mark have other readers than their space
const DECIDE_WHO_READS = ['community', 'space', 'page', 'quiz'];

const NO_PROPS: string[] = [];

const COMMENTS_THAT_COUNT = ['space.comment.created' as const, 'space.comment.deleted' as const];

// The two pages of a lesson: for the readers of its space, and for every other member while it is free (PageController.php)
const LESSON_PAGE = 'SpacePages/Show';
const FREE_LESSON_PAGE = 'SpacePages/Preview';

export interface CommunityShellProps {
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  activeSpaceCuid?: string | undefined;
  /**
   * wide (default): the content uses the full width next to the navigation (grids, settings). readable: about 75
   * characters per line, for posts, comments and profiles (#1264).
   */
  contentWidth?: 'wide' | 'readable';
  /**
   * For a chat (#1582): on a small screen, the content takes the height that is left. The page gives it to AppLayout too
   */
  fillsScreen?: boolean;
  /**
   * The props of the page that follow the space tree and the access of the member too, beside the ones of the shell: they
   * load again at a change of the tree, and after the live connection ended. Give the same array at each render
   */
  treeProps?: string[];
  children: ReactNode;
}

/**
 * Hears the comments of the lessons of the open space
 */
function LessonCommentsOfSpace({ communityCuid, spaceCuid, onChange }: { communityCuid: string; spaceCuid: string; onChange: () => void }) {
  useSocket({
    channel: useMemo(() => ({ type: 'space' as const, communityCuid, spaceCuid }), [communityCuid, spaceCuid]),
    event: COMMENTS_THAT_COUNT,
    callback: (_event, payload) => {
      // A comment on a post, a resource or an event is not one of them
      if (payload.page_cuid) {
        onChange();
      }
    },
  });
  return null;
}

/**
 * Community pages: the space navigation in a sidebar (desktop) or a drawer (mobile), next to the content. The button of
 * the drawer sits at the end of the title bar (#1873), and the drawer starts with the page actions when the bar has no room.
 * The navigation reloads when the space tree of the community changes (SpaceTreeChanged event), when the live connection
 * comes back after it ended, and when the channel of the open space is refused. When the server refuses the open page at
 * such a reload, the member goes to the home of the community with a short message (#1817); when the server fails, the
 * page stays as it is. Members see who is
 * online under it (#1187), and get links above the spaces: their messages (#1186), the programs when there is one to see
 * (#1862) and the member directory (#148).
 * The people who decide on reports get a third one, "Reports", with the count of the open reports that they may decide
 * on (#1394, reports design 6.4 point 1); the count follows the live updates of their queue. The people who manage the lessons
 * get "Lesson comments" above it, with the count of the threads that wait for an answer (#1440, ADR 0097). A visitor (nobody signed in, #1387) gets a static page: no channel, no presence, and none of these links.
 * The content, with its report dialog, starts again when the address shows another space (PageOfAddress): the shell stays.
 */
export function CommunityShell({
  community,
  spaceGroups,
  activeSpaceCuid,
  contentWidth = 'wide',
  fillsScreen = false,
  treeProps = NO_PROPS,
  children,
}: CommunityShellProps) {
  const [drawerOpen, setDrawerOpen] = useState(false);
  const contentKey = useContentKey();
  const user = useTypedPage().props.auth.user;
  const isMember = community.is_member === true && !!user;
  // The globe of the public spaces (#1579): for a member only. A space of a personal community is for its owner only, also
  // when its row says public
  const markPublicSpaces = isMember && community.visibility !== 'personal';
  const showsOnlineStatus = user?.show_online_status !== false;
  const { url: pageUrl, component, props: pageProps } = usePage();
  const messagesHref = route(MESSAGES_URL, { communitySlug: community.slug });
  const onMessagesPage = isCurrentUrl(messagesHref, pageUrl, 'prefix');
  // The programs (#1862): the entry is marked on the catalog and on the page of each program ("/program/...")
  const homeHref = route(COMMUNITY_URL, { communitySlug: community.slug });
  const programsHref = route(PROGRAMS_URL, { communitySlug: community.slug });
  const onProgramsPage = isCurrentUrl(programsHref, pageUrl) || isCurrentUrl(`${homeHref}/program`, pageUrl, 'prefix');
  // The member directory (#148). The page of one member is another address ("/member/..."): the link is not marked there
  const membersHref = route(MEMBERS_URL, { communitySlug: community.slug });
  const onMembersPage = isCurrentUrl(membersHref, pageUrl);
  // The queue of the team (#1394): for the people who read it only, the server gives the count to them alone. A personal
  // community has nobody to report
  const showsReports = isMember && community.open_moderation_cases !== undefined && community.visibility !== 'personal';
  const reportsHref = route(MODERATION_CASES_URL, { communitySlug: community.slug });
  // The queue and the page of each case
  const onReportsPage = isCurrentUrl(reportsHref, pageUrl, 'prefix');
  // The comments of the lessons (#1440): the server gives the count to the people who manage a space that has some
  const showsLessonComments = isMember && community.lesson_comments_waiting !== undefined;
  const lessonCommentsHref = route(LESSON_COMMENTS_URL, { communitySlug: community.slug });
  const onLessonCommentsPage = isCurrentUrl(lessonCommentsHref, pageUrl);
  // Every reload of the shell goes through here. The server may refuse the open page at a reload: the space closed for the
  // member, or the right to read the queue went away (`handleRefusedReload`)
  const { showToast } = useAppData();
  useEffect(reloadWorked, []);
  // Two reloads can bring the page of a free lesson one after the other: one message
  const toldFree = useRef(false);
  const reloadProps = useCallback(
    (only: string[], onFinish?: () => void) => {
      const path = window.location.pathname;
      router.reload({
        only,
        onSuccess: (answer) => {
          // The space closed for the member, and the open lesson is free: its page stays as the page of a free lesson (#1881)
          const isFreeNow = component === LESSON_PAGE && answer.component === FREE_LESSON_PAGE && window.location.pathname === path;
          if (isFreeNow && !toldFree.current) {
            toldFree.current = true;
            const { space, page } = answer.props as unknown as Pick<FreePreview, 'space'> & { page: Pick<FreePreview, 'type'> };
            showToast({ severity: 'info', summary: FREE_PREVIEW_WORDS.lostAccess(page.type, space.name), life: LONG_TOAST_LIFE });
          }
          reloadWorked();
        },
        onHttpException: (response: RefusedAnswer) => handleRefusedReload(response, { homeHref, path, showToast }),
        ...(onFinish ? { onFinish } : {}),
      });
    },
    [component, homeHref, showToast],
  );
  // "Back" shows the page of before: who reads the space can be another now, and the field of a text says it (#1581)
  useEffect(() => {
    if (isMember && activeSpaceCuid && cameFromHistory()) {
      reloadProps(DECIDE_WHO_READS);
    }
  }, [isMember, activeSpaceCuid, reloadProps]);
  // A direct message arrived or went: the unread count of the navigation follows (#1186). The messages page reloads it itself
  const userChannel = useMemo(() => ({ type: 'user' as const, userCuid: user?.cuid ?? '' }), [user?.cuid]);
  useSocket({
    channel: userChannel,
    event: ['conversation.message.created', 'conversation.message.deleted'],
    callback: () => {
      if (isMember && !onMessagesPage) {
        reloadProps(['community']);
      }
    },
    // A visitor opens no connection at all (#1387)
    enabled: isMember,
  });
  // The queue of the person changed in this community (#1394, design 8.3): the count of "Reports" loads again
  useSocket({
    channel: userChannel,
    event: 'moderation_cases.changed',
    callback: (_event, payload) => {
      if (payload.community_cuid === community.cuid) {
        reloadProps(['community']);
      }
    },
    enabled: showsReports,
  });
  // A comment came or went in the open space, or a notification about one: the count of "Lesson comments" loads again (#1440)
  const reloadLessonComments = useSpacedRun(
    useCallback((done: () => void) => reloadProps(['community'], done), [reloadProps]),
    SHELL_RELOAD_GAP_MS,
  );
  useSocket({
    channel: userChannel,
    event: 'notifications.changed',
    callback: (_event, payload) => {
      if (payload.community_cuid === community.cuid) {
        reloadLessonComments();
      }
    },
    enabled: showsLessonComments,
  });
  // The links of a member above the spaces: the messages, the programs when there is one to see (the server says it), then
  // the member directory. A personal community has one member: no messages, no directory, nobody online (#1575), and the server
  // shows no program there
  const hasOthers = isMember && community.visibility !== 'personal';
  const memberLinks = hasOthers ? (
    <div className="flex flex-col gap-1">
      <NavItem
        href={messagesHref}
        current={onMessagesPage}
        icon={<FaEnvelope />}
        end={<CountBadge count={community.unread_direct_messages ?? 0} label="unread" />}
        onClick={() => setDrawerOpen(false)}
      >
        Messages
      </NavItem>
      {community.shows_programs === true && (
        <NavItem href={programsHref} current={onProgramsPage} icon={<FaRoute />} onClick={() => setDrawerOpen(false)}>
          {PROGRAM_WORDS.title}
        </NavItem>
      )}
      <NavItem href={membersHref} current={onMembersPage} icon={<FaUsers />} onClick={() => setDrawerOpen(false)}>
        Members
      </NavItem>
      {showsLessonComments && (
        <NavItem
          href={lessonCommentsHref}
          current={onLessonCommentsPage}
          icon={<FaComments />}
          end={<CountBadge count={community.lesson_comments_waiting ?? 0} label={LESSON_QUESTIONS_WORDS.menuCountLabel} />}
          onClick={() => setDrawerOpen(false)}
        >
          {LESSON_QUESTIONS_WORDS.title}
        </NavItem>
      )}
      {showsReports && (
        <NavItem
          href={reportsHref}
          current={onReportsPage}
          icon={<FaFlag />}
          end={<CountBadge count={community.open_moderation_cases ?? 0} label={MODERATION_WORDS.menuCountLabel} />}
          onClick={() => setDrawerOpen(false)}
        >
          {MODERATION_WORDS.menuLabel}
        </NavItem>
      )}
    </div>
  ) : null;

  const fetchOnlineMembers = useCallback(() => knowiiApiClient.communities.onlineMembers(community.cuid), [community.cuid]);
  // `online.isKnown`: a list that did not come never says that nobody is online (#1589)
  const online = usePresence({
    channel: hasOthers ? communityOnlineChannel(community.cuid) : null,
    visible: showsOnlineStatus,
    fetchMembers: fetchOnlineMembers,
    currentUserCuid: user?.cuid ?? null,
  });

  // The channel is for the members: the server refuses a person who only reads the public pages
  const channel = useMemo(() => ({ type: 'community' as const, communityCuid: community.cuid }), [community.cuid]);
  // The navigation changed, or the current space (renamed, moved, other visibility): load both again (#1180, #1128).
  // The steps of a program, and the numbers of its card, follow the spaces of their pages (#1862), and the lock page lists the
  // free lessons of now (#1881). Inertia ignores a prop that the page does not have.
  const reloadSpaceTree = useCallback(() => {
    // A free lesson that this tab showed may be closed now: "Back" asks the server (#1881)
    forgetFreeLessons(community.cuid);
    reloadProps(['spaceGroups', 'space', 'programs', 'program', 'freePreviews', ...treeProps]);
  }, [community.cuid, reloadProps, treeProps]);

  useSocket({
    channel,
    event: 'community.space_tree.changed',
    callback: reloadSpaceTree,
    enabled: isMember,
  });

  // The programs that the members see changed (#1862): the entry "Programs", the catalog and the page of a program follow
  useSocket({
    channel,
    event: 'community.programs.changed',
    callback: () =>
      reloadProps([
        'community',
        'programs',
        'program',
        'cohorts',
        'cohortsOver',
        'cohort',
        'canManage',
        'canMakeCohort',
        'closed_gates',
        'rooms',
      ]),
    enabled: isMember,
  });

  // A cohort of the person changed (#2063): its days, its hosts, its places, or that they are in it. Who writes the programs hears of each one
  useSocket({
    channel: userChannel,
    event: 'cohort.changed',
    callback: (_event, payload) => {
      if (payload.community_cuid === community.cuid) {
        reloadProps(['cohorts', 'cohortsOver', 'cohort']);
      }
    },
    enabled: isMember && (pageProps['cohorts'] !== undefined || pageProps['cohort'] !== undefined),
  });

  // The access of the member may have changed while no event could come: the server ends the live connection of an
  // account whose access shrinks (ADR 0075), and the channel of the open space can then be refused. The shell loads the
  // community, the navigation and the space again: the server answers with the lock page, the refusal or the space as it
  // is now. The change of the space tree can be one of the events that did not come: what follows it loads too. A connection
  // that drops many times loads them once per SHELL_RELOAD_GAP_MS at most, and the last time too
  const reloadShell = useSpacedRun(
    useCallback(
      (done: () => void) => {
        forgetFreeLessons(community.cuid);
        reloadProps([...SHELL_PROPS, ...treeProps], done);
      },
      [community.cuid, reloadProps, treeProps],
    ),
    SHELL_RELOAD_GAP_MS,
  );
  useSocketReconnected(reloadShell, !!user);
  const spaceChannel = useMemo(
    () => ({ type: 'space' as const, communityCuid: community.cuid, spaceCuid: activeSpaceCuid ?? '' }),
    [community.cuid, activeSpaceCuid],
  );
  useSocketRefused(spaceChannel, reloadShell, !!user && !!activeSpaceCuid);
  // Nobody joins the channel of a space that they do not read: a space that the navigation shows locked, or does not show
  const readsActiveSpace = spaceGroups.some(({ spaces }) =>
    (spaces ?? []).some((space) => space.cuid === activeSpaceCuid && !isLockedSpace(space)),
  );

  // The community was renamed or changed: the breadcrumb and the titles follow (#1128)
  useSocket({
    channel,
    event: 'community.updated',
    callback: () => reloadProps(['community']),
    enabled: isMember,
  });

  const getSpaceHref = useCallback(
    (space: NavigationSpace) => route(SPACE_URL, { communitySlug: community.slug, spaceSlug: space.slug }),
    [community.slug],
  );

  // The button opens the drawer from the title bar of AppLayout (#1873). It is the last control of the bar and comes before
  // the content, on the screen and for the keyboard
  const titleBar = use(TitleBarEndContext);
  const spacesButton = (
    <Button
      variant="secondary"
      size="sm"
      // A target of 44 px that looks like a button of 36 px: the bar is not higher than the target
      className="-mr-1 h-11 self-start rounded-xl border-4 border-transparent bg-clip-padding px-2.5 large-text:whitespace-nowrap md:hidden"
      onClick={() => setDrawerOpen(true)}
    >
      <FaBars aria-hidden="true" />
      Spaces
    </Button>
  );

  return (
    <div className={cn('flex flex-col gap-6 md:flex-row', fillsScreen && 'fill-screen-part max-md:gap-2')}>
      {showsLessonComments && activeSpaceCuid !== undefined && readsActiveSpace && (
        <LessonCommentsOfSpace communityCuid={community.cuid} spaceCuid={activeSpaceCuid} onChange={reloadLessonComments} />
      )}
      <aside aria-label={`${community.name} spaces`} className="hidden w-60 shrink-0 md:block">
        <div className="sticky top-4 flex flex-col gap-6">
          {memberLinks}
          <SpaceNavigation
            spaceGroups={spaceGroups}
            activeSpaceCuid={activeSpaceCuid}
            getSpaceHref={getSpaceHref}
            markPublicSpaces={markPublicSpaces}
          />
          {hasOthers && online.isKnown && (
            <OnlineMembers
              communitySlug={community.slug}
              members={online.members}
              hidden={!showsOnlineStatus}
              headingId="online-now-sidebar"
            />
          )}
        </div>
      </aside>

      {titleBar === undefined ? spacesButton : titleBar.end && createPortal(spacesButton, titleBar.end)}
      <Drawer open={drawerOpen} onClose={() => setDrawerOpen(false)} title={<span dir="auto">{community.name}</span>}>
        {titleBar?.actions && (
          // A press on an action goes up to here: the drawer closes, like after a press on a space
          <div
            className="-mx-1 mb-4 flex flex-wrap gap-1 border-b border-border pb-3 sm:hidden [&>*]:h-11"
            onClick={() => setDrawerOpen(false)}
          >
            {titleBar.actions}
          </div>
        )}
        {memberLinks && <div className="mb-5">{memberLinks}</div>}
        <SpaceNavigation
          spaceGroups={spaceGroups}
          activeSpaceCuid={activeSpaceCuid}
          getSpaceHref={getSpaceHref}
          markPublicSpaces={markPublicSpaces}
          onNavigate={() => setDrawerOpen(false)}
          // The drawer has the color of a card: the ring of the new content dot takes its color
          surface="surface"
        />
        {hasOthers && online.isKnown && (
          <OnlineMembers
            communitySlug={community.slug}
            members={online.members}
            hidden={!showsOnlineStatus}
            headingId="online-now-drawer"
            className="mt-6"
          />
        )}
      </Drawer>

      {/* A container: the layouts inside adapt to the width left by the navigation, not to the window (#1264) */}
      <div id={SPACE_CONTENT_ID} className={cn('@container min-w-0 grow outline-none', fillsScreen && 'fill-screen-part')}>
        <ModerationRulesProvider community={community}>
          <ReportDialogProvider key={contentKey} community={community}>
            {contentWidth === 'readable' ? (
              <div className={cn('readable-width', fillsScreen && 'fill-screen-part')}>{children}</div>
            ) : (
              children
            )}
          </ReportDialogProvider>
        </ModerationRulesProvider>
      </div>
    </div>
  );
}
