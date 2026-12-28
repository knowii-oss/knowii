import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type { Community, ModerationCase, NavigationSpaceGroup } from '@knowii/common';
import {
  COMMUNITY_URL,
  knowiiApiClient,
  MODERATION_CASES_PAGE_SIZE,
  MODERATION_CASES_STATUS_QUERY_PARAM,
  MODERATION_CASES_URL,
  useSocket,
  useSocketReconnected,
  useTypedPage,
} from '@knowii/common';
import { FaFlag } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { isPlainRefusal, isServerFailure } from '@/Components/Spaces/refused-reload';
import { SHELL_RELOAD_GAP_MS, useSpacedRun } from '@/Components/Spaces/use-spaced-run';
import { ModerationCaseList } from '@/Components/Moderation/ModerationCaseList';
import { MODERATION_WORDS } from '@/Components/Moderation/moderation-words';
import type { BreadcrumbItem } from '@/Components/ui';
import { EmptyState, focusInView, LinkTabs, LoadMoreButton, PageHeading } from '@/Components/ui';

interface Props {
  // WARNING: aligned with ModerationCasePageController::index
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  status: 'open' | 'closed';
  // The first page of the list
  cases: ModerationCase[];
  // The offset of "Load more", null at the end of the list
  nextOffset: number | null;
}

interface ListState {
  items: ModerationCase[];
  nextOffset: number | null;
  // How many cases the last "Load more" added, for the status line
  loaded: number | null;
  error: string | null;
}

/**
 * The queue of the team of a community (#1394, reports design 6.4): the open reports, oldest first, or the closed ones,
 * the latest close first, 20 at a time. For the people who may decide; the server answers the others. The open list
 * follows the live updates of the queue of the person (design 8.3).
 */
export default function ModerationIndexPage({ community, spaceGroups, status, cases, nextOffset }: Props) {
  const user = useTypedPage().props.auth.user;
  const [list, setList] = useState<ListState>({ items: cases, nextOffset, loaded: null, error: null });
  const [loadingMore, setLoadingMore] = useState(false);
  const [reloading, setReloading] = useState(false);
  const listRef = useRef<HTMLDivElement>(null);
  const focusCuid = useRef<string | null>(null);

  // A new first page from the server (a live update): the list starts again
  const [shownPage, setShownPage] = useState(cases);
  if (shownPage !== cases) {
    setShownPage(cases);
    setList({ items: cases, nextOffset, loaded: null, error: null });
  }

  // The focus goes to the first case that "Load more" added
  useEffect(() => {
    const cuid = focusCuid.current;
    if (cuid === null) {
      return;
    }
    focusCuid.current = null;
    const link = listRef.current?.querySelector<HTMLElement>(`[data-case-cuid="${cuid}"]`);
    if (link) {
      focusInView(link);
    }
  }, [list.items]);

  const userChannel = useMemo(() => ({ type: 'user' as const, userCuid: user?.cuid ?? '' }), [user?.cuid]);
  const reloadCases = useCallback((onFinish?: () => void) => {
    router.reload({
      only: ['cases', 'nextOffset'],
      // The shell reloads at the same moment: it says what happened, and leaves the page when it is refused
      onHttpException: (response) => (isPlainRefusal(response) || isServerFailure(response) ? false : undefined),
      onStart: () => setReloading(true),
      onFinish: () => {
        setReloading(false);
        onFinish?.();
      },
    });
  }, []);
  useSocket({
    channel: userChannel,
    event: 'moderation_cases.changed',
    callback: (_event, payload) => {
      if (payload.community_cuid === community.cuid && status === 'open') {
        reloadCases();
      }
    },
    enabled: !!user,
  });
  // The changes of the time without a connection: the shell loads the count again, and the list goes with it
  useSocketReconnected(useSpacedRun(reloadCases, SHELL_RELOAD_GAP_MS), !!user && status === 'open');

  const loadMore = async () => {
    if (loadingMore || list.nextOffset === null) {
      return;
    }
    setLoadingMore(true);
    const result = await knowiiApiClient.communities.moderationCases.list(
      community.cuid,
      status,
      MODERATION_CASES_PAGE_SIZE,
      list.nextOffset,
    );
    setLoadingMore(false);
    if (!result.ok) {
      setList((current) => ({ ...current, error: result.message || MODERATION_WORDS.loadFailed }));
      return;
    }
    setList((current) => {
      const known = new Set(current.items.map((item) => item.cuid));
      const added = result.data.items.filter((item) => !known.has(item.cuid));
      focusCuid.current = added[0]?.cuid ?? null;
      return {
        items: [...current.items, ...added],
        nextOffset: result.data.pagination.nextOffset,
        loaded: added.length,
        error: null,
      };
    });
  };

  const baseHref = route(MODERATION_CASES_URL, { communitySlug: community.slug });
  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
      icon: <CommunityIcon visibility={community.visibility} />,
    },
    { label: MODERATION_WORDS.queueTitle },
  ];

  const open = status === 'open';

  return (
    <AppLayout
      browserPageTitle={`${MODERATION_WORDS.queueTitle} - ${community.name}`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <CommunityShell community={community} spaceGroups={spaceGroups}>
        <div ref={listRef} className="flex flex-col gap-6">
          <PageHeading>{MODERATION_WORDS.queueTitle}</PageHeading>
          <LinkTabs
            ariaLabel={MODERATION_WORDS.tabsLabel}
            items={[
              { label: MODERATION_WORDS.open, href: baseHref, current: open },
              {
                label: MODERATION_WORDS.closed,
                href: route(MODERATION_CASES_URL, { communitySlug: community.slug, [MODERATION_CASES_STATUS_QUERY_PARAM]: 'closed' }),
                current: !open,
              },
            ]}
          />

          {/* "20 more loaded": polite, and always in the page so that a screen reader reads each change */}
          <p role="status" aria-live="polite" className="sr-only">
            {list.loaded !== null ? `${list.loaded} more loaded` : ''}
          </p>

          {list.items.length === 0 ? (
            <EmptyState
              icon={<FaFlag />}
              title={open ? MODERATION_WORDS.emptyOpenTitle : MODERATION_WORDS.emptyClosedTitle}
              {...(open ? { description: MODERATION_WORDS.emptyOpenText } : {})}
            />
          ) : (
            <ModerationCaseList
              cases={list.items}
              communitySlug={community.slug}
              label={open ? MODERATION_WORDS.listLabel : MODERATION_WORDS.closedListLabel}
              busy={reloading}
            />
          )}

          {list.error !== null && (
            <p role="alert" className="text-center text-sm text-danger-text">
              {list.error}
            </p>
          )}

          {list.nextOffset !== null && list.items.length > 0 && (
            <LoadMoreButton onClick={() => void loadMore()} loading={loadingMore}>
              {open ? MODERATION_WORDS.loadMore : MODERATION_WORDS.loadOlder}
            </LoadMoreButton>
          )}
        </div>
      </CommunityShell>
    </AppLayout>
  );
}
