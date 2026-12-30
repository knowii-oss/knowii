import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';

// The shape that SearchResultResource.php sends
const result = {
  cuid: 'k1',
  type: 'comment',
  slug: null,
  title: null,
  title_parts: null,
  extract: [
    { text: 'A ', match: false },
    { text: 'review', match: true },
  ],
  author: { cuid: 'u1', name: 'Ada', username: 'ada', avatar_url: null, can_open: true },
  created_at: '2026-12-30T10:00:00.000000Z',
  space: { cuid: 's1', name: 'Talk', slug: 'talk', emoji: '💬', type: 'discussion', locked: false },
  item: { type: 'post', cuid: 'p1', slug: 'my-post', title: 'My post', is_deleted: false },
};
const lesson = {
  ...result,
  cuid: 'l1',
  type: 'lesson',
  slug: 'one-note',
  title: 'One note',
  title_parts: [{ text: 'One note', match: false }],
  item: null,
  // A hidden space gives no cuid and no emoji
  space: { name: 'Course', slug: 'course', type: 'course', locked: false },
};
const pagination = { limit: 20, offset: 20, previousOffset: 0, nextOffset: null, currentPage: 2, pageCount: 2, totalCount: 22 };

function answer(body: unknown, status = 200) {
  const fetchMock = vi.fn().mockResolvedValue({ ok: status < 400, status, json: () => Promise.resolve(body) });
  vi.stubGlobal('fetch', fetchMock);
  return () => new URL(fetchMock.mock.calls[0]?.[0] as string, 'https://knowii.example.com');
}

describe('the search of a community (#123)', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it.each(['posts', 'comments', 'pages'] as const)('asks the route of the %s, with the question as it is', async (kind) => {
    const url = answer({ data: [result, lesson], metadata: { pagination, isCapped: false, isComplete: true } });

    const found = await knowiiApiClient.communities.search('c1', kind, '"weekly review" & été #1', 20, 40);

    expect(url().pathname).toBe(`/api/v1/communities/c1/search/${kind}`);
    expect(Object.fromEntries(url().searchParams)).toEqual({ query: '"weekly review" & été #1', limit: '20', offset: '40' });
    expect(found.ok && found.data.items[0]).toEqual({ ...result, created_at: new Date(result.created_at) });
    expect(found.ok && found.data.items[1]?.space).toEqual(lesson.space);
    expect(found.ok && found.data.metadata).toEqual({ isCapped: false, isComplete: true });
  });

  it('keeps the words of the server for a refused question, and the status of too many searches', async () => {
    answer({ message: 'This search takes too long. Add a word.' }, 422);
    expect(await knowiiApiClient.communities.search('c1', 'posts', 'a', 20, 0)).toMatchObject({
      ok: false,
      status: 422,
      message: 'This search takes too long. Add a word.',
    });
    answer({ message: 'Too Many Attempts.' }, 429);
    expect(await knowiiApiClient.communities.search('c1', 'posts', 'a', 20, 0)).toMatchObject({ ok: false, status: 429 });
  });
});
