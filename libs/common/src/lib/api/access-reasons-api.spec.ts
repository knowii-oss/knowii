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
const ada = { cuid: 'u1', name: 'Ada', username: 'ada', avatar_url: null, reasons: [reason], ended_reasons: [] };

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

  it('reads the own groups with their reasons', async () => {
    const fetchMock = answer(Response.json({ message: '', data: [{ group: { cuid: 'g1', name: 'Club' }, reasons: [reason] }] }));

    const result = await knowiiApiClient.communities.ownAccess('c1');

    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/communities/c1/membership/access');
    expect(result).toMatchObject({ ok: true, data: [{ group: { name: 'Club' }, reasons: [{ account: 'Atlas Shop' }] }] });
  });
});
