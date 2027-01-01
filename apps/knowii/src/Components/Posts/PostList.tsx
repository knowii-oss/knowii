import { useCallback, useMemo, useRef, useState } from 'react';
import type { Community, Paginated, Post, Space, SpaceContentPayload } from '@knowii/common';
import { knowiiApiClient, POST_URL, POSTS_PER_PAGE, useAppData, useSocket } from '@knowii/common';
import { FaArrowUp, FaPen } from 'react-icons/fa6';
import { SignInPrompt, useIsVisitor } from '@/Components/Reader/Reader';
import { FIRST_STEPS_WORDS } from '@/Components/Communities/first-steps-words';
import { readersOf } from '@/Components/Spaces/readers';
import {
  Button,
  cn,
  EmptyState,
  ErrorBoundary,
  focusTargetClasses,
  linkOfListItem,
  LoadMoreButton,
  useFocusAfterEmptyBox,
  useFocusAfterRender,
} from '@/Components/ui';
import { useListAfterDrop } from '@/Components/ShownAgain/use-list-after-drop';
import { PostCard } from './PostCard';
import { PostComposer } from './PostComposer';

export interface PostListProps {
  community: Community;
  space: Space;
  initialPosts: Paginated<Post>;
  canContribute: boolean;
  canReact: boolean;
  // The member can moderate the space: the composer offers "Notify now" (#1497)
  canModerate?: boolean;
}

/**
 * The posts of a discussion space, pinned first, with "Load more" and the composer for new posts.
 */
export function PostList({ community, space, initialPosts, canContribute, canReact, canModerate = false }: PostListProps) {
  const { showToast } = useAppData();
  const isVisitor = useIsVisitor();
  const [posts, setPosts] = useState<Post[]>(initialPosts.items);
  const [nextOffset, setNextOffset] = useState<number | null>(initialPosts.pagination.nextOffset);
  const [loading, setLoading] = useState(false);
  const [composerOpen, setComposerOpen] = useState(false);

  // Live updates (#1180). New posts wait behind a button, so the list never moves under the reader
  const [newPosts, setNewPosts] = useState<string[]>([]);
  const waitBehindButton = (cuid: string) => setNewPosts((current) => (current.includes(cuid) ? current : [...current, cuid]));
  const sectionRef = useRef<HTMLElement>(null);
  const channel = useMemo(
    () => ({ type: 'space' as const, communityCuid: community.cuid, spaceCuid: space.cuid }),
    [community.cuid, space.cuid],
  );

  const refreshPost = useCallback(
    async (postCuid: string) => {
      const result = await knowiiApiClient.communities.posts.get(community.cuid, space.cuid, postCuid);
      if (result.ok) {
        // A post that became a marker (#1565) leaves the list: a marker shows only on its own page
        setPosts((current) =>
          result.data.deleted_at === null
            ? current.map((post) => (post.cuid === postCuid ? result.data : post))
            : current.filter((post) => post.cuid !== postCuid),
        );
      }
    },
    [community.cuid, space.cuid],
  );

  useSocket({
    channel,
    // A visitor gets a static page: no connection (#1387)
    enabled: !isVisitor,
    event: [
      'space.post.created',
      'space.post.updated',
      'space.post.deleted',
      'space.comment.created',
      'space.comment.deleted',
      'space.reactions.changed',
    ],
    callback: (event, payload) => {
      const { post_cuid: postCuid, comment_cuid: commentCuid } = payload as SpaceContentPayload;
      if (!postCuid) {
        return;
      }
      // The own new post of the reader is already in the list: its event does not come back to this page
      if (event === 'space.post.created') {
        waitBehindButton(postCuid);
        return;
      }
      if (event === 'space.post.deleted') {
        setPosts((current) => current.filter((post) => post.cuid !== postCuid));
        setNewPosts((current) => current.filter((cuid) => cuid !== postCuid));
        return;
      }
      // The reactions of a comment do not show in the list
      if (event === 'space.reactions.changed' && commentCuid) {
        return;
      }
      // Edited, pinned, its reactions or its number of comments changed: load it again if it is shown
      setPosts((current) => {
        if (current.some((post) => post.cuid === postCuid)) {
          void refreshPost(postCuid);
        }
        return current;
      });
    },
  });

  // The posts of the time without a connection: the new ones wait behind the button too
  useListAfterDrop<Post>({
    channel,
    enabled: !isVisitor,
    items: posts,
    nextOffset,
    loading,
    pageSize: POSTS_PER_PAGE,
    alsoLive: newPosts,
    list: (limit, offset) => knowiiApiClient.communities.posts.list(community.cuid, space.cuid, limit, offset),
    sectionRef,
    onLoaded: (loaded) => {
      const shown = new Set(posts.map((post) => post.cuid));
      const lastShown = loaded.items.findLastIndex((post) => shown.has(post.cuid));
      const isNew = (post: Post, at: number) => at < lastShown && !shown.has(post.cuid);
      setPosts(loaded.items.filter((post, at) => !isNew(post, at)));
      setNewPosts(loaded.items.filter(isNew).map((post) => post.cuid));
      setNextOffset(loaded.nextOffset);
    },
  });

  const showNewPosts = async () => {
    const result = await knowiiApiClient.communities.posts.list(community.cuid, space.cuid, POSTS_PER_PAGE, 0);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    // The first page again, then the posts already loaded below it
    setPosts((current) => [...result.data.items, ...current.filter((post) => !result.data.items.some((item) => item.cuid === post.cuid))]);
    setNewPosts([]);
    // The button goes away: keyboard users continue on the first post instead of losing the focus
    requestAnimationFrame(() => sectionRef.current?.querySelector<HTMLElement>('article a')?.focus());
  };

  const href = (post: Post) => route(POST_URL, { communitySlug: community.slug, spaceSlug: space.slug, postSlug: post.slug });

  const focusAfterRender = useFocusAfterRender();
  const loadMore = async () => {
    if (nextOffset === null) {
      return;
    }
    setLoading(true);
    const pressed = document.activeElement;
    const result = await knowiiApiClient.communities.posts.list(community.cuid, space.cuid, POSTS_PER_PAGE, nextOffset);
    setLoading(false);
    if (result.ok) {
      // A post can move between pages when new posts arrive: skip the ones already shown
      setPosts((current) => [...current, ...result.data.items.filter((post) => !current.some((shown) => shown.cuid === post.cuid))]);
      setNextOffset(result.data.pagination.nextOffset);
      const first = result.data.items.find((post) => !posts.some((shown) => shown.cuid === post.cuid));
      if (first && document.activeElement === pressed) {
        // The button goes away with the last page: the reader continues on the first new post
        focusAfterRender(() => linkOfListItem(sectionRef.current, first.cuid));
      }
    } else {
      showToast({ severity: 'error', summary: result.message });
    }
  };

  // The first action is in the box, and in the header once there are posts (#1589). A new post of another person is no "No posts yet"
  const isEmpty = posts.length === 0 && newPosts.length === 0;
  useFocusAfterEmptyBox(sectionRef, isEmpty);
  const signIn = isVisitor && space.posting_policy === 'members';

  const onPublished = (post: Post) => {
    // An earlier try can be there already: a live update, or the read after a lost connection, brought it (#1981)
    setNewPosts((current) => current.filter((cuid) => cuid !== post.cuid));
    setPosts((current) => {
      const pinned = current.filter((item) => item.is_pinned);
      const others = current.filter((item) => !item.is_pinned && item.cuid !== post.cuid);
      return [...pinned, post, ...others];
    });
  };

  return (
    <section
      ref={sectionRef}
      data-focus-place
      tabIndex={-1}
      aria-label={`Posts in ${space.name}`}
      className={cn('flex flex-col gap-4', focusTargetClasses)}
    >
      {canContribute && !isEmpty && (
        <div className="flex justify-end">
          <Button onClick={() => setComposerOpen(true)}>
            <FaPen aria-hidden="true" />
            New post
          </Button>
        </div>
      )}
      {signIn && !isEmpty && <SignInPrompt className="text-right">Sign in to post</SignInPrompt>}

      <div role="status" aria-live="polite" className="flex justify-center empty:hidden">
        {newPosts.length > 0 && (
          <Button variant="secondary" size="sm" onClick={() => void showNewPosts()}>
            <FaArrowUp aria-hidden="true" />
            {newPosts.length === 1 ? '1 new post' : `${newPosts.length} new posts`}
          </Button>
        )}
      </div>

      {isEmpty && (
        <EmptyState
          titleAs="h2"
          icon="💬"
          title="No posts yet"
          description={
            !canContribute
              ? 'Posts and their comments will show here.'
              : community.visibility === 'personal'
                ? FIRST_STEPS_WORDS.personalLists.posts
                : 'Say hello, ask a question or share what you work on.'
          }
          action={
            canContribute ? (
              <Button onClick={() => setComposerOpen(true)}>
                <FaPen aria-hidden="true" />
                Write the first post
              </Button>
            ) : (
              signIn && <SignInPrompt>Sign in to post</SignInPrompt>
            )
          }
        />
      )}
      {posts.length > 0 && (
        <ul className="flex flex-col gap-3">
          {posts.map((post) => (
            <li key={post.cuid} data-list-item={post.cuid}>
              <ErrorBoundary variant="block" label={`the post "${post.title}"`}>
                <PostCard
                  post={post}
                  href={href(post)}
                  communityCuid={community.cuid}
                  communitySlug={community.slug}
                  canReact={canReact}
                  // An own reaction does not come back as a live update
                  onReacted={(reactions) =>
                    setPosts((current) => current.map((item) => (item.cuid === post.cuid ? { ...item, reactions } : item)))
                  }
                />
              </ErrorBoundary>
            </li>
          ))}
        </ul>
      )}

      {nextOffset !== null && (
        <LoadMoreButton onClick={() => void loadMore()} loading={loading}>
          Load more posts
        </LoadMoreButton>
      )}

      <PostComposer
        open={composerOpen}
        communityCuid={community.cuid}
        spaceCuid={space.cuid}
        spaceName={space.name}
        readers={readersOf(community, space)}
        canModerate={canModerate}
        onClose={() => setComposerOpen(false)}
        onSaved={onPublished}
        onSavedBefore={waitBehindButton}
      />
    </section>
  );
}
