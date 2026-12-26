import { useEffect, useMemo, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import type { Comment, CommentSubject, Community, ContentRemovalInput, Pagination, SpaceContentPayload, UnseenLine } from '@knowii/common';
import { knowiiApiClient, useAppData, useSocket } from '@knowii/common';
import { FaChevronDown, FaChevronRight, FaLink, FaPen, FaReply, FaTrash } from 'react-icons/fa6';
import { Button, Checkbox, ErrorBoundary, LoadMoreButton, MarkdownContent, RelativeTime, useFocusAfterRender } from '@/Components/ui';
import { CommentForm } from './CommentForm';
import { commentBecomesMarker, commentDeletionLine, commentsAfterDeletion } from './delete-rules';
import { COMMENT_QUERY_PARAM, commentInAddress } from '@/Components/Notifications/notification-link';
import { useNotificationsOptional } from '@/Components/Notifications/NotificationsProvider';
import { DeleteContentDialog } from '@/Components/Moderation/DeleteContentDialog';
import type { RemovalErrors } from '@/Components/Moderation/removal-errors';
import { removalErrorsOf } from '@/Components/Moderation/removal-errors';
import { ReactionBar } from '@/Components/Reactions/ReactionBar';
import { RemovalNote } from '@/Components/Reports/RemovalNote';
import { ReportMenu } from '@/Components/Reports/ReportMenu';
import { useIsVisitor } from '@/Components/Reader/Reader';
import { onHistoryMove } from '../../history-moves';
import { CommentWayIn } from './CommentWayIn';

export interface CommentSectionProps {
  /**
   * The community of the item, as the reader sees it: a person who is not a member gets the way to comment (#1578)
   */
  community: Community;
  // The post, the resource (#1034) or the event (#1516) that the comments are about
  subject: CommentSubject;
  initialComments: Comment[];
  /**
   * The pagination of the first page (ADR 0073): without it, the first page holds every comment
   */
  initialPagination?: Pagination | undefined;
  currentUserCuid: string | null;
  canComment: boolean;
  /**
   * Nobody adds a comment here, member or not: a person who is not a member then gets no way to comment either (#1578).
   * Today only the comments of a post marker (#1344): apart from it, the comment policies ask only for a member who can
   * read the space (an event draft has no comment section, and only members read it)
   */
  closed?: boolean | undefined;
  canModerate: boolean;
  /**
   * Called when the number of comments (top-level and replies) changes
   */
  onCountChange?: (count: number) => void;
  /**
   * Called when the comments change: the delete dialog of the post says what happens to them (#1565). `complete` is
   * false while some comments are not loaded yet (ADR 0073), and `total` counts every comment of the item
   */
  onCommentsChange?: (comments: Comment[], complete: boolean, total: number) => void;
}

const countAll = (comments: Comment[]) => comments.reduce((total, comment) => total + 1 + (comment.replies?.length ?? 0), 0);

/**
 * The anchor of a comment in the page (#1205): `#comment-{cuid}` links to it
 */
export const commentAnchor = (cuid: string) => `comment-${cuid}`;

const HIGHLIGHT_MILLISECONDS = 2500;

// The buttons that open a form, found again after the form closes (#1624)
type FormOpener = 'reply' | 'edit';

/**
 * The comment element (author, time and text): the target of the focus after a save (#1624)
 */
const commentElement = (cuid: string) => document.getElementById(commentAnchor(cuid));

const openerButton = (cuid: string, opener: FormOpener) =>
  commentElement(cuid)?.querySelector<HTMLButtonElement>(`[data-opens="${opener}"]`);

const COMMENTS_TITLE_ID = 'comments-title';

/**
 * A comment, or the button of its thread when the thread is collapsed
 */
const commentOrThread = (cuid: string) => commentElement(cuid) ?? document.querySelector<HTMLElement>(`[aria-controls="thread-${cuid}"]`);

/**
 * Where the focus goes after a delete (#1565): the marker that stays, else the next comment of the same list, the one
 * before it, the comment that the reply answered, or the title of the comments. Found after the render.
 */
function focusAfterDeletion(before: Comment[], target: Comment, marker: boolean): () => HTMLElement | null {
  if (marker) {
    return () => commentElement(target.cuid);
  }
  const parent = target.parent_cuid === null ? null : before.find((comment) => comment.cuid === target.parent_cuid);
  const siblings = parent ? (parent.replies ?? []) : before;
  const index = siblings.findIndex((comment) => comment.cuid === target.cuid);
  const neighbour = siblings[index + 1] ?? siblings[index - 1] ?? parent ?? null;
  return () => (neighbour ? commentOrThread(neighbour.cuid) : null) ?? document.getElementById(COMMENTS_TITLE_ID);
}

/**
 * A saved comment in the list, once: the live update may have brought it before the response of the API (#1624)
 */
function withCreated(comments: Comment[], created: Comment): Comment[] {
  if (created.parent_cuid === null) {
    return comments.some((comment) => comment.cuid === created.cuid) ? comments : [...comments, { ...created, replies: [] }];
  }
  return comments.map((comment) =>
    comment.cuid === created.parent_cuid && !comment.replies?.some((reply) => reply.cuid === created.cuid)
      ? { ...comment, replies: [...(comment.replies ?? []), created] }
      : comment,
  );
}

/**
 * The comments with one more page (ADR 0073): a thread that is already there gets the replies that it does not have
 * yet (a page that starts inside a thread has its top-level comment again), any other thread comes at the end
 */
export function withPage(comments: Comment[], page: Comment[]): Comment[] {
  const next = [...comments];
  for (const thread of page) {
    const index = next.findIndex((comment) => comment.cuid === thread.cuid);
    const shown = index === -1 ? undefined : next[index];
    if (shown === undefined) {
      next.push(thread);
      continue;
    }
    const known = new Set((shown.replies ?? []).map((reply) => reply.cuid));
    next[index] = { ...thread, replies: [...(shown.replies ?? []), ...(thread.replies ?? []).filter((reply) => !known.has(reply.cuid))] };
  }
  return next;
}

/**
 * The top-level comment of the thread that holds a comment (the comment itself, or the parent of a reply)
 */
function threadOf(comments: Comment[], cuid: string): string | null {
  return comments.find((comment) => comment.cuid === cuid || comment.replies?.some((reply) => reply.cuid === cuid))?.cuid ?? null;
}

/**
 * The cuid of the post, the resource or the event of the comments
 */
const commentSubjectCuid = (subject: CommentSubject): string =>
  'postCuid' in subject ? subject.postCuid : 'resourceCuid' in subject ? subject.resourceCuid : subject.eventCuid;

/**
 * The cuid of the item of the same kind in a live update: the comments of an event listen to `event_cuid` (#1516)
 */
const payloadSubjectCuid = (subject: CommentSubject, data: SpaceContentPayload): string | null | undefined =>
  'postCuid' in subject ? data.post_cuid : 'resourceCuid' in subject ? data.resource_cuid : data.event_cuid;

const collapsedStorageKey = (subjectCuid: string) => `knowii:collapsed-comments:${subjectCuid}`;

function readCollapsed(subjectCuid: string): string[] {
  try {
    const value: unknown = JSON.parse(window.localStorage.getItem(collapsedStorageKey(subjectCuid)) ?? '[]');
    return Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : [];
  } catch {
    return [];
  }
}

/**
 * Scrolls to a comment, moves the focus to it and highlights it for a moment (#1205)
 */
function showComment(cuid: string) {
  const element = document.getElementById(commentAnchor(cuid));
  if (!element) {
    return;
  }
  element.scrollIntoView({ block: 'center' });
  element.focus({ preventScroll: true });
  element.dataset['highlighted'] = 'true';
  window.setTimeout(() => {
    delete element.dataset['highlighted'];
  }, HIGHLIGHT_MILLISECONDS);
}

/**
 * Comments of a post, a resource or an event, oldest first, with one level of replies. Authors edit their comments; authors and moderators
 * delete them. A comment with replies of other people stays as a marker; a moderator can delete the replies too (#1565).
 */
export function CommentSection(props: CommentSectionProps) {
  const { community, subject, currentUserCuid, canComment, closed = false, canModerate, onCountChange, onCommentsChange } = props;
  const { showToast } = useAppData();
  const isVisitor = useIsVisitor();
  // The lines of the comments that the page shows count as seen, those of a later page do not (#1853)
  const notifications = useNotificationsOptional();
  const [comments, setComments] = useState<Comment[]>(props.initialComments);
  // The next page of the comments (ADR 0073), null once every comment is loaded
  const [nextOffset, setNextOffset] = useState<number | null>(props.initialPagination?.nextOffset ?? null);
  const [loadingMore, setLoadingMore] = useState(false);
  // The number of every comment of the item at the last answer of the server, and the number of the loaded ones then:
  // the count of the title is the first one, changed by what the page did since
  const [counted, setCounted] = useState(() => ({
    total: props.initialPagination?.totalCount ?? countAll(props.initialComments),
    loaded: countAll(props.initialComments),
  }));
  const [replyingTo, setReplyingTo] = useState<string | null>(null);
  // The comment whose "Reply" button opened the reply form: a reply to a reply opens the form of its thread (#1624)
  const replyOpener = useRef<string | null>(null);
  const [editing, setEditing] = useState<string | null>(null);
  const [pendingDeletion, setPendingDeletion] = useState<Comment | null>(null);
  // The comment of the delete dialog, kept while the dialog fades out
  const [deletionTarget, setDeletionTarget] = useState<Comment | null>(null);
  // "Also delete the replies (N)": moderators only (#1565)
  const [deleteReplies, setDeleteReplies] = useState(false);
  const [deleting, setDeleting] = useState(false);
  // The element that gets the focus once the delete dialog is closed (#1565)
  const focusAfterClose = useRef<(() => HTMLElement | null) | null>(null);

  // An answer that comes after the member left the page shows no comment: its lines stay new
  const mounted = useRef(true);
  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);

  const focusAfterRender = useFocusAfterRender();
  // The top-level comment form: a person who joins from "Join to comment" lands in its field (#1578)
  const composer = useRef<HTMLDivElement>(null);

  const totalOf = (next: Comment[], count: { total: number; loaded: number }) => count.total + countAll(next) - count.loaded;

  const update = (next: Comment[], page?: { nextOffset: number | null; totalCount: number }) => {
    const count = page ? { total: page.totalCount, loaded: countAll(next) } : latest.current.counted;
    const complete = (page ? page.nextOffset : latest.current.nextOffset) === null;
    setComments(next);
    if (page) {
      setNextOffset(page.nextOffset);
      setCounted(count);
    }
    // The values of now for the next call before the render (a page that loads after another one)
    latest.current = {
      ...latest.current,
      comments: next,
      counted: count,
      nextOffset: page ? page.nextOffset : latest.current.nextOffset,
    };
    onCountChange?.(totalOf(next, count));
    onCommentsChange?.(next, complete, totalOf(next, count));
  };

  // Live updates (#1180): a comment of this subject changed, or the reactions of one: load the comments again. The
  // forms keep what the member is typing (they are keyed by comment).
  const channel = useMemo(
    () => ({ type: 'space' as const, communityCuid: subject.communityCuid, spaceCuid: subject.spaceCuid }),
    [subject.communityCuid, subject.spaceCuid],
  );
  const subjectCuid = commentSubjectCuid(subject);

  // Collapsed threads (#1205), kept per post or resource in the browser. A link to a comment opens its thread.
  const [collapsed, setCollapsed] = useState<ReadonlySet<string>>(() => {
    const kept = new Set(readCollapsed(subjectCuid));
    const target = commentInAddress();
    const thread = target ? threadOf(props.initialComments, target) : null;
    if (thread) {
      kept.delete(thread);
    }
    return kept;
  });
  const changeCollapsed = (next: ReadonlySet<string>) => {
    setCollapsed(next);
    try {
      window.localStorage.setItem(collapsedStorageKey(subjectCuid), JSON.stringify([...next]));
    } catch {
      // Storage full or blocked: the threads stay collapsed until the page reloads
    }
  };
  const toggleThread = (cuid: string) => {
    const next = new Set(collapsed);
    if (!next.delete(cuid)) {
      next.add(cuid);
    }
    changeCollapsed(next);
  };

  // The comment that the address names. While a later page of comments holds it, the place of the next page has its anchor.
  // Inertia moves a new page to the element that the "#" names, or to the top of the page when there is none, and it can do
  // that after this page moved to the comment. With an element for the "#" at each moment, it never goes to the top
  const [linked, setLinked] = useState(commentInAddress);
  const awaited = linked !== null && threadOf(comments, linked) === null ? linked : null;

  // The latest values for the hashchange listener, which is registered once
  const latest = useRef({ comments, collapsed, changeCollapsed, nextOffset, counted });
  useEffect(() => {
    latest.current = { comments, collapsed, changeCollapsed, nextOffset, counted };
  });

  /**
   * Loads the next pages until the comment is loaded or no page is left (a link to a comment of a later page)
   */
  const loadUntil = async (cuid: string): Promise<void> => {
    while (threadOf(latest.current.comments, cuid) === null && latest.current.nextOffset !== null) {
      const result = await knowiiApiClient.communities.comments.list(subject, latest.current.nextOffset);
      if (!result.ok || !mounted.current) {
        return;
      }
      update(withPage(latest.current.comments, result.data.items), result.data.pagination);
      notifications?.seeLines(result.data.unseenNotifications);
    }
  };

  /**
   * The thread of the comment opens: the comment is in the page when this returns
   */
  const openThreadOf = (target: string) => {
    const { comments: current, collapsed: closed, changeCollapsed: change } = latest.current;
    const thread = threadOf(current, target);
    if (thread && closed.has(thread)) {
      const next = new Set(closed);
      next.delete(thread);
      flushSync(() => change(next));
    }
  };

  /**
   * Opens the comment of the URL: its page is loaded first, then its thread opens
   */
  const openTarget = async (target: string) => {
    const wasLoaded = threadOf(latest.current.comments, target) !== null;
    if (!wasLoaded) {
      await loadUntil(target);
    }
    openThreadOf(target);
    if (wasLoaded) {
      showComment(target);
      return;
    }
    // The loaded page is in the document after the next render
    focusAfterRender(() => {
      showComment(target);
      return null;
    });
  };
  const openTargetRef = useRef(openTarget);
  const openThreadOfRef = useRef(openThreadOf);
  useEffect(() => {
    openTargetRef.current = openTarget;
    openThreadOfRef.current = openThreadOf;
  });

  // Open the comment of the URL (#1205): on the first render, and when the hash changes (a link on the same page). A
  // comment of a later page is loaded first (ADR 0073)
  useEffect(() => {
    const initial = commentInAddress();
    if (initial) {
      if (threadOf(latest.current.comments, initial) === null) {
        void openTargetRef.current(initial);
      } else {
        showComment(initial);
      }
    }
    const onHashChange = () => {
      const target = commentInAddress();
      if (target) {
        void openTargetRef.current(target);
      }
    };
    window.addEventListener('hashchange', onHashChange);
    // The "#" changed on this page: its element is there before Inertia hears of the change and looks for it
    const stop = onHistoryMove(() => {
      const target = commentInAddress();
      flushSync(() => setLinked(target));
      if (target) {
        openThreadOfRef.current(target);
      }
      return false;
    });
    return () => {
      window.removeEventListener('hashchange', onHashChange);
      stop();
    };
  }, []);

  const copyLink = async (comment: Comment) => {
    // The address of an email names a comment in its query (#1393): the link names this one only
    const link = new URL(window.location.href);
    link.searchParams.delete(COMMENT_QUERY_PARAM);
    link.hash = commentAnchor(comment.cuid);
    const url = link.href;
    try {
      await navigator.clipboard.writeText(url);
      showToast({ severity: 'success', summary: 'Link copied' });
    } catch {
      showToast({ severity: 'error', summary: 'Could not copy the link', detail: url });
    }
  };

  useSocket({
    channel,
    // A visitor gets a static page: no connection (#1387)
    enabled: !isVisitor,
    event: ['space.comment.created', 'space.comment.updated', 'space.comment.deleted', 'space.reactions.changed'],
    callback: (event, payload) => {
      const data = payload as SpaceContentPayload;
      const aboutThisSubject = payloadSubjectCuid(subject, data) === subjectCuid;
      if (!aboutThisSubject || (event === 'space.reactions.changed' && !data.comment_cuid)) {
        return;
      }
      void reload();
    },
  });

  /**
   * Loads again the pages that the page shows (ADR 0073): from the first one to the last loaded one, also the ones that came
   * while this ran (the page of a link)
   */
  const reload = async () => {
    let loaded: Comment[] = [];
    let offset: number | null = 0;
    let last: Pagination | null = null;
    const lines: UnseenLine[] = [];
    const isShown = (from: number) => latest.current.nextOffset === null || from < latest.current.nextOffset;
    while (offset !== null && (last === null || isShown(offset))) {
      const result = await knowiiApiClient.communities.comments.list(subject, offset);
      if (!result.ok || !mounted.current) {
        return;
      }
      loaded = withPage(loaded, result.data.items);
      lines.push(...result.data.unseenNotifications);
      last = result.data.pagination;
      offset = last.nextOffset;
    }
    if (last !== null) {
      update(loaded, { nextOffset: offset, totalCount: last.totalCount });
      notifications?.seeLines(lines);
    }
  };
  const reloadRef = useRef(reload);
  useEffect(() => {
    reloadRef.current = reload;
  });
  const hasLaterPage = nextOffset !== null;
  const registerCommentPages = notifications?.registerCommentPages;
  useEffect(() => {
    if (!hasLaterPage || registerCommentPages === undefined) {
      return;
    }
    registerCommentPages(() => void reloadRef.current());
    return () => registerCommentPages(null);
  }, [hasLaterPage, registerCommentPages]);

  const loadMore = async () => {
    const offset = latest.current.nextOffset;
    if (offset === null || loadingMore) {
      return;
    }
    setLoadingMore(true);
    const result = await knowiiApiClient.communities.comments.list(subject, offset);
    if (!mounted.current) {
      return;
    }
    setLoadingMore(false);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    const before = latest.current.comments;
    update(withPage(before, result.data.items), result.data.pagination);
    notifications?.seeLines(result.data.unseenNotifications);
    // The focus goes to the first new thread, else it stays on the button
    const first = result.data.items.find((thread) => !before.some((comment) => comment.cuid === thread.cuid));
    if (first) {
      focusAfterRender(() => commentElement(first.cuid));
    }
  };

  const create = async (body: string, parentCuid: string | null): Promise<string | null> => {
    const result = await knowiiApiClient.communities.comments.create(subject, { body, parent_cuid: parentCuid });
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return result.errors['body']?.[0] ?? result.message;
    }
    const created = result.data;
    // The comments of now: a live update may have changed them during the request
    update(withCreated(latest.current.comments, created));
    setReplyingTo(null);
    replyOpener.current = null;
    if (created.parent_cuid !== null) {
      // The reply form goes away: the focus goes to the new reply (#1624). The top-level form stays and keeps it (#1618).
      focusAfterRender(() => commentElement(created.cuid));
    }
    return null;
  };

  const openReply = (comment: Comment, topLevel: Comment) => {
    replyOpener.current = comment.cuid;
    setReplyingTo(topLevel.cuid);
  };

  const cancelReply = () => {
    const opener = replyOpener.current;
    replyOpener.current = null;
    setReplyingTo(null);
    if (opener) {
      focusAfterRender(() => openerButton(opener, 'reply'));
    }
  };

  const save = async (target: Comment, body: string): Promise<string | null> => {
    const result = await knowiiApiClient.communities.comments.update(subject, target.cuid, { body });
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return result.errors['body']?.[0] ?? result.message;
    }
    const replace = (comment: Comment): Comment =>
      comment.cuid === target.cuid
        ? { ...comment, body: result.data.body, body_html: result.data.body_html, edited_at: result.data.edited_at }
        : { ...comment, replies: comment.replies?.map(replace) };
    update(latest.current.comments.map(replace));
    setEditing(null);
    // The edit form goes away: the focus goes to the edited comment (#1624)
    focusAfterRender(() => commentElement(target.cuid));
    return null;
  };

  const cancelEdit = (target: Comment) => {
    setEditing(null);
    focusAfterRender(() => openerButton(target.cuid, 'edit'));
  };

  const askDeletion = (comment: Comment) => {
    setDeleteReplies(false);
    setDeletionTarget(comment);
    setPendingDeletion(comment);
  };

  // A marker goes only with its replies: only a moderator sees its "Delete" (#1565)
  const deletesReplies = (target: Comment) => target.deleted_at !== null || (canModerate && deleteReplies);

  const confirmDeletion = async (reason: ContentRemovalInput | null): Promise<RemovalErrors | void> => {
    const target = pendingDeletion;
    if (!target || deleting) {
      return;
    }
    const withReplies = deletesReplies(target);
    setDeleting(true);
    const result = await knowiiApiClient.communities.comments.delete(subject, target.cuid, {
      ...(withReplies ? { delete_replies: true } : {}),
      ...reason,
    });
    setDeleting(false);
    if (!result.ok) {
      const errors = removalErrorsOf(result.errors);
      if (errors) {
        return errors;
      }
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    // The comments of now: a live update may have changed them during the request
    const before = latest.current.comments;
    const marker = commentBecomesMarker(target, currentUserCuid, withReplies);
    update(commentsAfterDeletion(before, target, currentUserCuid, withReplies));
    // The dialog gives the focus back once it is closed: the "Delete" button is gone, the marker or a neighbour gets it
    focusAfterClose.current = focusAfterDeletion(before, target, marker);
    setPendingDeletion(null);
    showToast({ severity: 'success', summary: 'Comment deleted' });
  };

  const afterDeletionDialog = () => {
    const find = focusAfterClose.current;
    focusAfterClose.current = null;
    setDeletionTarget(null);
    setDeleteReplies(false);
    if (find) {
      // After the unmount of the dialog: Headless UI then gives the focus to the last element it knew, in a microtask
      window.setTimeout(() => focusAfterRender(find), 0);
    }
  };

  const renderComment = (comment: Comment, topLevel: Comment) => {
    const isAuthor = currentUserCuid !== null && comment.author?.cuid === currentUserCuid;
    const authorName = comment.author ? comment.author.name : 'Deleted member';
    // The marker of a deleted comment that still has replies of other people (#1344, #1565)
    const isMarker = comment.deleted_at !== null;
    return (
      <article
        id={commentAnchor(comment.cuid)}
        // The target of a link to the comment gets the focus (#1205), and its outline stays until the focus leaves (#1484)
        tabIndex={-1}
        aria-label={isMarker ? 'Deleted comment' : `Comment by ${authorName}`}
        className="-mx-2 flex scroll-mt-24 flex-col gap-1 rounded-lg px-2 py-1 transition-colors duration-700 outline-none focus:outline-2 focus:outline-solid focus:outline-primary motion-reduce:transition-none data-[highlighted=true]:bg-secondary/15"
      >
        {isMarker ? (
          <>
            <p className="text-sm text-muted italic">This comment was deleted.</p>
            {comment.removal_case_cuid !== undefined && <RemovalNote communityName={community.name} caseCuid={comment.removal_case_cuid} />}
          </>
        ) : (
          <p className="text-xs wrap-anywhere text-muted">
            <span dir="auto" className="font-bold text-primary">
              {authorName}
            </span>{' '}
            · <RelativeTime date={comment.created_at} />
            {comment.edited_at && ' · edited'}
          </p>
        )}
        {isMarker ? null : editing === comment.cuid ? (
          <CommentForm
            communityCuid={subject.communityCuid}
            label="Edit your comment"
            submitLabel="Save"
            initialBody={comment.body ?? ''}
            autoFocus
            onSubmit={(values) => save(comment, values.body)}
            onCancel={() => cancelEdit(comment)}
          />
        ) : (
          <ErrorBoundary variant="block" label={`the comment by ${authorName}`}>
            <MarkdownContent html={comment.body_html} className="text-sm" />
            <ReactionBar
              target={{ ...subject, commentCuid: comment.cuid }}
              initialReactions={comment.reactions}
              canReact={canComment}
              itemLabel={`the comment by ${authorName}`}
            />
          </ErrorBoundary>
        )}
        {editing !== comment.cuid && (
          <div className="flex flex-wrap gap-1">
            {canComment && (
              <Button
                size="sm"
                variant="ghost"
                aria-label={isMarker ? 'Reply in the thread of the deleted comment' : `Reply to ${authorName}`}
                data-opens="reply"
                onClick={() => openReply(comment, topLevel)}
              >
                <FaReply aria-hidden="true" />
                Reply
              </Button>
            )}
            <Button
              size="sm"
              variant="ghost"
              aria-label={isMarker ? 'Copy the link to the deleted comment' : `Copy the link to the comment by ${authorName}`}
              onClick={() => void copyLink(comment)}
            >
              <FaLink aria-hidden="true" />
              Copy the link
            </Button>
            {isAuthor && (
              <Button size="sm" variant="ghost" aria-label="Edit your comment" data-opens="edit" onClick={() => setEditing(comment.cuid)}>
                <FaPen aria-hidden="true" />
                Edit
              </Button>
            )}
            {/* A marker goes only with its replies: a moderator only. The rank decides for the others (#1394) */}
            {(isMarker ? canModerate : (comment.can_delete ?? isAuthor)) && (
              <Button
                size="sm"
                variant="ghost"
                aria-label={isMarker ? 'Delete this empty comment' : `Delete the comment by ${authorName}`}
                onClick={() => askDeletion(comment)}
              >
                <FaTrash aria-hidden="true" />
                Delete
              </Button>
            )}
            {!isMarker && (
              <ReportMenu
                label={`More actions for the comment by ${authorName}`}
                target={{ kind: 'comment', cuid: comment.cuid, author: comment.author }}
              />
            )}
          </div>
        )}
      </article>
    );
  };

  const total = totalOf(comments, counted);

  return (
    <section aria-labelledby={COMMENTS_TITLE_ID} className="flex flex-col gap-4 border-t border-border pt-6">
      <div className="flex flex-wrap items-center justify-between gap-2">
        {/* The focus goes here after the delete of the last comment (#1565) */}
        <h2
          id={COMMENTS_TITLE_ID}
          tabIndex={-1}
          className="rounded-sm text-lg font-extrabold outline-none focus:outline-2 focus:outline-offset-2 focus:outline-solid focus:outline-primary"
        >
          {total === 0 ? 'Comments' : total === 1 ? '1 comment' : `${total} comments`}
        </h2>
        {comments.length > 0 && (
          <div className="flex gap-1">
            <Button size="sm" variant="ghost" disabled={collapsed.size === 0} onClick={() => changeCollapsed(new Set())}>
              Expand all
            </Button>
            <Button
              size="sm"
              variant="ghost"
              disabled={comments.every((comment) => collapsed.has(comment.cuid))}
              onClick={() => changeCollapsed(new Set(comments.map((comment) => comment.cuid)))}
            >
              Collapse all
            </Button>
          </div>
        )}
      </div>

      {comments.length === 0 && <p className="text-sm text-muted">No comments yet.</p>}

      <ol className="flex flex-col gap-5">
        {comments.map((comment) => {
          const authorName = comment.deleted_at !== null ? 'a deleted comment' : (comment.author?.name ?? 'a deleted member');
          const replyCount = comment.replies?.length ?? 0;
          const isCollapsed = collapsed.has(comment.cuid);
          const threadId = `thread-${comment.cuid}`;
          return (
            <li key={comment.cuid} className="flex gap-1">
              <Button
                size="sm"
                variant="ghost"
                iconOnly
                aria-expanded={!isCollapsed}
                aria-controls={threadId}
                aria-label={`${isCollapsed ? 'Expand' : 'Collapse'} the thread of ${authorName}`}
                onClick={() => toggleThread(comment.cuid)}
              >
                {isCollapsed ? <FaChevronRight aria-hidden="true" /> : <FaChevronDown aria-hidden="true" />}
              </Button>
              {isCollapsed ? (
                <p id={threadId} className="flex min-h-8 items-center text-xs text-muted">
                  <span dir="auto" className="font-bold wrap-anywhere text-primary">
                    {comment.deleted_at !== null ? 'Deleted comment' : comment.author ? comment.author.name : 'Deleted member'}
                  </span>
                  &nbsp;· {replyCount === 0 ? 'no replies' : replyCount === 1 ? '1 reply' : `${replyCount} replies`}
                </p>
              ) : (
                <div id={threadId} className="flex min-w-0 flex-1 flex-col gap-3">
                  {renderComment(comment, comment)}
                  {(replyCount > 0 || replyingTo === comment.cuid) && (
                    <div className="relative">
                      {/* The thread line collapses the thread on click, like Reddit. The button above does it for the keyboard. */}
                      <button
                        type="button"
                        tabIndex={-1}
                        aria-hidden="true"
                        className="group absolute top-0 bottom-0 left-0 w-4 cursor-pointer"
                        onClick={() => toggleThread(comment.cuid)}
                      >
                        <span className="absolute top-0 bottom-0 left-0 w-0.5 bg-border group-hover:bg-secondary" />
                      </button>
                      <ol
                        className="flex flex-col gap-3 pl-6"
                        aria-label={
                          comment.deleted_at !== null ? 'Replies to the deleted comment' : `Replies to the comment by ${authorName}`
                        }
                      >
                        {comment.replies?.map((reply) => (
                          <li key={reply.cuid}>{renderComment(reply, comment)}</li>
                        ))}
                        {replyingTo === comment.cuid && (
                          <li>
                            <CommentForm
                              communityCuid={subject.communityCuid}
                              label={`Reply to ${comment.author?.name ?? 'the comment'}`}
                              submitLabel="Reply"
                              autoFocus
                              onSubmit={(values) => create(values.body, comment.cuid)}
                              onCancel={cancelReply}
                            />
                          </li>
                        )}
                      </ol>
                    </div>
                  )}
                </div>
              )}
            </li>
          );
        })}
      </ol>

      {nextOffset !== null && (
        <div id={awaited !== null ? commentAnchor(awaited) : undefined} className="flex scroll-mt-24 flex-col">
          <LoadMoreButton onClick={() => void loadMore()} loading={loadingMore}>
            Load more comments
          </LoadMoreButton>
        </div>
      )}

      {canComment ? (
        <div ref={composer}>
          <CommentForm
            communityCuid={subject.communityCuid}
            label="Write a comment"
            submitLabel="Comment"
            onSubmit={(values) => create(values.body, null)}
          />
        </div>
      ) : (
        // A person who is not a member: the way to comment (#1578), never where nobody comments. After a join, the comment
        // field gets the focus
        !closed && (
          <CommentWayIn
            community={community}
            focusAfterJoin={() => composer.current?.querySelector('textarea') ?? document.getElementById(COMMENTS_TITLE_ID)}
          />
        )
      )}

      <DeleteContentDialog
        open={pendingDeletion !== null}
        onClose={() => setPendingDeletion(null)}
        onAfterClose={afterDeletionDialog}
        authorName={deletionTarget?.author && deletionTarget.author.cuid !== currentUserCuid ? deletionTarget.author.name : null}
        busy={deleting}
        onDelete={confirmDeletion}
        title="Delete this comment?"
        description={[
          deletionTarget ? commentDeletionLine(deletionTarget, currentUserCuid, deletesReplies(deletionTarget)) : null,
          'This cannot be undone.',
        ]
          .filter((line) => line !== null)
          .join(' ')}
      >
        {/* A moderator chooses to delete the replies of other people too (#1565). A marker always goes with them. */}
        {canModerate && deletionTarget && deletionTarget.deleted_at === null && (deletionTarget.replies?.length ?? 0) > 0 ? (
          <label className="flex cursor-pointer items-start gap-3 text-sm">
            <Checkbox
              checked={deleteReplies}
              onChange={(event) => {
                // Busy: the choice stays as it was sent
                if (!deleting) {
                  setDeleteReplies(event.target.checked);
                }
              }}
            />
            <span className="pt-0.5">Also delete the replies ({deletionTarget.replies?.length ?? 0})</span>
          </label>
        ) : null}
      </DeleteContentDialog>
    </section>
  );
}
