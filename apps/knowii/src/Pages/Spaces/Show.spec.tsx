import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import type { Community, LegalPageSlug, Space } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import type { ToolkitLinkProps } from '@/Components/ui';
import { ToolkitProvider } from '@/Components/ui';
import { eventFixture } from '@/test-utils/events';
import { spyOnFollowApi } from '@/test-utils/notifications';
import SpacePage from './Show';

// The props that every page shares: the footer reads them
const shared = vi.hoisted(() => ({
  community: null as { is_member?: boolean } | null,
  legalPages: [] as LegalPageSlug[],
  features: ['programs'],
}));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router: { reload: vi.fn(), visit: vi.fn() },
  usePage: () => ({
    props: { auth: { user: null }, jetstream: { flash: {} }, newsletter: { enabled: false, turnstileSiteKey: null }, ...shared },
    url: '/',
  }),
}));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children, fillsScreen }: { children: React.ReactNode; fillsScreen?: boolean }) => (
    <div data-testid="layout" data-fills-screen={fillsScreen}>
      {children}
    </div>
  ),
}));
vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({
    children,
    fillsScreen,
    contentWidth,
    treeProps,
  }: {
    children: React.ReactNode;
    fillsScreen?: boolean;
    contentWidth?: string;
    treeProps?: string[];
  }) => (
    <div data-testid="shell" data-fills-screen={fillsScreen} data-content-width={contentWidth} data-tree-props={treeProps?.join(' ')}>
      {children}
    </div>
  ),
}));
vi.mock('@/Components/Chat/ChatSpace', () => ({
  ChatSpace: ({ follow }: { follow?: { cuid: string } }) => <p data-follows={follow?.cuid}>The chat</p>,
}));
vi.mock('@/Components/Posts/PostList', () => ({ PostList: () => null }));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
});

const props = {
  community: { cuid: 'c1', slug: 'tests', name: 'Tests', visibility: 'private' } as Community,
  space: { cuid: 's1', slug: 'news', name: 'News', type: 'discussion', visibility: 'public', emoji: '📰' } as Space,
  spaceGroups: [],
  permissions: { canManageSpaces: false },
  posts: null,
  resources: null,
  pages: null,
  progress: null,
  chat: null,
  program: null,
  inProgram: null,
};

describe('SpacePage, a public space (#1493)', () => {
  it('shows no "Public" label next to the name of the space', () => {
    render(
      <AppDataProvider>
        {/* eslint-disable-next-line @typescript-eslint/no-explicit-any */}
        <SpacePage {...(props as any)} />
      </AppDataProvider>,
    );

    const heading = screen.getByRole('heading', { level: 1, name: /News/ });
    expect(within(heading).queryByText('Public')).toBeNull();
  });
});

describe('SpacePage, the marks "Free preview" of the list (#1881)', () => {
  it.each([
    [true, 'permissions pages'],
    [false, 'permissions'],
  ])('follow the space tree for the people who manage the pages only, and the rights for everybody: %s', (canManagePages, treeProps) => {
    render(
      <AppDataProvider>
        {/* eslint-disable-next-line @typescript-eslint/no-explicit-any */}
        <SpacePage {...({ ...props, permissions: { ...props.permissions, canManagePages } } as any)} />
      </AppDataProvider>,
    );

    expect(screen.getByTestId('shell')).toHaveAttribute('data-tree-props', treeProps);
  });
});

describe('SpacePage, "Make a program from this course" (#1865)', () => {
  it.each([
    [['programs'], null, true],
    [[], null, false],
    // No button and no notice: the page "Programs" says it (#1910)
    [['programs'], { programs: { message: 'Programs are in the plan Oak.' } }, false],
  ])('needs the feature of the instance (#1908) and a plan that has it (#1910): %j, %j', (features, closed, offered) => {
    shared.features = features;
    const course = {
      ...props,
      space: { ...props.space, type: 'course', visibility: 'members' },
      pages: [{ cuid: 'p1', slug: 'first', title: 'First', type: 'page', parent_cuid: null, position: 0 }],
      permissions: { canManageSpaces: true, canManagePages: true },
      closed_gates: closed,
    };
    render(
      <AppDataProvider>
        {/* eslint-disable-next-line @typescript-eslint/no-explicit-any */}
        <SpacePage {...(course as any)} />
      </AppDataProvider>,
    );

    expect(screen.queryByRole('button', { name: 'Make a program from this course' }) !== null).toBe(offered);
    expect(screen.queryByText('Programs are in the plan Oak.')).toBeNull();
    shared.features = ['programs'];
  });
});

describe('SpacePage, the way in of an open community (#1486)', () => {
  const renderPage = (community: Community) =>
    render(
      <AppDataProvider>
        {/* eslint-disable-next-line @typescript-eslint/no-explicit-any */}
        <SpacePage {...({ ...props, community } as any)} />
      </AppDataProvider>,
    );

  it('shows "Sign up to join Tests" and "Sign in" in the header to a visitor (#1578)', () => {
    renderPage({ ...props.community, join_policy: 'open', is_member: false } as Community);

    const header = screen.getByRole('banner');
    expect(within(header).getByRole('link', { name: 'Sign up to join Tests' })).toBeInTheDocument();
    expect(within(header).getByRole('link', { name: 'Sign in' })).toBeInTheDocument();
  });

  it('says that a community by invitation is by invitation, with no "Sign in" in the body (the top bar has it) and no "Sign up" (#1578, #1594)', () => {
    renderPage({ ...props.community, join_policy: 'invitation', is_member: false } as Community);

    const header = screen.getByRole('banner');
    expect(within(header).getByText('This community is by invitation. Ask the team for an invitation.')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Sign in' })).toBeNull();
    expect(screen.queryByRole('link', { name: /Sign up/ })).toBeNull();
    expect(screen.queryByRole('button', { name: /^Join/ })).toBeNull();
  });
});

describe('SpacePage, the level of the space (#1497)', () => {
  const renderPage = (community: Community, space: Space = props.space) =>
    render(
      <AppDataProvider>
        {/* eslint-disable-next-line @typescript-eslint/no-explicit-any */}
        <SpacePage {...({ ...props, community, space } as any)} />
      </AppDataProvider>,
    );

  beforeEach(() => {
    spyOnFollowApi();
  });
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('shows the level of the space to a member', async () => {
    renderPage({ ...props.community, is_member: true } as Community);

    expect(await screen.findByRole('button', { name: 'Notifications: Only what is for me' })).toBeInTheDocument();
  });

  it.each([
    [true, 's1'],
    [false, null],
  ])('lets a member only follow the threads of a chat space (member: %s) (#1584)', (isMember, followed) => {
    vi.spyOn(knowiiApiClient.notificationLevels, 'get');
    render(
      <AppDataProvider>
        <SpacePage
          {...({
            ...props,
            community: { ...props.community, is_member: isMember },
            space: { ...props.space, type: 'chat' },
            chat: { messages: [], has_more: false, first_unread_cuid: null },
          } as any)}
        />
      </AppDataProvider>,
    );

    expect(screen.getByText('The chat').getAttribute('data-follows')).toBe(followed);
    // Only a page that comes from the history asks for the navigation again
    expect(router.reload).not.toHaveBeenCalled();
  });

  it('loads the navigation again after a new level: other places of the page say it too (#1584)', async () => {
    renderPage({ ...props.community, is_member: true } as Community);
    await userEvent.click(await screen.findByRole('button', { name: /^Notifications:/ }));

    await userEvent.click(screen.getByRole('radio', { name: /^Muted/ }));

    await waitFor(() => expect(router.reload).toHaveBeenCalledExactlyOnceWith({ only: ['spaceGroups'] }));
  });

  it('shows no control to a visitor, nor to a signed-in person who is not a member', async () => {
    renderPage({ ...props.community, is_member: false } as Community);
    renderPage({ ...props.community } as Community);

    await waitFor(() => expect(knowiiApiClient.notificationLevels.get).not.toHaveBeenCalled());
    expect(screen.queryByRole('button', { name: /^Notifications:/ })).toBeNull();
  });

  it('says that a resources space holds links of any kind (#1592)', () => {
    renderPage({ ...props.community, is_member: true } as Community, { ...props.space, type: 'resources' } as Space);

    expect(screen.getByText('Useful links will show here.')).toBeInTheDocument();
  });

  it('says who can fix a link without an address (#1594)', () => {
    renderPage({ ...props.community, is_member: true } as Community, { ...props.space, type: 'link', url: null } as Space);

    expect(screen.getByText('This link has no valid address. The team can fix it.')).toBeInTheDocument();
  });

  it('shows no control for a link space', async () => {
    renderPage({ ...props.community, is_member: true } as Community, { ...props.space, type: 'link', url: null } as Space);

    expect(knowiiApiClient.notificationLevels.get).not.toHaveBeenCalled();
    expect(screen.queryByRole('button', { name: /^Notifications:/ })).toBeNull();
  });
});

describe('SpacePage, an events space (#1514, design 6.1)', () => {
  const eventsSpace = { ...props.space, cuid: 's9', slug: 'office-hours', name: 'Office hours', type: 'events', emoji: '' } as Space;
  const pagination = { limit: 20, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: 1 };
  // What a press on "Upcoming" or "Past" does: the visit of the router, which gives new props to the same page
  let visit: ((href: string) => void) | null = null;
  afterEach(() => {
    visit = null;
  });
  // The link of the application for the toolkit: a press visits, and stays in the page
  const VisitLink = ({ href, children, className, 'aria-current': ariaCurrent }: ToolkitLinkProps) => (
    <a
      href={href}
      className={className}
      aria-current={ariaCurrent}
      onClick={(event) => {
        event.preventDefault();
        visit?.(href);
      }}
    >
      {children}
    </a>
  );
  const tree = (scope: 'upcoming' | 'past', titles: string[], canContribute: boolean) => (
    <AppDataProvider>
      <ToolkitProvider linkComponent={VisitLink}>
        <SpacePage
          // eslint-disable-next-line @typescript-eslint/no-explicit-any
          {...({
            ...props,
            space: eventsSpace,
            permissions: { canManageSpaces: false, canContribute },
            events: {
              items: titles.map((title, index) => eventFixture(`e${index}-${scope}`, title, { is_past: scope === 'past' })),
              pagination,
            },
            eventsScope: scope,
          } as any)}
        />
      </ToolkitProvider>
    </AppDataProvider>
  );

  it('shows the list of the events with "Upcoming" and "Past", and "New event" for a reader who may create one', () => {
    render(tree('upcoming', ['Weekly review'], true));

    expect(screen.getByRole('link', { name: 'Upcoming' })).toHaveAttribute('aria-current', 'page');
    expect(screen.getByRole('link', { name: 'Past' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Weekly review' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'New event' })).toBeInTheDocument();
    // The empty state of the other types of space does not show
    expect(screen.queryByText('No events yet')).toBeNull();
  });

  it('shows no "New event" to a reader who may not create one', () => {
    render(tree('upcoming', ['Weekly review'], false));

    expect(screen.queryByRole('link', { name: 'New event' })).toBeNull();
  });

  it('starts a new list when the scope of the page changes: the link keeps the state of the page', () => {
    const { rerender } = render(tree('upcoming', ['Weekly review'], false));
    expect(screen.getByRole('list', { name: 'Upcoming events' })).toBeInTheDocument();

    // The visit to "?scope=past" gives new props to the same page
    rerender(tree('past', ['Last week'], false));

    expect(screen.getByRole('link', { name: 'Past' })).toHaveAttribute('aria-current', 'page');
    expect(screen.getByRole('list', { name: 'Past events' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Last week' })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Weekly review' })).toBeNull();
  });

  it('keeps "Upcoming" and "Past" in the page when the keyboard presses one: the focus stays on it, and a status names the new list', async () => {
    const user = userEvent.setup();
    const { rerender } = render(tree('upcoming', ['Weekly review'], false));
    visit = (href) =>
      rerender(href.endsWith('scope=past') ? tree('past', ['Last week'], false) : tree('upcoming', ['Weekly review'], false));
    const past = screen.getByRole('link', { name: 'Past' });

    past.focus();
    await user.keyboard('{Enter}');

    expect(screen.getByRole('list', { name: 'Past events' })).toBeInTheDocument();
    // The same link, not a new one: a link that goes away drops the focus on the page
    expect(screen.getByRole('link', { name: 'Past' })).toBe(past);
    expect(past).toHaveFocus();
    expect(past).toHaveAttribute('aria-current', 'page');
    const status = within(screen.getByRole('region', { name: 'Events in Office hours' })).getByRole('status');
    expect(status).toHaveTextContent('Past events: 1');
    expect(status).toHaveAttribute('aria-live', 'polite');
  });
});

// jsdom has no layout: `max-md:hidden` is what a test can see of "hidden on a small screen"
describe('SpacePage, a chat on a small screen (#1582)', () => {
  const chat = { messages: [], has_more: false, first_unread_cuid: null };
  const chatSpace = { ...props.space, type: 'chat', name: 'General', description: 'Say hello here' } as Space;
  const renderPage = (space: Space, community: Partial<Community> = { is_member: true }) =>
    render(
      <AppDataProvider>
        <SpacePage
          // eslint-disable-next-line @typescript-eslint/no-explicit-any
          {...({ ...props, community: { ...props.community, ...community }, space, chat: space.type === 'chat' ? chat : null } as any)}
        />
      </AppDataProvider>,
    );
  const about = () => screen.getByRole('button', { name: 'About this space' });
  const foldedPart = (element: HTMLElement) => element.closest('.max-md\\:hidden');

  beforeEach(() => {
    spyOnFollowApi();
  });
  afterEach(() => {
    vi.restoreAllMocks();
    shared.community = null;
    shared.legalPages = [];
  });

  it('fills the screen, with one row above the chat: the name of the space and a button for the rest', async () => {
    renderPage(chatSpace);

    expect(screen.getByTestId('layout')).toHaveAttribute('data-fills-screen', 'true');
    expect(screen.getByTestId('shell')).toHaveAttribute('data-fills-screen', 'true');
    expect(about()).toHaveClass('md:hidden');
    expect(about()).toHaveAttribute('aria-expanded', 'false');
    const level = await screen.findByRole('button', { name: /^Notifications:/ });
    expect(foldedPart(screen.getByText('Say hello here'))).not.toBeNull();
    expect(foldedPart(screen.getByText('Public'))).not.toBeNull();
    expect(foldedPart(level)).not.toBeNull();
    expect(foldedPart(screen.getByRole('heading', { level: 1, name: /General/ }))).toBeNull();

    await userEvent.click(about());

    expect(about()).toHaveAttribute('aria-expanded', 'true');
    expect(foldedPart(screen.getByText('Say hello here'))).toBeNull();
    expect(foldedPart(screen.getByText('Public'))).toBeNull();
    expect(foldedPart(level)).toBeNull();
    // The button names the parts that it shows
    const parts = (about().getAttribute('aria-controls') ?? '').split(' ').map((id) => document.getElementById(id));
    expect(parts[0]).toHaveTextContent('Say hello here');
    expect(parts[1]).toContainElement(level);
  });

  it('has "Report content" for a reader who is not a member in the part that opens: the page has no footer there', async () => {
    shared.community = { is_member: false };
    shared.legalPages = ['privacy-policy', 'content-policy'];
    renderPage(chatSpace, { is_member: false, visibility: 'public', join_policy: 'open' });
    expect(screen.queryByRole('link', { name: 'Report content' })).toBeNull();
    // The way in never folds
    expect(foldedPart(screen.getByRole('link', { name: 'Sign up to join Tests' }))).toBeNull();

    await userEvent.click(about());

    const link = screen.getByRole('link', { name: 'Report content' });
    expect(foldedPart(link)).toBeNull();
    expect(screen.getByRole('link', { name: 'Privacy policy' })).toBeInTheDocument();
    // From md up, the footer of the page has it
    expect(link.closest('.md\\:hidden')).not.toBeNull();
  });

  it('is wide, for the thread beside the messages, and keeps the words above them at a width that reads well', () => {
    renderPage(chatSpace);

    expect(screen.getByTestId('shell')).toHaveAttribute('data-content-width', 'wide');
    expect(screen.getByText('Say hello here').closest('.readable-width')).not.toBeNull();
    expect(screen.getByText('The chat').closest('.readable-width')).toBeNull();
  });

  it('changes nothing for the other spaces', () => {
    renderPage({ ...chatSpace, type: 'pages' } as Space);

    expect(screen.getByTestId('shell')).toHaveAttribute('data-content-width', 'readable');

    expect(screen.getByTestId('layout')).toHaveAttribute('data-fills-screen', 'false');
    expect(screen.getByTestId('shell')).toHaveAttribute('data-fills-screen', 'false');
    expect(screen.queryByRole('button', { name: 'About this space' })).toBeNull();
    expect(foldedPart(screen.getByText('Say hello here'))).toBeNull();
  });
});
