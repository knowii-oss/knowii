import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type { Community, LessonQuestion, LessonQuestionsView, NavigationSpaceGroup, SpaceType } from '@knowii/common';
import {
  COMMUNITY_URL,
  knowiiApiClient,
  LESSON_COMMENTS_MAX_PAGE_SIZE,
  LESSON_COMMENTS_PAGE_SIZE,
  LESSON_COMMENTS_SPACE_QUERY_PARAM,
  LESSON_COMMENTS_URL,
  LESSON_COMMENTS_VIEW_QUERY_PARAM,
  useSocket,
  useSocketReconnected,
  useTypedPage,
} from '@knowii/common';
import { FaComments } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import type { QuestionList } from '@/Components/LessonComments/lesson-question-list';
import { listed, nextPage, shownOnServer, withLiveUpdate, withMore } from '@/Components/LessonComments/lesson-question-list';
import type { LessonQuestionLineProps } from '@/Components/LessonComments/LessonQuestionLine';
import { LessonQuestionLine } from '@/Components/LessonComments/LessonQuestionLine';
import { filterWords, LESSON_QUESTIONS_WORDS as WORDS } from '@/Components/LessonComments/lesson-questions-words';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { isPlainRefusal, isServerFailure } from '@/Components/Spaces/refused-reload';
import { SHELL_RELOAD_GAP_MS, useSpacedRun } from '@/Components/Spaces/use-spaced-run';
import { Button, EmptyState, focusInView, InputLabel, LinkTabs, LoadMoreButton, PageHeading, Select } from '@/Components/ui';

interface Props {
  // WARNING: aligned with LessonCommentsController.php
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  view: LessonQuestionsView;
  // The course of the filter, null for all of them
  space: string | null;
  // The courses and the pages spaces to choose from
  spaces: { cuid: string; name: string; emoji: string; type: SpaceType }[];
  // The first page of the list
  questions: LessonQuestion[];
  // The offset of "Load more", null at the end of the list
  nextOffset: number | null;
}

interface ListState extends QuestionList {
  // How many lines the last "Load more" added, for the status line
  loaded: number | null;
  error: string | null;
  // New lines that "All" does not show yet
  unseen: LessonQuestion[];
}

const EVERY_SPACE = 'all';
const COMMENT_EVENTS = ['space.comment.created' as const, 'space.comment.updated' as const, 'space.comment.deleted' as const];
const firstPage = (questions: LessonQuestion[], nextOffset: number | null): ListState => ({
  lines: questions.map(listed),
  hasMore: nextOffset !== null,
  loaded: null,
  error: null,
  unseen: [],
});

/**
 * The comments of the lessons and of the pages, for the people who manage them (#1440, ADR 0097): the threads that wait for an
 * answer, the ones without any answer of the team first, then "They wrote again"; or every thread. 20 at a time. The list follows
 * the live updates of the comments, and nothing moves under the hand (`withLiveUpdate`).
 */
export default function LessonCommentsPage({ community, spaceGroups, view, space, spaces, questions, nextOffset }: Props) {
  const user = useTypedPage().props.auth.user;
  const [list, setList] = useState<ListState>(() => firstPage(questions, nextOffset));
  const [loadingMore, setLoadingMore] = useState(false);
  const listRef = useRef<HTMLDivElement>(null);
  const focusCuid = useRef<string | null>(null);

  // Another filter: the list starts again
  const [shownPage, setShownPage] = useState(questions);
  if (shownPage !== questions) {
    setShownPage(questions);
    setList(firstPage(questions, nextOffset));
  }

  // The list as it is now, for an answer that comes later. An answer of before an act of the person is out of date
  const latest = useRef(list);
  const revision = useRef(0);
  useEffect(() => {
    latest.current = list;
  }, [list]);

  // The focus goes to the first line that "Load more" added
  useEffect(() => {
    const cuid = focusCuid.current;
    if (cuid === null) {
      return;
    }
    focusCuid.current = null;
    const link = listRef.current?.querySelector<HTMLElement>(`[data-question="${cuid}"]`);
    if (link) {
      focusInView(link);
    }
  }, [list.lines]);

  const reloadCount = useCallback((done: () => void) => {
    router.reload({
      only: ['community'],
      // The shell reloads too: it says what happened, and leaves the page when it is refused
      onHttpException: (response) => (isPlainRefusal(response) || isServerFailure(response) ? false : undefined),
      onFinish: done,
    });
  }, []);

  // Many comments can come in a row
  const countAgain = useSpacedRun(reloadCount, SHELL_RELOAD_GAP_MS);
  const again = useRef<() => void>(() => undefined);
  const refresh = useSpacedRun(
    useCallback(
      (done: () => void) => {
        const at = revision.current;
        const shown = shownOnServer(latest.current.lines, view);
        const limit = Math.min(LESSON_COMMENTS_MAX_PAGE_SIZE, shown + LESSON_COMMENTS_PAGE_SIZE);
        void knowiiApiClient.communities.lessonComments.list(community.cuid, { view, space, limit, offset: 0 }).then((result) => {
          if (at !== revision.current) {
            again.current();
          } else if (result.ok) {
            setList((current) => ({
              ...current,
              ...withLiveUpdate(current, result.data.items, result.data.pagination.nextOffset !== null, view),
            }));
          }
          done();
        });
      },
      [community.cuid, space, view],
    ),
    SHELL_RELOAD_GAP_MS,
  );
  useEffect(() => {
    again.current = refresh;
  }, [refresh]);

  const commentsChanged = useCallback(() => {
    refresh();
    countAgain();
  }, [refresh, countAgain]);
  // A notification can be about a comment. The shell loads the number of the navigation again
  const userChannel = useMemo(() => ({ type: 'user' as const, userCuid: user?.cuid ?? '' }), [user?.cuid]);
  useSocket({
    channel: userChannel,
    event: 'notifications.changed',
    callback: (_event, payload) => {
      if (payload.community_cuid === community.cuid) {
        refresh();
      }
    },
    enabled: !!user,
  });
  // The changes of the time without a connection
  useSocketReconnected(refresh, !!user);

  const loadMore = async () => {
    if (loadingMore) {
      return;
    }
    setLoadingMore(true);
    revision.current += 1;
    const result = await knowiiApiClient.communities.lessonComments.list(community.cuid, {
      view,
      space,
      ...nextPage(list.lines, view),
    });
    setLoadingMore(false);
    revision.current += 1;
    if (!result.ok) {
      setList((current) => ({ ...current, error: result.message }));
      return;
    }
    const next = withMore(latest.current, result.data.items, result.data.pagination.nextOffset !== null);
    // Without a new line, the button goes all the same: the focus goes to the last line
    focusCuid.current = (next.added[0] ?? next.lines.at(-1)?.question)?.comment.cuid ?? null;
    setList((current) => ({ ...current, lines: next.lines, hasMore: next.hasMore, loaded: next.added.length, error: null }));
  };

  // The new lines come above the others, which stay: a person can write an answer in one of them
  const showNew = () => {
    focusCuid.current = list.unseen[0]?.comment.cuid ?? null;
    revision.current += 1;
    setList((current) => ({ ...current, lines: [...current.unseen.map(listed), ...current.lines], unseen: [] }));
  };

  const address = (next: { view: LessonQuestionsView; space: string | null }) =>
    route(LESSON_COMMENTS_URL, {
      communitySlug: community.slug,
      ...(next.view === 'all' ? { [LESSON_COMMENTS_VIEW_QUERY_PARAM]: 'all' } : {}),
      ...(next.space === null ? {} : { [LESSON_COMMENTS_SPACE_QUERY_PARAM]: next.space }),
    });

  const line = (item: (typeof list.lines)[number], heading: LessonQuestionLineProps['heading']) => (
    <li key={item.question.comment.cuid} className="min-w-0">
      <LessonQuestionLine
        community={community}
        currentUserCuid={user?.cuid ?? ''}
        line={item}
        heading={heading}
        showsState={view === 'all'}
        onAct={() => {
          revision.current += 1;
        }}
        onChange={({ end, question }) => {
          revision.current += 1;
          setList((current) => ({
            ...current,
            lines: current.lines.map((one) =>
              one.question.comment.cuid === item.question.comment.cuid ? { ...one, end, question: question ?? one.question } : one,
            ),
          }));
          reloadCount(() => undefined);
        }}
      />
    </li>
  );
  const unanswered = view === 'all' ? list.lines : list.lines.filter((item) => !item.wroteAgain);
  const wroteAgain = view === 'all' ? [] : list.lines.filter((item) => item.wroteAgain);
  const filter = filterWords(spaces);

  return (
    <AppLayout
      browserPageTitle={`${WORDS.title} - ${community.name}`}
      breadcrumbItems={[
        {
          label: community.name,
          href: route(COMMUNITY_URL, { communitySlug: community.slug }),
          icon: <CommunityIcon visibility={community.visibility} />,
        },
        { label: WORDS.title },
      ]}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <CommunityShell community={community} spaceGroups={spaceGroups} contentWidth="readable">
        {user &&
          spaces.map((one) => <SpaceComments key={one.cuid} community={community.cuid} space={one.cuid} onChange={commentsChanged} />)}
        <div ref={listRef} className="flex flex-col gap-6">
          <PageHeading>{WORDS.title}</PageHeading>
          <div className="flex flex-wrap items-end justify-between gap-x-6 gap-y-4">
            <LinkTabs
              ariaLabel={WORDS.tabsLabel}
              items={[
                { label: WORDS.waiting, href: address({ view: 'waiting', space }), current: view === 'waiting' },
                { label: WORDS.all, href: address({ view: 'all', space }), current: view === 'all' },
              ]}
            />
            {spaces.length > 1 && (
              <div className="w-full @md:w-60">
                <InputLabel htmlFor="lesson-comments-space">{filter.label}</InputLabel>
                <Select
                  id="lesson-comments-space"
                  className="mt-1"
                  options={[{ value: EVERY_SPACE, label: filter.every }, ...spaces.map((one) => ({ value: one.cuid, label: one.name }))]}
                  value={space ?? EVERY_SPACE}
                  onChange={(value) =>
                    router.visit(address({ view, space: value === EVERY_SPACE ? null : value }), {
                      preserveScroll: true,
                      preserveState: true,
                    })
                  }
                />
              </div>
            )}
          </div>

          {/* "20 more loaded": polite, and always in the page so that a screen reader reads each change */}
          <p role="status" aria-live="polite" className="sr-only">
            {list.loaded !== null ? WORDS.moreLoaded(list.loaded) : ''}
          </p>

          {list.unseen.length > 0 && (
            <Button variant="secondary" size="sm" className="touch-target self-center" onClick={showNew}>
              {WORDS.showNew(list.unseen.length)}
            </Button>
          )}

          {list.lines.length === 0 && (
            <EmptyState icon={<FaComments />} title={view === 'all' ? WORDS.emptyAll : WORDS.emptyWaiting} description={WORDS.emptyText} />
          )}
          {unanswered.length > 0 && (
            <ul aria-label={view === 'all' ? WORDS.all : WORDS.waiting} className="flex flex-col gap-3">
              {unanswered.map((item) => line(item, 'h2'))}
            </ul>
          )}
          {wroteAgain.length > 0 && (
            <section aria-labelledby="wrote-again-title" className="flex flex-col gap-3">
              <h2 id="wrote-again-title" className="text-sm font-bold text-muted">
                {WORDS.wroteAgainTitle}
              </h2>
              <ul aria-labelledby="wrote-again-title" className="flex flex-col gap-3">
                {wroteAgain.map((item) => line(item, 'h3'))}
              </ul>
            </section>
          )}

          {list.error !== null && (
            <p role="alert" className="text-center text-sm text-danger-text">
              {list.error}
            </p>
          )}

          {list.hasMore && (
            <LoadMoreButton onClick={() => void loadMore()} loading={loadingMore}>
              {WORDS.loadMore}
            </LoadMoreButton>
          )}
        </div>
      </CommunityShell>
    </AppLayout>
  );
}

/**
 * Hears the comments of one space
 */
function SpaceComments({ community, space, onChange }: { community: string; space: string; onChange: () => void }) {
  const channel = useMemo(() => ({ type: 'space' as const, communityCuid: community, spaceCuid: space }), [community, space]);
  useSocket({ channel, event: COMMENT_EVENTS, callback: onChange });
  return null;
}
