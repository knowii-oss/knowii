import type { ChatMessage, ReactionSummary } from '@knowii/common';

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
  /**
   * Whether the server has newer ones: only where a person reads on from the start (`listOn`)
   */
  hasNewer?: boolean;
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

// A session can have thousands of messages, and a page that holds them all has no time left for the next one
const LIMITS = { showsAtMost: 150, keeps: 100 };

/**
 * How many of the oldest messages leave a long feed whose reader is at the end (#1935): "Load older messages" brings them again. None
 * when one of them is in use
 */
export function leavingCount(messages: ChatMessage[], isInUse: (cuid: string) => boolean, { showsAtMost, keeps } = LIMITS): number {
  const count = messages.length > showsAtMost ? messages.length - keeps : 0;
  return messages.slice(0, count).some((message) => isInUse(message.cuid)) ? 0 : count;
}

/**
 * What a page received since a request started. The answer of that request can be older: these messages win over it, and an
 * own reaction, whose live update does not come back to the page, stays
 */
export class ReceivedMessages {
  private readonly messages = new Map<string, ChatMessage>();
  private readonly reactions = new Map<string, ReactionSummary>();

  clear(): void {
    this.messages.clear();
    this.reactions.clear();
  }

  add(message: ChatMessage): void {
    this.messages.set(message.cuid, message);
  }

  react(cuid: string, reactions: ReactionSummary): void {
    const message = this.messages.get(cuid);
    if (message) {
      this.messages.set(cuid, { ...message, reactions });
    } else {
      this.reactions.set(cuid, reactions);
    }
  }

  all(): ChatMessage[] {
    return [...this.messages.values()];
  }

  /**
   * The message of the answer, as it is now
   */
  newest(message: ChatMessage): ChatMessage {
    const reactions = this.reactions.get(message.cuid);
    return this.messages.get(message.cuid) ?? (reactions ? { ...message, reactions } : message);
  }
}

export const withReactions = (list: ChatMessage[], cuid: string, reactions: ReactionSummary): ChatMessage[] =>
  list.map((item) => (item.cuid === cuid ? { ...item, reactions } : item));

const cuidsUpTo = (list: ChatMessage[], cuid: string | null): string[] =>
  list.slice(0, list.findIndex((message) => message.cuid === cuid) + 1).map((message) => message.cuid);

/**
 * What a read of the newest messages has to reach, noted when it starts
 */
export interface ReadTarget {
  /**
   * The oldest message of the room, null for an empty room
   */
  oldest: string | null;
  /**
   * The newest message of the room with no missed message under it, null when no message is sure. A message that came later
   * (a live one before the read, an own one) can stand over missed messages
   */
  joint: string | null;
}

/**
 * The newest messages of the server, read again after a lost connection (#1849): without a gap, oldest first
 */
export interface NewestMessages extends Feed {
  target: ReadTarget;
}

export interface CaughtUp {
  feed: Feed;
  /**
   * The messages that the room did not show
   */
  missed: ChatMessage[];
  /**
   * More messages were missed than one read holds: the messages of before left the feed, because a gap would be over them
   */
  isCut: boolean;
  /**
   * More messages were missed than these
   */
  missedMore: boolean;
}

/**
 * The feed after a read of the newest messages: they replace the part of the feed that they cover, so edits, deletions and
 * reactions are those of the server, and no gap stays. What came during the read (`received`) is newer than its answer.
 *
 * A read has a limit. In a longer feed, the messages that are older than the read stay as they were: a reader keeps their
 * place, and an edit of the time without a connection does not show there before the page loads again. They leave the feed
 * only when the read did not come down to `joint` or to a message under it: there can be a gap between them and the read.
 */
export function catchUp(shown: Feed, newest: NewestMessages, received: ReceivedMessages): CaughtUp {
  const known = new Set(shown.messages.map((message) => message.cuid));
  // The part of the feed without a gap. Each of its messages proves that nothing is missing under it
  const sure = new Set(cuidsUpTo(shown.messages, newest.target.joint));
  const joins = newest.messages.some((message) => sure.has(message.cuid));
  // The start of the chat is there: nothing is older
  const isWhole = !newest.hasMore;
  const readStart = newest.messages[0];
  const firstKnown = newest.messages.findIndex((message) => known.has(message.cuid));
  const older =
    joins && !isWhole && readStart
      ? shown.messages
          .slice(
            0,
            shown.messages.findIndex((message) => message.cuid === newest.messages[firstKnown]?.cuid),
          )
          .filter((message) => new Date(message.created_at) <= new Date(readStart.created_at))
      : [];
  // The read can go back beyond the feed: "Load older messages" brings that part
  const start = joins && older.length === 0 ? firstKnown : 0;
  const read = newest.messages.slice(start);
  const feed = received.all().reduce(withLiveMessage, {
    messages: [...older, ...read.map((message) => received.newest(message))],
    hasMore: older.length > 0 ? shown.hasMore : start > 0 || newest.hasMore,
  });
  const oldest = shown.messages[0];
  return {
    feed,
    missed: read.filter((message) => !known.has(message.cuid)),
    isCut: !joins && !isWhole && oldest !== undefined && !newest.messages.some((message) => message.cuid === oldest.cuid),
    missedMore: !joins && !isWhole,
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
 * member, sent from another tab or device, and not the deleted ones. A reader who did not reach the bottom since the last read
 * with new messages (`reachedBottom`) did not read what the line counts: it stays, and counts on.
 */
export function newMessagesLine(
  line: NewMessagesLine | null,
  { feed, missed, missedMore }: CaughtUp,
  currentUserCuid: string | null,
  reachedBottom: boolean,
): NewMessagesLine | null {
  const counts = (message: ChatMessage) => !message.deleted_at && (message.author === null || message.author.cuid !== currentUserCuid);
  const news = missed.filter(counts);
  const first = news[0];
  const place = (cuid: string | undefined) => feed.messages.findIndex((message) => message.cuid === cuid);
  const lineAt = line === null ? -1 : place(line.cuid);
  if (first === undefined) {
    return lineAt === -1 ? null : line;
  }
  if (line !== null && lineAt !== -1 && !reachedBottom) {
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
