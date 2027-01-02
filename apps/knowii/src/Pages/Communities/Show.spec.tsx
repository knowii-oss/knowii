import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type {
  AfterProgram,
  CatchUp,
  Community,
  CommunityPermissions,
  CommunityResource,
  GettingStarted,
  OwnershipOffer,
  SpaceEvent,
  UserProgram,
} from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { eventFixture } from '@/test-utils/events';
import { emitSocketEvent } from '@/test-utils/fake-echo';
import { nextProgramOf, userProgramOf } from '@/test-utils/programs';
import { gettingStartedFixture } from '@/test-utils/getting-started';
import { spyOnNotificationApi } from '@/test-utils/notifications';
import { lockedSpaceFixture, spaceFixture, spaceGroupFixture } from '@/test-utils/spaces';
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
  usePage: () => ({ props: { auth: { user: { cuid: 'u1' } }, ...shared.props }, url: '/community/knowii' }),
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
// A community at work: with a place for resources
const spaceGroups = [spaceGroupFixture([spaceFixture('library', { name: 'Library', type: 'resources' })])];

describe('the home of a community and the "Catch up" card (#1476)', () => {
  beforeEach(() => {
    Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true, configurable: true });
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
          spaceGroups={spaceGroups}
          nextStep={null}
          gettingStarted={gettingStarted}
          runningProgram={runningProgram}
          afterProgram={afterProgram}
        />
      </NotificationsProvider>
    </AppDataProvider>
  );

  it('shows the question of the owner first, before the program of the person (#1910)', () => {
    const offer = {
      cuid: 'q1',
      owner: { cuid: 'o', name: 'Olivia', username: 'olivia' },
      member: { cuid: 'u1', name: 'Ursula', username: 'ursula' },
      accept_member_role: false,
      created_at: '2026-12-30T09:00:00.000000Z',
      ends_at: '2027-01-06T09:00:00.000000Z',
      refusal: null,
      owned_max: null,
    } as OwnershipOffer;
    const home = (of: Community) => (
      <AppDataProvider>
        <NotificationsProvider userCuid="u1">
          <CommunityPage
            community={of}
            permissions={permissions}
            recentResources={[]}
            nextEvents={[]}
            spaceGroups={spaceGroups}
            ownershipOffer={offer}
            nextStep={null}
            gettingStarted={null}
            runningProgram={userProgramOf()}
            afterProgram={null}
          />
        </NotificationsProvider>
      </AppDataProvider>
    );
    const { rerender } = render(home(community));

    const card = screen.getByRole('region', { name: 'Olivia asks you to become the owner of Knowii' });
    expect(within(card).getByRole('button', { name: 'Become the owner' })).toBeInTheDocument();
    const program = screen.getByRole('region', { name: 'Notes that work' });
    expect(card.compareDocumentPosition(program)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);

    // The owner takes it back while this page is open
    vi.mocked(router.reload).mockReset();
    act(() => emitSocketEvent('user.u1', 'ownership_offer.changed', { community_cuid: 'another' }));
    expect(router.reload).not.toHaveBeenCalled();
    act(() => emitSocketEvent('user.u1', 'ownership_offer.changed', { community_cuid: community.cuid }));
    expect(router.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['ownershipOffer'] }));

    // Each community has a card of its own: an answer that is under way in one does not close the buttons of the next one
    rerender(home({ ...community, cuid: 'another', name: 'Writers Club' }));
    expect(card).not.toBeInTheDocument();
    expect(screen.getByRole('region', { name: 'Olivia asks you to become the owner of Writers Club' })).toBeInTheDocument();
  });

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
    expect(router.reload).toHaveBeenCalledWith({
      only: [
        'spaceGroups',
        'gettingStarted',
        'permissions',
        'recentResources',
        'nextEvents',
        'nextStep',
        'closed_gates',
        'runningProgram',
        'afterProgram',
        'cohorts',
        'ownershipOffer',
      ],
    });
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
      'permissions,recentResources,nextEvents,nextStep,closed_gates,runningProgram,afterProgram,cohorts,ownershipOffer',
    );
  });

  it('sets the card "Members" beside the others only where both have room: with large text it stands under them', () => {
    renderHome();
    const column = screen.getByRole('region', { name: 'Members' }).parentElement;
    expect(column).toHaveClass('lg:@4xl:w-1/5', 'lg:@4xl:min-w-40');
    expect(column?.parentElement).toHaveClass('flex-col', 'lg:@4xl:flex-row');
    expect(column?.parentElement).not.toHaveClass('lg:flex-row');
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
    await screen.findByRole('heading', { name: 'Recent resources' });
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
      // The spaces, the resources and the members
      null,
      null,
      null,
    ]);
  });

  it('drops the finished card of a community when the page shows another one (#1398)', () => {
    shared.props = { communityCount: 1, catchUp: null };
    const page = (shown: Community, gettingStarted: GettingStarted | null) => (
      <AppDataProvider>
        <NotificationsProvider userCuid="u1">
          <CommunityPage
            community={shown}
            permissions={permissions}
            recentResources={[]}
            nextEvents={[]}
            spaceGroups={spaceGroups}
            nextStep={null}
            gettingStarted={gettingStarted}
            runningProgram={null}
            afterProgram={null}
          />
        </NotificationsProvider>
      </AppDataProvider>
    );
    const { rerender } = render(page(community, gettingStartedFixture({}, { card: { state: 'done' } })));
    rerender(page(community, null));
    expect(screen.getByRole('region', { name: 'You are all set' })).toBeInTheDocument();

    rerender(page({ ...community, cuid: 'c2', slug: 'kitchen', name: 'Kitchen' }, null));
    expect(screen.queryByRole('region', { name: 'You are all set' })).toBeNull();
  });

  describe('"Next events" (#1514, design 6.7 point 1)', () => {
    it('shows the block after the "Catch up" card and before "Recent resources", with a line per event', async () => {
      shared.props = { communityCount: 1, catchUp: null };
      renderHome([eventFixture('e1', 'Weekly review'), eventFixture('e2', 'Workshop', { state: 'cancelled' })]);

      const card = screen.getByRole('region', { name: 'Next events' });
      const resources = screen.getByRole('region', { name: 'Recent resources' });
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
      expect(screen.getByRole('region', { name: 'Recent resources' })).toBeInTheDocument();
    });
  });
});

describe('the first steps on the home (#1575)', () => {
  type Home = React.ComponentProps<typeof CommunityPage>;

  const homeWith = (props: Partial<Home>) => (
    <AppDataProvider>
      <NotificationsProvider userCuid="u1">
        <CommunityPage
          community={community}
          permissions={permissions}
          recentResources={[]}
          nextEvents={[]}
          spaceGroups={[]}
          nextStep={null}
          gettingStarted={null}
          runningProgram={null}
          afterProgram={null}
          {...props}
        />
      </NotificationsProvider>
    </AppDataProvider>
  );
  const personal: Community = { ...community, name: "Nina's place", visibility: 'personal', member_count: 1 };
  const general = spaceGroupFixture([spaceFixture('general', { name: 'General' })]);
  const resource = {
    cuid: 'r1',
    name: 'A good read',
    slug: 'a-good-read',
    level: 'unknown',
    type: 'article',
    resource: { name: 'A good read', url: 'https://example.com/read' },
  } as unknown as CommunityResource;
  const titles = () => screen.getAllByRole('heading', { level: 2 }).map((title) => title.textContent);

  beforeEach(() => {
    Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true, configurable: true });
    shared.props = { communityCount: 1, catchUp: null };
    spyOnNotificationApi();
    vi.mocked(router.visit).mockReset();
  });
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it.each([
    [
      'the first space to a person who can make it',
      { nextStep: 'first_space' as const },
      ['Start with a first space', 'Members'],
      'Add your first space',
    ],
    [
      'what the place is to the person of a personal community',
      { community: personal, nextStep: 'first_space' as const },
      ['This place is yours'],
      'Add your first space',
    ],
    [
      'the invitation to an owner who is alone, before the spaces',
      { nextStep: 'invite' as const, community: { ...community, member_count: 1 }, spaceGroups: [general] },
      ['Invite your members', 'Spaces', 'Members'],
      null,
    ],
    ['who opens spaces to a member who sees none', {}, ['No space is open to you', 'Members'], null],
    [
      'the same to a moderator who sees only the empty group of a hidden space',
      { spaceGroups: [spaceGroupFixture([])] },
      ['No space is open to you', 'Members'],
      null,
    ],
    ['the spaces when there is nothing else', { spaceGroups: [general] }, ['Spaces', 'Members'], null],
    ['the resources, and no list of spaces', { spaceGroups, recentResources: [resource] }, ['Recent resources', 'Members'], null],
    [
      'the spaces, and no resources, beside a locked place for them',
      { spaceGroups: [spaceGroupFixture([lockedSpaceFixture('library', { type: 'resources' })])] },
      ['Spaces', 'Members'],
      null,
    ],
    ['the spaces in a personal community', { community: personal, spaceGroups: [general] }, ['Spaces'], null],
    ['the spaces before an empty place for resources', { spaceGroups }, ['Spaces', 'Recent resources', 'Members'], null],
    [
      'a space that the member sees locked',
      { spaceGroups: [spaceGroupFixture([lockedSpaceFixture('patrons')])] },
      ['Spaces', 'Members'],
      null,
    ],
    [
      'the events, and no list of spaces',
      { spaceGroups: [general], nextEvents: [eventFixture('e1', 'Weekly review')] },
      ['Next events', 'Members'],
      null,
    ],
    [
      'the program, and no list of spaces',
      { spaceGroups: [general], runningProgram: userProgramOf() },
      ['🌱Notes that work', 'Members'],
      null,
    ],
    [
      'what comes after a program, and no list of spaces',
      {
        spaceGroups: [general],
        afterProgram: {
          completed: { cuid: 'p1', title: 'Notes that work' },
          next: nextProgramOf('p2', { title: 'Letters' }),
          other_programs: null,
        },
      },
      ['Letters', 'Members'],
      null,
    ],
    [
      '"Getting started", then the spaces',
      { spaceGroups: [general], gettingStarted: gettingStartedFixture() },
      ['Getting started', 'Spaces', 'Members'],
      null,
    ],
  ])('shows %s', async (_what, props, expected, button) => {
    const { container } = render(homeWith(props));

    expect(titles()).toEqual(expected);
    // Others can be in spaces that the reader does not see: never "yet" (#1589)
    expect(screen.queryAllByText('No resources to show')).toHaveLength(
      !expected.includes('Recent resources') || 'recentResources' in props ? 0 : 1,
    );
    // No button that the person cannot use
    expect(screen.queryAllByRole('button', { name: 'Add your first space' })).toHaveLength(button === null ? 0 : 1);
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it.each([
    ['has the way to the settings for a moderator who manages the spaces', true, 1],
    ['has no way to the settings for another member', false, 0],
  ])('without an open space, the home %s', (_what, canManageSpaces, links) => {
    render(homeWith({ permissions: { ...permissions, canManageSpaces } }));
    expect(screen.getByText('The team opens spaces for members. They then show in the list of spaces.')).toBeInTheDocument();
    expect(screen.queryAllByRole('link', { name: 'Manage the spaces' })).toHaveLength(links);
  });

  it('tells an owner who is alone how to invite', () => {
    render(homeWith({ nextStep: 'invite', spaceGroups: [general] }));
    expect(screen.getByText('You are the only person here. Send an invitation by email, or share an invite link.')).toBeInTheDocument();
  });

  it('says who sees a personal community, over the whole width', () => {
    render(homeWith({ community: personal, nextStep: 'first_space' }));
    expect(screen.getByText(/^Only you see it\./).closest('[data-focus-place]')).toHaveClass('grow');
    expect(screen.queryByRole('link', { name: 'See the team' })).toBeNull();
  });

  it('makes the first space and opens it', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.spaces, 'create')
      .mockResolvedValue({ ok: true, message: '', data: spaceFixture('general') });
    render(homeWith({ nextStep: 'first_space' }));

    await userEvent.click(screen.getByRole('button', { name: 'Add your first space' }));
    const dialog = within(await screen.findByRole('dialog', { name: 'Your first space' }));
    await userEvent.click(dialog.getByRole('button', { name: 'Add the space' }));

    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/spaces.show', expect.anything()));
    expect(create).toHaveBeenCalledWith('c1', expect.objectContaining({ name: 'General', type: 'discussion' }));
  });

  it('keeps the dialog and its name when a space of another manager takes the box away, then goes to that space', async () => {
    const { rerender } = render(homeWith({ nextStep: 'first_space' }));
    screen.getByRole('button', { name: 'Add your first space' }).focus();
    await userEvent.keyboard('{Enter}');
    const name = () => within(screen.getByRole('dialog', { name: 'Your first space' })).getByLabelText('Name');
    await screen.findByRole('dialog', { name: 'Your first space' });
    await userEvent.type(name(), 'Field notes');

    rerender(homeWith({ nextStep: null, spaceGroups: [general] }));
    expect(name()).toHaveValue('Field notes');

    await userEvent.keyboard('{Escape}');
    await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));
    await waitFor(() => expect(screen.getByRole('link', { name: /General/ })).toHaveFocus());
  });

  it('keeps the focus in the content when the box goes away without a dialog', () => {
    const { rerender } = render(homeWith({ nextStep: 'first_space' }));
    screen.getByRole('button', { name: 'Add your first space' }).focus();
    rerender(homeWith({ nextStep: null, spaceGroups: [general] }));
    expect(document.activeElement).toHaveAttribute('data-focus-place');
  });

  it('keeps the focus in the content when the first member joins', () => {
    const { rerender } = render(homeWith({ nextStep: 'invite', spaceGroups: [general] }));
    screen.getByRole('link', { name: 'Invite people' }).focus();
    rerender(homeWith({ nextStep: null, spaceGroups: [general] }));
    expect(document.activeElement).toHaveAttribute('data-focus-place');
  });

  it('starts the dialog again for another community', async () => {
    const { rerender } = render(homeWith({ nextStep: 'first_space' }));
    rerender(homeWith({ community: { ...personal, cuid: 'c2' }, nextStep: 'first_space' }));
    await userEvent.click(screen.getByRole('button', { name: 'Add your first space' }));
    expect(within(await screen.findByRole('dialog')).getByLabelText('Name')).toHaveValue('Notes');
  });

  describe('when the plan has no space (#1910)', () => {
    const notice = { message: 'New spaces are in the plan Birch.', plan_url: '/tests/plan' };

    it('says it in the place of the button', async () => {
      const { container } = render(homeWith({ nextStep: 'first_space', closed_gates: { spaces: notice } }));

      expect(screen.getAllByText(notice.message)).toHaveLength(1);
      expect(screen.getByRole('link', { name: 'See the plans' })).toHaveAttribute('href', '/tests/plan');
      expect(titles()).toEqual(['No spaces yet', 'Members']);
      expect(screen.queryByRole('button', { name: 'Add your first space' })).toBeNull();
      expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    });

    it('keeps the focus in the content when the plan ends while the focus is on the button', () => {
      const { rerender } = render(homeWith({ nextStep: 'first_space' }));
      screen.getByRole('button', { name: 'Add your first space' }).focus();
      rerender(homeWith({ nextStep: 'first_space', closed_gates: { spaces: notice } }));
      expect(document.activeElement).toHaveAttribute('data-focus-place');
    });

    it('says nothing where the community has a space', () => {
      render(homeWith({ nextStep: null, spaceGroups: [general], closed_gates: { spaces: notice } }));
      expect(screen.queryByText(notice.message)).toBeNull();
    });

    it('reads it again after a refusal, stays quiet when that fails, and gives the focus to the content', async () => {
      vi.mocked(router.reload).mockReset();
      vi.spyOn(knowiiApiClient.communities.spaces, 'create').mockResolvedValue({
        ok: false,
        status: 403,
        message: notice.message,
        errors: {},
        isRule: true,
        isOfPlan: true,
        planUrl: '/tests/plan',
      });
      const { rerender } = render(homeWith({ nextStep: 'first_space' }));
      await userEvent.click(screen.getByRole('button', { name: 'Add your first space' }));
      const dialog = within(await screen.findByRole('dialog', { name: 'Your first space' }));
      await userEvent.click(dialog.getByRole('button', { name: 'Add the space' }));

      expect(await dialog.findByRole('alert')).toHaveTextContent(notice.message);
      const options = vi.mocked(router.reload).mock.lastCall?.[0];
      // With the spaces: another person can have taken the last place, and the home then shows this space
      expect(options?.only).toEqual(expect.arrayContaining(['spaceGroups', 'nextStep', 'closed_gates']));
      expect([options?.onHttpException?.({} as never), options?.onNetworkError?.({} as never)]).toEqual([false, false]);

      rerender(homeWith({ nextStep: 'first_space', closed_gates: { spaces: notice } }));
      await userEvent.click(dialog.getByRole('button', { name: 'Cancel' }));
      await waitFor(() => expect(document.activeElement).toHaveAttribute('data-focus-place'), { timeout: 2000 });
    });

    it.each([
      ['the first space comes', { nextStep: null, spaceGroups: [general] }],
      ['the plan has a place again', { nextStep: 'first_space' as const }],
    ])('keeps the focus in the content when %s', async (_name, after) => {
      const { rerender } = render(homeWith({ nextStep: 'first_space', closed_gates: { spaces: notice } }));
      screen.getByRole('link', { name: 'See the plans' }).focus();

      rerender(homeWith(after));
      expect(screen.queryByText(notice.message)).toBeNull();
      await waitFor(() => expect(document.activeElement).toHaveAttribute('data-focus-place'));
    });
  });

  it('suggests notes in a personal community', async () => {
    render(homeWith({ community: personal, nextStep: 'first_space' }));
    await userEvent.click(screen.getByRole('button', { name: 'Add your first space' }));
    expect(within(await screen.findByRole('dialog')).getByLabelText('Name')).toHaveValue('Notes');
  });

  it('opens the settings at the field of the email address', () => {
    render(homeWith({ nextStep: 'invite', spaceGroups: [general] }));
    expect(screen.getByRole('link', { name: 'Invite people' })).toHaveAttribute('href', '/communities.settings#invitation-email');
  });

  it('does not load the home of the others again when somebody joins', () => {
    vi.mocked(router.reload).mockReset();
    render(homeWith({ spaceGroups: [general] }));

    act(() => emitSocketEvent('community.c1', 'community.members.changed', { community_cuid: 'c1' }));

    expect(router.reload).not.toHaveBeenCalled();
  });

  it('asks for the next step of an owner who is alone again when the first member joins', () => {
    vi.mocked(router.reload).mockReset();
    render(homeWith({ nextStep: 'invite', spaceGroups: [general] }));
    expect(router.reload).not.toHaveBeenCalled();

    act(() => emitSocketEvent('community.c1', 'community.members.changed', { community_cuid: 'c1' }));

    expect(router.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['community', 'nextStep'] }));
    // The home stays when the server refuses or does not answer
    const [options] = vi.mocked(router.reload).mock.calls[0] ?? [];
    expect([options?.onHttpException?.({} as never), options?.onNetworkError?.({} as never)]).toEqual([false, false]);
  });
});
