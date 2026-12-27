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

  it('sends several changes in one request, and gives what a member without access gets of each page', async () => {
    const data = [{ cuid: 'p1', page_access: { access: 'free', space_name: 'Writing course', can_set_free_preview: true } }];
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 200, json: () => Promise.resolve({ message: '', data }) });
    vi.stubGlobal('fetch', fetchMock);
    const pages = [{ cuid: 'p1', free_preview: true }];

    const result = await knowiiApiClient.communities.freePreviews.change('c1', pages);

    expect(fetchMock).toHaveBeenCalledExactlyOnceWith(
      '/api/v1/communities/c1/free-previews',
      expect.objectContaining({ method: 'PATCH', body: JSON.stringify({ pages }) }),
    );
    expect(result.ok && result.data).toEqual(data);
  });
});
