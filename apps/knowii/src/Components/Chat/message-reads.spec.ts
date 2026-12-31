import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ApiResult, ChatMessage } from '@knowii/common';
import { MessageReads, READS_EVERY_MS } from './message-reads';

const message = (cuid: string) => ({ cuid }) as ChatMessage;
const ok = <T>(data: T) => ({ ok: true as const, message: '', data });
const FAILED = { ok: false as const, status: 503, message: 'No answer.', errors: {} };

let written: string[];
const get = vi.fn(async (cuid: string): Promise<ApiResult<ChatMessage>> => ok(message(cuid)));
const list = vi.fn(async (): Promise<ApiResult<{ messages: ChatMessage[]; hasMore: boolean }>> =>
  ok({ messages: written.slice(-50).map(message), hasMore: true }),
);

describe('the reads of live messages (#1935)', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    written = [];
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.clearAllMocks();
  });

  it('reads the first one at once, and at most once in a second when 100 come in a minute', async () => {
    const reads = new MessageReads({ get, list });
    const shown: string[] = [];
    let most = 0;
    for (let at = 0; at < 100; at += 1) {
      written.push(`m${at}`);
      void reads.read(`m${at}`).then((result) => result.ok && shown.push(result.data.cuid));
      if (at === 0) {
        expect(get).toHaveBeenCalledOnce();
      }
      const before = get.mock.calls.length + list.mock.calls.length;
      await vi.advanceTimersByTimeAsync(600);
      most = Math.max(most, get.mock.calls.length + list.mock.calls.length - before);
    }
    await vi.advanceTimersByTimeAsync(READS_EVERY_MS);
    expect(most).toBe(1);
    expect(get.mock.calls.length + list.mock.calls.length).toBeLessThanOrEqual(61);
    // Each one, in its order
    expect(shown).toEqual(written);
  });

  it('reads an older message that changed alone, and asks for a message once', async () => {
    const reads = new MessageReads({ get, list });
    written = ['m1', 'm2'];
    const all = [reads.read('m1'), reads.read('m2'), reads.read('m2'), reads.read('old')];
    await vi.advanceTimersByTimeAsync(READS_EVERY_MS);
    expect((await Promise.all(all)).map((one) => one.ok && one.data.cuid)).toEqual(['m1', 'm2', 'm2', 'old']);
    expect(list).toHaveBeenCalledOnce();
    expect(get.mock.calls).toEqual([['m1'], ['old']]);
  });

  it('does not ask for each message alone when the list does not answer', async () => {
    const reads = new MessageReads({ get, list });
    list.mockResolvedValueOnce(FAILED);
    const all = [reads.read('m1'), reads.read('m2'), reads.read('m3')];
    await vi.advanceTimersByTimeAsync(READS_EVERY_MS);
    expect((await Promise.all(all)).map((one) => one.ok)).toEqual([true, false, false]);
    expect(get).toHaveBeenCalledOnce();
  });
});
