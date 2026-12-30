import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';

function answer(status: number, body: unknown = {}) {
  const fetchMock = vi.fn().mockResolvedValue({ ok: status < 400, status, json: () => Promise.resolve(body) });
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

describe('the plan of a community (#1910)', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('is read at its address', async () => {
    const fetchMock = answer(404, { message: 'Not found' });

    expect((await knowiiApiClient.communities.plan('c1')).ok).toBe(false);
    expect(new URL(fetchMock.mock.calls[0]?.[0] as string, 'https://knowii.example.com').pathname).toBe('/api/v1/communities/c1/plan');
  });
});

describe('the transfer of a community', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it.each([
    ['an owner who stays an admin', {}, {}],
    ['an owner who read that they become a member (#1910)', { accept_member_role: true }, { accept_member_role: true }],
    ['an owner with a second factor', { code: '123456' }, { code: '123456' }],
    ['a field for the code that is empty', { code: '' }, {}],
  ])('sends the new owner, the password and what the owner said: %s', async (_case, more, sent) => {
    const fetchMock = answer(422, { message: 'Invalid' });

    await knowiiApiClient.communities.transferOwnership('c1', { member: 'u', password: 'secret', ...more });

    expect(new URL(fetchMock.mock.calls[0]?.[0] as string, 'https://knowii.example.com').pathname).toBe('/api/v1/communities/c1/ownership');
    const options = fetchMock.mock.calls[0]?.[1] as RequestInit;
    expect(options.method).toBe('POST');
    expect(JSON.parse(options.body as string)).toEqual({ member: 'u', password: 'secret', ...sent });
  });
});

describe('the deletion of a community', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('names the community in the body of the request, for the check of the server', async () => {
    const fetchMock = answer(204);

    const deleted = await knowiiApiClient.communities.delete({ community: { cuid: 'c1' }, name: 'Knowledge Builders' });

    expect(deleted.ok).toBe(true);
    expect(new URL(fetchMock.mock.calls[0]?.[0] as string, 'https://knowii.example.com').pathname).toBe('/api/v1/communities/c1');
    const options = fetchMock.mock.calls[0]?.[1] as RequestInit;
    expect(options.method).toBe('DELETE');
    expect(JSON.parse(options.body as string)).toEqual({ name: 'Knowledge Builders' });
  });

  it('gives the words of the server when it refuses, for example for another name', async () => {
    answer(422, { message: 'Invalid', errors: { name: ['Give the name of the community to delete it'] } });

    expect(await knowiiApiClient.communities.delete({ community: { cuid: 'c1' }, name: 'Another name' })).toEqual({
      ok: false,
      status: 422,
      message: 'Invalid',
      errors: { name: ['Give the name of the community to delete it'] },
      isRule: true,
    });
  });

  it('gives an error, never an exception, without a network', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')));

    expect(await knowiiApiClient.communities.delete({ community: { cuid: 'c1' }, name: 'Knowledge Builders' })).toMatchObject({
      ok: false,
      message: 'Could not reach the server. Check your connection, then try again.',
    });
  });
});
