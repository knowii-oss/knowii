import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';
import type { LockScreenUpdateInput } from '../types/space-lock-screen.schema';

// The shape that SpaceLockScreenResource.php sends to the writers of a lock screen
const lockScreen = {
  space: { cuid: 's1', name: 'Advanced course', slug: 'advanced-course', emoji: '', type: 'course', space_group_cuid: 'g1', locked: true },
  title: 'Join the advanced course',
  body_html: '<p>Six weeks.</p>',
  image: null,
  ways_in: [{ name: 'Buy the course', text: '', url: 'https://shop.example.com/course' }],
  body: 'Six weeks.',
  image_upload_cuid: null,
  show_locked: true,
  updated_at: '2026-12-20T10:00:00.000000Z',
};

const input: LockScreenUpdateInput = {
  show_locked: true,
  title: 'Join the advanced course',
  body: 'Six weeks.',
  image_upload_cuid: null,
  image_alt: null,
  ways_in: [{ name: 'Buy the course', text: '', url: 'https://shop.example.com/course' }],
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

describe('the lock screen calls (#1421, ADR 0082)', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('replaces the whole lock screen and the switch with one PUT, and parses the answer of its writers', async () => {
    const fetchMock = answer({ message: 'Lock screen saved', data: lockScreen });

    const result = await knowiiApiClient.communities.spaces.lockScreen.update('c1', 's1', input);

    expect(callOf(fetchMock).url).toBe('/api/v1/communities/c1/spaces/s1/lock-screen');
    expect(callOf(fetchMock).options.method).toBe('PUT');
    expect(JSON.parse(callOf(fetchMock).options.body ?? '')).toEqual(input);
    expect(result.ok && result.data.show_locked).toBe(true);
    expect(result.ok && result.data.body).toBe('Six weeks.');
  });

  it('keeps the key of each field of a refusal, the place of a way in too', async () => {
    answer(
      {
        message: 'The request is invalid',
        errors: {
          'ways_in.1.url': ['The ways in.1.url field must be a valid URL.'],
          show_locked: ['Only a space for access groups can be shown with a lock'],
        },
      },
      400,
    );

    const result = await knowiiApiClient.communities.spaces.lockScreen.update('c1', 's1', input);

    expect(result).toMatchObject({
      ok: false,
      status: 400,
      errors: {
        'ways_in.1.url': ['The ways in.1.url field must be a valid URL.'],
        show_locked: ['Only a space for access groups can be shown with a lock'],
      },
    });
  });
});

describe('the Markdown preview', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('asks for a preview without video players when told, as the save of a lock screen renders it', async () => {
    const fetchMock = answer({ data: { html: '<p>x</p>' } });

    expect(await knowiiApiClient.markdown.preview('x', undefined, 'c1', { videos: false })).toBe('<p>x</p>');
    expect(JSON.parse(callOf(fetchMock).options.body ?? '')).toEqual({ markdown: 'x', community_cuid: 'c1', videos: false });
  });

  it('sends no option otherwise: the other texts keep their players', async () => {
    const fetchMock = answer({ data: { html: '<p>x</p>' } });

    await knowiiApiClient.markdown.preview('x');

    expect(JSON.parse(callOf(fetchMock).options.body ?? '')).toEqual({ markdown: 'x', community_cuid: null });
  });
});
