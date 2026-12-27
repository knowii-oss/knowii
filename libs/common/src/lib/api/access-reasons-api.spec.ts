import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';

const reason = {
  cuid: 'r1',
  kind: 'rule',
  granted_by: null,
  invite_link: null,
  account: 'Atlas Shop',
  starts_at: '2027-01-04T10:00:00+00:00',
  ends_at: null,
  note: null,
  removable: false,
  ended_at: null,
  ended_by: null,
};
const ada = {
  cuid: 'u1',
  name: 'Ada',
  username: 'ada',
  avatar_url: null,
  reasons: [reason],
  ended_reasons: [],
  ends_at: null,
  reads_every_space: false,
};

const answer = (response: Response) => {
  const fetchMock = vi.fn().mockResolvedValue(response);
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
};

afterEach(() => vi.unstubAllGlobals());

describe('the reasons for access (#1452)', () => {
  it('gives the member with what stays after a removal that leaves a reason', async () => {
    const fetchMock = answer(Response.json({ message: '', data: ada }));

    const result = await knowiiApiClient.communities.accessGroups.members.remove('c1', 'g1', 'u1');

    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/communities/c1/access-groups/g1/members/u1');
    expect(result).toMatchObject({ ok: true, data: { cuid: 'u1', reasons: [{ kind: 'rule' }] } });
  });

  it('gives no member when the person left the group', async () => {
    answer(new Response(null, { status: 204 }));

    expect(await knowiiApiClient.communities.accessGroups.members.remove('c1', 'g1', 'u1')).toMatchObject({ ok: true, data: undefined });
  });

  it('asks for the ends before a moment, and changes the end of one reason', async () => {
    const pagination = { limit: 20, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: 1 };
    const listed = answer(Response.json({ data: [ada], metadata: { pagination } }));
    const list = await knowiiApiClient.communities.accessGroups.members.list('c1', 'g1', 20, 0, '2027-02-09T23:30:00.000Z');
    expect(list.ok).toBe(true);
    expect(listed.mock.calls[0]?.[0]).toBe(
      '/api/v1/communities/c1/access-groups/g1/members?limit=20&offset=0&ends_before=2027-02-09T23%3A30%3A00.000Z',
    );

    const changed = answer(Response.json({ message: '', data: ada }));
    const change = await knowiiApiClient.communities.accessGrants.update('c1', 'r1', { ends_at: null });
    expect(change).toMatchObject({ ok: true, data: { cuid: 'u1' } });
    expect(changed.mock.calls[0]?.[0]).toBe('/api/v1/communities/c1/access-grants/r1');
    expect(changed.mock.calls[0]?.[1]).toMatchObject({ method: 'PATCH', body: JSON.stringify({ ends_at: null }) });
  });

  it('reads the own groups with their reasons', async () => {
    const fetchMock = answer(
      Response.json({
        message: '',
        data: [{ group: { cuid: 'g1', name: 'Club' }, state: 'holds', at: null, once: false, reasons: [reason] }],
      }),
    );

    const result = await knowiiApiClient.communities.ownAccess('c1');

    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/communities/c1/membership/access');
    expect(result).toMatchObject({ ok: true, data: [{ group: { name: 'Club' }, reasons: [{ account: 'Atlas Shop' }] }] });
  });
});
