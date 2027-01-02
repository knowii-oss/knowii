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
  places_left: null,
  weeks: 6,
  week: null,
  hosts: [host],
  mine: {
    state: 'host',
    kept_by: null,
    entered_at: null,
    notice_at: null,
    notice_version: null,
    can_enter: false,
    refusal: { reason: 'is_host', message: 'A host' },
  },
  notice: null,
  people_count: 0,
  kept_count: 1,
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

const pagination = { limit: 20, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: 1 };

describe('the calls of the cohorts (#2062, ADR 0108)', () => {
  const { cohorts } = knowiiApiClient.communities;
  const path = '/api/v1/communities/c1/programs/p1/cohorts';

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('checks the steps of a cohort, also before it is made, and opens spaces for it (#2064)', async () => {
    const space = { cuid: 's1', slug: 'basics', name: 'Note basics' };
    const check = {
      steps_count: 2,
      closed: [{ space, steps: [{ cuid: 't1', number: 1, title: 'Write one' }] }],
      drafts: [],
      unknown: [{ cuid: 't2', number: 2 }],
      opened_spaces: [],
      can_open_spaces: true,
      openers: [host],
      can_let_people_in: true,
    };
    let fetchMock = answer({ message: 'Check', data: check });
    expect(await cohorts.check('c1', 'p1', null)).toMatchObject({ ok: true, data: check });
    expect(callOf(fetchMock)).toEqual(['GET', `${path}/check`, undefined]);
    fetchMock = answer({ message: 'Check', data: check });
    expect(await cohorts.check('c1', 'p1', 'k1')).toMatchObject({ ok: true, data: check });
    expect(callOf(fetchMock)).toEqual(['GET', `${path}/k1/check`, undefined]);
    fetchMock = answer({ message: 'Spaces opened', data: { ...check, closed: [], opened_spaces: [space] } });
    expect(await cohorts.openSpaces('c1', 'p1', 'k1', ['s1'])).toMatchObject({ ok: true, data: { opened_spaces: [space] } });
    expect(callOf(fetchMock)).toEqual(['POST', `${path}/k1/open-spaces`, { spaces: ['s1'] }]);
  });

  it('reads a page of the list, and a cohort as a member gets it', async () => {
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

    fetchMock = answer({ message: 'Hosts saved', data: [host] });
    expect(await cohorts.setHosts('c1', 'p1', 'k1', ['u1'])).toMatchObject({ ok: true, data: [{ cuid: 'u1' }] });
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

  it('says yes to the text that the person read, and gives the new text when it changed', async () => {
    const notice = {
      version: 1,
      key: '1-new',
      title: 'Who sees what you do',
      lines: [{ subject: 'The hosts of this cohort', text: 'see it.' }],
    };
    const mine = { ...cohort.mine, state: 'none', can_enter: true, refusal: null };
    let fetchMock = answer({ message: 'Read it again', metadata: { reason: 'notice_changed' }, data: { ...cohort, mine, notice } }, 409);
    expect(await cohorts.enter('c1', 'p1', 'k1', '1-old')).toMatchObject({
      ok: false,
      message: 'Read it again',
      current: { notice: { key: '1-new' } },
    });
    expect(callOf(fetchMock)).toEqual(['POST', `${path}/k1/entry`, { notice_key: '1-old' }]);

    const at = '2027-02-10T10:00:00.000000Z';
    fetchMock = answer({
      message: 'In',
      data: { ...cohort, mine: { ...mine, state: 'in', can_enter: false, entered_at: at, notice_at: at, notice_version: 1 } },
    });
    expect(await cohorts.enter('c1', 'p1', 'k1', '1-new')).toMatchObject({
      ok: true,
      data: { mine: { state: 'in', notice_at: new Date(at) } },
    });
  });

  it.each([
    ['leave', () => cohorts.leave('c1', 'p1', 'k1'), 'DELETE', '/entry'],
    ['decline', () => cohorts.decline('c1', 'p1', 'k1'), 'POST', '/place/decline'],
    ['takePlaceBack', () => cohorts.takePlaceBack('c1', 'p1', 'k1', 'u 2'), 'DELETE', '/places/u%202'],
    ['takeOut', () => cohorts.takeOut('c1', 'p1', 'k1', 'u2'), 'DELETE', '/people/u2'],
  ])('%s has no answer to read', async (_name, call, method, end) => {
    const fetchMock = answer(null, 204);
    expect(await call()).toMatchObject({ ok: true });
    expect(callOf(fetchMock)).toEqual([method, `${path}/k1${end}`, undefined]);
  });

  it('keeps places, and reads the people, the kept places and the cohorts of the person', async () => {
    let fetchMock = answer({ message: 'Places kept', data: cohort });
    expect(await cohorts.keepPlaces('c1', 'p1', 'k1', ['u2'])).toMatchObject({ ok: true, data: { kept_count: 1 } });
    expect(callOf(fetchMock)).toEqual(['POST', `${path}/k1/places`, { people: ['u2'] }]);

    fetchMock = answer({ message: 'People', metadata: { pagination }, data: [{ person: host }] });
    expect(await cohorts.people('c1', 'p1', 'k1', 'in', 20, 0)).toMatchObject({ ok: true, data: { items: [{ person: { cuid: 'u1' } }] } });
    expect(callOf(fetchMock)).toEqual(['GET', `${path}/k1/people?state=in&limit=20&offset=0`, undefined]);

    fetchMock = answer({
      message: 'People',
      metadata: { pagination },
      data: [{ person: host, given_at: '2027-02-10T10:00:00Z', declined_at: null }],
    });
    expect(await cohorts.places('c1', 'p1', 'k1', 20, 0)).toMatchObject({ ok: true, data: { items: [{ declined_at: null }] } });
    expect(callOf(fetchMock)).toEqual(['GET', `${path}/k1/people?state=kept&limit=20&offset=0`, undefined]);

    // Who of a few members is in a list
    fetchMock = answer({ message: 'People', metadata: { pagination }, data: [] });
    await cohorts.people('c1', 'p1', 'k1', 'in', 2, 0, ['u1', 'u 2']);
    expect(callOf(fetchMock)[1]).toBe(`${path}/k1/people?state=in&limit=2&offset=0&people=u1,u%202`);
    fetchMock = answer({ message: 'People', metadata: { pagination }, data: [] });
    await cohorts.places('c1', 'p1', 'k1', 1, 0, ['u1']);
    expect(callOf(fetchMock)[1]).toBe(`${path}/k1/people?state=kept&limit=1&offset=0&people=u1`);

    const mine = {
      ...cohort,
      program: { cuid: 'p1', title: 'Notes', slug: 'notes', emoji: '' },
      community: { cuid: 'c1', name: 'Club', slug: 'club' },
    };
    fetchMock = answer({ message: 'Your cohorts', metadata: { pagination }, data: [mine] });
    expect(await knowiiApiClient.users.cohorts.list(0, 20)).toMatchObject({
      ok: true,
      data: { items: [{ program: { slug: 'notes' } }] },
    });
    expect(callOf(fetchMock)).toEqual(['GET', '/api/v1/user/cohorts?limit=20&offset=0', undefined]);
  });
});
