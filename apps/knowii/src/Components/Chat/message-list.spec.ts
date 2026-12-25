import { describe, expect, it } from 'vitest';
import type { ChatMessage } from '@knowii/common';
import type { CaughtUp, Feed, NewestMessages, NewMessagesLine } from './message-list';
import { catchUp, caughtUpText, newMessagesLine, newMessagesText, withLiveMessage, withMessage } from './message-list';

const at = (minute: number) => new Date(Date.UTC(2026, 0, 1, 8, minute));
const message = (minute: number, extra: Partial<ChatMessage> = {}): ChatMessage =>
  ({
    cuid: `m${minute}`,
    body: `Text ${minute}`,
    body_html: `<p>Text ${minute}</p>`,
    author: { cuid: 'ada', name: 'Ada', username: 'ada', avatar_url: null },
    parent_cuid: null,
    reply_count: 0,
    last_reply_at: null,
    edited_at: null,
    deleted_at: null,
    reactions: [],
    created_at: at(minute),
    ...extra,
  }) as ChatMessage;
const range = (from: number, to: number) => Array.from({ length: to - from + 1 }, (_, index) => message(from + index));
const cuids = (messages: ChatMessage[]) => messages.map((item) => item.cuid);
const mine = { cuid: 'me', name: 'Me', username: 'me', avatar_url: null };

const feed = (messages: ChatMessage[], hasMore = false): Feed => ({ messages, hasMore });
const newest = (messages: ChatMessage[], oldestShown: string | null, hasMore = false): NewestMessages => ({
  messages,
  oldestShown,
  hasMore,
});

describe('a message that changed', () => {
  it('keeps its place between messages of the same second', () => {
    const sameSecond = [message(1), message(2, { created_at: at(1) }), message(3, { created_at: at(1) })];

    expect(cuids(withMessage(sameSecond, message(1, { body: 'Changed' })))).toEqual(['m1', 'm2', 'm3']);
  });

  it('that is older than the feed does not go above a gap', () => {
    expect(cuids(withLiveMessage(feed([message(5)], true), message(1)).messages)).toEqual(['m5']);
    expect(cuids(withLiveMessage(feed([message(5)]), message(1)).messages)).toEqual(['m1', 'm5']);
  });
});

describe('the feed after a lost connection (#1849)', () => {
  it('takes the part that the read covers from the server, and keeps the start of the feed where it was', () => {
    const result = catchUp(
      feed(range(3, 5), true),
      newest([...range(1, 3), message(4, { body: 'Edited' }), ...range(5, 7)], 'm3', false),
      [],
    );

    expect(cuids(result.feed.messages)).toEqual(['m3', 'm4', 'm5', 'm6', 'm7']);
    expect(result.feed.messages[1]?.body).toBe('Edited');
    // m1 and m2 are older than the feed: "Load older messages" still brings them
    expect(result.feed.hasMore).toBe(true);
    expect(cuids(result.missed)).toEqual(['m6', 'm7']);
    expect(result).toMatchObject({ isCut: false, missedMore: false });
  });

  it('fills the hole under a message that came live before the read', () => {
    const result = catchUp(feed([message(1), message(9)]), newest(range(1, 9), 'm1'), []);

    expect(cuids(result.feed.messages)).toEqual(cuids(range(1, 9)));
    expect(cuids(result.missed)).toEqual(cuids(range(2, 8)));
  });

  it('keeps what came during the read: the answer of the server is older', () => {
    const live = [message(2, { body: 'Newer' }), message(4)];
    const result = catchUp(feed([message(1), ...live]), newest([message(1), message(2), message(3)], 'm1'), live);

    expect(cuids(result.feed.messages)).toEqual(['m1', 'm2', 'm3', 'm4']);
    expect(result.feed.messages[1]?.body).toBe('Newer');
    expect(cuids(result.missed)).toEqual(['m3']);
  });

  it('keeps the older messages that the member loaded during the read', () => {
    const result = catchUp(feed(range(1, 5), true), newest(range(3, 6), 'm3', true), []);

    expect(cuids(result.feed.messages)).toEqual(cuids(range(1, 6)));
    expect(cuids(result.missed)).toEqual(['m6']);
  });

  it('holds only the messages of the read when it did not come down to the feed: no gap', () => {
    const result = catchUp(feed(range(1, 5)), newest(range(20, 30), 'm1', true), []);

    expect(cuids(result.feed.messages)).toEqual(cuids(range(20, 30)));
    expect(result.feed.hasMore).toBe(true);
    expect(result).toMatchObject({ isCut: true, missedMore: true });
  });

  it('knows the number of missed messages when the read came down to a part of the feed', () => {
    const result = catchUp(feed(range(1, 25)), newest(range(20, 30), 'm1', true), []);

    expect(cuids(result.feed.messages)).toEqual(cuids(range(20, 30)));
    expect(cuids(result.missed)).toEqual(cuids(range(26, 30)));
    expect(result).toMatchObject({ isCut: true, missedMore: false });
  });

  it('goes on to the start of the chat when the oldest message of the feed is gone', () => {
    const result = catchUp(feed(range(2, 4), true), newest([message(1), ...range(3, 5)], 'm2', false), []);

    expect(cuids(result.feed.messages)).toEqual(['m1', 'm3', 'm4', 'm5']);
    expect(result.feed.hasMore).toBe(false);
    expect(result.isCut).toBe(false);
  });

  it('fills an empty room with the newest page', () => {
    const result = catchUp(feed([]), newest(range(1, 3), null, true), []);

    expect(cuids(result.feed.messages)).toEqual(['m1', 'm2', 'm3']);
    expect(result.feed.hasMore).toBe(true);
    expect(result).toMatchObject({ isCut: false, missedMore: true });
  });
});

describe('the line of new messages (#1849)', () => {
  const caught = (shown: ChatMessage[], missed: ChatMessage[], more: Partial<CaughtUp> = {}): CaughtUp => ({
    feed: feed([...shown, ...missed]),
    missed,
    isCut: false,
    missedMore: false,
    ...more,
  });
  const line = (cuid: string, count: number, atLeast = false): NewMessagesLine => ({ cuid, count, atLeast });

  it('counts the messages of the others, not an own message of another device and not a deleted one', () => {
    const missed = [message(2, { author: mine }), message(3), message(4, { deleted_at: at(5), author: null }), message(5)];

    expect(newMessagesLine(null, caught([message(1)], missed), 'me', true)).toEqual(line('m3', 2));
    expect(caughtUpText(caught([message(1)], missed), 'me')).toBe('2 new messages came while you were not connected.');
  });

  it('does not come for own messages, or for a change of a message that was there', () => {
    const own = caught([message(1)], [message(2, { author: mine })]);

    expect(newMessagesLine(null, own, 'me', true)).toBeNull();
    expect(caughtUpText(own, 'me')).toBe('');
    expect(newMessagesLine(line('m1', 1), caught([message(1)], []), 'me', true)).toEqual(line('m1', 1));
  });

  it('moves to the messages of the next time for a reader who was at the bottom', () => {
    expect(newMessagesLine(line('m2', 2), caught(range(1, 3), [message(4)]), 'me', true)).toEqual(line('m4', 1));
  });

  it('stays and counts on for a reader who was not at the bottom', () => {
    expect(newMessagesLine(line('m2', 2), caught(range(1, 3), range(4, 5)), 'me', false)).toEqual(line('m2', 4));
  });

  it('starts at the first new message when its own message left the feed', () => {
    expect(newMessagesLine(line('m1', 2), { ...caught([], range(8, 9)), missedMore: true }, 'me', false)).toEqual(line('m8', 2, true));
    expect(newMessagesLine(line('m1', 2), caught(range(8, 9), []), 'me', false)).toBeNull();
  });

  it('says how many came', () => {
    expect(newMessagesText(line('m1', 1))).toBe('1 new message');
    expect(newMessagesText(line('m1', 12))).toBe('12 new messages');
    expect(newMessagesText(line('m1', 500, true))).toBe('At least 500 new messages');
    expect(caughtUpText(caught([], range(1, 3), { isCut: true, missedMore: true }), 'me')).toBe(
      'At least 3 new messages came while you were not connected. The older messages are not shown any more.',
    );
  });
});
