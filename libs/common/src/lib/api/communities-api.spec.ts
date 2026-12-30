import { afterEach, describe, expect, it, vi } from 'vitest';
import { ownershipOfferSchema } from '../types/community.schema';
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

describe('the question to a new owner (#1910)', () => {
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

    await knowiiApiClient.communities.askNewOwner('c1', { member: 'u', password: 'secret', ...more });

    expect(new URL(fetchMock.mock.calls[0]?.[0] as string, 'https://knowii.example.com').pathname).toBe(
      '/api/v1/communities/c1/ownership-offer',
    );
    const options = fetchMock.mock.calls[0]?.[1] as RequestInit;
    expect(options.method).toBe('POST');
    expect(JSON.parse(options.body as string)).toEqual({ member: 'u', password: 'secret', ...sent });
  });

  it('is read as the owner gets it, and as the person who is asked gets it', async () => {
    const question = {
      cuid: 'q1',
      owner: { cuid: 'o', name: 'Olivia', username: 'olivia' },
      member: { cuid: 'u', name: 'Ursula', username: 'ursula' },
      accept_member_role: false,
      created_at: '2026-12-30T09:00:00.000000Z',
      ends_at: '2027-01-06T09:00:00.000000Z',
    };
    answer(201, { data: question });
    expect(await knowiiApiClient.communities.askNewOwner('c1', { member: 'u', password: 'secret' })).toMatchObject({
      ok: true,
      data: question,
    });

    for (const more of [
      { refusal: null, owned_max: null },
      { refusal: 'Confirm your email address first.', owned_max: 10 },
    ]) {
      expect(ownershipOfferSchema.parse({ ...question, ...more })).toEqual({ ...question, ...more });
    }
  });

  it('gives the community to the person who said yes', async () => {
    const garden = {
      cuid: 'c1',
      name: 'Atlas Garden',
      slug: 'atlas-garden',
      description: 'Notes and maps',
      visibility: 'private',
      created_at: '2026-12-01T09:00:00.000000Z',
      updated_at: '2026-12-30T09:00:00.000000Z',
    };
    answer(200, { data: garden });
    expect(await knowiiApiClient.communities.becomeOwner('c1', 'q1')).toMatchObject({
      ok: true,
      data: { cuid: 'c1', slug: 'atlas-garden' },
    });
  });

  it('is answered with a yes, or ended, at addresses of its own', async () => {
    const calls = [
      {
        call: () => knowiiApiClient.communities.becomeOwner('c1', 'q1'),
        method: 'POST',
        path: '/api/v1/communities/c1/ownership-offer/acceptance',
      },
      {
        call: () => knowiiApiClient.communities.endOwnershipOffer('c1', 'q1'),
        method: 'DELETE',
        path: '/api/v1/communities/c1/ownership-offer',
      },
    ];
    for (const { call, method, path } of calls) {
      const fetchMock = answer(409, { message: 'This question is over' });
      expect(await call()).toMatchObject({ ok: false, status: 409 });
      expect(new URL(fetchMock.mock.calls[0]?.[0] as string, 'https://knowii.example.com').pathname).toBe(path);
      const options = fetchMock.mock.calls[0]?.[1] as RequestInit;
      expect(options.method).toBe(method);
      expect(JSON.parse(options.body as string)).toEqual({ offer: 'q1' });
    }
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
