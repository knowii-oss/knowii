import { afterEach, describe, expect, it, vi } from 'vitest';
import { communityJoinMetadataSchema } from '../types/member.schema';
import { knowiiApiClient } from './knowii-api-client';

function answer(body: unknown, status = 201) {
  const fetchMock = vi.fn().mockResolvedValue({ ok: status < 400, status, json: () => Promise.resolve(body) });
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

// The shape of a community as a member reads it (CommunityResource.php)
const COMMUNITY = {
  cuid: 'tz4a98xxat96iws9zmbrgj3a',
  created_at: '2026-12-20T10:00:00.000000Z',
  updated_at: '2026-12-20T10:00:00.000000Z',
  name: 'Atlas',
  description: '',
  visibility: 'private',
  slug: 'atlas',
  is_member: true,
};

const requestOf = (fetchMock: ReturnType<typeof answer>) => {
  const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
  return { path: new URL(url, 'https://knowii.example.com').pathname, init };
};

describe('the joins and the page after a join (#1398)', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('sends the page of the person with the open join', async () => {
    const fetchMock = answer({ message: 'Community joined' });

    await knowiiApiClient.communities.members.join('c1', '/community/atlas/space/talk/post/hello');

    const { path, init } = requestOf(fetchMock);
    expect(path).toBe('/api/v1/communities/c1/membership');
    expect(init.method).toBe('POST');
    expect(JSON.parse(init.body as string)).toEqual({ from: '/community/atlas/space/talk/post/hello' });
  });

  it('sends no body with an open join without a page', async () => {
    const fetchMock = answer({ message: 'Community joined' });

    await knowiiApiClient.communities.members.join('c1');

    expect(requestOf(fetchMock).init.body).toBeUndefined();
  });

  it('joins through an invite link with the address of the link, and reads the community and the page after the join', async () => {
    const fetchMock = answer({
      message: 'Community joined',
      data: COMMUNITY,
      metadata: { hidden_from_member_list: true, landing: '/community/atlas/space/welcome' },
    });

    const result = await knowiiApiClient.inviteLinks.join('t0k3n');

    expect(requestOf(fetchMock).path).toBe('/api/v1/invite-links/t0k3n/membership');
    expect(requestOf(fetchMock).init.method).toBe('POST');
    expect(requestOf(fetchMock).init.body).toBeUndefined();
    expect(result.ok && result.data.community.slug).toBe('atlas');
    expect(result.ok && result.data.metadata).toEqual({ hidden_from_member_list: true, landing: '/community/atlas/space/welcome' });
  });

  it('reads the page after the join with the question of the link, and nothing else after the path', async () => {
    const joined = async (landing: string) => {
      answer({ message: 'Community joined', data: COMMUNITY, metadata: { hidden_from_member_list: false, landing } });
      const result = await knowiiApiClient.communities.members.join('c1');
      return result.ok && 'metadata' in result.data ? result.data.metadata.landing : null;
    };

    for (const question of ['ada', 'atomic notes', 'https://other.example:80/?a=b&c#d', '\u00e9t\u00e9 ~ 100%']) {
      const landing = `/community/atlas/search?query=${encodeURIComponent(question)}`;
      expect(await joined(landing)).toBe(landing);
    }
    for (const landing of [
      '/community/atlas/search?next=ada',
      '/community/atlas/search?query=a&next=b',
      '/community/atlas/search?query=a#b',
    ]) {
      expect(await joined(landing)).toBeNull();
    }
  });

  it('refuses an answer of a join without the metadata of the join', async () => {
    answer({ message: 'Community joined', data: COMMUNITY, metadata: { hidden_from_member_list: false } });

    expect((await knowiiApiClient.inviteLinks.join('t0k3n')).ok).toBe(false);
    expect((await knowiiApiClient.communities.members.join('c1')).ok).toBe(false);
  });

  it('gives the page to open with the refusal of a member, and only a path of this instance (#1883)', async () => {
    const refusal = { message: 'You are already a member of this community', errors: {} };
    const joined = async (metadata: unknown) => {
      answer({ ...refusal, metadata }, 422);
      return knowiiApiClient.communities.members.join('c1');
    };

    const landing = '/community/atlas/program/first-steps';
    expect(await joined({ landing })).toEqual({ ok: false, status: 422, ...refusal, isRule: true, landing });
    for (const metadata of [undefined, null, {}, { landing: '//elsewhere.example' }]) {
      expect(await joined(metadata)).toEqual({ ok: false, status: 422, ...refusal, isRule: true });
    }
  });

  it('gives the end of a pause of the joins with its refusal, and nothing of an answer that has another form (#1910)', async () => {
    const refused = async (metadata: unknown) => {
      answer({ message: 'Nobody new can join Atlas until 6 January 2031, 13:05.', metadata }, 422);
      return knowiiApiClient.communities.members.join('c1');
    };
    const until = '2031-01-06T13:05:27Z';
    expect(await refused({ reason: 'joins_paused', until })).toMatchObject({ ok: false, status: 422, pausedUntil: until });
    for (const metadata of [undefined, { reason: 'joins_paused' }, { reason: 'other', until }]) {
      expect(await refused(metadata)).not.toHaveProperty('pausedUntil');
    }
  });

  it('starts and ends a pause of the joins without a body, and reads its end on the community (#1910)', async () => {
    const until = '2031-01-06T13:05:27Z';
    const started = answer({ message: 'Nobody new can join for 7 days', data: { ...COMMUNITY, joins_paused_until: until } }, 200);
    expect(await knowiiApiClient.communities.pauseJoins('c1')).toMatchObject({ ok: true, data: { joins_paused_until: until } });
    expect(requestOf(started).path).toBe('/api/v1/communities/c1/join-pause');
    expect(requestOf(started).init.method).toBe('PUT');
    expect(requestOf(started).init.body).toBeUndefined();

    const ended = answer({ message: 'People can join again', data: COMMUNITY }, 200);
    const result = await knowiiApiClient.communities.endJoinPause('c1');
    expect(result.ok && result.data.joins_paused_until).toBeUndefined();
    expect(result.ok).toBe(true);
    expect(requestOf(ended).path).toBe('/api/v1/communities/c1/join-pause');
    expect(requestOf(ended).init.method).toBe('DELETE');

    // When the server fails, the words are the ones of the button
    answer({}, 500);
    expect(await knowiiApiClient.communities.pauseJoins('c1')).toMatchObject({ message: 'We could not start the pause. Try again.' });
    expect(await knowiiApiClient.communities.endJoinPause('c1')).toMatchObject({ message: 'We could not end the pause. Try again.' });
  });

  it('reads the page after the join only as a path of slugs and of the words of the routes', () => {
    const parse = (landing: unknown) => communityJoinMetadataSchema.safeParse({ hidden_from_member_list: false, landing }).success;

    for (const path of ['/community/atlas', '/community/atlas-2/space/welcome', '/community/atlas/space/talk/post/hello-world-3']) {
      expect(parse(path), path).toBe(true);
    }
    for (const value of [
      '',
      '/',
      'community/atlas',
      '//elsewhere.example/community/atlas',
      '/\\elsewhere.example',
      'https://elsewhere.example/community/atlas',
      'javascript:alert(1)',
      '/community//atlas',
      '/community/atlas/',
      '/community/../atlas',
      '/community/Atlas',
      '/community/atlas?tab=about',
      '/community/atlas#top',
      '/community/%2F%2Felsewhere.example',
      '/community/a%2fb',
      ' /community/atlas',
      '/community/atlas ',
      '/community/at las',
      '/community/atlas\n',
      '/community/\natlas',
      '/community/at\tlas',
      '/community/atlas\u0000',
      '/community/at\u0007las',
      '/community/atl\u00e1s',
      undefined,
      42,
    ]) {
      expect(parse(value), JSON.stringify(value)).toBe(false);
    }
  });
});
