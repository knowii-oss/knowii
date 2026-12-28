import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import type { AfterProgram, CatchUp, Community, CommunityPermissions, GettingStarted, SpaceEvent, UserProgram } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { eventFixture } from '@/test-utils/events';
import { nextProgramOf, userProgramOf } from '@/test-utils/programs';
import { gettingStartedFixture } from '@/test-utils/getting-started';
import { spyOnNotificationApi } from '@/test-utils/notifications';
import { NotificationsProvider } from '@/Components/Notifications/NotificationsProvider';
import * as history from '@/history-moves';
import { router } from '@inertiajs/react';
import CommunityPage from './Show';

const shared = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, className }: { children: React.ReactNode; href: string; className?: string }) => (
    <a href={href} className={className}>
      {children}
    </a>
  ),
  router: { visit: vi.fn(), reload: vi.fn() },
  usePage: () => ({ props: shared.props, url: '/community/knowii' }),
}));
vi.mock('ziggy-js', () => ({
  useRoute: () => (name: string, params: Record<string, string>) => `/${name}/${Object.values(params ?? {}).join('/')}`,
}));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <div>{children}</div> }));
vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({ children, treeProps }: { children: React.ReactNode; treeProps?: string[] }) => (
    <div data-testid="shell" data-tree-props={treeProps?.join()}>
      {children}
    </div>
  ),
}));

const community = { cuid: 'c1', slug: 'knowii', name: 'Knowii', visibility: 'private', member_count: 3 } as Community;
const permissions = {} as CommunityPermissions;

describe('the home of a community and the "Catch up" card (#1476)', () => {
  beforeEach(() => {
    Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
    spyOnNotificationApi();
  });
  afterEach(() => {
    vi.restoreAllMocks();
  });

  const renderHome = (
    nextEvents: SpaceEvent[] = [],
    gettingStarted: GettingStarted | null = null,
    runningProgram: UserProgram | null = null,
    afterProgram: AfterProgram | null = null,
  ) => render(homeOf(community, nextEvents, gettingStarted, runningProgram, afterProgram));
  const homeOf = (
    community: Community,
    nextEvents: SpaceEvent[] = [],
    gettingStarted: GettingStarted | null = null,
    runningProgram: UserProgram | null = null,
    afterProgram: AfterProgram | null = null,
  ) => (
    <AppDataProvider>
      <NotificationsProvider userCuid="u1">
        <CommunityPage
          community={community}
          permissions={permissions}
          recentResources={[]}
          nextEvents={nextEvents}
          spaceGroups={[]}
          gettingStarted={gettingStarted}
          runningProgram={runningProgram}
          afterProgram={afterProgram}
        />
      </NotificationsProvider>
    </AppDataProvider>
  );

  it('shows the program that the member goes on with (#1864)', () => {
    renderHome([], null, userProgramOf());

    const card = screen.getByRole('region', { name: 'Notes that work' });
    expect(within(card).getByRole('link', { name: 'Continue' })).toBeInTheDocument();
    // The person is in this community
    expect(card).not.toHaveTextContent('In Tests');
  });

  it('says what comes next after the last program, and not while one runs (#1868)', async () => {
    const after = {
      completed: { cuid: 'p1', title: 'Notes that work' },
      next: nextProgramOf('p2', { title: 'Letters', for_whom: 'You want to write' }),
      other_programs: null,
    };
    const { unmount } = renderHome([], null, null, after);

    const card = screen.getByRole('region', { name: 'Letters' });
    expect(card).toHaveTextContent('You completed Notes that work.');
    expect(card).toHaveTextContent('You want to write');
    expect(within(card).getByRole('link', { name: 'Open the program' })).toBeInTheDocument();
    expect((await axe.run(card, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    unmount();

    renderHome([], null, userProgramOf(), after);
    expect(screen.queryByText(/You completed/)).toBeNull();
  });

  it.each([
    [
      { count: 1, program: { title: 'Letters', slug: 'letters' } },
      'One more program is open for you: Letters.',
      'Open the program',
      '/programs.show',
    ],
    [{ count: 3, program: null }, '3 more programs are open for you.', 'See the other programs', '/programs.index'],
  ])('says in one line, with one link, where to go on when the team chose nothing: %j', async (other_programs, line, link, href) => {
    renderHome([], null, null, { completed: { cuid: 'p1', title: 'Notes that work' }, next: null, other_programs });

    const card = screen.getByRole('region', { name: line });
    expect(card).toHaveTextContent('You completed Notes that work.');
    const links = within(card).getAllByRole('link');
    expect(links).toHaveLength(1);
    expect(links[0]).toHaveAccessibleName(link);
    expect(links[0]).toHaveAttribute('href', href);
    expect((await axe.run(card, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it('reads the cards of the member again when the home comes from the history of the tab', () => {
    vi.mocked(router.reload).mockReset();
    const { unmount } = renderHome();
    // The server gave this page now
    expect(router.reload).not.toHaveBeenCalled();
    unmount();

    vi.spyOn(history, 'cameFromHistory').mockReturnValue(true);
    const { rerender } = renderHome();
    expect(router.reload).toHaveBeenCalledTimes(1);
    expect(router.reload).toHaveBeenCalledWith({ only: ['runningProgram', 'afterProgram', 'gettingStarted'] });
    rerender(homeOf(community));
    expect(router.reload).toHaveBeenCalledTimes(1);
    // The home of another community, on the same component
    rerender(homeOf({ ...community, cuid: 'c2', slug: 'other', name: 'Other' }));
    expect(router.reload).toHaveBeenCalledTimes(2);
  });

  it('loads what the open spaces give to the home again with the navigation', () => {
    renderHome();
    expect(screen.getByTestId('shell')).toHaveAttribute(
      'data-tree-props',
      'permissions,recentResources,nextEvents,runningProgram,afterProgram',
    );
  });

  it('gives "See the team" 44 px on a touch screen', () => {
    renderHome();
    expect(screen.getByRole('link', { name: 'See the team' })).toHaveClass('touch-target');
  });

  it('shows the program that the member goes on with before "Getting started"', () => {
    renderHome([], gettingStartedFixture(), userProgramOf());

    const program = screen.getByRole('region', { name: 'Notes that work' });
    const start = screen.getByRole('region', { name: 'Getting started' });
    expect(program.compareDocumentPosition(start) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it('shows the card as the first card of the home, for this community', async () => {
    shared.props = { communityCount: 1, catchUp: { since: '2026-11-01' } };
    const catchUp = vi.spyOn(knowiiApiClient.notifications, 'catchUp').mockResolvedValue({
      ok: true,
      message: '',
      data: {
        lines: [
          {
            kind: 'announcement',
            title: 'Maintenance on Sunday',
            excerpt: 'We move the servers.',
            space: { cuid: 's1', slug: 'news', name: 'News' },
            author: null,
            date: new Date('2026-11-14T09:00:00Z'),
            target: {
              post_slug: 'maintenance',
              post_cuid: 'p1',
              comment_cuid: null,
              chat_message_cuid: null,
              thread_cuid: null,
              resource_cuid: null,
              resource_slug: null,
              page_slug: null,
              event_cuid: null,
              event_slug: null,
            },
          },
        ],
        has_more: false,
      },
    });
    renderHome();

    const card = await screen.findByRole('region', { name: 'Catch up' });
    expect(catchUp).toHaveBeenCalledWith('c1', '2026-11-01', expect.anything());
    const cards = [...document.querySelectorAll('section, [role="region"]')];
    expect(cards[0]).toBe(card);
    expect(screen.getByRole('heading', { name: 'Knowii', level: 1 })).toBeInTheDocument();
  });

  it('shows no card without a date, and no card for a community with no line', async () => {
    shared.props = { communityCount: 1, catchUp: null };
    const catchUp = vi.spyOn(knowiiApiClient.notifications, 'catchUp');
    const { unmount } = renderHome();
    expect(screen.queryByRole('region', { name: 'Catch up' })).toBeNull();
    expect(catchUp).not.toHaveBeenCalled();
    unmount();

    shared.props = { communityCount: 1, catchUp: { since: '2026-11-01' } };
    catchUp.mockResolvedValue({ ok: true, message: '', data: { lines: [], has_more: false } });
    renderHome();
    await screen.findByRole('heading', { name: 'Recent Resources' });
    expect(screen.queryByRole('region', { name: 'Catch up' })).toBeNull();
  });

  it('shows the "Getting started" card first, before "Catch up" (#1398)', async () => {
    shared.props = { communityCount: 1, catchUp: { since: '2026-11-01' } };
    vi.spyOn(knowiiApiClient.notifications, 'catchUp').mockResolvedValue({
      ok: true,
      message: '',
      data: {
        lines: [
          {
            kind: 'announcement',
            title: 'News',
            excerpt: 'Text',
            space: null,
            author: null,
            date: new Date('2026-11-14T09:00:00Z'),
            target: {},
          },
        ],
        has_more: false,
      } as unknown as CatchUp,
    });
    renderHome([], gettingStartedFixture());

    await screen.findByRole('region', { name: 'Catch up' });
    expect(screen.getAllByRole('region').map((region) => region.getAttribute('data-testid'))).toEqual([
      'getting-started-card',
      'catch-up-card',
      null,
      null,
    ]);
  });

  it('drops the finished card of a community when the page shows another one (#1398)', () => {
    shared.props = { communityCount: 1, catchUp: null };
    const page = (shown: Community, gettingStarted: GettingStarted | null) => (
      <NotificationsProvider userCuid="u1">
        <CommunityPage
          community={shown}
          permissions={permissions}
          recentResources={[]}
          nextEvents={[]}
          spaceGroups={[]}
          gettingStarted={gettingStarted}
          runningProgram={null}
          afterProgram={null}
        />
      </NotificationsProvider>
    );
    const { rerender } = render(page(community, gettingStartedFixture({}, { card: { state: 'done' } })));
    rerender(page(community, null));
    expect(screen.getByRole('region', { name: 'You are all set' })).toBeInTheDocument();

    rerender(page({ ...community, cuid: 'c2', slug: 'kitchen', name: 'Kitchen' }, null));
    expect(screen.queryByRole('region', { name: 'You are all set' })).toBeNull();
  });

  describe('"Next events" (#1514, design 6.7 point 1)', () => {
    it('shows the block after the "Catch up" card and before "Recent Resources", with a line per event', async () => {
      shared.props = { communityCount: 1, catchUp: null };
      renderHome([eventFixture('e1', 'Weekly review'), eventFixture('e2', 'Workshop', { state: 'cancelled' })]);

      const card = screen.getByRole('region', { name: 'Next events' });
      const resources = screen.getByRole('region', { name: 'Recent Resources' });
      expect(card.compareDocumentPosition(resources) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      const lines = within(card).getAllByRole('listitem');
      expect(lines).toHaveLength(2);
      const first = lines[0] as HTMLElement;
      expect(within(first).getByRole('link', { name: 'Weekly review' })).toHaveAttribute('href', '/events.show');
      expect(first.querySelector('time')).toHaveAttribute('datetime', '2026-11-18T16:00:00.000Z');
      // The home names the space of each event
      expect(within(first).getByText('Office hours')).toBeInTheDocument();
      expect(within(first).queryByText('Cancelled')).toBeNull();
      // A cancelled event stays in the list, with its label
      expect(within(lines[1] as HTMLElement).getByText('Cancelled')).toBeInTheDocument();
    });

    it('shows no block when no event is planned', () => {
      shared.props = { communityCount: 1, catchUp: null };
      renderHome([]);

      expect(screen.queryByRole('region', { name: 'Next events' })).toBeNull();
      expect(screen.getByRole('region', { name: 'Recent Resources' })).toBeInTheDocument();
    });
  });
});
