import type { ReactNode } from 'react';
import { beforeAll, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import type { Community, CommunityResource, EventPermissions, Page, Pagination, Post, PostPermissions, Space } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { PostList } from '@/Components/Posts/PostList';
import { ResourceList } from '@/Components/Resources/ResourceList';
import { PageList } from '@/Components/SpacePages/PageList';
import EventPage from '@/Pages/Events/Show';
import PostPage from '@/Pages/Posts/Show';
import ResourcePage from '@/Pages/Resources/Show';
import { eventFixture } from '@/test-utils/events';

/*
 * Each place that opens a form gives it the readers of its space of now (#1581): not a copy, not nothing. The forms have their own tests
 */

vi.mock('@inertiajs/react', () => ({
  Link: ({ children }: { children: ReactNode }) => <a href="/x">{children}</a>,
  Head: () => null,
  router: { reload: vi.fn(), visit: vi.fn(), replace: vi.fn(), clearHistory: vi.fn(), on: () => () => undefined },
  usePage: () => ({ props: { auth: { user: { cuid: 'me' } }, jetstream: { flash: {} } }, url: '/' }),
}));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));
vi.mock('@/Components/Spaces/CommunityShell', () => ({ CommunityShell: ({ children }: { children: ReactNode }) => <div>{children}</div> }));
const says = vi.hoisted(() => async (name: string) => {
  const { readersSentence } = await import('@/Components/Spaces/readers-words');
  return {
    [name]: ({ readers }: { readers?: Parameters<typeof readersSentence>[0] | null }) => (
      <p data-testid={name}>{readers ? readersSentence(readers) : 'no line'}</p>
    ),
  };
});
vi.mock('@/Components/Posts/PostComposer', () => says('PostComposer'));
vi.mock('@/Components/Comments/CommentSection', () => says('CommentSection'));
vi.mock('@/Components/Resources/ResourceDetails', () => ({ ResourceDetails: () => null }));
vi.mock('@/Components/Resources/CreateResourceDialog', () => says('CreateResourceDialog'));
vi.mock('@/Components/SpacePages/PageEditor', () => says('PageEditor'));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
  Element.prototype.scrollIntoView = vi.fn();
});

const now = new Date();
const none = { limit: 10, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: 0 } as Pagination;
const place = { comments: [], commentsPagination: none, spaceGroups: [], program: null, inProgram: null };
const post = {
  cuid: 'p1',
  title: 'Plan',
  slug: 'plan',
  body_html: '',
  author: null,
  deleted_at: null,
  comments_count: 0,
  created_at: now,
  updated_at: now,
};

const MAY: PostPermissions = {
  canManageSpaces: false,
  canContribute: true,
  canModerate: false,
  canUpdatePost: true,
  canDeletePost: false,
  canDeletePostWithComments: false,
  canPinPost: false,
  canComment: true,
};

type Place = (community: Community, space: Space) => ReactNode;
const PLACES: [string, string, Space['type'], Place][] = [
  [
    'a new post',
    'PostComposer',
    'discussion',
    (community, space) => (
      <PostList {...{ community, space, initialPosts: { items: [], pagination: none }, canContribute: true, canReact: true }} />
    ),
  ],
  [
    'a new resource',
    'CreateResourceDialog',
    'resources',
    (community, space) => (
      <ResourceList {...{ community, space, initialResources: { items: [], pagination: none }, canContribute: true }} />
    ),
  ],
  [
    'a new page',
    'PageEditor',
    'pages',
    (community, space) => <PageList {...{ community, space, pages: [] as Page[], canManagePages: true }} />,
  ],
  [
    'a comment of a post',
    'CommentSection',
    'discussion',
    (community, space) => <PostPage {...place} {...{ community, space, post: post as unknown as Post, permissions: MAY }} />,
  ],
  [
    'the edit of a post',
    'PostComposer',
    'discussion',
    (community, space) => <PostPage {...place} {...{ community, space, post: post as unknown as Post, permissions: MAY }} />,
  ],
  [
    'a comment of a resource',
    'CommentSection',
    'resources',
    (community, space) => (
      <ResourcePage
        {...place}
        {...{
          community,
          space,
          article: null,
          resource: {
            cuid: 'r1',
            slug: 'r',
            name: 'R',
            curator: null,
            resource: { name: 'R' },
            type: 'article',
            level: 'beginner',
            created_at: now,
            updated_at: now,
          } as unknown as CommunityResource,
          permissions: { canComment: true, canModerate: false, canCapture: false, canUpdate: false, canDelete: false },
        }}
      />
    ),
  ],
  [
    'a comment of an event',
    'CommentSection',
    'events',
    (community, space) => (
      <EventPage
        {...place}
        {...{
          community,
          space,
          event: eventFixture('e1', 'Talk'),
          permissions: { canComment: true } as EventPermissions,
          deleteReaderName: null,
        }}
      />
    ),
  ],
];

it.each(PLACES)('gives the readers of now to %s', (_name, form, type, at) => {
  const community = {
    cuid: 'c1',
    slug: 'tests',
    name: 'Tests',
    visibility: 'private',
    join_policy: 'invitation',
    is_member: true,
  } as Community;
  const space = { cuid: 's1', slug: 's', name: 'S', type, visibility: 'members' } as Space;
  const page = (changes: Partial<Community>, visibility: Space['visibility']) => (
    <AppDataProvider>{at({ ...community, ...changes }, { ...space, visibility } as Space)}</AppDataProvider>
  );
  const { rerender } = render(page({}, 'members'));
  const line = () => screen.getByTestId(form);
  expect(line()).toHaveTextContent(/^Every member of Tests can read this\.$/);
  rerender(page({ join_policy: 'open' }, 'members'));
  expect(line()).toHaveTextContent(/^Every member of Tests can read this, and anyone can join\.$/);
  rerender(page({}, 'groups'));
  expect(line()).toHaveTextContent(/^Only members with access to this space can read this\.$/);
  rerender(page({}, 'public'));
  expect(line()).toHaveTextContent(/^Anyone on the internet can read this, with your name\.$/);
});
