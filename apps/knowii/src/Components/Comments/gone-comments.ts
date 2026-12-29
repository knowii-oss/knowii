import type { Comment } from '@knowii/common';
import { allComments } from './delete-rules';

/**
 * The comments that a member writes about: the thread that gets their reply, and the comment that they edit
 */
export interface WrittenAbout {
  thread: string | null;
  edited: string | null;
}

/**
 * A thread as it was when a comment went that a member writes about, with the cuids of the threads before it
 */
export interface GoneThread {
  thread: Comment;
  before: string[];
}

const asMarker = (comment: Comment): Comment => ({
  ...comment,
  body: '',
  body_html: '',
  author: null,
  edited_at: null,
  reactions: [],
  deleted_at: comment.deleted_at ?? new Date(),
});

const isAbout = (thread: Comment, { thread: answered, edited }: WrittenAbout) =>
  thread.cuid === answered || (edited !== null && allComments([thread]).some((comment) => comment.cuid === edited));

/**
 * After the last of the comments that were before it
 */
function inItsPlace(comments: Comment[], comment: Comment, before: readonly string[]): Comment[] {
  const place = comments.findLastIndex((other) => before.includes(other.cuid)) + 1;
  return [...comments.slice(0, place), comment, ...comments.slice(place)];
}

/**
 * The comments of the page, with the ones that are gone while a member writes about them: each one is a marker in its place, so that
 * the field of the member stays, with its words and its focus
 */
export function withGoneComments(comments: Comment[], gone: readonly GoneThread[], about: WrittenAbout): Comment[] {
  return gone.reduce((shown, { thread, before }) => {
    if (!isAbout(thread, about)) {
      return shown;
    }
    const replies = thread.replies ?? [];
    const index = replies.findIndex((reply) => reply.cuid === about.edited);
    const edited = replies[index];
    const now = shown.find((comment) => comment.cuid === thread.cuid);
    if (now === undefined) {
      return inItsPlace(shown, { ...asMarker(thread), replies: edited ? [asMarker(edited)] : [] }, before);
    }
    const isThere = now.replies?.some((reply) => reply.cuid === about.edited);
    if (edited === undefined || isThere) {
      return shown;
    }
    const earlier = replies.slice(0, index).map((reply) => reply.cuid);
    return shown.map((comment) =>
      comment === now ? { ...now, replies: inItsPlace(now.replies ?? [], asMarker(edited), earlier) } : comment,
    );
  }, comments);
}

/**
 * The threads of the page that lost a comment that a member writes about
 */
export function goneThreads(before: Comment[], now: Comment[], about: WrittenAbout): GoneThread[] {
  const there = new Set(allComments(now).map((comment) => comment.cuid));
  return before.flatMap((thread, index) => {
    const isGone =
      (thread.cuid === about.thread && !there.has(thread.cuid)) ||
      (about.edited !== null && isAbout(thread, { thread: null, edited: about.edited }) && !there.has(about.edited));
    return isGone ? [{ thread, before: before.slice(0, index).map((comment) => comment.cuid) }] : [];
  });
}
