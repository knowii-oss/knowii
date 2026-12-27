import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';

function answer(body: unknown, status = 200) {
  const fetchMock = vi.fn().mockResolvedValue({ ok: status < 400, status, json: () => Promise.resolve(body) });
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

describe('the features of the instance (#1908, ADR 0087)', () => {
  afterEach(() => vi.unstubAllGlobals());

  it('reads the names that exist', async () => {
    const fetchMock = answer({ message: '', data: { features: ['programs'] } });

    expect(await knowiiApiClient.features.list()).toMatchObject({ ok: true, data: { features: ['programs'] } });
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/v1/features');
    expect((fetchMock.mock.calls[0]?.[1] as { method: string }).method).toBe('GET');
  });

  it('leaves out a name of a newer instance, and refuses an answer without a list', async () => {
    answer({ message: '', data: { features: ['of_tomorrow', 'rooms', 'programs'] } });
    expect(await knowiiApiClient.features.list()).toMatchObject({ ok: true, data: { features: ['programs', 'rooms'] } });

    answer({ message: '', data: {} });
    expect(await knowiiApiClient.features.list()).toMatchObject({ ok: false });
  });
});
