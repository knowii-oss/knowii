import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';

// The shape that ModerationCaseResource.php sends for a line of the queue
const line = {
  cuid: 'm1',
  item_kind: 'post',
  item_cuid: 'p1',
  source: 'report',
  status: 'open',
  space: { cuid: 's1', slug: 'general', name: 'General' },
  author: { cuid: 'u1', name: 'Ana Example', username: 'ana', avatar_url: null },
  content_title: 'A loud post',
  excerpt: 'Buy now',
  reports_count: 2,
  reasons: ['spam'],
  result: 'Open',
  content_action: null,
  member_removed: false,
  ground: null,
  note: null,
  decided_by: null,
  decided_at: null,
  closed_at: null,
  created_at: '2026-12-20T09:00:00.000000Z',
};

const pagination = { limit: 20, offset: 20, previousOffset: 0, nextOffset: null, currentPage: 2, pageCount: 2, totalCount: 21 };

function answer(body: unknown, status = 200) {
  const fetchMock = vi.fn().mockResolvedValue({ ok: status < 400, status, json: () => Promise.resolve(body) });
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

describe('the queue of the team (#1394)', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('reads a page of the open or the closed cases', async () => {
    const fetchMock = answer({ data: [line], metadata: { pagination } });

    const result = await knowiiApiClient.communities.moderationCases.list('c1', 'closed', 20, 20);

    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/communities/c1/moderation-cases?status=closed&limit=20&offset=20');
    expect(result.ok && result.data.items[0]?.result).toBe('Open');
    expect(result.ok && result.data.pagination.nextOffset).toBeNull();
  });

  it('reads the count and one case', async () => {
    let fetchMock = answer({ data: { count: 3 } });
    const count = await knowiiApiClient.communities.moderationCases.count('c1');
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/communities/c1/moderation-cases/count');
    expect(count.ok && count.data.count).toBe(3);

    fetchMock = answer({
      data: { ...line, content_copy: 'Buy now', held: false, can_remove_member: true, next_case_cuid: 'm2', reports: [] },
    });
    const one = await knowiiApiClient.communities.moderationCases.get('c1', 'm1');
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/communities/c1/moderation-cases/m1');
    expect(one.ok && one.data.next_case_cuid).toBe('m2');
  });

  it('sends a decision and gives back the message of a conflict', async () => {
    const fetchMock = answer({ message: 'Ana Example decided already: Kept.' }, 409);

    const result = await knowiiApiClient.communities.moderationCases.decide('c1', 'm1', {
      content_action: 'removed',
      delete_replies: true,
      ground: 'policy_spam',
    });

    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    expect(url).toBe('/api/v1/communities/c1/moderation-cases/m1/decision');
    expect(init.method).toBe('POST');
    expect(JSON.parse(init.body as string)).toEqual({ content_action: 'removed', delete_replies: true, ground: 'policy_spam' });
    expect(result).toEqual({ ok: false, status: 409, message: 'Ana Example decided already: Kept.', errors: {}, isRule: true });
  });
});
