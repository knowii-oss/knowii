import { afterEach, describe, expect, it, vi } from 'vitest';
import type { CommentSubject } from './knowii-api-client';
import { knowiiApiClient } from './knowii-api-client';

const comment = {
  cuid: 'k1',
  body: 'Hello',
  body_html: '<p>Hello</p>',
  edited_at: null,
  deleted_at: null,
  author: null,
  parent_cuid: null,
  created_at: '2026-12-28T10:00:00.000000Z',
  updated_at: '2026-12-28T10:00:00.000000Z',
};

afterEach(() => vi.unstubAllGlobals());

const called = async (call: () => Promise<unknown>, data: unknown) => {
  const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 200, json: () => Promise.resolve({ message: '', data }) });
  vi.stubGlobal('fetch', fetchMock);
  await call();
  const [url, options] = fetchMock.mock.calls[0] as [string, { method: string }];
  return `${options.method.toUpperCase()} ${url}`;
};

const space = { communityCuid: 'c1', spaceCuid: 's1' };
const comments = knowiiApiClient.communities.comments;

describe('the address of the comments', () => {
  it.each<[string, CommentSubject, string]>([
    ['a post', { ...space, postCuid: 'x1' }, 'posts/x1'],
    ['a resource', { ...space, resourceCuid: 'x1' }, 'resources/x1'],
    ['an event', { ...space, eventCuid: 'x1' }, 'events/x1'],
    ['a lesson or a page (#1440)', { ...space, pageCuid: 'x1' }, 'pages/x1'],
  ])('of %s', async (_kind, subject, item) => {
    const base = `/api/v1/communities/c1/spaces/s1/${item}/comments`;

    expect(await called(() => comments.create(subject, { body: 'Hello' }, { value: '' }), comment)).toBe(`POST ${base}`);
    expect(await called(() => comments.update(subject, 'k1', { body: 'Hello' }), comment)).toBe(`PATCH ${base}/k1`);
    expect(await called(() => comments.delete(subject, 'k1'), null)).toBe(`DELETE ${base}/k1`);
    expect(await called(() => knowiiApiClient.communities.reactions.toggle({ ...subject, commentCuid: 'k1' }, '👍'), {})).toBe(
      `POST ${base}/k1/reactions`,
    );
  });
});

describe('the switch of the comments of a lesson (#1440)', () => {
  it.each([
    [true, 'PUT'],
    [false, 'DELETE'],
  ])('closed %s is %s', async (closed, method) => {
    expect(await called(() => knowiiApiClient.communities.pages.setCommentsClosed('c1', 's1', 'p1', closed), null)).toBe(
      `${method} /api/v1/communities/c1/spaces/s1/pages/p1/comments-closed`,
    );
  });
});
