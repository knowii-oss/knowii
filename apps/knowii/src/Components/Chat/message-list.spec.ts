import { describe, expect, it } from 'vitest';
import type { ChatMessage } from '@knowii/common';
import type { CaughtUp, Feed, NewestMessages, NewMessagesLine } from './message-list';
import {
  catchUp,
  caughtUpText,
  leavingCount,
  newMessagesLine,
  newMessagesText,
  ReceivedMessages,
  withLiveMessage,
  withMessage,
} from './message-list';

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
// A read that started when `joint` was the newest message with nothing missed under it
const newest = (messages: ChatMessage[], joint: string | null, hasMore = false): NewestMessages => ({
  messages,
  hasMore,
  target: { oldest: null, joint },
});
const received = (messages: ChatMessage[] = []) => {
  const all = new ReceivedMessages();
  messages.forEach((item) => all.add(item));
  return all;
};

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
      newest([...range(1, 3), message(4, { body: 'Edited' }), ...range(5, 7)], 'm5'),
      received(),
    );

    expect(cuids(result.feed.messages)).toEqual(['m3', 'm4', 'm5', 'm6', 'm7']);
    expect(result.feed.messages[1]?.body).toBe('Edited');
    // m1 and m2 are older than the feed: "Load older messages" still brings them
    expect(result.feed.hasMore).toBe(true);
    expect(cuids(result.missed)).toEqual(['m6', 'm7']);
    expect(result).toMatchObject({ isCut: false, missedMore: false });
  });

  it('has no older messages to load when the read starts with the oldest one of the chat', () => {
    expect(catchUp(feed(range(1, 5), true), newest(range(1, 6), 'm5'), received()).feed.hasMore).toBe(false);
  });

  it('fills the hole under a message that came live before the read', () => {
    const result = catchUp(feed([message(1), message(9)]), newest(range(1, 9), 'm1'), received());

    expect(cuids(result.feed.messages)).toEqual(cuids(range(1, 9)));
    expect(cuids(result.missed)).toEqual(cuids(range(2, 8)));
  });

  it('keeps what came during the read: the answer of the server is older', () => {
    const live = [message(2, { body: 'Newer' }), message(4)];
    const result = catchUp(feed([message(1), ...live]), newest([message(1), message(2), message(3)], 'm2'), received(live));

    expect(cuids(result.feed.messages)).toEqual(['m1', 'm2', 'm3', 'm4']);
    expect(result.feed.messages[1]?.body).toBe('Newer');
    expect(cuids(result.missed)).toEqual(['m3']);
  });

  it('keeps the older messages that the member loaded during the read', () => {
    const result = catchUp(feed(range(1, 5), true), newest(range(3, 6), 'm5', true), received());

    expect(cuids(result.feed.messages)).toEqual(cuids(range(1, 6)));
    expect(cuids(result.missed)).toEqual(['m6']);
  });

  it('keeps the older messages as they were when a long feed goes back beyond the read', () => {
    const shown = [message(1, { body: 'As before' }), ...range(2, 25)];
    const result = catchUp(feed(shown), newest([message(20, { body: 'Edited' }), ...range(21, 30)], 'm25', true), received());

    expect(cuids(result.feed.messages)).toEqual(cuids(range(1, 30)));
    expect(result.feed.messages[0]?.body).toBe('As before');
    expect(result.feed.messages[19]?.body).toBe('Edited');
    expect(result.feed.hasMore).toBe(false);
    expect(cuids(result.missed)).toEqual(cuids(range(26, 30)));
    expect(result).toMatchObject({ isCut: false, missedMore: false });
  });

  it('keeps them also when the first message of the read, or the newest one before the drop, is not in the other list', () => {
    const shown = range(1, 25).filter((item) => item.cuid !== 'm20');
    const read = range(20, 30).filter((item) => item.cuid !== 'm25');
    const result = catchUp(feed(shown), newest(read, 'm25', true), received());

    expect(cuids(result.feed.messages)).toEqual(cuids([...range(1, 24), ...range(26, 30)]));
    expect(result.isCut).toBe(false);
  });

  it('holds only the messages of the read when it did not come down to the feed: no gap', () => {
    const result = catchUp(feed(range(1, 5)), newest(range(20, 30), 'm5', true), received());

    expect(cuids(result.feed.messages)).toEqual(cuids(range(20, 30)));
    expect(result.feed.hasMore).toBe(true);
    expect(result).toMatchObject({ isCut: true, missedMore: true });
  });

  it('does not take a message that can stand over a gap for a proof', () => {
    const result = catchUp(feed([...range(1, 5), message(30)]), newest(range(20, 30), 'm5', true), received());

    expect(cuids(result.feed.messages)).toEqual(cuids(range(20, 30)));
    expect(result).toMatchObject({ isCut: true, missedMore: true });
  });

  it('lets the oldest message of the feed go when the server does not have it any more', () => {
    const result = catchUp(feed(range(2, 4), true), newest([message(1), ...range(3, 5)], 'm4'), received());

    expect(cuids(result.feed.messages)).toEqual(['m3', 'm4', 'm5']);
    // m1 comes with "Load older messages"
    expect(result.feed.hasMore).toBe(true);
    expect(result.isCut).toBe(false);
  });

  it('lets it go also when nothing older is left, or when the read had to stop', () => {
    const atStart = catchUp(feed(range(1, 4)), newest(range(2, 5), 'm4'), received());
    const atLimit = catchUp(feed(range(2, 4), true), newest([message(1), ...range(3, 5)], 'm4', true), received());

    expect(cuids(atStart.feed.messages)).toEqual(['m2', 'm3', 'm4', 'm5']);
    expect(atStart.feed.hasMore).toBe(false);
    expect(cuids(atLimit.feed.messages)).toEqual(['m3', 'm4', 'm5']);
    expect(atLimit.feed.hasMore).toBe(true);
  });

  it('is not cut when the read holds the whole chat, also when no message of before is there any more', () => {
    const result = catchUp(feed(range(1, 3)), newest(range(20, 22), 'm3'), received());

    expect(cuids(result.feed.messages)).toEqual(['m20', 'm21', 'm22']);
    expect(result).toMatchObject({ isCut: false, missedMore: false });
  });

  it('fills an empty room with the newest page', () => {
    const result = catchUp(feed([]), newest(range(1, 3), null, true), received());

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

  it('counts a message of a deleted account', () => {
    expect(newMessagesLine(null, caught([message(1)], [message(2, { author: null })]), 'me', true)).toEqual(line('m2', 1));
  });

  it('goes up to a missed message that stands over it', () => {
    const all = { ...caught([], []), feed: feed(range(1, 5)), missed: [message(2), message(5)] };

    expect(newMessagesLine(line('m3', 2), all, 'me', false)).toEqual(line('m2', 4));
  });

  it('does not come for own messages, or for a change of a message that was there', () => {
    const own = caught([message(1)], [message(2, { author: mine })]);

    expect(newMessagesLine(null, own, 'me', true)).toBeNull();
    expect(caughtUpText(own, 'me')).toBe('');
    expect(newMessagesLine(line('m1', 1), caught([message(1)], []), 'me', true)).toEqual(line('m1', 1));
  });

  it('moves to the messages of the next time for a reader who reached the bottom', () => {
    expect(newMessagesLine(line('m2', 2), caught(range(1, 3), [message(4)]), 'me', true)).toEqual(line('m4', 1));
  });

  it('stays and counts on for a reader who did not reach the bottom', () => {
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

describe('a long feed (#1935)', () => {
  it('lets the oldest messages go when it has more than 150, and none when one of them is in use', () => {
    expect(leavingCount(range(1, 150), () => false)).toBe(0);
    expect(leavingCount(range(1, 151), () => false)).toBe(51);
    expect(leavingCount(range(1, 151), (cuid) => cuid === 'm51')).toBe(0);
    expect(leavingCount(range(1, 151), (cuid) => cuid === 'm52')).toBe(51);
  });
});
