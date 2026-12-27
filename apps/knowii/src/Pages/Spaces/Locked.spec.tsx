import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import type { Community, FreePreviewLink, LockedAccess, SpaceLockScreen } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { router } from '@inertiajs/react';
import LockedSpacePage from './Locked';

const layout = vi.hoisted(() => ({ title: '', breadcrumb: [] as Array<{ label: string; href?: string }> }));
const sockets = vi.hoisted(() => ({ useSocket: vi.fn(), usePresence: vi.fn(() => ({ members: [] })) }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router: { reload: vi.fn(), visit: vi.fn() },
  usePage: () => ({ props: { auth: { user: { cuid: 'u1' } } }, url: '/community/atlas/space/advanced-course' }),
}));

vi.mock('@knowii/common', async () => ({
  ...(await vi.importActual<Record<string, unknown>>('@knowii/common')),
  useTypedPage: () => ({ props: { auth: { user: { cuid: 'u1', show_online_status: true } } } }),
  useSocket: sockets.useSocket,
  usePresence: sockets.usePresence,
}));

vi.mock('@/Layouts/AppLayout', () => ({
  default: ({
    children,
    browserPageTitle,
    breadcrumbItems,
  }: {
    children: React.ReactNode;
    browserPageTitle: string;
    breadcrumbItems?: Array<{ label: string; href?: string }>;
  }) => {
    layout.title = browserPageTitle;
    layout.breadcrumb = breadcrumbItems ?? [];
    return <main>{children}</main>;
  },
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}${params ? `/${Object.values(params).join('/')}` : ''}`,
    writable: true,
  });
});

beforeEach(() => {
  sockets.useSocket.mockClear();
});

const community = {
  cuid: 'c1',
  name: 'Atlas Garden',
  slug: 'atlas',
  visibility: 'private',
  is_member: true,
  unread_direct_messages: 0,
} as Community;

const lockScreen: SpaceLockScreen = {
  space: {
    cuid: 's1',
    name: 'Advanced course',
    slug: 'advanced-course',
    emoji: '🎓',
    type: 'course',
    space_group_cuid: 'g1',
    locked: true,
  },
  title: 'Advanced course',
  body_html: '',
  image: null,
  ways_in: [{ name: 'Buy the course', text: 'Lifetime access', url: 'https://shop.example.com/course' }],
};

const pageOf = (freePreviews: FreePreviewLink[], screenOfSpace = lockScreen, access: LockedAccess[] = []) => (
  <AppDataProvider>
    <LockedSpacePage
      community={community}
      spaceGroups={[]}
      space={screenOfSpace.space}
      lockScreen={screenOfSpace}
      freePreviews={freePreviews}
      access={access}
    />
  </AppDataProvider>
);
const renderPage = (freePreviews: FreePreviewLink[] = []) => render(pageOf(freePreviews));

describe('The lock page (#1421, design 6.2)', () => {
  it('the title of the page and the breadcrumb name the space; the lock screen is in the community shell', async () => {
    const { container } = renderPage();

    expect(layout.title).toBe('Advanced course - Atlas Garden');
    expect(layout.breadcrumb).toEqual([
      expect.objectContaining({ label: 'Atlas Garden', href: '/communities.show/atlas' }),
      expect.objectContaining({ label: 'Advanced course' }),
    ]);
    expect(screen.getByRole('heading', { level: 1, name: 'Advanced course' })).toBeInTheDocument();
    expect(screen.getByRole('complementary', { name: 'Atlas Garden spaces' })).toBeInTheDocument();
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations).toEqual(
      [],
    );
  });

  it('joins the channels of the community and of the member only, never a channel of the space (row 18)', () => {
    renderPage();

    const channels = sockets.useSocket.mock.calls.map(([options]) => (options as { channel: { type: string } }).channel.type);
    expect(channels.length).toBeGreaterThan(0);
    expect(channels).not.toContain('space');
    expect(channels).toContain('community');
    // The presence of the community only, never the presence of the space
    for (const [options] of sockets.usePresence.mock.calls as unknown as Array<[{ channel: string | null }]>) {
      expect(options.channel === null || !options.channel.includes('.space.')).toBe(true);
    }
  });

  it('loads what it says about the access again with the navigation', () => {
    renderPage();
    const [onTree] = sockets.useSocket.mock.calls
      .map(([options]) => options as { event: unknown; callback: () => void })
      .filter(({ event }) => event === 'community.space_tree.changed');
    onTree?.callback();

    expect(router.reload).toHaveBeenLastCalledWith(expect.objectContaining({ only: expect.arrayContaining(['access']) as string[] }));
  });

  it('follows a rename of the space that the reload of the navigation brings, in the heading and the breadcrumb', () => {
    render(
      <AppDataProvider>
        <LockedSpacePage
          community={community}
          spaceGroups={[]}
          freePreviews={[]}
          access={[]}
          space={{ ...lockScreen.space, name: 'Expert course' }}
          lockScreen={lockScreen}
        />
      </AppDataProvider>,
    );

    expect(screen.getByRole('heading', { level: 1, name: 'Expert course' })).toBeInTheDocument();
    expect(layout.title).toBe('Expert course - Atlas Garden');
    expect(screen.queryByText('Advanced course')).toBeNull();
  });

  it('keeps a written title after a rename, with the new name of the space under it', () => {
    render(
      <AppDataProvider>
        <LockedSpacePage
          community={community}
          spaceGroups={[]}
          freePreviews={[]}
          access={[]}
          space={{ ...lockScreen.space, name: 'Expert course' }}
          lockScreen={{ ...lockScreen, title: 'Join the course' }}
        />
      </AppDataProvider>,
    );

    expect(screen.getByRole('heading', { level: 1, name: 'Join the course' })).toBeInTheDocument();
    expect(screen.getByText('Expert course')).toBeInTheDocument();
  });

  it('says that the access of the reader ended (#1452)', () => {
    render(pageOf([], lockScreen, [{ group: { cuid: 'g1', name: 'Club' }, state: 'ended', at: '2020-01-28T12:00:00+00:00' }]));

    expect(
      screen.getByText(/^Your access to .*Club.* ended on 28 January 2020.*\. What you wrote and what you did stays\.$/),
    ).toBeInTheDocument();
  });

  it('offers no "Join", no composer and no count: the reader is a member already', () => {
    renderPage();

    expect(screen.queryByRole('button', { name: /^Join/ })).toBeNull();
    expect(screen.queryByRole('textbox')).toBeNull();
    expect(screen.queryByText(/members? (online|inside)/i)).toBeNull();
  });

  it('names a locked link space without an emoji in the breadcrumb with no "opens outside" sign (design 6.1)', () => {
    const link = { ...lockScreen.space, name: 'Partner shop', type: 'link' as const, emoji: '' };
    render(
      <AppDataProvider>
        <LockedSpacePage
          community={community}
          spaceGroups={[]}
          freePreviews={[]}
          access={[]}
          space={link}
          lockScreen={{ ...lockScreen, space: link, title: 'Partner shop' }}
        />
      </AppDataProvider>,
    );

    const crumb = layout.breadcrumb[1] as { label: string; icon?: unknown };
    expect(crumb.label).toBe('Partner shop');
    expect(crumb.icon).toBeUndefined();
  });
});

describe('"Try it first" on the lock page (#1881, free-preview.md 9.6)', () => {
  const free = (slug: string, title: string, type: 'lesson' | 'page' = 'lesson') => ({ cuid: slug, slug, title, type });
  const words = () => screen.getByRole('region', { name: 'Try it first' }).querySelector('p')?.textContent;

  it('lists the free lessons after the text of the managers and before the ways in, in the order of the server', async () => {
    const { container } = render(
      pageOf([free('b', 'What a note is for'), free('a', 'Link two notes')], { ...lockScreen, body_html: '<p>Six weeks.</p>' }),
    );

    const block = screen.getByRole('region', { name: 'Try it first' });
    expect(words()).toBe('These lessons are free for every member of Atlas Garden.');
    expect(within(block).getByRole('heading', { level: 2 })).toHaveTextContent('Try it first');
    expect(
      within(block)
        .getAllByRole('link')
        .map((link) => [link.textContent, link.getAttribute('href')]),
    ).toEqual([
      ['What a note is for', '/pages.show/atlas/advanced-course/b'],
      ['Link two notes', '/pages.show/atlas/advanced-course/a'],
    ]);
    within(block)
      .getAllByRole('link')
      .forEach((link) => expect(link).toHaveClass('min-h-11'));
    expect(screen.getByText('Six weeks.').compareDocumentPosition(block)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect(block.compareDocumentPosition(screen.getByRole('region', { name: 'Ways in' }))).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations).toEqual(
      [],
    );
  });

  it('has its own words for one lesson and for pages, and follows the list of now', () => {
    const { rerender } = renderPage([free('a', 'One')]);
    expect(words()).toBe('This lesson is free for every member of Atlas Garden.');
    rerender(pageOf([free('a', 'One', 'page')]));
    expect(words()).toBe('This page is free for every member of Atlas Garden.');
    rerender(pageOf([free('a', 'One', 'page'), free('b', 'Two', 'page')]));
    expect(words()).toBe('These pages are free for every member of Atlas Garden.');
    rerender(pageOf([]));
    expect(screen.queryByRole('region', { name: 'Try it first' })).toBeNull();
  });
});
