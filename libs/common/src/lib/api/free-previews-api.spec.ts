import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';

// What PageResource.php sends to a person who manages the pages
const page = {
  cuid: 'p1',
  kind: 'page',
  title: 'What a text is for',
  slug: 'what-a-text-is-for',
  position: 0,
  body: null,
  body_html: null,
  video: null,
  has_quiz: false,
  free_preview: true,
  created_at: '2026-12-20T10:00:00.000000Z',
  updated_at: '2026-12-20T10:00:00.000000Z',
};

describe('the mark "Free preview" of a page (#1881, ADR 0086)', () => {
  afterEach(() => vi.unstubAllGlobals());

  it.each([
    [true, 'PUT'],
    [false, 'DELETE'],
  ])('sends %s with %s, and gives the page of the answer', async (isFree, method) => {
    const fetchMock = vi
      .fn()
      .mockResolvedValue({ ok: true, status: 200, json: () => Promise.resolve({ message: '', data: { ...page, free_preview: isFree } }) });
    vi.stubGlobal('fetch', fetchMock);

    const result = await knowiiApiClient.communities.pages.setFreePreview('c1', 's1', 'p1', isFree);

    expect(fetchMock).toHaveBeenCalledExactlyOnceWith(
      '/api/v1/communities/c1/spaces/s1/pages/p1/free-preview',
      expect.objectContaining({ method }),
    );
    expect(result.ok && result.data.free_preview).toBe(isFree);
  });
});
