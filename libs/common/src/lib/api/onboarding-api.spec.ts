import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';

// The shape that OnboardingResource.php sends
const setting = {
  access_groups: [{ cuid: 'g1', name: 'Free tier', fed_by_rule: false }],
  landing_space: { cuid: 's1', name: 'Welcome', slug: 'welcome', type: 'discussion', visibility: 'members' },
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

describe('the calls of the setting "New members" (#1398, ADR 0083)', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('reads the setting, with and without a landing space', async () => {
    const fetchMock = answer({ message: 'Setting of new members', data: setting });

    const result = await knowiiApiClient.communities.onboarding.get('c1');

    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/onboarding');
    expect(callOf(fetchMock).options.method).toBe('GET');
    expect(result).toMatchObject({ ok: true, data: setting });

    answer({ message: 'Setting of new members', data: { access_groups: [], landing_space: null } });
    expect(await knowiiApiClient.communities.onboarding.get('c1')).toMatchObject({ ok: true, data: { landing_space: null } });
  });

  it('replaces both fields with one PUT: the community home is null, and it is sent', async () => {
    const fetchMock = answer({ message: 'Setting of new members saved', data: { access_groups: [], landing_space: null } });

    await knowiiApiClient.communities.onboarding.update('c1', { access_groups: [], landing_space: null });

    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/onboarding');
    expect(callOf(fetchMock).options.method).toBe('PUT');
    expect(JSON.parse(callOf(fetchMock).options.body ?? '')).toEqual({ access_groups: [], landing_space: null });
  });

  it('sends the setting that it read, and a 409 gives the setting of now', async () => {
    const refusal = { message: 'Another person changed this setting', data: setting };
    const fetchMock = answer(refusal, 409);
    const input = { access_groups: [], landing_space: null, expected: { access_groups: ['g2'], landing_space: null } };

    const result = await knowiiApiClient.communities.onboarding.update('c1', input);

    expect(JSON.parse(callOf(fetchMock).options.body ?? '')).toEqual(input);
    expect(result).toEqual({ ok: false, status: 409, message: refusal.message, errors: {}, isRule: true, current: setting });

    // Only a 409 holds it
    answer(refusal, 422);
    expect(await knowiiApiClient.communities.onboarding.update('c1', input)).not.toHaveProperty('current');
    answer({ message: refusal.message }, 409);
    expect(await knowiiApiClient.communities.onboarding.update('c1', input)).not.toHaveProperty('current');
  });

  it('keeps the place of a refused group in the list', async () => {
    answer({ message: 'The request is invalid', errors: { 'access_groups.1': ['No'], landing_space: ['Not this one'] } }, 400);

    expect(await knowiiApiClient.communities.onboarding.update('c1', { access_groups: ['g1', 'g2'], landing_space: 's1' })).toMatchObject({
      ok: false,
      errors: { 'access_groups.1': ['No'], landing_space: ['Not this one'] },
    });
  });
});
