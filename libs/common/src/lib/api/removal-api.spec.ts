import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';

const reason = { ground: 'policy_spam', note: 'Only links' } as const;
const { communities, resources } = knowiiApiClient;

/**
 * Sends the request and gives its method, address and body
 */
async function sent(request: () => Promise<unknown>) {
  const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 204, json: () => Promise.resolve(null) });
  vi.stubGlobal('fetch', fetchMock);
  await request();
  const [address, options] = fetchMock.mock.calls[0] as [string, { method: string; body?: string }];
  return [options.method, address, options.body === undefined ? undefined : (JSON.parse(options.body) as unknown)];
}

describe('a delete with the rule and the note (#1394)', () => {
  afterEach(() => vi.unstubAllGlobals());

  const comment = { communityCuid: 'c1', spaceCuid: 's1', postCuid: 'p1' };

  it.each([
    ['a post', () => communities.posts.delete('c1', 's1', 'p1', reason), '/spaces/s1/posts/p1'],
    ['a comment', () => communities.comments.delete(comment, 'k1', reason), '/spaces/s1/posts/p1/comments/k1'],
    ['a chat message', () => communities.chat.delete('c1', 's1', 'm1', reason), '/spaces/s1/messages/m1'],
    ['a resource', () => resources.delete('c1', 's1', 'r1', reason), '/spaces/s1/resources/r1'],
    ['an event', () => communities.events.delete('c1', 's1', 'e1', reason), '/spaces/s1/events/e1'],
    ['a member', () => communities.members.remove('c1', 'u1', reason), '/members/u1'],
  ])('%s', async (_kind, request, address) => {
    expect(await sent(request)).toEqual(['DELETE', `/api/v1/communities/c1${address}`, reason]);
  });

  it.each([
    ['a post', () => communities.posts.delete('c1', 's1', 'p1')],
    ['a comment', () => communities.comments.delete(comment, 'k1')],
    ['a chat message', () => communities.chat.delete('c1', 's1', 'm1')],
    ['a resource', () => resources.delete('c1', 's1', 'r1')],
    ['an event', () => communities.events.delete('c1', 's1', 'e1')],
    ['a member', () => communities.members.remove('c1', 'u1')],
  ])('%s without a reason sends no body', async (_kind, request) => {
    expect((await sent(request))[2]).toBeUndefined();
  });
});
