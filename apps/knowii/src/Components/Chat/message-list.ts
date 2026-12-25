import type { ChatMessage } from '@knowii/common';

const sortByTime = (messages: ChatMessage[]) =>
  [...messages].sort((a, b) => new Date(a.created_at).getTime() - new Date(b.created_at).getTime());

/**
 * The list with this message: in the place of the same message of before, if it was there, else in the order of time
 */
export const withMessage = (list: ChatMessage[], message: ChatMessage): ChatMessage[] =>
  list.some((item) => item.cuid === message.cuid)
    ? list.map((item) => (item.cuid === message.cuid ? message : item))
    : sortByTime([...list, message]);

export const withOlder = (older: ChatMessage[], shown: ChatMessage[]): ChatMessage[] =>
  sortByTime([...older.filter((item) => !shown.some((message) => message.cuid === item.cuid)), ...shown]);

/**
 * The messages that a room shows: a part of the chat without a gap, up to the newest message
 */
export interface Feed {
  messages: ChatMessage[];
  /**
   * Whether the server has older ones
   */
  hasMore: boolean;
}

/**
 * The feed with one message, new or changed. A message that is older than the feed comes with "Load older messages": here,
 * it would stand above a gap
 */
export function withLiveMessage(feed: Feed, message: ChatMessage): Feed {
  const oldest = feed.messages[0];
  const isBeforeFeed =
    feed.hasMore &&
    oldest !== undefined &&
    new Date(message.created_at) < new Date(oldest.created_at) &&
    !feed.messages.some((item) => item.cuid === message.cuid);
  return isBeforeFeed ? feed : { ...feed, messages: withMessage(feed.messages, message) };
}

/**
 * The newest messages of the server, read again after a lost connection (#1849): without a gap, oldest first
 */
export interface NewestMessages extends Feed {
  /**
   * The oldest message of the room when the read started, null for an empty room
   */
  oldestShown: string | null;
}

export interface CaughtUp {
  feed: Feed;
  /**
   * The messages that the room did not show
   */
  missed: ChatMessage[];
  /**
   * The read ended before the oldest message of the room: the older messages of the room left the feed
   */
  isCut: boolean;
  /**
   * The read did not come down to any message of the room: more messages can have been missed than these
   */
  missedMore: boolean;
}

/**
 * The feed after a read of the newest messages: they replace the part of the feed that they cover, so edits, deletions and
 * reactions are those of the server, and no gap stays. What came during the read (`received`) is newer than its answer.
 */
export function catchUp(shown: Feed, newest: NewestMessages, received: ChatMessage[]): CaughtUp {
  const start = newest.messages.findIndex((message) => message.cuid === newest.oldestShown);
  // The start of the chat is there, also when the oldest message of the room is not: nothing is older
  const isCut = newest.oldestShown !== null && start === -1 && newest.hasMore;
  // The older messages that the member loaded during the read
  const older = isCut
    ? []
    : shown.messages.slice(
        0,
        Math.max(
          0,
          shown.messages.findIndex((message) => message.cuid === newest.oldestShown),
        ),
      );
  const read = newest.messages.slice(Math.max(0, start));
  const known = new Set(shown.messages.map((message) => message.cuid));
  const feed = received.reduce(withLiveMessage, {
    messages: [...older, ...read],
    hasMore: start === -1 ? newest.hasMore : shown.hasMore,
  });
  return {
    feed,
    missed: read.filter((message) => !known.has(message.cuid)),
    isCut,
    missedMore: newest.oldestShown === null ? newest.hasMore : isCut && !read.some((message) => known.has(message.cuid)),
  };
}

/**
 * The line over the first message that the member missed
 */
export interface NewMessagesLine {
  cuid: string;
  count: number;
  /**
   * More messages came than the room knows
   */
  atLeast: boolean;
}

/**
 * The line of new messages after a read (#1849). It counts as the unread counts of the server do: not the messages of the
 * member, sent from another tab or device, and not the deleted ones. A reader who was not at the bottom since the last line
 * did not read what it counts: the line stays, and counts on.
 */
export function newMessagesLine(
  line: NewMessagesLine | null,
  { feed, missed, missedMore }: CaughtUp,
  currentUserCuid: string | null,
  wasAtBottom: boolean,
): NewMessagesLine | null {
  const counts = (message: ChatMessage) => !message.deleted_at && (message.author === null || message.author.cuid !== currentUserCuid);
  const news = missed.filter(counts);
  const first = news[0];
  const place = (cuid: string | undefined) => feed.messages.findIndex((message) => message.cuid === cuid);
  const lineAt = line === null ? -1 : place(line.cuid);
  if (first === undefined) {
    return lineAt === -1 ? null : line;
  }
  if (line !== null && lineAt !== -1 && !wasAtBottom) {
    const from = Math.min(lineAt, place(first.cuid));
    const unread = feed.messages.slice(from).filter(counts);
    return { cuid: feed.messages[from]?.cuid ?? first.cuid, count: unread.length, atLeast: line.atLeast };
  }
  return { cuid: first.cuid, count: news.length, atLeast: missedMore };
}

const words = (count: number, atLeast: boolean) => `${atLeast ? 'At least ' : ''}${count} new ${count === 1 ? 'message' : 'messages'}`;

export const newMessagesText = (line: NewMessagesLine): string => words(line.count, line.atLeast);

/**
 * One sentence for a screen reader after a read, empty when nothing is new
 */
export function caughtUpText({ missed, isCut, missedMore }: CaughtUp, currentUserCuid: string | null): string {
  const line = newMessagesLine(null, { feed: { messages: missed, hasMore: false }, missed, isCut, missedMore }, currentUserCuid, true);
  const news = line === null ? '' : `${words(line.count, line.atLeast)} came while you were not connected.`;
  return [news, isCut ? OLDER_NOT_SHOWN_TEXT : ''].filter((text) => text !== '').join(' ');
}

export const OLDER_NOT_SHOWN_TEXT = 'The older messages are not shown any more.';
