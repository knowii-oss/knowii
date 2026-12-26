import type { Comment, Pagination } from '@knowii/common';

/**
 * A run of comments that is loaded without a hole (ADR 0073): the positions `from` (included) to `to` (not included) in the
 * order of the server, the replies counted. `to` is Infinity when no comment comes after them.
 */
export interface LoadedRange {
  from: number;
  to: number;
  threads: Comment[];
}

/**
 * The comments with one more page: a thread that is already there gets the replies that it does not have yet (a page that
 * starts inside a thread has its top-level comment again), any other thread comes at the end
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

export const rangeOf = (page: { items: Comment[]; pagination: Pagination }): LoadedRange => ({
  from: page.pagination.offset,
  to: page.pagination.nextOffset ?? Infinity,
  threads: page.items,
});

/**
 * The ranges in the order of the page. Two ranges that touch become one: no hole between them any more
 */
export function joinRanges(ranges: LoadedRange[]): LoadedRange[] {
  const joined: LoadedRange[] = [];
  for (const range of [...ranges].sort((a, b) => a.from - b.from)) {
    const last = joined.at(-1);
    if (last && range.from <= last.to) {
      joined[joined.length - 1] = { from: last.from, to: Math.max(last.to, range.to), threads: withPage(last.threads, range.threads) };
    } else {
      joined.push(range);
    }
  }
  return joined;
}

/**
 * Every loaded comment, once: a thread that two ranges hold is one thread
 */
export const commentsOf = (ranges: LoadedRange[]): Comment[] =>
  ranges.reduce<Comment[]>((comments, range) => withPage(comments, range.threads), []);

/**
 * The first positions of `wanted` that `loaded` does not hold, or null when it holds them all
 */
export function firstMissing(wanted: Omit<LoadedRange, 'threads'>[], loaded: LoadedRange[]): { from: number; to: number } | null {
  for (const { from, to } of wanted) {
    const start = loaded.reduce((at, range) => (range.from <= at && at < range.to ? range.to : at), from);
    if (start < to) {
      return { from: start, to };
    }
  }
  return null;
}
