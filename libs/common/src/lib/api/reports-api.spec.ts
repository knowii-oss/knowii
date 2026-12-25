import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';

const report = {
  cuid: 'r1',
  community: { cuid: 'c1', slug: 'notes', name: 'Notes' },
  item_kind: 'post',
  item_cuid: 'p1',
  reason: 'spam',
  text: null,
  good_faith: false,
  result: 'open',
  result_label: 'Open',
  result_text: null,
  item_url: null,
  created_at: '2026-12-20T09:00:00.000000Z',
};
const pagination = { limit: 20, offset: 20, previousOffset: 0, nextOffset: null, currentPage: 2, pageCount: 2, totalCount: 21 };

function answer(body: unknown, status = 200) {
  const fetchMock = vi.fn().mockResolvedValue({ ok: status < 400, status, json: () => Promise.resolve(body) });
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

describe('the reports of a member (#1394)', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('sends a report and keeps the message of the server', async () => {
    const fetchMock = answer({ message: 'Thanks.', data: report }, 201);

    const result = await knowiiApiClient.communities.reports.send('c1', { item_kind: 'post', item_cuid: 'p1', reason: 'spam' });

    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/communities/c1/reports');
    expect(fetchMock.mock.calls[0]?.[1]).toMatchObject({ method: 'POST', body: '{"item_kind":"post","item_cuid":"p1","reason":"spam"}' });
    expect(result.ok && result.message).toBe('Thanks.');
  });

  it('withdraws a report', async () => {
    const fetchMock = answer(null, 204);

    const result = await knowiiApiClient.communities.reports.withdraw('c1', 'r1');

    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/communities/c1/reports/r1');
    expect(fetchMock.mock.calls[0]?.[1]).toMatchObject({ method: 'DELETE' });
    expect(result.ok).toBe(true);
  });

  it('reads the pages of the two lists of the account', async () => {
    let fetchMock = answer({ data: [report], metadata: { pagination } });
    const reports = await knowiiApiClient.users.reports.list(20, 20);
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/user/reports?limit=20&offset=20');
    expect(reports.ok && reports.data.items[0]?.result_label).toBe('Open');

    fetchMock = answer({ data: [], metadata: { pagination } });
    const decisions = await knowiiApiClient.users.moderationDecisions.list(20, 40);
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/user/moderation-decisions?limit=20&offset=40');
    expect(decisions.ok && decisions.data.items).toEqual([]);
  });
});
