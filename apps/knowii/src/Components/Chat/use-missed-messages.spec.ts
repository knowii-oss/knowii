import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, renderHook } from '@testing-library/react';
import type { ChatMessage } from '@knowii/common';
import type { ChatBackend } from './chat-backend';
import type { NewestMessages, ReadTarget } from './message-list';
import { CATCH_UP_GAP_MS, CATCH_UP_MAX_PAGES, CATCH_UP_PAGE_TIMEOUT_MS, useMissedMessages } from './use-missed-messages';

type Page = Awaited<ReturnType<ChatBackend['list']>>;

const messages = (from: number, to: number) =>
  Array.from({ length: to - from + 1 }, (_, index) => ({ cuid: `m${from + index}` }) as ChatMessage);
const page = (from: number, to: number, hasMore = true): Page => ({
  ok: true,
  message: '',
  data: { messages: messages(from, to), hasMore },
});
const refused = (status: number): Page => ({ ok: false, status, message: 'No', errors: {} });

const list = vi.fn<ChatBackend['list']>();
const onRead = vi.fn<(newest: NewestMessages) => void>();

const target = (oldest: string | null, joint = oldest): ReadTarget => ({ oldest, joint });
const start = (reaches = target('m1')) => {
  // The same function at each render, as the room gives it
  const onStart = () => reaches;
  return renderHook(() => useMissedMessages(list, onStart, onRead)).result;
};
const read = (hook: ReturnType<typeof start>) => act(async () => hook.current.read());
const wait = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));

beforeEach(() => {
  vi.useFakeTimers();
  list.mockReset();
  onRead.mockReset();
});
afterEach(() => {
  vi.useRealTimers();
});

describe('the read of the missed messages (#1849)', () => {
  it('asks once when the newest page holds the oldest message of the room', async () => {
    list.mockResolvedValue(page(1, 50));

    await read(start());

    expect(list.mock.calls).toEqual([[undefined]]);
    expect(onRead).toHaveBeenCalledExactlyOnceWith({ messages: messages(1, 50), hasMore: true, target: target('m1') });
  });

  it('goes back page after page to the oldest message of the room, and gives all of them once', async () => {
    list.mockResolvedValueOnce(page(101, 150)).mockResolvedValueOnce(page(51, 100)).mockResolvedValueOnce(page(1, 50));

    await read(start());

    expect(list.mock.calls).toEqual([[undefined], ['m101'], ['m51']]);
    expect(onRead).toHaveBeenCalledExactlyOnceWith({ messages: messages(1, 150), hasMore: true, target: target('m1') });
  });

  it('stops at the start of the chat', async () => {
    list.mockResolvedValueOnce(page(51, 100)).mockResolvedValueOnce(page(2, 50, false));

    await read(start());

    expect(list).toHaveBeenCalledTimes(2);
    expect(onRead).toHaveBeenCalledExactlyOnceWith({ messages: messages(2, 100), hasMore: false, target: target('m1') });
  });

  it('stops at its limit, and says that older messages exist', async () => {
    let end = 10_000;
    list.mockImplementation(() => {
      end -= 50;
      return Promise.resolve(page(end + 1, end + 50));
    });

    await read(start());

    expect(list).toHaveBeenCalledTimes(CATCH_UP_MAX_PAGES);
    expect(onRead.mock.calls[0]?.[0].messages).toHaveLength(CATCH_UP_MAX_PAGES * 50);
    expect(onRead.mock.calls[0]?.[0].hasMore).toBe(true);
  });

  it('reads one page for an empty room', async () => {
    list.mockResolvedValue(page(51, 100));

    await read(start(target(null)));

    expect(list).toHaveBeenCalledTimes(1);
    expect(onRead).toHaveBeenCalledOnce();
  });

  it('fails without a change of the room when a page fails, or is empty although older messages exist', async () => {
    const hook = start();
    list.mockResolvedValueOnce(page(51, 100)).mockResolvedValueOnce(refused(500));
    await read(hook);
    expect(hook.current.failed).toBe(true);

    list.mockReset();
    list.mockResolvedValueOnce(page(51, 100)).mockResolvedValueOnce({ ok: true, message: '', data: { messages: [], hasMore: false } });
    await read(hook);
    await wait(CATCH_UP_GAP_MS);
    expect(list).toHaveBeenCalledTimes(2);
    expect(hook.current.failed).toBe(true);
    expect(onRead).not.toHaveBeenCalled();
  });

  it.each([403, 404, 422])('says nothing when the access ended (%i): the page around the room answers', async (status) => {
    list.mockResolvedValue(refused(status));
    const hook = start();

    await read(hook);

    expect(hook.current.failed).toBe(false);
    expect(onRead).not.toHaveBeenCalled();
  });

  it('runs one read at a time, and one more after the last return of the connection', async () => {
    const ends: (() => void)[] = [];
    list.mockImplementation(() => new Promise((resolve) => ends.push(() => resolve(page(1, 50)))));
    const hook = start();

    await read(hook);
    await read(hook);
    await read(hook);
    await wait(CATCH_UP_GAP_MS * 2);
    expect(list).toHaveBeenCalledTimes(1);

    await act(async () => ends[0]?.());
    await wait(CATCH_UP_GAP_MS);
    expect(list).toHaveBeenCalledTimes(2);

    await act(async () => ends[1]?.());
    await wait(CATCH_UP_GAP_MS * 2);
    expect(list).toHaveBeenCalledTimes(2);
  });

  it('gives up on a page that never comes, so the next read runs', async () => {
    list.mockReturnValueOnce(new Promise(() => undefined)).mockResolvedValue(page(1, 50));
    const hook = start();
    await read(hook);
    await read(hook);

    await wait(CATCH_UP_PAGE_TIMEOUT_MS);

    expect(list).toHaveBeenCalledTimes(2);
    expect(onRead).toHaveBeenCalledOnce();
    expect(hook.current.failed).toBe(false);
  });

  it('goes on beyond the oldest message of the room when no message is sure: others can be missing under it', async () => {
    list.mockResolvedValueOnce(page(51, 100)).mockResolvedValueOnce(page(1, 50, false));

    await read(start(target('m60', null)));

    expect(list).toHaveBeenCalledTimes(2);
  });

  it('is over when the room goes away', async () => {
    const onStart = () => target('m1');
    let end: () => void = () => undefined;
    list.mockReturnValue(new Promise((resolve) => (end = () => resolve(page(51, 100)))));
    const { result, unmount } = renderHook(() => useMissedMessages(list, onStart, onRead));
    await read(result);

    unmount();
    await act(async () => end());

    expect(list).toHaveBeenCalledTimes(1);
    expect(onRead).not.toHaveBeenCalled();
  });
});
