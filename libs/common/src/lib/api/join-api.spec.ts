import { afterEach, describe, expect, it, vi } from 'vitest';
import { communityJoinMetadataSchema } from '../types/member.schema';
import { knowiiApiClient } from './knowii-api-client';

function answer(body: unknown, status = 201) {
  const fetchMock = vi.fn().mockResolvedValue({ ok: status < 400, status, json: () => Promise.resolve(body) });
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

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

  it('joins through an invite link with the address of the link', async () => {
    const fetchMock = answer({ message: 'Community joined' });

    const result = await knowiiApiClient.inviteLinks.join('t0k3n');

    expect(requestOf(fetchMock).path).toBe('/api/v1/invite-links/t0k3n/membership');
    expect(requestOf(fetchMock).init.method).toBe('POST');
    // An answer without the community and its metadata is a failure
    expect(result.ok).toBe(false);
  });

  it('reads the page after the join only as a path of this instance', () => {
    const parse = (landing: unknown) => communityJoinMetadataSchema.safeParse({ hidden_from_member_list: false, landing }).success;

    expect(parse('/community/atlas')).toBe(true);
    expect(parse('/community/atlas/space/welcome')).toBe(true);
    expect(parse('//elsewhere.example/community/atlas')).toBe(false);
    expect(parse('/\\elsewhere.example')).toBe(false);
    expect(parse('https://elsewhere.example/community/atlas')).toBe(false);
    expect(parse('javascript:alert(1)')).toBe(false);
    expect(parse('community/atlas')).toBe(false);
    expect(parse('')).toBe(false);
    expect(parse(undefined)).toBe(false);
  });
});
