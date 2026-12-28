import { describe, expect, it, vi } from 'vitest';
import type { ApiResult, Paginated } from '@knowii/common';
import { loadShownAgain, MAX_SHOWN_REQUESTS } from './load-shown-again';

interface Item {
  cuid: string;
  at: number;
}

// The newest first: n40, n39, and so on
const itemsOf = (from: number, to: number): Item[] =>
  Array.from({ length: from - to + 1 }, (_unused, index) => ({ cuid: `n${from - index}`, at: from - index }));

/**
 * The server with these items: it gives them by limit and offset
 */
const serverWith = (items: Item[]) =>
  vi.fn(async (limit: number, offset: number): Promise<ApiResult<Paginated<Item>>> => ({
    ok: true,
    message: '',
    data: {
      items: items.slice(offset, offset + limit),
      pagination: {
        limit,
        offset,
        previousOffset: null,
        nextOffset: offset + limit < items.length ? offset + limit : null,
        currentPage: 1,
        pageCount: 1,
        totalCount: items.length,
      },
    },
  }));
const read = (server: ReturnType<typeof serverWith>, items: Item[], nextOffset: number | null, size = 10) =>
  loadShownAgain<Item>(server, { items, nextOffset }, size, (item) => item.at > (items[0]?.at ?? 0));

describe('loadShownAgain', () => {
  it('reads what the page shows with one request, also after "Load more"', async () => {
    const shown = itemsOf(40, 11);
    const server = serverWith(itemsOf(40, 1));

    expect(await read(server, shown, 30)).toEqual({ items: shown, nextOffset: 30, totalCount: 40 });
    expect(server.mock.calls).toEqual([[30, 0]]);
  });

  it('has the new items at the top, and keeps each item that they moved down', async () => {
    // More new items than a page holds
    const server = serverWith(itemsOf(75, 1));

    const again = await read(server, itemsOf(40, 31), 10);
    expect(again?.items).toEqual(itemsOf(75, 31));
    expect(again?.nextOffset).toBe(45);
  });

  it('leaves a deleted item out, and "Load more" goes on after the last item that the page had', async () => {
    const server = serverWith(itemsOf(40, 1).filter((item) => item.at !== 35));

    const again = await read(server, itemsOf(40, 21), 20);
    expect(again?.items.map((item) => item.at)).toEqual([40, 39, 38, 37, 36, 34, 33, 32, 31, 30, 29, 28, 27, 26, 25, 24, 23, 22, 21]);
    expect(again?.nextOffset).toBe(19);
    // The page after it has none of them: the read ends
    expect(server).toHaveBeenCalledTimes(2);
  });

  it('shows everything of a list that showed everything, also a new item at the end', async () => {
    const shown = itemsOf(5, 3);

    expect(await read(serverWith(itemsOf(5, 1)), shown, null)).toEqual({ items: itemsOf(5, 1), nextOffset: null, totalCount: 5 });
    expect(await read(serverWith(itemsOf(15, 1)), [], null)).toEqual({ items: itemsOf(15, 6), nextOffset: 10, totalCount: 15 });
  });

  it('starts with a full page when each item is gone', async () => {
    const again = await read(serverWith(itemsOf(20, 1)), itemsOf(40, 31), 10);
    expect(again).toEqual({ items: itemsOf(20, 11), nextOffset: 10, totalCount: 20 });
  });

  it('asks for 100 items at most in a request, and ends', async () => {
    const server = serverWith(itemsOf(3000, 1));

    await read(server, itemsOf(1500, 1251), 250);
    expect(server.mock.calls.slice(0, 3)).toEqual([
      [100, 0],
      [100, 100],
      [50, 200],
    ]);
    expect(server).toHaveBeenCalledTimes(MAX_SHOWN_REQUESTS);
  });

  it('gives nothing when an answer failed', async () => {
    const server = serverWith(itemsOf(40, 1));
    server.mockResolvedValueOnce({ ok: false, status: 500, message: '', errors: {} });

    expect(await read(server, itemsOf(40, 31), 10)).toBeNull();
  });
});
