import { beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import type { Community, NewestPost, SpaceEvent, SpaceGroup } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { eventFixture } from '@/test-utils/events';
import PublicCommunityPage from './Public';

const page = vi.hoisted(() => ({ user: null as { cuid: string } | null }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router: { visit: vi.fn(), reload: vi.fn() },
}));

vi.mock('@knowii/common', async () => ({
  ...(await vi.importActual<Record<string, unknown>>('@knowii/common')),
  useTypedPage: () => ({ props: { auth: { user: page.user } } }),
}));

vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children }: { children: React.ReactNode }) => <div>{children}</div>,
}));

vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({ children }: { children: React.ReactNode }) => <div>{children}</div>,
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}${params ? `/${Object.values(params).join('/')}` : ''}`,
    writable: true,
  });
});

const community = {
  cuid: 'c1',
  name: 'Tests',
  slug: 'tests',
  description: 'A place to learn',
  visibility: 'public',
  is_member: false,
} as Community;

const newestPosts: NewestPost[] = [
  {
    cuid: 'p1',
    title: 'Welcome everyone',
    slug: 'welcome-everyone',
    excerpt: 'The first words of the post',
    author: { cuid: 'u1', name: 'Ada Lovelace', username: 'ada', avatar_url: null },
    space: { cuid: 's1', slug: 'general', name: 'General', emoji: '💬' },
    created_at: new Date('2026-11-01T10:00:00Z'),
  },
  {
    cuid: 'p2',
    title: 'From a closed account',
    slug: 'from-a-closed-account',
    excerpt: '',
    author: null,
    space: { cuid: 's1', slug: 'general', name: 'General', emoji: '' },
    created_at: new Date('2026-10-31T10:00:00Z'),
  },
];

function renderPage(posts: NewestPost[] = newestPosts) {
  render(<PublicCommunityPage community={community} spaceGroups={[] as SpaceGroup[]} newestPosts={posts} nextEvents={[]} />);
}

const BY_INVITATION = 'This community is by invitation. Ask the team for an invitation.';

describe('The public community page (#1485)', () => {
  it('shows the name, the description, and to a visitor of a community by invitation the invitation text, with no "Sign in" in the body (the top bar has it) and no "Sign up" (#1578, #1594)', () => {
    page.user = null;
    renderPage();

    expect(screen.getByRole('heading', { level: 1, name: 'Tests' })).toBeInTheDocument();
    expect(screen.getByText('A place to learn')).toBeInTheDocument();
    // A long name breaks
    expect(screen.getByText('Ada Lovelace')).toHaveClass('min-w-0', 'wrap-anywhere');
    const slot = document.querySelector('[data-slot="join"]') as HTMLElement;
    expect(within(slot).getByText(BY_INVITATION)).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Sign in' })).toBeNull();
    expect(screen.queryByRole('link', { name: /Sign up/ })).toBeNull();
  });

  it('shows the invitation text, no "Sign in" and no "Sign up" to a signed-in person who is not a member of a community by invitation (#1578)', () => {
    page.user = { cuid: 'u9' };
    renderPage();

    expect(screen.getByRole('heading', { level: 1, name: 'Tests' })).toBeInTheDocument();
    expect(screen.getByText(BY_INVITATION)).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Sign in' })).toBeNull();
    expect(screen.queryByRole('link', { name: /Sign up/ })).toBeNull();
  });

  it('shows "Sign up to join Tests" and "Sign in" to a visitor when the community is open (#1486, #1578)', () => {
    page.user = null;
    render(
      <PublicCommunityPage
        community={{ ...community, join_policy: 'open' }}
        spaceGroups={[] as SpaceGroup[]}
        newestPosts={newestPosts}
        nextEvents={[]}
      />,
    );

    const slot = document.querySelector('[data-slot="join"]') as HTMLElement;
    expect(within(slot).getByRole('link', { name: 'Sign up to join Tests' })).toHaveAttribute('href', '/register');
    expect(within(slot).getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login');
    expect(screen.queryByRole('link', { name: 'Sign up' })).toBeNull();
  });

  it('shows "Join Tests" to a signed-in person who is not a member when the community is open (#1486, #1578)', () => {
    page.user = { cuid: 'u9' };
    render(
      <AppDataProvider>
        <PublicCommunityPage
          community={{ ...community, join_policy: 'open' }}
          spaceGroups={[] as SpaceGroup[]}
          newestPosts={newestPosts}
          nextEvents={[]}
        />
      </AppDataProvider>,
    );

    const slot = document.querySelector('[data-slot="join"]') as HTMLElement;
    expect(within(slot).getByRole('button', { name: 'Join Tests' })).toHaveAccessibleDescription(
      'Members see your name and profile. You can leave at any time.',
    );
  });

  it.each([
    ['a visitor', null],
    ['a signed-in person', { cuid: 'u9' }],
  ])('says to %s that a full community has no free place, and has no button and no sign-up (#1910)', (_, user) => {
    page.user = user;
    render(
      <AppDataProvider>
        <PublicCommunityPage
          community={{ ...community, join_policy: 'open', is_full: true }}
          spaceGroups={[] as SpaceGroup[]}
          newestPosts={newestPosts}
          nextEvents={[]}
        />
      </AppDataProvider>,
    );

    const slot = document.querySelector('[data-slot="join"]') as HTMLElement;
    expect(within(slot).getByText('Tests is full at the moment. You can join when there is a place.')).toBeInTheDocument();
    expect(within(slot).queryByRole('button')).toBeNull();
    expect(screen.queryByRole('link', { name: /Sign up/ })).toBeNull();
  });

  it('shows no "Join" when the community is by invitation (#1486)', () => {
    page.user = { cuid: 'u9' };
    render(
      <PublicCommunityPage
        community={{ ...community, join_policy: 'invitation' }}
        spaceGroups={[] as SpaceGroup[]}
        newestPosts={newestPosts}
        nextEvents={[]}
      />,
    );

    expect(screen.queryByRole('button', { name: 'Join' })).toBeNull();
    expect(screen.queryByText(/join/i)).toBeNull();
  });

  it('lists the newest posts: a link to the post, an excerpt, the author, the space and the date', () => {
    page.user = null;
    renderPage();

    const first = screen.getByRole('article', { name: 'Welcome everyone' });
    expect(within(first).getByRole('link', { name: 'Welcome everyone' })).toHaveAttribute(
      'href',
      '/posts.show/tests/general/welcome-everyone',
    );
    // A very long word of the excerpt breaks
    expect(within(first).getByText('The first words of the post')).toHaveClass('wrap-anywhere');
    expect(within(first).getByText(/Ada Lovelace/)).toBeInTheDocument();
    expect(within(first).getByText(/General/)).toBeInTheDocument();
    expect(first.querySelector('time')).not.toBeNull();
    // The name of the author is not a link: the member pages are for members
    expect(within(first).getAllByRole('link')).toHaveLength(1);
  });

  it('names an author whose account is deleted', () => {
    page.user = null;
    renderPage();
    expect(screen.getByText('Deleted member')).toBeInTheDocument();
  });

  it('shows a message without posts', () => {
    page.user = null;
    renderPage([]);

    expect(screen.getByText('No public posts yet')).toBeInTheDocument();
  });

  it('shows nothing of the members: no count, no team, no member list', () => {
    page.user = null;
    renderPage();

    expect(screen.queryByText(/[0-9]+ members?/i)).toBeNull();
    // The invitation line names the team as a group (#1594), never its people
    expect(screen.queryAllByText(/team/i).map((element) => element.textContent)).toEqual([BY_INVITATION]);
  });
});

describe('"Next events" on the public community page (#1514, design 6.7 point 3)', () => {
  const renderWith = (nextEvents: SpaceEvent[]) =>
    render(
      <PublicCommunityPage community={community} spaceGroups={[] as SpaceGroup[]} newestPosts={newestPosts} nextEvents={nextEvents} />,
    );

  it('lists the next events with the title as a link and the time, and nothing else of them', () => {
    page.user = null;
    renderWith([
      eventFixture('e1', 'Weekly review', { can_view_location: false, meeting_url: null }),
      eventFixture('e2', 'Workshop', { can_view_location: false, meeting_url: null }),
    ]);

    const card = screen.getByRole('region', { name: 'Next events' });
    expect(within(card).getAllByRole('listitem')).toHaveLength(2);
    expect(within(card).getByRole('link', { name: 'Weekly review' })).toHaveAttribute(
      'href',
      '/events.show/tests/office-hours/weekly-review',
    );
    expect(card.querySelector('time')).toHaveAttribute('datetime', '2026-11-18T16:00:00.000Z');
    // The title and the time only: no space name, no host
    expect(within(card).queryByText('Office hours')).toBeNull();
    expect(within(card).queryByText(/Ada Lovelace/)).toBeNull();
    // Before the newest posts
    const posts = screen.getByRole('region', { name: 'Newest posts' });
    expect(card.compareDocumentPosition(posts) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it('shows no block without an event', () => {
    page.user = null;
    renderWith([]);

    expect(screen.queryByRole('region', { name: 'Next events' })).toBeNull();
    expect(screen.queryByText('Next events')).toBeNull();
  });
});
