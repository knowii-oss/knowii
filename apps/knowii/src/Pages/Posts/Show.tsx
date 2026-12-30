import { useEffect, useMemo, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type {
  ApiResult,
  Comment,
  Community,
  ContentRemovalInput,
  Pagination,
  Post,
  PostPermissions,
  Space,
  NavigationSpaceGroup,
  SpaceContentPayload,
} from '@knowii/common';
import {
  COMMUNITY_URL,
  HttpStatus,
  POST_URL,
  knowiiApiClient,
  SPACE_TYPE_LABELS,
  SPACE_URL,
  useAppData,
  useSocket,
  useSocketHeardAgain,
  useTypedPage,
} from '@knowii/common';
import { useCopyLink } from '@/use-copy';
import { FaLink, FaPen, FaRegFaceSmile, FaThumbtack } from 'react-icons/fa6';
import { cameFromHistory } from '@/history-moves';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { handleRefusedReload, leaveGonePage, POST_DELETED_TEXT } from '@/Components/Spaces/refused-reload';
import { SHELL_RELOAD_GAP_MS, useSpacedRun } from '@/Components/Spaces/use-spaced-run';
import { PostComposer } from '@/Components/Posts/PostComposer';
import { CommentSection } from '@/Components/Comments/CommentSection';
import { countAllComments, postBecomesMarker, postDeletionLine } from '@/Components/Comments/delete-rules';
import { DeleteContentDialog } from '@/Components/Moderation/DeleteContentDialog';
import { ModerationRulesProvider } from '@/Components/Moderation/ModerationRules';
import type { RemovalErrors } from '@/Components/Moderation/removal-errors';
import { removalErrorsOf } from '@/Components/Moderation/removal-errors';
import { ContentMenu } from '@/Components/Content/ContentMenu';
import { MemberIdentity } from '@/Components/Members/MemberIdentity';
import type { ReactionBarHandle } from '@/Components/Reactions/ReactionBar';
import { ReactionBar } from '@/Components/Reactions/ReactionBar';
import { RemovalNote } from '@/Components/Reports/RemovalNote';
import { followSpaceOf } from '@/Components/Notifications/thread-follow-words';
import { ThreadFollowControl } from '@/Components/Notifications/ThreadFollowControl';
import { readersOf } from '@/Components/Spaces/readers';
import type { BreadcrumbItem } from '@/Components/ui';
import { Checkbox, cn, ErrorBoundary, MarkdownContent, PageHeading, RelativeTime, useFocusAfterRender } from '@/Components/ui';

interface Props {
  // WARNING: aligned with PostController.php
  community: Community;
  space: Space;
  spaceGroups: NavigationSpaceGroup[];
  post: Post;
  comments: Comment[];
  // The first page of the comments (ADR 0073)
  commentsPagination: Pagination;
  permissions: PostPermissions;
}

/**
 * The post with the notifications of now, when the server gave them
 */
const withFollowOf = (post: Post, result: ApiResult<Post>): Post =>
  result.ok ? { ...post, follow_state: result.data.follow_state, follow_reason: result.data.follow_reason } : post;

export default function PostPage(props: Props) {
  const { community, space } = props;
  const { showToast } = useAppData();
  const copyToClipboard = useCopyLink();
  const page = useTypedPage();
  const [post, setPost] = useState<Post>(props.post);
  const [editing, setEditing] = useState(false);
  const [confirmDelete, setConfirmDelete] = useState(false);
  // "Also delete the comments (N)": the moderators of the space (#1565)
  const [deleteComments, setDeleteComments] = useState(false);
  const [deleting, setDeleting] = useState(false);
  // The author reads why the team deletes their post (#1394). It stays the same while the dialog closes on a marker
  const [toldAuthor, setToldAuthor] = useState<string | null>(null);
  const pinning = useRef(false);
  const reactionBar = useRef<ReactionBarHandle>(null);
  // The comments of the page, for the delete dialog (#1565)
  const [comments, setComments] = useState<Comment[]>(props.comments);
  // Every comment is loaded, and the number of every comment of the post (ADR 0073: the comments are paged)
  const [commentsState, setCommentsState] = useState({
    complete: props.commentsPagination.nextOffset === null,
    total: props.commentsPagination.totalCount,
  });
  // After a delete that leaves a marker, the focus goes to its title once the dialog is closed (#1565)
  const focusTitleAfterClose = useRef(false);
  const focusAfterRender = useFocusAfterRender();
  const currentUserCuid = page.props.auth.user?.cuid ?? null;
  // The marker of a deleted post that still has comments of other people (#1344, #1565)
  const isMarker = post.deleted_at !== null;
  const postTitle = isMarker ? POST_DELETED_TEXT : post.title;
  // Nobody edits, pins or comments a marker; only a moderator deletes it, with its comments. The same rules as the
  // policies, so that the page is right without a reload after a delete
  const permissions: PostPermissions = isMarker
    ? { ...props.permissions, canUpdatePost: false, canDeletePost: false, canPinPost: false, canComment: false }
    : props.permissions;
  const canDelete = permissions.canDeletePost || (isMarker && permissions.canDeletePostWithComments);
  const deletesComments = isMarker || (permissions.canDeletePostWithComments && deleteComments);
  const commentCount = commentsState.complete ? countAllComments(comments) : commentsState.total;

  const spaceHref = route(SPACE_URL, { communitySlug: community.slug, spaceSlug: space.slug });

  /**
   * Shows the post as it is now. A marker has a new slug (#1565): the address follows, so that a reload finds it
   */
  const showPost = (next: Post) => {
    setPost(next);
    if (next.slug !== post.slug) {
      router.replace({
        url: route(POST_URL, { communitySlug: community.slug, spaceSlug: space.slug, postSlug: next.slug }),
        props: (current) => ({ ...current, post: next }),
        preserveState: true,
        preserveScroll: true,
      });
    }
  };

  // Live updates (#1180): the post changed elsewhere. Not while the member edits it: their save wins.
  const channel = useMemo(
    () => ({ type: 'space' as const, communityCuid: community.cuid, spaceCuid: space.cuid }),
    [community.cuid, space.cuid],
  );
  const readAgain = async () => {
    if (editing) {
      return null;
    }
    const result = await knowiiApiClient.communities.posts.get(community.cuid, space.cuid, post.cuid);
    if (result.ok) {
      // Edited, pinned, or now a marker
      showPost(result.data);
    }
    return result;
  };
  useSocket({
    channel,
    // A visitor gets a static page: no connection (#1387)
    enabled: !!page.props.auth.user,
    event: ['space.post.updated', 'space.post.deleted', 'space.reactions.changed'],
    callback: (event, payload) => {
      const data = payload as SpaceContentPayload;
      if (data.post_cuid !== post.cuid || (event === 'space.reactions.changed' && data.comment_cuid)) {
        return;
      }
      // The own delete of the reader leaves the page already: its event does not come back to this page. The refused reload after a
      // lost connection leaves it too: the first one that knows wins (`leaveGonePage`)
      if (event === 'space.post.deleted') {
        leaveGonePage({ href: spaceHref, words: POST_DELETED_TEXT, showToast });
        return;
      }
      void readAgain();
    },
  });
  // After a lost connection: the changes of that time did not come. The shell reads the page again too, but not for a page that opened
  // during the drop, and before the channel hears again. A post that is gone goes the way of the shell (`handleRefusedReload`): the first
  // one leaves the page, and the person reads one message
  const readAfterDrop = useSpacedRun((done) => {
    const path = window.location.pathname;
    void readAgain().then((result) => {
      done();
      if (result?.ok === false && result.status === HttpStatus.NOT_FOUND) {
        handleRefusedReload(
          { status: result.status, data: null },
          { homeHref: route(COMMUNITY_URL, { communitySlug: community.slug }), path, showToast },
        );
      }
    });
  }, SHELL_RELOAD_GAP_MS);
  useSocketHeardAgain(channel, readAfterDrop, !!page.props.auth.user);

  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
      icon: <CommunityIcon visibility={community.visibility} />,
    },
    { label: space.name, href: spaceHref, icon: <span aria-hidden="true">{space.emoji || SPACE_TYPE_LABELS[space.type].emoji}</span> },
    { label: postTitle },
  ];

  const copyLink = async () => {
    // The address of the post itself: without the comment that a link named
    const url = `${window.location.origin}${window.location.pathname}`;
    await copyToClipboard(url);
  };

  // The member can have changed the notifications of the post, or the level of the space, since the tab kept this page
  useEffect(() => {
    if (community.is_member !== true || !cameFromHistory()) {
      return;
    }
    void knowiiApiClient.communities.posts
      .get(community.cuid, space.cuid, post.cuid)
      .then((result) => setPost((current) => withFollowOf(current, result)));
    router.reload({ only: ['spaceGroups'] });
  }, [community.cuid, community.is_member, space.cuid, post.cuid]);

  /**
   * The first comment of a member makes them follow the post: the control says it. A choice that they made stays
   */
  const followAfterComment = async () => {
    if (post.follow_state !== null) {
      return;
    }
    const result = await knowiiApiClient.communities.posts.get(community.cuid, space.cuid, post.cuid);
    setPost((current) => withFollowOf(current, result));
  };

  const togglePin = async () => {
    if (pinning.current) {
      return;
    }
    pinning.current = true;
    const result = await knowiiApiClient.communities.posts.pin(community.cuid, space.cuid, post.cuid, !post.is_pinned);
    pinning.current = false;
    if (result.ok) {
      setPost((current) => ({ ...current, is_pinned: result.data.is_pinned, pinned_at: result.data.pinned_at }));
      showToast({ severity: 'success', summary: result.data.is_pinned ? 'Post pinned' : 'Post unpinned' });
    } else {
      showToast({ severity: 'error', summary: result.message });
    }
  };

  const askDeletion = () => {
    setDeleteComments(false);
    setToldAuthor(post.author !== null && post.author.cuid !== currentUserCuid ? post.author.name : null);
    setConfirmDelete(true);
  };

  const deletePost = async (reason: ContentRemovalInput | null): Promise<RemovalErrors | void> => {
    if (deleting) {
      return;
    }
    const withComments = deletesComments;
    setDeleting(true);
    const result = await knowiiApiClient.communities.posts.delete(community.cuid, space.cuid, post.cuid, {
      ...(withComments ? { delete_comments: true } : {}),
      ...reason,
    });
    if (!result.ok) {
      setDeleting(false);
      const errors = removalErrorsOf(result.errors);
      if (errors) {
        return errors;
      }
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    // A marker stays for the comments of other people (#1565): the person stays here and sees it with the discussion
    if (postBecomesMarker(post, comments, currentUserCuid, withComments, commentsState.complete)) {
      const marker = await knowiiApiClient.communities.posts.get(community.cuid, space.cuid, post.cuid);
      setDeleting(false);
      if (marker.ok && marker.data.deleted_at !== null) {
        showPost(marker.data);
        focusTitleAfterClose.current = true;
        setConfirmDelete(false);
        showToast({ severity: 'success', summary: 'Post deleted' });
        return;
      }
    }
    setDeleting(false);
    showToast({ severity: 'success', summary: 'Post deleted' });
    router.visit(spaceHref);
  };

  const afterDeletionDialog = () => {
    setDeleteComments(false);
    if (focusTitleAfterClose.current) {
      focusTitleAfterClose.current = false;
      // After the unmount of the dialog: Headless UI then gives the focus to the last element it knew, in a microtask
      window.setTimeout(() => focusAfterRender(() => document.getElementById('post-title')), 0);
    }
  };

  return (
    <AppLayout
      browserPageTitle={`${postTitle} - ${space.name} - ${community.name}`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <CommunityShell community={community} spaceGroups={props.spaceGroups} activeSpaceCuid={space.cuid} contentWidth="readable">
        <article aria-labelledby="post-title" className="flex flex-col gap-4 pb-4">
          <header className="flex flex-col gap-2 border-b border-border pb-4">
            {post.is_pinned && (
              <p className="flex items-center gap-1 text-xs font-bold text-secondary-text">
                <FaThumbtack aria-hidden="true" />
                Pinned
              </p>
            )}
            {/* The focus goes to the title of the marker after the delete (#1565). On a phone the title is the first line, before
                "Pinned" (#1873) */}
            <div className="flex items-start justify-between gap-2 max-md:order-first">
              <PageHeading
                id="post-title"
                dir="auto"
                tabIndex={-1}
                className={cn(
                  'rounded-sm outline-none focus:outline-2 focus:outline-offset-2 focus:outline-solid focus:outline-primary',
                  isMarker && 'text-muted italic',
                )}
              >
                {postTitle}
              </PageHeading>
              <ContentMenu
                className="max-md:-me-2 max-md:-mt-2"
                label={isMarker ? 'More actions for the deleted post' : 'More actions for this post'}
                actions={[
                  !isMarker && { label: 'Copy the link', icon: <FaLink />, onSelect: () => void copyLink() },
                  // A visitor sees the counts only (#1387)
                  !isMarker &&
                    !!page.props.auth.user &&
                    (post.reactions?.length ?? 0) > 0 && {
                      label: 'See who reacted',
                      icon: <FaRegFaceSmile />,
                      onSelect: () => reactionBar.current?.showWhoReacted(),
                    },
                  permissions.canUpdatePost && { label: 'Edit', icon: <FaPen />, onSelect: () => setEditing(true) },
                  permissions.canPinPost && {
                    label: post.is_pinned ? 'Unpin' : 'Pin',
                    icon: <FaThumbtack />,
                    onSelect: () => void togglePin(),
                  },
                ]}
                report={isMarker ? undefined : { kind: 'post', cuid: post.cuid, author: post.author }}
                onDelete={canDelete ? askDeletion : undefined}
              />
            </div>
            {isMarker && post.removal_case_cuid !== undefined && (
              <RemovalNote communityName={community.name} caseCuid={post.removal_case_cuid} />
            )}
            {!isMarker && (
              <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 max-md:mt-1 max-md:gap-y-3">
                <MemberIdentity author={post.author} communitySlug={community.slug}>
                  <RelativeTime date={post.created_at} />
                  {post.edited_at && (
                    <>
                      edited <RelativeTime date={post.edited_at} />
                    </>
                  )}
                </MemberIdentity>
                {community.is_member === true && (
                  <ThreadFollowControl
                    communityCuid={community.cuid}
                    space={followSpaceOf(space, props.spaceGroups)}
                    kind="post"
                    cuid={post.cuid}
                    isOwn={post.author !== null && post.author.cuid === currentUserCuid}
                    follow={post.follow_state === undefined ? undefined : { state: post.follow_state, reason: post.follow_reason ?? null }}
                  />
                )}
              </div>
            )}
          </header>

          {!isMarker && (
            <ErrorBoundary variant="block" label="this post">
              <MarkdownContent html={post.body_html ?? ''} />
              <ReactionBar
                ref={reactionBar}
                target={{ communityCuid: community.cuid, spaceCuid: space.cuid, postCuid: post.cuid }}
                initialReactions={post.reactions}
                canReact={permissions.canComment}
                // An own reaction does not come back as a live update
                onChanged={(reactions) => setPost((current) => ({ ...current, reactions }))}
                itemLabel="this post"
              />
            </ErrorBoundary>
          )}
        </article>

        <CommentSection
          community={community}
          subject={{ communityCuid: community.cuid, spaceCuid: space.cuid, postCuid: post.cuid }}
          initialComments={props.comments}
          initialPagination={props.commentsPagination}
          currentUserCuid={currentUserCuid}
          canComment={permissions.canComment}
          readers={readersOf(community, space)}
          // A marker keeps its comments and takes no new one: no way to comment for a person who is not a member (#1578)
          closed={isMarker}
          canModerate={permissions.canModerate}
          onCommented={() => void followAfterComment()}
          onCommentsChange={(next, complete, total) => {
            setComments(next);
            setCommentsState({ complete, total });
          }}
        />
      </CommunityShell>

      <PostComposer
        open={editing}
        communityCuid={community.cuid}
        spaceCuid={space.cuid}
        spaceName={space.name}
        readers={readersOf(community, space)}
        post={post}
        onClose={() => setEditing(false)}
        onSaved={setPost}
      />

      {/* Outside CommunityShell, which gives the rules to its content only */}
      <ModerationRulesProvider community={community}>
        <DeleteContentDialog
          open={confirmDelete}
          onClose={() => setConfirmDelete(false)}
          onAfterClose={afterDeletionDialog}
          authorName={toldAuthor}
          busy={deleting}
          onDelete={deletePost}
          title="Delete this post?"
          description={[
            postDeletionLine(post, comments, currentUserCuid, deletesComments, commentsState.complete),
            'This cannot be undone.',
          ]
            .filter((line) => line !== null)
            .join(' ')}
        >
          {/* A moderator chooses to delete the comments of other people too (#1565). A marker always goes with them. */}
          {!isMarker && permissions.canDeletePostWithComments && commentCount > 0 ? (
            <label className="flex cursor-pointer items-start gap-3 text-sm">
              <Checkbox
                checked={deleteComments}
                onChange={(event) => {
                  // Busy: the choice stays as it was sent
                  if (!deleting) {
                    setDeleteComments(event.target.checked);
                  }
                }}
              />
              <span className="pt-0.5">Also delete the comments ({commentCount})</span>
            </label>
          ) : null}
        </DeleteContentDialog>
      </ModerationRulesProvider>
    </AppLayout>
  );
}
