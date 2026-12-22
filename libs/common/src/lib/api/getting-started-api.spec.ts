import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';

// The shape that GettingStartedResource.php sends
const card = {
  state: 'open',
  steps: [
    { key: 'profile', done: true },
    {
      key: 'landing_space',
      done: false,
      space: { cuid: 's1', name: 'Welcome', slug: 'welcome', type: 'discussion', can_contribute: true },
    },
    { key: 'first_post', done: false },
  ],
  done_count: 1,
  total: 3,
  all_done: false,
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

describe('the calls of the "Getting started" card (#1398, ADR 0083)', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('reads the card of a community, with two or three steps', async () => {
    const fetchMock = answer({ message: 'Getting started', data: card });

    expect(await knowiiApiClient.communities.gettingStarted.get('c1')).toMatchObject({ ok: true, data: card });
    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/getting-started');
    expect(callOf(fetchMock).options.method).toBe('GET');

    const two = { ...card, steps: [card.steps[0], card.steps[2]], total: 2 };
    answer({ message: 'Getting started', data: two });
    expect(await knowiiApiClient.communities.gettingStarted.get('c1')).toMatchObject({ ok: true, data: two });
  });

  it('sends the wanted state with PATCH', async () => {
    const fetchMock = answer({ message: 'Getting started saved', data: { ...card, state: 'hidden' } });

    expect(await knowiiApiClient.communities.gettingStarted.update('c1', 'hidden')).toMatchObject({ ok: true, data: { state: 'hidden' } });
    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/getting-started');
    expect(callOf(fetchMock).options.method).toBe('PATCH');
    expect(JSON.parse(callOf(fetchMock).options.body ?? '')).toEqual({ state: 'hidden' });
  });

  it('gives the words of a refusal', async () => {
    answer({ message: 'Getting started is done' }, 422);

    expect(await knowiiApiClient.communities.gettingStarted.update('c1', 'hidden')).toMatchObject({
      ok: false,
      status: 422,
      message: 'Getting started is done',
    });
  });

  it('reads the open cards of the account: only the first has its steps', async () => {
    const cards = [
      { ...card, community: { cuid: 'c1', name: 'Garden', slug: 'garden' } },
      { state: 'open', community: { cuid: 'c2', name: 'Kitchen', slug: 'kitchen' } },
    ];
    const fetchMock = answer({ message: 'Getting started', data: cards });

    expect(await knowiiApiClient.users.gettingStarted()).toMatchObject({ ok: true, data: cards });
    expect(callOf(fetchMock).url).toBe('/api/v1/user/getting-started');
  });
});
