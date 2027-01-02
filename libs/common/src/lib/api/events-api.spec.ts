import { readFileSync } from 'node:fs';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';
import type { EventRequest } from './communities/event-request.schema';

// The answers of the server (ReactionTest.php)
const reactionAnswers = JSON.parse(
  readFileSync(`${import.meta.dirname}/../../../../../tests/Fixtures/reaction-answers.json`, 'utf8'),
) as Record<'the first reaction' | 'who reacted', unknown>;

// The shape that EventResource.php sends
const event = {
  cuid: 'e1',
  title: 'Weekly review office hour',
  slug: 'weekly-review-office-hour',
  state: 'published',
  starts_at: '2026-11-18T16:00:00.000000Z',
  ends_at: '2026-11-18T17:00:00.000000Z',
  time_zone: 'Europe/Brussels',
  is_past: false,
  location_visibility: 'members',
  can_view_location: true,
  meeting_url: 'https://meet.example.com/abc',
  place: null,
  has_room: false,
  my_answer: null,
  can_answer: true,
  replay_expected: false,
  places_left: null,
  capacity: null,
  cover: null,
  cover_alt: null,
  host: { cuid: 'u1', name: 'Ada', username: 'ada', avatar_url: null },
  space: { cuid: 's1', slug: 'office-hours', name: 'Office hours' },
  body: null,
  body_html: null,
  replay: {
    state: 'absent',
    source: null,
    url: null,
    video: null,
    film: null,
    published_at: null,
    planned_until: null,
    mine: null,
    team: null,
  },
  notes: null,
  notes_html: null,
  created_at: '2026-11-10T10:00:00.000000Z',
  updated_at: '2026-11-10T10:00:00.000000Z',
};

const pagination = { limit: 20, offset: 0, previousOffset: null, nextOffset: 20, currentPage: 1, pageCount: 2, totalCount: 21 };

const input: EventRequest = {
  title: 'Weekly review office hour',
  body: '',
  starts_at: '2026-11-18T17:00:00+01:00',
  ends_at: '2026-11-18T18:00:00+01:00',
  time_zone: 'Europe/Brussels',
  meeting_url: null,
  place: null,
  cover_upload_cuid: null,
  cover_alt: null,
};

function answer(body: unknown, status = 200) {
  const fetchMock = vi.fn().mockResolvedValue({ ok: status < 400, status, json: () => Promise.resolve(body) });
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

const callOf = (fetchMock: ReturnType<typeof answer>) => ({
  url: fetchMock.mock.calls[0]?.[0] as string,
  options: fetchMock.mock.calls[0]?.[1] as { method: string; body?: string },
});

describe('the calls of events (#1514, ADR 0053)', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('lists a page of the events of a space, with the scope, and parses the dates and the pagination', async () => {
    const fetchMock = answer({ message: 'Events', data: [event], metadata: { pagination } });

    const result = await knowiiApiClient.communities.events.list('c1', 's1', 'past', 20, 40);

    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/events?scope=past&limit=20&offset=40');
    expect(callOf(fetchMock).options.method).toBe('GET');
    expect(result.ok && result.data.items[0]?.starts_at).toBeInstanceOf(Date);
    expect(result.ok && result.data.pagination.nextOffset).toBe(20);
  });

  it('lists the first 20 upcoming events by default', async () => {
    const fetchMock = answer({ data: [], metadata: { pagination: { ...pagination, nextOffset: null, totalCount: 0 } } });

    const result = await knowiiApiClient.communities.events.list('c1', 's1', 'upcoming');

    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/events?scope=upcoming&limit=20&offset=0');
    expect(result.ok && result.data.items).toEqual([]);
  });

  it('gives the words of a limit when a list is refused, and fails without throwing on a broken answer', async () => {
    answer({ message: 'Too Many Requests' }, 429);
    expect(await knowiiApiClient.communities.events.list('c1', 's1', 'upcoming')).toEqual({
      ok: false,
      status: 429,
      message: 'Too many tries. Wait a minute, then try again.',
      errors: {},
    });

    answer({ data: [{ ...event, state: 'unknown' }], metadata: { pagination } });
    expect(await knowiiApiClient.communities.events.list('c1', 's1', 'upcoming')).toMatchObject({
      ok: false,
      message: 'We could not load the events. Try again.',
    });

    answer({ data: [event] });
    expect((await knowiiApiClient.communities.events.list('c1', 's1', 'upcoming')).ok).toBe(false);

    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('offline')));
    expect(await knowiiApiClient.communities.events.list('c1', 's1', 'upcoming')).toMatchObject({ ok: false, status: 0 });
  });

  it('lists the upcoming events of the community', async () => {
    const fetchMock = answer({ data: [event], metadata: { pagination } });

    const result = await knowiiApiClient.communities.events.listUpcoming('c1', 3);

    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/events?limit=3&offset=0');
    expect(result.ok && result.data.items[0]?.space?.slug).toBe('office-hours');
  });

  it.each([
    ['makeNext', 'POST', '', '{"expected_version":"n1"}'],
    ['publishNext', 'PATCH', '', '{"published":true,"expected_version":"n1"}'],
    ['removeNext', 'DELETE', '?expected_version=n1', undefined],
  ] as const)('%s names the version of the newer replay that the person saw (#1941)', async (call, method, query, body) => {
    const fetchMock = answer({ data: null });
    await knowiiApiClient.communities.events.replay[call]('c1', 's1', 'e1', 'n1');
    const { url, options } = callOf(fetchMock);
    expect([options.method, url, options.body]).toEqual([method, `/api/v1/communities/c1/spaces/s1/events/e1/replay/next${query}`, body]);
  });

  it('gets one event', async () => {
    const fetchMock = answer({ data: { ...event, body: 'Bring **questions**', body_html: '<p>Bring <strong>questions</strong></p>' } });

    const result = await knowiiApiClient.communities.events.get('c1', 's1', 'e1');

    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/events/e1');
    expect(callOf(fetchMock).options.method).toBe('GET');
    expect(result.ok && result.data.body).toBe('Bring **questions**');
  });

  it('answers a draft of another host like an event that does not exist', async () => {
    answer({ message: 'Not found' }, 404);

    expect(await knowiiApiClient.communities.events.get('c1', 's1', 'e1')).toMatchObject({ ok: false, status: 404 });
  });

  it('creates an event with POST and the times with their offset', async () => {
    const fetchMock = answer({ message: 'Event created', data: { ...event, state: 'draft' } }, 201);

    const result = await knowiiApiClient.communities.events.create('c1', 's1', { ...input, state: 'published', notify_now: true });

    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/events');
    expect(callOf(fetchMock).options.method).toBe('POST');
    expect(JSON.parse(callOf(fetchMock).options.body ?? '{}')).toEqual({ ...input, state: 'published', notify_now: true });
    expect(result.ok && result.data.state).toBe('draft');
  });

  it('gives the field errors of a refused time', async () => {
    answer(
      { message: 'Invalid', errors: { starts_at: ['This time does not exist in this zone. Choose 01:59 or earlier, or 03:00 or later.'] } },
      400,
    );

    const result = await knowiiApiClient.communities.events.create('c1', 's1', input);

    expect(!result.ok && result.status).toBe(400);
    expect(!result.ok && result.errors['starts_at']?.[0]).toBe(
      'This time does not exist in this zone. Choose 01:59 or earlier, or 03:00 or later.',
    );
  });

  it('changes an event with PATCH (in uppercase)', async () => {
    const fetchMock = answer({ data: { ...event, title: 'A better title' } });

    const result = await knowiiApiClient.communities.events.update('c1', 's1', 'e1', { title: 'A better title' });

    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/events/e1');
    expect(callOf(fetchMock).options).toMatchObject({ method: 'PATCH', body: JSON.stringify({ title: 'A better title' }) });
    expect(result.ok && result.data.title).toBe('A better title');
  });

  it('sets the state with PUT, and "tell the members now" only when it is asked', async () => {
    let fetchMock = answer({ data: { ...event, state: 'cancelled' } });
    const cancelled = await knowiiApiClient.communities.events.setState('c1', 's1', 'e1', 'cancelled');

    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/events/e1/state');
    expect(callOf(fetchMock).options).toMatchObject({ method: 'PUT', body: JSON.stringify({ state: 'cancelled' }) });
    expect(cancelled.ok && cancelled.data.state).toBe('cancelled');

    fetchMock = answer({ data: event });
    await knowiiApiClient.communities.events.setState('c1', 's1', 'e1', 'published', true);
    expect(callOf(fetchMock).options.body).toBe(JSON.stringify({ state: 'published', notify_now: true }));
  });

  it('keeps the message of a refused change of state (422)', async () => {
    answer({ message: 'An event that started cannot go back to draft. Cancel it instead.' }, 422);

    expect(await knowiiApiClient.communities.events.setState('c1', 's1', 'e1', 'draft')).toMatchObject({
      ok: false,
      status: 422,
      message: 'An event that started cannot go back to draft. Cancel it instead.',
    });
  });

  it('duplicates an event with POST and gives the copy', async () => {
    const fetchMock = answer({ data: { ...event, cuid: 'e2', slug: 'weekly-review-office-hour-2', state: 'draft' } }, 201);

    const result = await knowiiApiClient.communities.events.duplicate('c1', 's1', 'e1');

    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/events/e1/duplicate');
    expect(callOf(fetchMock).options.method).toBe('POST');
    expect(callOf(fetchMock).options.body).toBeUndefined();
    expect(result.ok && result.data.slug).toBe('weekly-review-office-hour-2');
  });

  it('deletes an event with DELETE', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 204, json: () => Promise.reject(new Error('no content')) });
    vi.stubGlobal('fetch', fetchMock);

    const result = await knowiiApiClient.communities.events.delete('c1', 's1', 'e1');

    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/events/e1');
    expect(callOf(fetchMock).options.method).toBe('DELETE');
    expect(result.ok).toBe(true);
  });

  describe('the answers (#1515)', () => {
    const noContent = () => {
      const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 204, json: () => Promise.reject(new Error('no content')) });
      vi.stubGlobal('fetch', fetchMock);
      return fetchMock;
    };

    it('gets the answer of the reader, and null when there is none', async () => {
      const fetchMock = answer({ message: 'Your answer', data: { answer: null, updated_at: null } });

      const result = await knowiiApiClient.communities.events.answer.get('c1', 's1', 'e1');

      expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/events/e1/answer');
      expect(callOf(fetchMock).options.method).toBe('GET');
      expect(result).toMatchObject({ ok: true, data: { answer: null, updated_at: null } });
    });

    it('sets the answer with PUT and parses the date', async () => {
      const fetchMock = answer({ message: 'Your answer', data: { answer: 'replay', updated_at: '2026-11-12T10:00:00.000000Z' } });

      const result = await knowiiApiClient.communities.events.answer.set('c1', 's1', 'e1', 'replay');

      expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/events/e1/answer');
      expect(callOf(fetchMock).options.method).toBe('PUT');
      expect(callOf(fetchMock).options.body).toBe(JSON.stringify({ answer: 'replay' }));
      expect(result.ok && result.data.answer).toBe('replay');
      expect(result.ok && result.data.updated_at).toBeInstanceOf(Date);
    });

    it('keeps the words of a refused answer (422), and the field error of an answer without a replay (400)', async () => {
      answer({ message: 'This event is full.' }, 422);
      expect(await knowiiApiClient.communities.events.answer.set('c1', 's1', 'e1', 'yes')).toMatchObject({
        ok: false,
        status: 422,
        message: 'This event is full.',
      });

      answer({ message: 'The provided data is invalid', errors: { answer: ['This event has no replay.'] } }, 400);
      expect(await knowiiApiClient.communities.events.answer.set('c1', 's1', 'e1', 'replay')).toMatchObject({
        ok: false,
        status: 400,
        errors: { answer: ['This event has no replay.'] },
      });
    });

    it('says that the answer is not saved when the request fails', async () => {
      vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('offline')));

      expect(await knowiiApiClient.communities.events.answer.set('c1', 's1', 'e1', 'yes')).toEqual({
        ok: false,
        status: 0,
        message: 'Could not reach the server. Check your connection, then try again.',
        errors: {},
      });
    });

    it('clears the answer with DELETE and accepts the empty answer (204)', async () => {
      const fetchMock = noContent();

      const result = await knowiiApiClient.communities.events.answer.clear('c1', 's1', 'e1');

      expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/events/e1/answer');
      expect(callOf(fetchMock).options.method).toBe('DELETE');
      expect(callOf(fetchMock).options.body).toBeUndefined();
      expect(result.ok).toBe(true);
    });

    it('reads why a live room cannot open, with the way to the plans when there is one (#1910)', async () => {
      const room = {
        open: false,
        session: null,
        opened_at: null,
        opens_at: '2026-11-18T15:00:00.000000Z',
        closes_at: null,
        closes_because: null,
        ended_at: null,
        ended_because: null,
        max_people: 12,
        can_join: true,
        can_run: true,
        can_moderate: false,
        turned_off: [{ what: 'microphone', at: '2026-11-18T16:20:00.123456Z' }],
        access_ends_at: null,
        people: [],
      };
      const read = async (more: object) => {
        answer({ message: 'Room', data: { ...room, ...more } });
        const result = await knowiiApiClient.communities.events.room.get('c1', 's1', 'e1');
        return result.ok ? result.data : null;
      };
      for (const cannot_open of [{ message: 'The room cannot open.', plan_url: '/plan' }, { message: 'The room cannot open.' }]) {
        expect((await read({ cannot_open }))?.cannot_open).toEqual(cannot_open);
      }
      expect(await read({})).not.toHaveProperty('cannot_open');
    });

    it('reads, opens and ends the live room of an event, and acts on the people in it (#1931)', async () => {
      const room = {
        open: true,
        session: 'cksession',
        opened_at: '2026-11-18T16:10:00.000000Z',
        opens_at: '2026-11-18T15:00:00.000000Z',
        closes_at: '2026-11-18T18:20:00.000000Z',
        closes_because: 'booked',
        ended_at: null,
        ended_because: null,
        max_people: 12,
        can_join: true,
        can_run: true,
        can_moderate: true,
        turned_off: [],
        access_ends_at: '2026-11-18T17:00:00.000000Z',
        groups: {
          ...{ id: 'r1', opened_at: '2026-11-18T16:30:00Z', closes_at: '2026-11-18T16:40:00Z', now: '2026-11-18T16:31:00Z' },
          yours: { id: 'g2', number: 2, people: [{ author: event.host, is_there: true }] },
        },
        people: [
          {
            author: event.host,
            runs_room: true,
            microphone: true,
            camera: false,
            screen: false,
            hand_raised_at: '2026-11-18T16:21:00.042000Z',
            in_other_room: true,
            can_remove: false,
          },
        ],
      };
      const base = '/api/v1/communities/c1/spaces/s1/events/e1/room';
      const client = knowiiApiClient.communities.events.room;

      let fetchMock = answer({ message: 'Room', data: room });
      const read = await client.get('c1', 's1', 'e1');
      expect(read.ok && read.data.opened_at).toBeInstanceOf(Date);
      expect(read.ok && read.data.people?.[0]).toMatchObject({ can_remove: false, in_other_room: true });
      expect(read.ok && read.data.groups).toMatchObject({ now: new Date('2026-11-18T16:31:00Z'), yours: { number: 2 } });
      expect(callOf(fetchMock)).toMatchObject({ url: base, options: { method: 'GET' } });
      fetchMock = answer({ message: 'Room', data: room });
      await client.get('c1', 's1', 'e1', 'p1');
      expect(callOf(fetchMock)).toMatchObject({ url: `${base}?place=p1`, options: { method: 'GET' } });

      fetchMock = answer({ message: 'Room', data: { ...room, people: null } }, 201);
      expect(await client.open('c1', 's1', 'e1')).toMatchObject({ ok: true, data: { people: null } });
      expect(callOf(fetchMock)).toMatchObject({ url: `${base}/sessions`, options: { method: 'POST' } });

      fetchMock = answer({ message: 'Room', data: room });
      expect((await client.turnOff('c1', 's1', 'e1', 'u1', 'screen')).ok).toBe(true);
      expect(callOf(fetchMock)).toMatchObject({
        url: `${base}/people/u1`,
        options: { method: 'PATCH', body: JSON.stringify({ screen: false }) },
      });

      fetchMock = noContent();
      expect((await client.setHand('c1', 's1', 'e1', true)).ok).toBe(true);
      expect(callOf(fetchMock)).toMatchObject({ url: `${base}/place`, options: { method: 'PATCH', body: JSON.stringify({ hand: true }) } });
      // The time that our server wrote, to the millisecond
      const until = read.ok ? read.data.people?.[0]?.hand_raised_at : null;
      fetchMock = noContent();
      expect((await client.lowerHands('c1', 's1', 'e1', until as Date)).ok).toBe(true);
      expect(callOf(fetchMock)).toMatchObject({
        url: `${base}/hands`,
        options: { method: 'DELETE', body: JSON.stringify({ until: '2026-11-18T16:21:00.042Z' }) },
      });

      fetchMock = noContent();
      expect((await client.remove('c1', 's1', 'e1', 'u1')).ok).toBe(true);
      expect(callOf(fetchMock)).toMatchObject({ url: `${base}/people/u1`, options: { method: 'DELETE' } });

      fetchMock = noContent();
      expect((await client.end('c1', 's1', 'e1')).ok).toBe(true);
      expect(callOf(fetchMock)).toMatchObject({ url: `${base}/end`, options: { method: 'POST' } });
    });

    it('gets a place in the live room, keeps the words of a refusal, and leaves (#1931)', async () => {
      const client = knowiiApiClient.communities.events.room;
      let fetchMock = answer(
        {
          message: 'Place in the room',
          data: { url: 'wss://rooms.example.com', token: 'a.b.c', expires_at: '2026-11-18T16:12:00.000000Z' },
        },
        201,
      );
      const place = await client.join('c1', 's1', 'e1', { device: 'd1' });
      expect(place.ok && place.data).toMatchObject({ url: 'wss://rooms.example.com', token: 'a.b.c' });
      expect(callOf(fetchMock)).toMatchObject({
        url: '/api/v1/communities/c1/spaces/s1/events/e1/room/place',
        options: { method: 'POST', body: '{"device":"d1"}' },
      });
      // Into a small group, and back to the session (#2049)
      for (const group of [{ id: 'g2', number: 2 }, null]) {
        fetchMock = answer({ message: 'Place', data: { url: 'wss://a', token: 'a', expires_at: '2026-11-18T16:12:00Z', group } }, 201);
        const there = await client.join('c1', 's1', 'e1', { device: 'd1', group: group?.id ?? null });
        expect(there.ok && there.data.group).toEqual(group);
        expect(callOf(fetchMock).options.body).toBe(JSON.stringify({ device: 'd1', group: group?.id ?? null }));
      }

      // The page comes back by itself, and the reader went on with another device (#1934)
      fetchMock = answer({ message: 'You went on with another device.', metadata: { elsewhere: true } }, 409);
      expect(await client.join('c1', 's1', 'e1', { device: 'd1', again: true })).toMatchObject({
        status: 409,
        metadata: { elsewhere: true },
      });
      expect(callOf(fetchMock)).toMatchObject({ options: { body: '{"device":"d1","again":true}' } });

      answer({ message: '12 of 12 places are taken.' }, 422);
      expect(await client.join('c1', 's1', 'e1', { device: 'd1' })).toMatchObject({
        ok: false,
        status: 422,
        message: '12 of 12 places are taken.',
      });

      // The shared screen: who has it, and the call that takes its place (#1934)
      const shared_by = { cuid: 'u2', name: 'Ben Host' };
      answer({ message: 'Ben Host is sharing the screen.', metadata: { shared_by } }, 409);
      expect(await client.setScreen('c1', 's1', 'e1', true)).toMatchObject({
        status: 409,
        message: 'Ben Host is sharing the screen.',
        metadata: { shared_by },
      });
      fetchMock = noContent();
      expect((await client.setScreen('c1', 's1', 'e1', true, 'u2')).ok).toBe(true);
      expect(callOf(fetchMock)).toMatchObject({
        url: '/api/v1/communities/c1/spaces/s1/events/e1/room/place',
        options: { method: 'PATCH', body: '{"screen":true,"instead_of":"u2"}' },
      });
      fetchMock = noContent();
      await client.setScreen('c1', 's1', 'e1', false);
      expect(callOf(fetchMock)).toMatchObject({ options: { body: '{"screen":false}' } });

      fetchMock = noContent();
      expect((await client.leave('c1', 's1', 'e1', { device: 'd1' })).ok).toBe(true);
      expect(callOf(fetchMock)).toMatchObject({ options: { method: 'DELETE', body: '{"device":"d1"}' } });

      // It goes out also when the page closes (#1976)
      fetchMock = noContent();
      expect((await client.giveBack('c1', 's1', 'e1', { expires_at: new Date('2026-11-18T17:02:00.123Z') })).ok).toBe(true);
      expect(callOf(fetchMock)).toMatchObject({
        url: '/api/v1/communities/c1/spaces/s1/events/e1/room/place/unused',
        options: { method: 'DELETE', keepalive: true, body: '{"expires_at":"2026-11-18T17:02:00.123Z"}' },
      });
    });

    it('reads, saves and removes the replay of an event (#1936)', async () => {
      const { replay } = event;
      const { get, save, remove } = knowiiApiClient.communities.events.replay;
      let fetchMock = answer({ message: 'Replay', data: replay });
      expect(await get('c1', 's1', 'e1')).toMatchObject({ ok: true, data: { state: 'absent', team: null } });
      expect(callOf(fetchMock)).toMatchObject({ url: '/api/v1/communities/c1/spaces/s1/events/e1/replay', options: { method: 'GET' } });

      fetchMock = answer({ message: 'Replay', data: replay });
      expect((await save('c1', 's1', 'e1', { published: false, expected_version: 'v1' })).ok).toBe(true);
      expect(callOf(fetchMock)).toMatchObject({
        url: '/api/v1/communities/c1/spaces/s1/events/e1/replay',
        options: { method: 'PATCH', body: JSON.stringify({ published: false, expected_version: 'v1' }) },
      });

      fetchMock = noContent();
      expect((await remove('c1', 's1', 'e1', 'v 1')).ok).toBe(true);
      expect(callOf(fetchMock)).toMatchObject({
        url: '/api/v1/communities/c1/spaces/s1/events/e1/replay?expected_version=v%201',
        options: { method: 'DELETE' },
      });
    });

    it('takes the reader out by the event, somebody else by their name in the replay, and reads the own list (#1941)', async () => {
      const own = {
        event: 'e1',
        title: 'Weekly review',
        starts_at: '2026-11-18T16:00:00.000000Z',
        community: { cuid: 'c1', name: 'Atlas Garden' },
        agreed_at: null,
        taken_out_at: '2026-11-20T09:00:00.000Z',
        taken_out_by_team: false,
        replay: 'none',
        in_the_replay: false,
        in_a_newer_replay: false,
        stays_in_it: false,
        left_out: false,
        can_be_made_again: null,
        is_alone: false,
        kept_by_team: false,
        can_manage_replay: false,
        goes_at: null,
        files_deleted: true,
        can_ask: false,
        request: { sent_at: '2026-11-20T09:00:00.000Z', due_at: '2026-11-27T09:00:00.000Z', answer: null, reason: null },
      };
      const { recordings } = knowiiApiClient.users;
      let fetchMock = answer({ message: 'You are out', data: own });
      expect(await recordings.takeOut('e1')).toMatchObject({ ok: true, data: { taken_out_at: new Date('2026-11-20T09:00:00Z') } });
      expect(callOf(fetchMock)).toMatchObject({ url: '/api/v1/user/recordings/e1', options: { method: 'DELETE' } });

      fetchMock = answer({ message: 'Recordings', data: [own], metadata: { pagination } });
      expect(await recordings.list(20)).toMatchObject({ ok: true, data: { items: [{ event: 'e1' }] } });
      expect(callOf(fetchMock).url).toBe('/api/v1/user/recordings?limit=20&offset=20');

      fetchMock = answer({ message: 'Replay', data: event.replay });
      expect((await knowiiApiClient.communities.events.replay.takeOut('c1', 's1', 'e1', 'u2')).ok).toBe(true);
      expect(callOf(fetchMock)).toMatchObject({
        url: '/api/v1/communities/c1/spaces/s1/events/e1/replay/people/u2',
        options: { method: 'DELETE' },
      });

      fetchMock = answer({ message: 'Sent', data: own });
      expect((await recordings.ask('e1', { at_ms: 1000 })).ok).toBe(true);
      expect(callOf(fetchMock)).toMatchObject({ url: '/api/v1/user/recordings/e1/requests', options: { method: 'POST' } });
      fetchMock = answer({ message: 'Replay', data: event.replay });
      const input = { answer: 'not_in_it', reason: 'No' } as const;
      expect((await knowiiApiClient.communities.events.replay.answer('c1', 's1', 'e1', 'r1', input)).ok).toBe(true);
      const url = '/api/v1/communities/c1/spaces/s1/events/e1/replay/requests/r1';
      expect(callOf(fetchMock)).toMatchObject({ url, options: { method: 'PATCH', body: JSON.stringify(input) } });
    });

    it('gives the replay of now when a change or a removal is about another one (409), and only then', async () => {
      const { save, remove } = knowiiApiClient.communities.events.replay;
      const now = {
        ...event.replay,
        team: {
          state: 'ready',
          source: 'link',
          progress: null,
          reason: null,
          is_recorded: false,
          can_try_again: false,
          recording_until: null,
          missing_ms: null,
          requests: null,
          people: null,
          is_made_again: false,
          has_unwatched_session: false,
          is_full: false,
          made_again_at: null,
          can_be_made_again: null,
          taken_out_at: null,
          goes_at: null,
          next: null,
          url: 'https://example.com',
          video: null,
          film: null,
          version: 'v2',
          members_told: true,
        },
      };
      const calls = [() => save('c1', 's1', 'e1', { published: false, expected_version: 'v1' }), () => remove('c1', 's1', 'e1', 'v1')];
      for (const call of calls) {
        answer({ message: 'It is published now.', data: now }, 409);
        expect(await call()).toMatchObject({
          ok: false,
          status: 409,
          message: 'It is published now.',
          current: { team: { version: 'v2' } },
        });
        answer({ message: 'It is published now.' }, 409);
        expect(await call()).not.toHaveProperty('current');
        answer({ message: 'Remove the replay first.', data: now }, 422);
        expect(await call()).not.toHaveProperty('current');
      }
    });

    it('lists the members of one answer, with the pagination and the three numbers', async () => {
      const members = [
        { cuid: 'u2', name: 'Bea', username: 'bea', avatar_url: null },
        { cuid: 'u3', name: 'Cy', username: 'cy', avatar_url: '/avatars/cy.webp' },
      ];
      const fetchMock = answer({
        message: 'Answers',
        data: members,
        metadata: { pagination: { ...pagination, totalCount: 45 }, counts: { yes: 12, replay: 45, no: 4 } },
      });

      const result = await knowiiApiClient.communities.events.answers.list('c1', 's1', 'e1', 'replay', 20, 20);

      expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/events/e1/answers?answer=replay&limit=20&offset=20');
      expect(callOf(fetchMock).options.method).toBe('GET');
      expect(result).toMatchObject({
        ok: true,
        data: { items: members, pagination: { nextOffset: 20, totalCount: 45 }, counts: { yes: 12, replay: 45, no: 4 } },
      });
    });

    it('lists the first 20 Yes answers by default, and fails without throwing when the numbers are missing', async () => {
      const fetchMock = answer({ data: [], metadata: { pagination } });

      const result = await knowiiApiClient.communities.events.answers.list('c1', 's1', 'e1');

      expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/events/e1/answers?answer=yes&limit=20&offset=0');
      expect(result).toMatchObject({ ok: false, message: 'We could not load the answers. Try again.' });
    });

    it('keeps the status of a refused list: the page closes it for a 403', async () => {
      answer({ message: 'This action is unauthorized.' }, 403);

      expect(await knowiiApiClient.communities.events.answers.list('c1', 's1', 'e1')).toMatchObject({ ok: false, status: 403 });
    });
  });

  it('gives the address of the calendar file of an event (#1515): a link downloads it, no request runs', () => {
    const fetchMock = answer({});

    expect(knowiiApiClient.communities.events.calendarFileUrl('c1', 's1', 'e1')).toBe(
      '/api/v1/communities/c1/spaces/s1/events/e1/calendar-file',
    );
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('lists a page of "Your events" with the scope, the limit and the offset, each event with its community (#1515)', async () => {
    const community = { cuid: 'c1', slug: 'example-community', name: 'Example community' };
    const fetchMock = answer({ message: 'Your events', data: [{ ...event, community }], metadata: { pagination } });

    const result = await knowiiApiClient.users.events.list('past', 20, 40);

    expect(callOf(fetchMock).url).toBe('/api/v1/user/events?scope=past&limit=20&offset=40');
    expect(callOf(fetchMock).options.method).toBe('GET');
    expect(result.ok && result.data.items[0]?.community).toEqual(community);
    expect(result.ok && result.data.pagination.nextOffset).toBe(20);
  });

  it('lists the first 20 upcoming events of "Your events" by default, and gives the message of a refusal', async () => {
    const fetchMock = answer({ data: [], metadata: { pagination: { ...pagination, nextOffset: null, totalCount: 0 } } });

    const result = await knowiiApiClient.users.events.list('upcoming');

    expect(callOf(fetchMock).url).toBe('/api/v1/user/events?scope=upcoming&limit=20&offset=0');
    expect(result.ok && result.data.items).toEqual([]);

    answer({ message: 'Unauthenticated.' }, 401);
    const refused = await knowiiApiClient.users.events.list('upcoming');
    expect(refused.ok).toBe(false);
  });
});

describe('the calls of the comments of an event (#1516)', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  const subject = { communityCuid: 'c1', spaceCuid: 's1', eventCuid: 'e1' };
  const comment = {
    cuid: 'k1',
    body: 'See you there',
    body_html: '<p>See you there</p>',
    parent_cuid: null,
    deleted: false,
    author: { cuid: 'u1', name: 'Ada', username: 'ada', avatar_url: null },
    reactions: [],
    replies: [],
    edited_at: null,
    created_at: '2026-11-10T10:00:00.000000Z',
    updated_at: '2026-11-10T10:00:00.000000Z',
  };

  it('uses the six addresses of the comments of an event, never a reaction on the event itself', async () => {
    const base = '/api/v1/communities/c1/spaces/s1/events/e1/comments';
    const calls: [string, string][] = [];
    const run = async (body: unknown, call: () => Promise<unknown>, status = 200) => {
      const fetchMock = answer(body, status);
      await call();
      calls.push([callOf(fetchMock).options.method, callOf(fetchMock).url]);
    };

    await run({ data: [comment] }, () => knowiiApiClient.communities.comments.list(subject));
    await run(
      { data: comment },
      () => knowiiApiClient.communities.comments.create(subject, { body: 'See you there', parent_cuid: null }, { value: '' }),
      201,
    );
    await run({ data: comment }, () => knowiiApiClient.communities.comments.update(subject, 'k1', { body: 'Changed' }));
    await run(null, () => knowiiApiClient.communities.comments.delete(subject, 'k1'), 204);
    await run(reactionAnswers['the first reaction'], () =>
      knowiiApiClient.communities.reactions.toggle({ ...subject, commentCuid: 'k1' }, '👍'),
    );
    await run(reactionAnswers['who reacted'], () => knowiiApiClient.communities.reactions.whoReacted({ ...subject, commentCuid: 'k1' }));

    expect(calls).toEqual([
      // One page of the comments (ADR 0073)
      ['GET', `${base}?limit=100&offset=0`],
      ['POST', base],
      ['PATCH', `${base}/k1`],
      ['DELETE', `${base}/k1`],
      ['POST', `${base}/k1/reactions`],
      ['GET', `${base}/k1/reactions`],
    ]);
  });

  it('gives the lines whose last comment is on the page (#1853)', async () => {
    const pagination = { limit: 100, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: 1 };
    const unseenNotifications = [{ cuid: 'n1', updated_at: '2026-12-20T10:00:00Z' }];
    answer({ data: [{ ...comment, deleted_at: null }], metadata: { totalCount: 1, pagination, unseenNotifications } });

    const result = await knowiiApiClient.communities.comments.list(subject);

    expect(result).toMatchObject({ ok: true, data: { pagination, unseenNotifications } });
  });

  it('keeps the addresses of the comments of a post and of a resource', async () => {
    let fetchMock = answer({ data: [] });
    await knowiiApiClient.communities.comments.list({ communityCuid: 'c1', spaceCuid: 's1', postCuid: 'p1' });
    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/posts/p1/comments?limit=100&offset=0');

    fetchMock = answer({ data: [] });
    await knowiiApiClient.communities.comments.list({ communityCuid: 'c1', spaceCuid: 's1', resourceCuid: 'r1' }, 200);
    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/resources/r1/comments?limit=100&offset=200');

    fetchMock = answer({ data: [] });
    await knowiiApiClient.communities.comments.pageOf({ communityCuid: 'c1', spaceCuid: 's1', postCuid: 'p1' }, 'x1');
    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/posts/p1/comments?limit=100&comment=x1');
  });
});

describe('the live rooms (#1933)', () => {
  afterEach(() => vi.unstubAllGlobals());

  it('keeps the next free times of a refusal, for the three calls that book the rooms', async () => {
    const metadata = { free_starts: ['2026-11-18T16:30:00Z'] };
    const refusal = { ok: false, status: 422, message: 'The rooms are not free at this time.', errors: {}, isRule: true, metadata };
    for (const call of [
      () => knowiiApiClient.communities.events.create('c1', 's1', input),
      () => knowiiApiClient.communities.events.update('c1', 's1', 'e1', { has_room: true }),
      () => knowiiApiClient.communities.events.setState('c1', 's1', 'e1', 'published'),
    ]) {
      answer({ message: refusal.message, metadata }, 422);
      expect(await call()).toEqual(refusal);
      answer({ message: 'Event', data: event });
      expect(await call()).toMatchObject({ ok: true, data: { cuid: 'e1' } });
    }
  });

  it('turns the camera of the reader on and off', async () => {
    for (const isOn of [true, false]) {
      const fetchMock = answer(null, 204);
      expect(await knowiiApiClient.communities.events.room.setCamera('c1', 's1', 'e1', isOn)).toMatchObject({ ok: true });
      const [url, request] = fetchMock.mock.calls[0] as [string, RequestInit];
      expect(url).toBe('/api/v1/communities/c1/spaces/s1/events/e1/room/place');
      expect(request.method).toBe('PATCH');
      expect(request.body).toBe(JSON.stringify({ camera: isOn }));
    }
  });

  it('reads why the room closes, and why its last session ended', async () => {
    const room = {
      open: true,
      session: 'cksession',
      opened_at: '2026-11-18T15:50:00Z',
      opens_at: '2026-11-18T15:00:00Z',
      closes_at: '2026-11-18T16:20:00Z',
      closes_because: 'no_host',
      ended_at: null,
      ended_because: null,
      max_people: 12,
      can_join: true,
      can_run: false,
      can_moderate: false,
      turned_off: [{ what: 'microphone', at: '2026-11-18T16:20:00.123456Z' }],
      access_ends_at: null,
      people: [],
    };
    answer({ message: 'Room', data: room });
    expect(await knowiiApiClient.communities.events.room.get('c1', 's1', 'e1')).toMatchObject({
      ok: true,
      data: { closes_because: 'no_host' },
    });
    answer({
      message: 'Room',
      data: {
        ...room,
        open: false,
        session: null,
        opened_at: null,
        closes_at: null,
        closes_because: null,
        ended_at: '2026-11-18T16:20:00Z',
        ended_because: 'team',
      },
    });
    expect(await knowiiApiClient.communities.events.room.get('c1', 's1', 'e1')).toMatchObject({
      ok: true,
      data: { ended_at: new Date('2026-11-18T16:20:00Z'), ended_because: 'team' },
    });
  });
});
