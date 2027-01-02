import type { ReactNode } from 'react';
import { Fragment, useEffect, useMemo, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import type {
  ApiResult,
  Comment,
  CommentSubject,
  Community,
  ContentRemovalInput,
  Pagination,
  ReactionSummary,
  SpaceContentPayload,
  UnseenLine,
} from '@knowii/common';
import { COMMENTS_PER_PAGE, HttpStatus, knowiiApiClient, useAppData, useSocket, useSocketHeardAgain } from '@knowii/common';
import { useCopyLink } from '@/use-copy';
import { FaChevronDown, FaChevronRight } from 'react-icons/fa6';
import { Button, Checkbox, cn, EmptyState, LoadMoreButton, RelativeTime, sentence, useFocusAfterRender } from '@/Components/ui';
import { SHELL_RELOAD_GAP_MS, useSpacedRun } from '@/Components/Spaces/use-spaced-run';
import type { CommentFormHandle } from './CommentForm';
import { CommentForm } from './CommentForm';
import { CommentItem } from './CommentItem';
import type { LoadedRange } from './comment-pages';
import { commentsOf, firstMissing, joinRanges, rangeOf } from './comment-pages';
import { allComments, commentBecomesMarker, commentDeletionLine, commentsAfterDeletion } from './delete-rules';
import type { GoneThread, WrittenAbout } from './gone-comments';
import { goneThreads, withGoneComments } from './gone-comments';
import { GONE_WORDS } from './gone-words';
import { watchPerson } from './person-moves';
import { COMMENT_QUERY_PARAM, commentInAddress } from '@/Components/Notifications/notification-link';
import { useNotificationsOptional } from '@/Components/Notifications/NotificationsProvider';
import { DeleteContentDialog } from '@/Components/Moderation/DeleteContentDialog';
import type { RemovalErrors } from '@/Components/Moderation/removal-errors';
import { removalErrorsOf } from '@/Components/Moderation/removal-errors';
import { contentMenuButton } from '@/Components/Content/ContentMenu';
import { MemberIdentity, UNDER_NAME } from '@/Components/Members/MemberIdentity';
import { useIsVisitor } from '@/Components/Reader/Reader';
import type { Readers } from '@/Components/Spaces/readers';
import { isReadOutside } from '@/Components/Spaces/readers';
import type { TypedText } from '@/typed-texts';
import { textsOf } from '@/typed-texts';
import { cameFromHistory, onHistoryMove } from '../../history-moves';
import { CommentWayIn } from './CommentWayIn';

export interface CommentSectionProps {
  /**
   * The community of the item, as the reader sees it: a person who is not a member gets the way to comment (#1578)
   */
  community: Community;
  // The post, the resource (#1034), the event (#1516), or the lesson or the page (#1440) that the comments are about
  subject: CommentSubject;
  initialComments: Comment[];
  /**
   * The pagination of the first page (ADR 0073): without it, the first page holds every comment
   */
  initialPagination?: Pagination | undefined;
  currentUserCuid: string | null;
  canComment: boolean;
  /**
   * Who can read a comment now (`readersOf`). A reply and an edit say it only where people outside the community read, and when their
   * words go out as a new comment
   */
  readers: Readers | null;
  /**
   * Nobody adds a comment here, member or not: a person who is not a member then gets no way to comment either (#1578).
   * The comments of a post marker (#1344), and the ones of a lesson that are off (#1440): apart from them, the comment
   * policies ask only for a member who can read the space (an event draft has no comment section, and only members read it)
   */
  closed?: boolean | undefined;
  /**
   * In the place of the form while the comments are closed (#1440), and of the words for no comment
   */
  closedNote?: ReactNode;
  /**
   * Whether the field "Write a comment", a reply or an edit holds words that are not sent
   */
  onDraft?: ((hasDraft: boolean) => void) | undefined;
  /**
   * What to do while there is no comment, for a person who can write the first one
   */
  emptyText?: string | undefined;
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
  /**
   * Called after the reader sent a comment or a reply: they can follow the item from now on
   */
  onCommented?: () => void;
}

const countAll = (comments: Comment[]) => comments.reduce((total, comment) => total + 1 + (comment.replies?.length ?? 0), 0);

/**
 * Some comments of the item are not loaded: after the first range, also when a later range holds the last comment
 */
const hasHole = (ranges: LoadedRange[]) => ranges[0]?.to !== Infinity;

/**
 * The anchor of a comment in the page (#1205): `#comment-{cuid}` links to it
 */
export const commentAnchor = (cuid: string) => `comment-${cuid}`;

const HIGHLIGHT_MILLISECONDS = 2500;

/**
 * The comment element (author, time and text): the target of the focus after a save (#1624)
 */
const commentElement = (cuid: string) => document.getElementById(commentAnchor(cuid));

// The button that opened the reply form, found again after the form closes (#1624)
const replyButton = (cuid: string) => commentElement(cuid)?.querySelector<HTMLButtonElement>('[data-opens="reply"]');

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
 * The comment of a delete is not in the page any more, or it is a marker now
 */
const isGone = (target: Comment, comments: Comment[]) => {
  const now = allComments(comments).find((comment) => comment.cuid === target.cuid);
  return now === undefined || (now.deleted_at !== null && target.deleted_at === null);
};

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
 * The top-level comment of the thread that holds a comment (the comment itself, or the parent of a reply)
 */
function threadOf(comments: Comment[], cuid: string): string | null {
  return comments.find((comment) => comment.cuid === cuid || comment.replies?.some((reply) => reply.cuid === cuid))?.cuid ?? null;
}

/**
 * The cuid of the post, the resource, the event or the page of the comments
 */
const commentSubjectCuid = (subject: CommentSubject): string => {
  if ('pageCuid' in subject) {
    return subject.pageCuid;
  }
  if ('eventCuid' in subject) {
    return subject.eventCuid;
  }
  return 'resourceCuid' in subject ? subject.resourceCuid : subject.postCuid;
};

/**
 * The cuid of the item of the same kind in a live update: the comments of an event listen to `event_cuid` (#1516), the ones of a
 * lesson to `page_cuid` (#1440)
 */
const payloadSubjectCuid = (subject: CommentSubject, data: SpaceContentPayload): string | null | undefined => {
  if ('pageCuid' in subject) {
    return data.page_cuid;
  }
  if ('eventCuid' in subject) {
    return data.event_cuid;
  }
  return 'resourceCuid' in subject ? data.resource_cuid : data.post_cuid;
};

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
 * Comments of a post, a resource, an event, a lesson or a page, oldest first, with one level of replies. Authors edit their comments; authors and moderators
 * delete them. A comment with replies of other people stays as a marker; a moderator can delete the replies too (#1565).
 */
export function CommentSection(props: CommentSectionProps) {
  const { community, subject, currentUserCuid, canComment, closed = false, canModerate, onCountChange, onCommentsChange } = props;
  const { showToast } = useAppData();
  const copyToClipboard = useCopyLink();
  const isVisitor = useIsVisitor();
  const subjectCuid = commentSubjectCuid(subject);
  // What the member wrote and did not send: no page that goes away takes it along (#1589)
  const texts = textsOf(currentUserCuid, {
    communityCuid: community.cuid,
    communitySlug: community.slug,
    cuid: subjectCuid,
    spaceCuid: subject.spaceCuid,
  });
  // The reply and the edit with words that are not sent, of some comments: their forms open with the page
  const keptReply = (some: Comment[], threads: Comment[]) => {
    const target = canComment ? some.find((comment) => texts.reply(comment.cuid)?.changed()) : undefined;
    return target ? { thread: threadOf(threads, target.cuid) ?? target.cuid, target, isBack: true } : null;
  };
  const keptEdit = (some: Comment[]) => {
    const isOwn = (comment: Comment) => currentUserCuid !== null && comment.deleted_at === null && comment.author?.cuid === currentUserCuid;
    const target = some.find((comment) => isOwn(comment) && texts.edit(comment.cuid)?.changed());
    return target ? { cuid: target.cuid, isBack: true } : null;
  };
  // The comments can close while a member writes (#1440): the field stays with its words, and the note says why nothing goes out
  const [hasDraft, setHasDraft] = useState(() => texts.field(null).changed());
  // The fields with words that are not sent: the one under the comments, a reply, an edit
  const drafts = useRef(new Set<string>());
  const sayDraft = (field: string, has: boolean) => {
    if (has) {
      drafts.current.add(field);
    } else {
      drafts.current.delete(field);
    }
    props.onDraft?.(drafts.current.size > 0);
  };
  const onDraft = (has: boolean) => {
    setHasDraft(has);
    sayDraft('comment', has);
  };
  // The lines of the comments that the page shows count as seen, those of a later page do not (#1853)
  const notifications = useNotificationsOptional();
  // The field "Write a comment" of the page says it for the members
  const readersOfAnswer = isReadOutside(props.readers) ? props.readers : null;
  // The loaded comments (ADR 0073): the first pages, and after a hole the page of a comment that a link named
  const [ranges, setRanges] = useState<LoadedRange[]>(() => [
    { from: 0, to: props.initialPagination?.nextOffset ?? Infinity, threads: props.initialComments },
  ]);
  const comments = useMemo(() => commentsOf(ranges), [ranges]);
  // The offset of the page that loads
  const [loadingMore, setLoadingMore] = useState<number | null>(null);
  // The number of every comment of the item at the last answer of the server, and the number of the loaded ones then:
  // the count of the title is the first one, changed by what the page did since
  const [counted, setCounted] = useState(() => ({
    total: props.initialPagination?.totalCount ?? countAll(props.initialComments),
    loaded: countAll(props.initialComments),
  }));
  // The open reply form: its thread, and the comment or the reply that it answers, as it was when the form opened. A live
  // update changes neither the form nor its text (#1584). `isBack`: the page opened with it, so it does not take the focus
  const [replying, setReplying] = useState<{ thread: string; target: Comment; isBack?: boolean } | null>(() =>
    keptReply(allComments(props.initialComments), props.initialComments),
  );
  const replyForm = useRef<CommentFormHandle>(null);
  const editForm = useRef<CommentFormHandle>(null);
  const [editing, setEditing] = useState<{ cuid: string; isBack?: boolean } | null>(() => keptEdit(allComments(props.initialComments)));
  // The comments that went while the member writes about them: their place stays in the page, with the field and its words
  const [lostThreads, setLostThreads] = useState<GoneThread[]>([]);
  // The replies and the edits that are not sent, whose comment went while the member was elsewhere. While some comments are not loaded,
  // only the ones that this page saw go
  const wordsOfGone = (threads: Comment[], isWhole: boolean) => {
    const there = new Map(allComments(threads).map((comment) => [comment.cuid, comment]));
    return texts.wordsOfGone((cuid, kind) => {
      const comment = there.get(cuid);
      return comment ? kind === 'reply' || comment.deleted_at === null : isWhole ? false : null;
    });
  };
  // "Back" shows the comments of that time: a comment that is not among them can be there
  const isOfNow = useRef(!cameFromHistory());
  // They come in the field of a new comment, which says so
  const [hasMovedWords, setHasMovedWords] = useState(
    () => canComment && wordsOfGone(props.initialComments, !cameFromHistory() && !props.initialPagination?.nextOffset).length > 0,
  );
  // "Comment posted", for a screen reader: the focus stays in the field, and the new comment comes above it (#1585)
  const [postedText, setPostedText] = useState('');
  const [pendingDeletion, setPendingDeletion] = useState<Comment | null>(null);
  // The comment of the delete dialog, kept while the dialog fades out
  const [deletionTarget, setDeletionTarget] = useState<Comment | null>(null);
  // "Also delete the replies (N)": moderators only (#1565)
  const [deleteReplies, setDeleteReplies] = useState(false);
  const [deleting, setDeleting] = useState(false);
  // The element that gets the focus once the delete dialog is closed (#1565)
  const focusAfterClose = useRef<(() => HTMLElement | null) | null>(null);
  // The comments around the comment of the question, when it opened
  const askedBeside = useRef<Comment[]>([]);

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

  /**
   * The comments of now lost some: a reply or an edit with words keeps its place, one without words closes
   */
  const keepWritten = (shown: Comment[]): GoneThread[] => {
    const { replying: reply, editing: edit, comments: loaded, lostThreads: before } = latest.current;
    // On their way, the words are in the field only
    const hasWords = (field: string, text: TypedText | null) => drafts.current.has(field) || text?.changed() === true;
    const answers = reply !== null && hasWords('reply', texts.reply(reply.target.cuid));
    const edits = edit !== null && hasWords(edit.cuid, texts.edit(edit.cuid));
    const about: WrittenAbout = { thread: answers ? reply.thread : null, edited: edits ? edit.cuid : null };
    const lost = goneThreads(withGoneComments(loaded, before, about), shown, about);
    setLostThreads(lost);
    const there = new Map(allComments(shown).map((comment) => [comment.cuid, comment]));
    const isGoneNow = (cuid: string) => {
      const comment = there.get(cuid);
      return comment === undefined || comment.deleted_at !== null;
    };
    if (answers && !there.has(reply.target.cuid)) {
      texts.sayGone(reply.target.cuid);
    } else if (reply !== null && !answers && !there.has(reply.thread)) {
      setReplying(null);
    }
    if (edits && isGoneNow(edit.cuid)) {
      texts.sayGone(edit.cuid);
    } else if (edit !== null && !edits && isGoneNow(edit.cuid)) {
      setEditing(null);
    }
    return lost;
  };

  /**
   * `total` is the number of every comment, when the server just gave it
   */
  const showRanges = (next: LoadedRange[], total?: number) => {
    const shown = commentsOf(next);
    const count = total === undefined ? latest.current.counted : { total, loaded: countAll(shown) };
    const lost = keepWritten(shown);
    setRanges(next);
    setCounted(count);
    // The values of now for the next call before the render (a page that loads after another one)
    latest.current = { ...latest.current, ranges: next, comments: shown, counted: count, lostThreads: lost };
    onCountChange?.(totalOf(shown, count));
    onCommentsChange?.(shown, !hasHole(next), totalOf(shown, count));
  };

  const changeComments = (change: (threads: Comment[], index: number) => Comment[]) =>
    showRanges(latest.current.ranges.map((range, index) => ({ ...range, threads: change(range.threads, index) })));

  // Live updates (#1180): a comment of this subject changed, or the reactions of one: load the comments again. The
  // forms keep what the member is typing (they are keyed by comment).
  const channel = useMemo(
    () => ({ type: 'space' as const, communityCuid: subject.communityCuid, spaceCuid: subject.spaceCuid }),
    [subject.communityCuid, subject.spaceCuid],
  );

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
  // A thread whose form holds an image or a video that waits stays open: the text of the form comes back with the thread, and the
  // image does not. The form gets the focus, and it says what waits
  const waitingFormIn = (thread: string) =>
    [
      replying?.thread === thread && replyForm.current,
      editing !== null && threadOf(comments, editing.cuid) === thread && editForm.current,
    ].find((form) => form && form.isWaiting()) || null;
  const collapse = (threads: string[]) => {
    const waiting = threads.map(waitingFormIn);
    changeCollapsed(new Set([...collapsed, ...threads.filter((_, index) => waiting[index] === null)]));
    waiting.find((form) => form !== null)?.focus();
  };
  const toggleThread = (cuid: string) => {
    if (collapsed.has(cuid)) {
      changeCollapsed(new Set([...collapsed].filter((thread) => thread !== cuid)));
    } else {
      collapse([cuid]);
    }
  };

  // The comment that the address names. While a later page of comments holds it, the place of the next page has its anchor.
  // Inertia moves a new page to the element that the "#" names, or to the top of the page when there is none, and it can do
  // that after this page moved to the comment. With an element for the "#" at each moment, it never goes to the top
  const [linked, setLinked] = useState(commentInAddress);
  // The comment that the address names and that is not in the comments any more
  const [gone, setGone] = useState<string | null>(null);
  const awaited = linked !== null && threadOf(comments, linked) === null ? linked : null;

  // The latest values for the hashchange listener, which is registered once
  const latest = useRef({ ranges, comments, collapsed, changeCollapsed, counted, replying, editing, lostThreads });
  useEffect(() => {
    latest.current = { ranges, comments, collapsed, changeCollapsed, counted, replying, editing, lostThreads };
  });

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
   * Opens the comment of the URL: the server gives the page that holds it (ADR 0073), then its thread opens
   */
  const openTarget = async (target: string) => {
    if (threadOf(latest.current.comments, target) !== null) {
      openThreadOf(target);
      showComment(target);
      return;
    }
    const stopWatch = watchPerson();
    const result = await knowiiApiClient.communities.comments.pageOf(subject, target);
    const personMoved = stopWatch();
    // Another comment has the address now: its own request shows it
    if (!mounted.current || commentInAddress() !== target) {
      return;
    }
    if (result.ok) {
      showRanges(joinRanges([...latest.current.ranges, rangeOf(result.data)]), result.data.pagination.totalCount);
      notifications?.seeLines(result.data.unseenNotifications);
    } else if (threadOf(latest.current.comments, target) === null) {
      if (result.status !== HttpStatus.NOT_FOUND) {
        showToast({ severity: 'error', summary: result.message });
        return;
      }
      setLinked(null);
      setGone(target);
      if (!personMoved) {
        focusAfterRender(() => {
          document.getElementById(COMMENTS_TITLE_ID)?.scrollIntoView({ block: 'center' });
          return null;
        });
      }
      return;
    }
    openThreadOf(target);
    if (!personMoved) {
      // The loaded page is in the document after the next render
      focusAfterRender(() => {
        showComment(target);
        return null;
      });
    }
  };
  const openTargetRef = useRef(openTarget);

  /**
   * Opens the reply and the edit of these comments that have words which are not sent. Never in the place of an open form
   */
  const bringBack = (some: Comment[]) => {
    const reply = keptReply(some, latest.current.comments);
    const edit = keptEdit(some);
    setReplying((open) => open ?? reply);
    setEditing((open) => open ?? edit);
  };
  const bringBackRef = useRef(bringBack);
  useEffect(() => {
    bringBackRef.current = bringBack;
  });
  // A reply or an edit that was on its way when the person left can be refused once the page is open again: its form comes back
  useEffect(() => {
    const stops = allComments(comments).flatMap((comment) =>
      [texts.reply(comment.cuid), texts.edit(comment.cuid)].map((text) => text?.subscribe(() => bringBackRef.current([comment]))),
    );
    return () => stops.forEach((stop) => stop?.());
  }, [comments, texts]);
  /**
   * The words of the comments that are gone come in the field of a new comment. Only when the page opens, or gets one more part or the
   * comments of now: never at a live update, while the member writes in that field
   */
  const moveWordsOfGone = () => {
    const { comments: loaded, ranges: parts, replying: reply, editing: edit } = latest.current;
    // The words of an open field are in that field only
    const open = [reply && texts.reply(reply.target.cuid), edit && texts.edit(edit.cuid)];
    const words = canComment ? wordsOfGone(loaded, isOfNow.current && !hasHole(parts)).filter((text) => !open.includes(text)) : [];
    if (words.length > 0) {
      texts.moveToField(words);
    }
    return words.length > 0;
  };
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
      flushSync(() => {
        setLinked(target);
        setGone(null);
      });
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
    await copyToClipboard(url);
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
   * Loads again the comments that the page shows (ADR 0073), also the ones that came while this ran (the page of a link).
   * After a hole, a new or a deleted comment before them moves their positions: the range grows by that number, so that no
   * comment goes from the screen
   */
  const loadShownAgain = async () => {
    const known = latest.current.counted.total;
    let total = known;
    let loaded: LoadedRange[] = [];
    const lines: UnseenLine[] = [];
    const missing = () =>
      firstMissing(
        latest.current.ranges.map(({ from, to }) =>
          from === 0 ? { from, to } : { from: Math.max(0, from - Math.max(0, known - total)), to: to + Math.max(0, total - known) },
        ),
        loaded,
      );
    for (let next = missing(); next !== null; next = missing()) {
      const result = await knowiiApiClient.communities.comments.list(subject, next.from, Math.min(COMMENTS_PER_PAGE, next.to - next.from));
      if (!result.ok || !mounted.current) {
        return;
      }
      loaded = joinRanges([...loaded, rangeOf(result.data)]);
      total = result.data.pagination.totalCount;
      lines.push(...result.data.unseenNotifications);
    }
    isOfNow.current = true;
    showRanges(loaded, total);
    notifications?.seeLines(lines);
  };
  // One at a time, so that an older answer never comes last. An event that comes during it gives one more
  const reloading = useRef<Promise<void> | null>(null);
  const reloadAgain = useRef(false);
  const reloadAll = async () => {
    while (reloadAgain.current && mounted.current) {
      reloadAgain.current = false;
      await loadShownAgain();
    }
  };
  // Ends when the comments of now are there, also when a reload runs already
  const reload = () => {
    reloadAgain.current = true;
    reloading.current ??= reloadAll().finally(() => {
      reloading.current = null;
    });
    return reloading.current;
  };
  // After a lost connection: the comments of that time did not come
  const reloadAfterDrop = useSpacedRun((done) => void reload().finally(done), SHELL_RELOAD_GAP_MS);
  useSocketHeardAgain(channel, reloadAfterDrop, !isVisitor);
  const reloadRef = useRef(reload);
  useEffect(() => {
    reloadRef.current = reload;
  });
  /**
   * The comments of now say where the words belong that no field shows: their form opens again, or they come in the field of a new
   * comment
   */
  const bringWordsBack = async () => {
    await reload();
    if (!mounted.current) {
      return;
    }
    bringBack(allComments(latest.current.comments));
    if (moveWordsOfGone()) {
      setHasMovedWords(true);
    }
  };
  const openWords = () => {
    // The ones that a page saw go are known, also while the comments of now load
    moveWordsOfGone();
    if (isOfNow.current) {
      return;
    }
    // "Back": a comment that went meanwhile is on the page of that time
    void (wordsOfGone(latest.current.comments, true).length > 0 ? bringWordsBack() : reload());
  };
  const openWordsRef = useRef(openWords);
  const bringWordsBackRef = useRef(bringWordsBack);
  useEffect(() => {
    bringWordsBackRef.current = bringWordsBack;
  });
  useEffect(() => openWordsRef.current(), []);
  // A comment or an edit was on its way when the person left, and the page is open again. No live update says it: the tab made the change
  useEffect(() => texts.onAnsweredAway(() => void bringWordsBackRef.current()), [texts]);
  const hasLaterPage = hasHole(ranges);
  const registerCommentPages = notifications?.registerCommentPages;
  useEffect(() => {
    if (!hasLaterPage || registerCommentPages === undefined) {
      return;
    }
    registerCommentPages(() => void reloadRef.current());
    return () => registerCommentPages(null);
  }, [hasLaterPage, registerCommentPages]);

  /**
   * The next page after a loaded range: at the end of the comments, or in a hole between two ranges
   */
  const loadMore = async (offset: number) => {
    if (loadingMore !== null) {
      return;
    }
    setLoadingMore(offset);
    const stopWatch = watchPerson();
    const result = await knowiiApiClient.communities.comments.list(subject, offset);
    const personMoved = stopWatch();
    if (!mounted.current) {
      return;
    }
    setLoadingMore(null);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    const before = new Set(allComments(latest.current.comments).map((comment) => comment.cuid));
    showRanges(joinRanges([...latest.current.ranges, rangeOf(result.data)]), result.data.pagination.totalCount);
    notifications?.seeLines(result.data.unseenNotifications);
    // The focus goes to the first new thread, or to the first new reply when the page has no new thread
    const isNew = (comment: Comment) => !before.has(comment.cuid);
    const first = result.data.items.find(isNew) ?? allComments(result.data.items).find(isNew);
    bringBack(allComments(result.data.items).filter(isNew));
    if (moveWordsOfGone()) {
      setHasMovedWords(true);
    }
    if (first && !personMoved) {
      focusAfterRender(() => commentElement(first.cuid) ?? commentOrThread(first.parent_cuid ?? ''));
    }
  };

  /**
   * Why a comment was not saved, for its field: the text stays there, and nothing else says it (#1595)
   */
  const notSaved = (result: Extract<ApiResult<Comment>, { ok: false }>): string => result.errors['body']?.[0] ?? result.message;

  /**
   * A save ends its own form only: the person can be in the reply or the edit of another comment by now
   */
  const endReply = (target: Comment): boolean => {
    const isOpen = latest.current.replying?.target.cuid === target.cuid;
    if (isOpen) {
      setReplying(null);
    }
    return isOpen;
  };
  const endEdit = (target: Comment): boolean => {
    const isOpen = latest.current.editing?.cuid === target.cuid;
    if (isOpen) {
      setEditing(null);
    }
    return isOpen;
  };

  /**
   * `ends` closes the form of the words, when it is not the field of a new comment, and says whether it was still open
   */
  const create = async (body: string, parentCuid: string | null, typed: TypedText | null, ends?: () => boolean): Promise<string | null> => {
    // Empty during the request: the same words again are then a change, which a screen reader says
    setPostedText('');
    const result = await knowiiApiClient.communities.comments.create(
      subject,
      { body, parent_cuid: parentCuid },
      typed?.key ?? { value: '' },
    );
    if (!result.ok) {
      if (!mounted.current) {
        texts.answeredAway();
      } else if (result.errors['parent_cuid'] || (ends && parentCuid === null)) {
        // The comment is gone, also when no live update said so. Its words need a place when another form is open by now
        void bringWordsBack();
      } else if (result.savedCuid !== undefined) {
        // The first words are saved: the person sees them beside the ones that stay in the field (#1981). Before the reason: a comment
        // that comes above the form would push it out of the window
        await reload();
        if (!mounted.current) {
          // The person left while the comments loaded
          texts.answeredAway();
        }
      }
      return notSaved(result);
    }
    const created = result.data;
    if (!mounted.current) {
      texts.answeredAway();
    }
    props.onCommented?.();
    // The comments of now: a live update may have changed them during the request
    const { ranges: loaded } = latest.current;
    const home =
      created.parent_cuid === null
        ? loaded.length - 1
        : loaded.findLastIndex((range) => range.threads.some((thread) => thread.cuid === created.parent_cuid));
    changeComments((threads, index) => (index === home ? withCreated(threads, created) : threads));
    if (ends) {
      // The form goes away: the focus goes to the new comment (#1624). The top-level form stays and keeps it (#1618).
      if (ends()) {
        focusAfterRender(() => commentElement(created.cuid));
      }
    } else {
      setHasMovedWords(false);
      setPostedText('Comment posted');
    }
    return null;
  };

  const openReply = (comment: Comment, topLevel: Comment) => {
    // One reply at a time. A form with a text of the person stays, with the person that it answers: no "Reply" loses a text.
    // The form of this comment can be open already
    const form = replyForm.current;
    if (form && (form.isChanged() || replying?.target.cuid === comment.cuid)) {
      form.focus();
      return;
    }
    const next = { thread: topLevel.cuid, target: comment };
    texts.startReply(comment.cuid, replyStart(next));
    setReplying(next);
  };

  const cancelReply = (target: Comment) => {
    texts.endReply(target.cuid, texts.reply(target.cuid));
    setReplying(null);
    focusAfterRender(() => replyButton(target.cuid) ?? document.getElementById(COMMENTS_TITLE_ID));
  };

  /**
   * The start of a reply: the name of the person when the reply answers a reply, so that a flat thread says who answers whom
   * (#1584). The answer to the first comment of a thread, or to an own reply, needs no name. A person who left has none: the
   * name of a person who is not a member mentions nobody
   */
  const replyStart = ({ thread, target }: { thread: string; target: Comment }) =>
    target.cuid === thread || !target.author || target.author.can_open === false || target.author.cuid === currentUserCuid
      ? ''
      : `@${target.author.username} `;

  const repliedTo = (target: Comment) => (target.deleted_at !== null ? 'a deleted comment' : (target.author?.name ?? 'a deleted member'));

  const startEdit = (comment: Comment) => {
    // The text of the edit that is open comes back, an image that waits in it does not. After the menu gave the focus back
    if (editForm.current?.isWaiting() && editing?.cuid !== comment.cuid) {
      focusAfterRender(() => {
        editForm.current?.focus();
        return null;
      });
      return;
    }
    texts.startEdit(comment.cuid, comment.body ?? '');
    setEditing({ cuid: comment.cuid });
  };

  const save = async (target: Comment, body: string): Promise<string | null> => {
    const result = await knowiiApiClient.communities.comments.update(subject, target.cuid, { body });
    if (!result.ok) {
      if (!mounted.current) {
        texts.answeredAway();
      } else if (result.status === HttpStatus.NOT_FOUND) {
        void bringWordsBack();
        // Not the words of the server: they ask to load the page again, which would lose the text
        return `Not saved. ${GONE_WORDS.edited}`;
      }
      return notSaved(result);
    }
    if (!mounted.current) {
      texts.answeredAway();
    }
    const replace = (comment: Comment): Comment =>
      comment.cuid === target.cuid
        ? { ...comment, body: result.data.body, body_html: result.data.body_html, edited_at: result.data.edited_at }
        : { ...comment, replies: comment.replies?.map(replace) };
    changeComments((threads) => threads.map(replace));
    if (endEdit(target)) {
      // The edit form goes away: the focus goes to the edited comment (#1624)
      focusAfterRender(() => commentElement(target.cuid));
    }
    return null;
  };

  const cancelEdit = (target: Comment) => {
    texts.endEdit(target.cuid, texts.edit(target.cuid));
    setEditing(null);
    // "Edit" is in the menu of the comment
    focusAfterRender(() => contentMenuButton(commentElement(target.cuid)) ?? document.getElementById(COMMENTS_TITLE_ID));
  };

  /**
   * An own reaction does not come back as a live update
   */
  const showReactions = (target: Comment, reactions: ReactionSummary) => {
    const change = (comment: Comment): Comment =>
      comment.cuid === target.cuid ? { ...comment, reactions } : { ...comment, replies: comment.replies?.map(change) };
    changeComments((threads) => threads.map(change));
  };

  const askDeletion = (comment: Comment) => {
    askedBeside.current = comments;
    setDeleteReplies(false);
    setDeletionTarget(comment);
    setPendingDeletion(comment);
  };

  // A marker goes only with its replies: only a moderator sees its "Delete" (#1565)
  const deletesReplies = (target: Comment) => target.deleted_at !== null || (canModerate && deleteReplies);

  // Another person deleted the comment of the question at the same moment: there is nothing to ask any more
  const deletedElsewhere = pendingDeletion !== null && !deleting && isGone(pendingDeletion, comments);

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
    if (!result.ok) {
      const errors = removalErrorsOf(result.errors);
      if (!errors) {
        // The comment can be gone already: then the question closes (deletedElsewhere)
        await reload();
      }
      setDeleting(false);
      if (errors) {
        return errors;
      }
      if (!isGone(target, latest.current.comments)) {
        showToast({ severity: 'error', summary: result.message });
      }
      return;
    }
    setDeleting(false);
    // The comments of now: a live update may have changed them during the request
    const before = latest.current.comments;
    const marker = commentBecomesMarker(target, currentUserCuid, withReplies);
    changeComments((threads) => commentsAfterDeletion(threads, target, currentUserCuid, withReplies));
    // The dialog gives the focus back once it is closed: the "Delete" button is gone, the marker or a neighbour gets it
    focusAfterClose.current = focusAfterDeletion(before, target, marker);
    setPendingDeletion(null);
    showToast({ severity: 'success', summary: 'Comment deleted' });
  };

  const afterDeletionDialog = () => {
    if (deletedElsewhere) {
      const marker = allComments(comments).some((comment) => comment.cuid === pendingDeletion.cuid);
      focusAfterClose.current = focusAfterDeletion(askedBeside.current, pendingDeletion, marker);
      setPendingDeletion(null);
      showToast({ severity: 'info', summary: 'This comment was deleted already' });
    }
    const find = focusAfterClose.current;
    focusAfterClose.current = null;
    setDeletionTarget(null);
    setDeleteReplies(false);
    if (find) {
      // After the unmount of the dialog: Headless UI then gives the focus to the last element it knew, in a microtask
      window.setTimeout(() => focusAfterRender(find), 0);
    }
  };

  // The comments, and the place of the ones that are gone while the member writes about them
  const listed = withGoneComments(comments, lostThreads, { thread: replying?.thread ?? null, edited: editing?.cuid ?? null });
  const loadedCuids = new Set(allComments(comments).map((comment) => comment.cuid));
  // What the member can do with the words of a reply or an edit whose place is gone. As a new comment, the readers of the comments read
  // them; words that can only be copied have no reader
  const lostPlace = (what: string) => ({
    readers: canComment ? props.readers : null,
    goneNote: `${what} ${canComment ? GONE_WORDS.sendOrCopy : GONE_WORDS.copyOnly}`,
    canCopy: true,
    copyOnly: !canComment,
    submitLabel: GONE_WORDS.send,
  });

  const renderComment = (comment: Comment, topLevel: Comment) => {
    const isGoneNow = !loadedCuids.has(comment.cuid);
    const isDeleted = isGoneNow || comment.deleted_at !== null;
    const isAuthor = currentUserCuid !== null && comment.author?.cuid === currentUserCuid;
    return (
      <CommentItem
        id={commentAnchor(comment.cuid)}
        comment={comment}
        isGone={isGoneNow}
        community={community}
        subject={subject}
        isAuthor={isAuthor}
        canComment={canComment}
        // A marker goes only with its replies: a moderator only. The rank decides for the others (#1394)
        canDelete={comment.deleted_at !== null ? canModerate : (comment.can_delete ?? isAuthor)}
        hasToggle={comment === topLevel && (comment.replies?.length ?? 0) > 0}
        editForm={
          editing?.cuid === comment.cuid && (
            <CommentForm
              ref={editForm}
              communityCuid={subject.communityCuid}
              label="Edit your comment"
              submitLabel="Save"
              initialBody={comment.body ?? ''}
              readers={readersOfAnswer}
              text={texts.edit(comment.cuid) ?? undefined}
              autoFocus={!editing.isBack}
              onSubmit={(values) =>
                isDeleted ? create(values.body, null, texts.edit(comment.cuid), () => endEdit(comment)) : save(comment, values.body)
              }
              onCancel={() => cancelEdit(comment)}
              onDraft={(has) => sayDraft(comment.cuid, has)}
              {...(isDeleted && lostPlace(GONE_WORDS.edited))}
            />
          )
        }
        onReply={() => openReply(comment, topLevel)}
        onCopyLink={() => void copyLink(comment)}
        onEdit={() => startEdit(comment)}
        onDelete={() => askDeletion(comment)}
        onReacted={(reactions) => showReactions(comment, reactions)}
      />
    );
  };

  const total = totalOf(comments, counted);
  // Only a comment with replies closes
  const threads = comments.filter((comment) => (comment.replies?.length ?? 0) > 0);
  // Where the comments of a hole come: after the last thread before it
  const holes = new Map<string, number>();
  ranges.slice(0, -1).forEach((range, index) => {
    const before = commentsOf(ranges.slice(0, index + 1)).at(-1);
    if (before && !holes.has(before.cuid)) {
      holes.set(before.cuid, range.to);
    }
  });
  const lastOffset = ranges.at(-1)?.to ?? Infinity;
  // The end of the first range has the anchor of a comment that is not loaded yet
  const anchorAt = (offset: number) => (awaited !== null && offset === ranges[0]?.to ? commentAnchor(awaited) : undefined);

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
        {threads.length > 0 && (
          <div className="flex flex-wrap gap-1">
            <Button
              size="sm"
              variant="ghost"
              className="max-md:h-11"
              disabled={collapsed.size === 0}
              onClick={() => changeCollapsed(new Set())}
            >
              Expand all
            </Button>
            <Button
              size="sm"
              variant="ghost"
              className="max-md:h-11"
              disabled={threads.every((comment) => collapsed.has(comment.cuid))}
              onClick={() => collapse(threads.map((comment) => comment.cuid))}
            >
              Collapse all
            </Button>
          </div>
        )}
      </div>

      {/* A link to a comment that is not there any more: the "#" of the address has its element here, and the words are said */}
      {(linked !== null || gone !== null) && (
        <p role="status" id={gone !== null ? commentAnchor(gone) : undefined} className="scroll-mt-24 text-sm text-muted empty:sr-only">
          {gone !== null && 'This comment is no longer here.'}
        </p>
      )}

      {listed.length === 0 && !(closed && props.closedNote) && (
        <EmptyState size="inline" title="No comments yet" description={canComment && (props.emptyText ?? 'Write the first one.')} />
      )}

      <ol className="flex flex-col gap-3 md:gap-4">
        {listed.map((comment) => {
          const isThreadGone = !loadedCuids.has(comment.cuid);
          const authorName = comment.deleted_at !== null ? 'a deleted comment' : (comment.author?.name ?? 'a deleted member');
          const replyCount = comment.replies?.length ?? 0;
          const repliesText = replyCount === 0 ? 'no replies' : replyCount === 1 ? '1 reply' : `${replyCount} replies`;
          // A field with words is never out of view because its thread is gone
          const isCollapsed = collapsed.has(comment.cuid) && !isThreadGone;
          const threadId = `thread-${comment.cuid}`;
          const hole = holes.get(comment.cuid);
          return (
            <Fragment key={comment.cuid}>
              <li className="relative">
                {/* At the end of the header, before the menu. The same button in an open and in a closed thread, so that it keeps
                    the focus */}
                {(replyCount > 0 || isCollapsed) && (
                  <Button
                    size="sm"
                    variant="ghost"
                    iconOnly
                    className="absolute end-8 top-1 z-10 text-muted max-md:end-9 max-md:size-11"
                    aria-expanded={!isCollapsed}
                    aria-controls={threadId}
                    aria-label={`${isCollapsed ? 'Expand' : 'Collapse'} the thread of ${authorName}`}
                    onClick={() => toggleThread(comment.cuid)}
                  >
                    {isCollapsed ? <FaChevronRight aria-hidden="true" /> : <FaChevronDown aria-hidden="true" />}
                  </Button>
                )}
                {isCollapsed ? (
                  <div id={threadId} className="flex min-h-13 items-center py-1 pe-20 large-text:pe-0 large-text:pt-12 md:min-h-10">
                    {comment.deleted_at !== null ? (
                      <p className={cn('text-sm text-muted italic', UNDER_NAME)}>Deleted comment · {repliesText}</p>
                    ) : (
                      <MemberIdentity author={comment.author} communitySlug={community.slug}>
                        <RelativeTime date={comment.created_at} />
                        {repliesText}
                      </MemberIdentity>
                    )}
                  </div>
                ) : (
                  <div id={threadId} className="flex min-w-0 flex-col gap-1">
                    {renderComment(comment, comment)}
                    {(replyCount > 0 || replying?.thread === comment.cuid) && (
                      <div className="relative">
                        {/* The thread line collapses the thread on click, like Reddit. The button above does it for the keyboard. */}
                        <button
                          type="button"
                          tabIndex={-1}
                          aria-hidden="true"
                          className="group absolute start-0 top-0 bottom-0 w-4 cursor-pointer md:start-2"
                          onClick={() => toggleThread(comment.cuid)}
                        >
                          <span className="absolute start-0 top-0 bottom-0 w-0.5 bg-border group-hover:bg-overlay/60 md:start-1.5" />
                        </button>
                        <ol
                          className={cn('flex flex-col gap-1 ps-4', UNDER_NAME)}
                          aria-label={
                            comment.deleted_at !== null ? 'Replies to the deleted comment' : `Replies to the comment by ${authorName}`
                          }
                        >
                          {comment.replies?.map((reply) => (
                            <li key={reply.cuid}>{renderComment(reply, comment)}</li>
                          ))}
                          {replying?.thread === comment.cuid && (
                            <li className="py-2">
                              <CommentForm
                                key={replying.target.cuid}
                                ref={replyForm}
                                communityCuid={subject.communityCuid}
                                label={`Reply to ${repliedTo(replying.target)}`}
                                shownLabel={sentence`Reply to ${repliedTo(replying.target)}`}
                                submitLabel="Reply"
                                initialBody={replyStart(replying)}
                                startsWithName={replyStart(replying) !== ''}
                                readers={readersOfAnswer}
                                text={texts.reply(replying.target.cuid) ?? undefined}
                                autoFocus={!replying.isBack}
                                onSubmit={(values) =>
                                  create(values.body, isThreadGone ? null : replying.thread, texts.reply(replying.target.cuid), () =>
                                    endReply(replying.target),
                                  )
                                }
                                onCancel={() => cancelReply(replying.target)}
                                onDraft={(has) => sayDraft('reply', has)}
                                {...(isThreadGone
                                  ? lostPlace(GONE_WORDS.answered)
                                  : !loadedCuids.has(replying.target.cuid) && {
                                      goneNote: `${GONE_WORDS.answered} ${GONE_WORDS.stillInThread}`,
                                    })}
                              />
                            </li>
                          )}
                        </ol>
                      </div>
                    )}
                  </div>
                )}
              </li>
              {hole !== undefined && (
                <li id={anchorAt(hole)} className="flex scroll-mt-24 flex-col">
                  <LoadMoreButton onClick={() => void loadMore(hole)} loading={loadingMore === hole}>
                    Load the comments in between
                  </LoadMoreButton>
                </li>
              )}
            </Fragment>
          );
        })}
      </ol>

      {lastOffset !== Infinity && (
        <div id={anchorAt(lastOffset)} className="flex scroll-mt-24 flex-col">
          <LoadMoreButton onClick={() => void loadMore(lastOffset)} loading={loadingMore === lastOffset}>
            Load more comments
          </LoadMoreButton>
        </div>
      )}

      {closed && props.closedNote}
      {canComment || (closed && hasDraft) ? (
        <div ref={composer}>
          {hasMovedWords && (
            <p role="status" className="mb-2 rounded-lg border border-border bg-well px-3 py-2 text-sm">
              {GONE_WORDS.moved}
            </p>
          )}
          <CommentForm
            communityCuid={subject.communityCuid}
            label="Write a comment"
            submitLabel="Comment"
            readers={props.readers}
            text={texts.field(null)}
            onSubmit={(values) => create(values.body, null, texts.field(null))}
            onDraft={onDraft}
          />
          {/* In the page before its words, else a screen reader does not say them */}
          <p role="status" className="sr-only">
            {postedText}
          </p>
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
        open={pendingDeletion !== null && !deletedElsewhere}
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
