import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';

const comment = {
  cuid: 'q1',
  body: 'Is it long enough?',
  body_html: '<p>Is it long enough?</p>',
  edited_at: null,
  deleted_at: null,
  author: { cuid: 'u1', name: 'Ada', username: 'ada', avatar_url: null },
  parent_cuid: null,
  created_at: '2026-12-20T09:00:00.000000Z',
  updated_at: '2026-12-20T09:00:00.000000Z',
};
// The shape that LessonQuestionResource.php sends
const question = {
  comment,
  page: { cuid: 'p1', slug: 'write-a-title', title: 'Write a title' },
  space: { cuid: 's1', slug: 'writing', name: 'Writing course', emoji: '' },
  replies_count: 0,
  last_words: null,
  answered_by_team: false,
  settled: false,
  waiting: true,
  can_reply: true,
};
const pagination = { limit: 20, offset: 20, previousOffset: 0, nextOffset: null, currentPage: 2, pageCount: 2, totalCount: 21 };

function answer(body: unknown) {
  const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 200, json: () => Promise.resolve(body) });
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

describe('the comments of the lessons, for the team (#1440)', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('reads a page of the threads, of every space or of one', async () => {
    const fetchMock = answer({ data: [question], metadata: { pagination } });
    const list = knowiiApiClient.communities.lessonComments.list;

    const result = await list('c1', { view: 'waiting', space: null, limit: 20, offset: 20 });
    await list('c1', { view: 'all', space: 's1', limit: 20, offset: 0 });

    expect(fetchMock.mock.calls.map((call) => call[0])).toEqual([
      '/api/v1/communities/c1/lesson-comments?view=waiting&limit=20&offset=20',
      '/api/v1/communities/c1/lesson-comments?view=all&space=s1&limit=20&offset=0',
    ]);
    expect(result.ok && result.data.items[0]?.comment.cuid).toBe('q1');
  });

  it('says that a thread needs no answer, with the last comment that the person read, and takes it back', async () => {
    const fetchMock = answer({ data: { ...question, waiting: false, settled: true } });

    const settled = await knowiiApiClient.communities.lessonComments.settle('c1', 'q1', 'r1');
    await knowiiApiClient.communities.lessonComments.unsettle('c1', 'q1');

    const [put, del] = fetchMock.mock.calls;
    expect(put?.[0]).toBe('/api/v1/communities/c1/lesson-comments/q1/settled');
    expect(put?.[1]).toMatchObject({ method: 'PUT', body: JSON.stringify({ last_comment: 'r1' }) });
    expect(del?.[0]).toBe('/api/v1/communities/c1/lesson-comments/q1/settled');
    expect(del?.[1]).toMatchObject({ method: 'DELETE' });
    expect(settled.ok && settled.data.settled).toBe(true);
  });
});
