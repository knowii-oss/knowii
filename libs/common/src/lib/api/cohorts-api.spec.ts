import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';

const host = { cuid: 'u1', name: 'Hanna Host', username: 'hanna', avatar_url: null };
// The shape that CohortResource.php sends to a host
const cohort = {
  cuid: 'k1',
  title: 'Spring 2027',
  slug: 'spring-2027',
  starts_on: '2027-03-01',
  ends_on: '2027-04-11',
  entry_until: '2027-03-08',
  time_zone: 'Europe/Brussels',
  phase: 'coming',
  places: null,
  hosts: [host],
  created_at: '2027-01-21T10:00:00.000000Z',
  updated_at: '2027-01-21T10:00:00.000000Z',
  state: 'draft',
  entry: 'named',
  opened_at: null,
};

function answer(body: unknown, status = 200) {
  const fetchMock = vi.fn().mockResolvedValue({ ok: status < 400, status, json: () => Promise.resolve(body) });
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

const callOf = (fetchMock: ReturnType<typeof answer>) => {
  const options = fetchMock.mock.calls[0]?.[1] as { method: string; body?: string };
  return [options.method, fetchMock.mock.calls[0]?.[0] as string, options.body === undefined ? undefined : JSON.parse(options.body)];
};

describe('the calls of the cohorts (#2062, ADR 0108)', () => {
  const { cohorts } = knowiiApiClient.communities;
  const path = '/api/v1/communities/c1/programs/p1/cohorts';

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('reads a page of the list, and a cohort as a member gets it', async () => {
    const pagination = { limit: 20, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: 1 };
    let fetchMock = answer({ message: 'Cohorts', metadata: { pagination }, data: [cohort] });
    expect(await cohorts.list('c1', 'p1', 20, 0)).toMatchObject({ ok: true });
    expect(callOf(fetchMock)).toEqual(['GET', `${path}?limit=20&offset=0`, undefined]);

    const { state: _state, entry: _entry, opened_at: _openedAt, ...forAMember } = cohort;
    fetchMock = answer({ message: 'Cohort', data: forAMember });
    // A day stays a text
    expect(await cohorts.get('c1', 'p1', 'k1')).toMatchObject({ ok: true, data: { starts_on: '2027-03-01', hosts: [{ cuid: 'u1' }] } });
    expect(callOf(fetchMock)).toEqual(['GET', `${path}/k1`, undefined]);
  });

  it('creates, opens, closes, names the hosts and deletes', async () => {
    const input = { title: 'Spring 2027', starts_on: '2027-03-01', ends_on: '2027-04-11' };
    let fetchMock = answer({ message: 'Cohort created', data: cohort }, 201);
    expect(await cohorts.create('c1', 'p1', input)).toMatchObject({ ok: true, data: { state: 'draft' } });
    expect(callOf(fetchMock)).toEqual(['POST', path, input]);

    fetchMock = answer({ message: 'Cohort opened', data: { ...cohort, state: 'open', opened_at: '2027-02-01T10:00:00.000000Z' } });
    expect(await cohorts.open('c1', 'p1', 'k1')).toMatchObject({ ok: true, data: { state: 'open' } });
    expect(callOf(fetchMock)).toEqual(['POST', `${path}/k1/open`, undefined]);

    fetchMock = answer({ message: 'Cohort closed', data: { ...cohort, state: 'closed' } });
    expect(await cohorts.close('c1', 'p1', 'k1')).toMatchObject({ ok: true, data: { state: 'closed' } });
    expect(callOf(fetchMock)).toEqual(['POST', `${path}/k1/close`, undefined]);

    fetchMock = answer({ message: 'Hosts', data: [host] });
    expect(await cohorts.hosts('c1', 'p1', 'k1')).toMatchObject({ ok: true, data: [{ cuid: 'u1' }] });
    expect(callOf(fetchMock)).toEqual(['GET', `${path}/k1/hosts`, undefined]);

    fetchMock = answer({ message: 'Hosts saved', data: [host] });
    expect(await cohorts.setHosts('c1', 'p1', 'k1', ['u1'])).toMatchObject({ ok: true });
    expect(callOf(fetchMock)).toEqual(['PUT', `${path}/k1/hosts`, { hosts: ['u1'] }]);

    fetchMock = answer(null, 204);
    expect(await cohorts.remove('c1', 'p1', 'k1')).toMatchObject({ ok: true });
    expect(callOf(fetchMock)).toEqual(['DELETE', `${path}/k1`, undefined]);
  });

  it('gives the cohort of now when another person changed it first', async () => {
    const message = 'Another person changed this cohort in the meantime. Nothing was saved.';
    const fetchMock = answer({ message, metadata: { reason: 'cohort_changed' }, data: { ...cohort, title: 'Spring' } }, 409);
    expect(await cohorts.update('c1', 'p1', 'k1', { places: 20, version_at: new Date('2027-01-21T10:00:00Z') })).toMatchObject({
      ok: false,
      current: { title: 'Spring' },
    });
    expect(callOf(fetchMock)).toEqual(['PATCH', `${path}/k1`, { places: 20, version_at: '2027-01-21T10:00:00.000Z' }]);
  });
});
