import type { ReactElement, ReactNode } from 'react';
import { useState } from 'react';
import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import axe from 'axe-core';
import userEvent from '@testing-library/user-event';
import type { Community, NavigationSpaceGroup } from '@knowii/common';
import { AppDataProvider, knowiiApiClient, useSocket } from '@knowii/common';
import { router } from '@inertiajs/react';
import { fakeJoin, emitChannelRefused, emitConnectionState, emitSocketEvent, fakeEcho, resetFakeEcho } from '@/test-utils/fake-echo';
import { ContentMenu } from '@/Components/Content/ContentMenu';
import { Toaster } from '@/Components/ui';
import * as history from '@/history-moves';
import { forgetHistory, forgetHistoryOfClosedSpaces } from '@/history-spaces';
import { SPACE_CONTENT_ID } from '@/Components/SkipLink';
import { TitleBarEndContext } from '@/Layouts/title-bar-end';
import { CommunityShell } from './CommunityShell';
import { SHELL_RELOAD_GAP_MS } from './use-spaced-run';
import { DeleteContentDialog } from '@/Components/Moderation/DeleteContentDialog';
import { MODERATION_RULES, SPAM_RULE } from '@/test-utils/moderation-rules';
import { sentenceText } from '@/test-utils/sentence-text';

// The user of the page: null for a visitor. And the address of the page that is open
const signedIn = vi.hoisted(() => ({
  user: null as { cuid: string; username?: string; show_online_status: boolean } | null,
  url: '/',
  component: '',
  props: {},
}));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { reload: vi.fn(), visit: vi.fn(), clearHistory: vi.fn() },
  usePage: () => ({ props: { auth: { user: signedIn.user }, ...signedIn.props }, url: signedIn.url, component: signedIn.component }),
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', { value: () => '/space', writable: true });
  Object.defineProperty(window, 'Echo', {
    value: {
      private: () => ({ listen: () => undefined, stopListening: () => undefined, error: () => undefined, subscribed: () => undefined }),
      leaveChannel: () => undefined,
      connector: fakeEcho.connector,
    },
    writable: true,
  });
});

const community = { cuid: 'c1', name: 'Tests', slug: 'tests' } as Community;

function renderShell(contentWidth?: 'wide' | 'readable', fillsScreen = false) {
  render(
    <AppDataProvider>
      <CommunityShell
        community={community}
        spaceGroups={[]}
        fillsScreen={fillsScreen}
        {...(contentWidth === undefined ? {} : { contentWidth })}
      >
        <p>Content</p>
      </CommunityShell>
    </AppDataProvider>,
  );
  return screen.getByText('Content');
}

describe('CommunityShell (#1264)', () => {
  it('makes the content a container, so that its layouts follow the width left by the navigation', () => {
    const content = renderShell();

    expect(content.closest('.\\@container')).not.toBeNull();
    expect(content.closest('.readable-width')).toBeNull();
  });

  it('keeps long text at a readable width when asked', () => {
    const content = renderShell('readable');

    expect(content.parentElement).toHaveClass('readable-width');
    expect(content.closest('.\\@container')).not.toBeNull();
  });

  it.each(['wide', 'readable'] as const)('hands the height of a small screen down to a %s chat (#1582)', (width) => {
    const content = renderShell(width, true);

    // Every element between the page and the chat takes part: one that does not would end the chain
    let element = content.parentElement;
    let parts = 0;
    while (element && !element.contains(screen.getByRole('complementary', { name: 'Tests spaces' }))) {
      expect(element).toHaveClass('fill-screen-part');
      parts += 1;
      element = element.parentElement;
    }
    expect(parts).toBe(width === 'readable' ? 2 : 1);
    expect(element).toHaveClass('fill-screen-part');
  });

  it('keeps the usual height for the other pages', () => {
    expect(renderShell('readable').closest('.fill-screen-part')).toBeNull();
  });

  it('is where "Skip to content" goes: the content, after the navigation of the spaces (#1598)', () => {
    const content = renderShell();

    const start = document.getElementById(SPACE_CONTENT_ID);
    expect(start).toContainElement(content);
    expect(start).not.toContainElement(screen.getByRole('complementary', { name: 'Tests spaces' }));
  });

  it('names the navigation of the spaces', () => {
    renderShell();

    expect(screen.getByRole('complementary', { name: 'Tests spaces' })).toBeInTheDocument();
  });
});

describe('the button "Spaces" of a phone (#1873)', () => {
  const inBar = () => (
    <AppDataProvider>
      <TitleBarHost
        actions={
          <a href="/settings" onClick={(event) => event.preventDefault()}>
            Settings
          </a>
        }
      >
        <CommunityShell community={community} spaceGroups={[]}>
          <p>Content</p>
        </CommunityShell>
      </TitleBarHost>
    </AppDataProvider>
  );

  function TitleBarHost({ actions, children }: { actions: ReactElement; children: ReactNode }) {
    const [end, setEnd] = useState<HTMLElement | null>(null);
    return (
      <>
        <div data-testid="bar">
          {actions}
          <div ref={setEnd} />
        </div>
        <TitleBarEndContext value={{ end, actions }}>{children}</TitleBarEndContext>
      </>
    );
  }

  it('sits at the end of the title bar, after the page actions, with a target of 44 px', () => {
    render(inBar());

    const bar = screen.getByTestId('bar');
    const button = within(bar).getByRole('button', { name: 'Spaces' });
    expect(button).toHaveClass('h-11', 'md:hidden');
    expect(within(bar).getByRole('link', { name: 'Settings' }).compareDocumentPosition(button)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect(screen.getAllByRole('button', { name: 'Spaces' })).toHaveLength(1);
  });

  it('stays in the page without a title bar', () => {
    renderShell();

    expect(screen.getByRole('button', { name: 'Spaces' })).toBeInTheDocument();
  });

  it('opens the drawer with the page actions first, which the bar has no room for, and gives the focus back', async () => {
    render(inBar());
    const button = screen.getByRole('button', { name: 'Spaces' });
    await userEvent.click(button);

    const drawer = await screen.findByRole('dialog', { name: 'Tests' });
    const action = within(drawer).getByRole('link', { name: 'Settings' });
    expect(action.parentElement).toHaveClass('sm:hidden', '[&>*]:h-11');
    expect(action.compareDocumentPosition(within(drawer).getByRole('navigation', { name: 'Spaces' }))).toBe(
      Node.DOCUMENT_POSITION_FOLLOWING,
    );

    await userEvent.click(action);
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await waitFor(() => expect(button).toHaveFocus());
  });
});

describe('CommunityShell, the rules of a removal (#1480)', () => {
  it('gives the dialogs of its content what the author reads about the chosen rule', async () => {
    const user = userEvent.setup();
    render(
      <AppDataProvider>
        <CommunityShell community={{ ...community, moderation_rules: MODERATION_RULES }} spaceGroups={[]}>
          <DeleteContentDialog
            open
            title="Delete this comment?"
            description="This cannot be undone."
            authorName="Bruno"
            busy={false}
            onClose={vi.fn()}
            onDelete={vi.fn()}
          />
        </CommunityShell>
      </AppDataProvider>,
    );

    await user.click(await screen.findByRole('button', { name: /Which rule does it break\?/ }));
    await user.click(await screen.findByRole('option', { name: 'Spam' }));

    expect(screen.getByText(sentenceText(`What Bruno reads: ${SPAM_RULE}`))).toBeInTheDocument();
  });
});

describe('CommunityShell, the report dialog of its pages (#1394)', () => {
  afterEach(() => {
    signedIn.user = null;
  });

  it('lets a member report an item of the page', async () => {
    signedIn.user = { cuid: 'u1', username: 'mo', show_online_status: false };
    const user = userEvent.setup();
    render(
      <AppDataProvider>
        <CommunityShell community={{ ...community, visibility: 'private', is_member: true }} spaceGroups={[]}>
          <ContentMenu report={{ kind: 'post', cuid: 'p1', author: { name: 'Bruno Author', username: 'bruno' } }} />
        </CommunityShell>
      </AppDataProvider>,
    );

    await user.click(screen.getByRole('button', { name: 'More actions' }));
    await user.click(await screen.findByRole('menuitem', { name: 'Report this post' }));

    expect(await screen.findByRole('dialog', { name: 'Report this post' })).toHaveTextContent('Only the team of Tests sees your report');
  });
});

describe('CommunityShell for a visitor (#1387)', () => {
  const channelOpened = vi.fn();

  beforeEach(() => {
    channelOpened.mockReset();
    Object.defineProperty(window, 'Echo', {
      value: {
        private: (channel: string) => {
          channelOpened(channel);
          return { listen: () => undefined, stopListening: () => undefined, error: () => undefined, subscribed: () => undefined };
        },
        join: (channel: string) => {
          channelOpened(channel);
          return fakeJoin(channel);
        },
        leaveChannel: () => undefined,
        connector: fakeEcho.connector,
      },
      writable: true,
    });
  });

  afterEach(() => {
    signedIn.user = null;
  });

  it('opens no channel and no presence without a user', () => {
    signedIn.user = null;
    renderShell();

    expect(channelOpened).not.toHaveBeenCalled();
    expect(screen.queryByText('Messages')).toBeNull();
  });

  it('opens its channels for a signed-in member, and not the one of the community for a person outside', () => {
    signedIn.user = { cuid: 'u1', show_online_status: true };
    const shellOf = (isMember: boolean) => (
      <AppDataProvider>
        <CommunityShell community={{ ...community, is_member: isMember }} spaceGroups={[]}>
          <p>Content</p>
        </CommunityShell>
      </AppDataProvider>
    );
    const { rerender } = render(shellOf(false));

    expect(channelOpened).not.toHaveBeenCalledWith('community.c1');

    // The person joins
    rerender(shellOf(true));
    expect(channelOpened).toHaveBeenCalledWith('community.c1');
    expect(channelOpened).toHaveBeenCalledWith('user.u1');
  });
});

// What a page of a community can have, asked again when the access may have changed. The lock page has its free lessons (#1881)
const SHELL_PROPS = [
  'community',
  'spaceGroups',
  'space',
  'programs',
  'program',
  'cohorts',
  'cohortsOver',
  'cohort',
  'canManage',
  'canMakeCohort',
  'canManageMembers',
  'freePreviews',
  'closed_gates',
  'rooms',
];

// A space group with a public space: the globe shows to a member only (#1579)
const publicGroups: NavigationSpaceGroup[] = [
  {
    cuid: 'talk',
    name: 'Talk',
    position: 0,
    created_at: new Date(),
    updated_at: new Date(),
    spaces: [
      {
        cuid: 'open',
        name: 'Open talk',
        slug: 'open-talk',
        description: '',
        emoji: '',
        type: 'discussion',
        visibility: 'public',
        posting_policy: 'members',
        position: 0,
        space_group_cuid: 'talk',
        locked: false,
        created_at: new Date(),
        updated_at: new Date(),
      },
    ],
  },
];

describe('the links of a member above the spaces: "Messages" and "Members" (#1186, #148)', () => {
  // The addresses of the pages, as the routes of the application build them
  const routes: Record<string, string> = {
    'messages.index': '/community/tests/messages',
    'members.index': '/community/tests/members',
    'communities.show': '/community/tests',
    'programs.index': '/community/tests/programs',
    'members.show': '/community/tests/member/ada',
    'moderation-cases.index': '/community/tests/reports',
    'lesson-comments.index': '/community/tests/lesson-comments',
    'spaces.show': '/community/tests/space/general',
  };
  let previousRoute: unknown;
  let previousEcho: unknown;

  beforeAll(() => {
    previousRoute = (globalThis as { route?: unknown }).route;
    previousEcho = (window as { Echo?: unknown }).Echo;
    Object.defineProperty(globalThis, 'route', { value: (name: string) => routes[name] ?? '/', writable: true });
    // A member joins the presence channel of the community (#1187)
    Object.defineProperty(window, 'Echo', { value: fakeEcho, writable: true });
    vi.spyOn(knowiiApiClient.communities, 'onlineMembers').mockResolvedValue({ ok: true, message: '', data: [] });
  });
  afterAll(() => {
    Object.defineProperty(globalThis, 'route', { value: previousRoute, writable: true });
    Object.defineProperty(window, 'Echo', { value: previousEcho, writable: true });
    vi.restoreAllMocks();
  });
  beforeEach(() => {
    signedIn.user = { cuid: 'u1', show_online_status: true };
    signedIn.url = '/community/tests';
  });
  afterEach(() => {
    signedIn.user = null;
    signedIn.url = '/';
  });

  function renderFor(changes: Partial<Community> = {}, spaceGroups: NavigationSpaceGroup[] = []) {
    return render(
      <AppDataProvider>
        <CommunityShell
          community={{ ...community, is_member: true, visibility: 'private', ...changes } as Community}
          spaceGroups={spaceGroups}
        >
          <p>Content</p>
        </CommunityShell>
      </AppDataProvider>,
    );
  }

  const sidebar = () => screen.getByRole('complementary', { name: 'Tests spaces' });
  const openDrawer = async () => {
    await userEvent.click(screen.getByRole('button', { name: 'Spaces' }));
    return screen.findByRole('dialog', { name: 'Tests' });
  };

  it('shows "Members" to a member in the sidebar, under "Messages" and above the spaces', () => {
    renderFor();

    const links = within(sidebar()).getAllByRole('link');
    expect(links.map((link) => link.textContent)).toEqual(['Messages', 'Members']);
    expect(links[1]).toHaveAttribute('href', '/community/tests/members');
    // Above the navigation of the spaces
    const spaces = within(sidebar()).getByRole('navigation');
    expect((links[1] as HTMLElement).compareDocumentPosition(spaces) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    // The icon is a decoration: the word is the name of the link
    expect(within(sidebar()).getByRole('link', { name: 'Members' }).querySelector('svg')?.closest('[aria-hidden="true"]')).not.toBeNull();
  });

  it('shows "Members" in the drawer of a narrow screen, under "Messages", and closes the drawer on a press', async () => {
    renderFor();

    const drawer = await openDrawer();
    const links = within(drawer)
      .getAllByRole('link')
      .map((link) => link.textContent);
    expect(links.slice(0, 2)).toEqual(['Messages', 'Members']);

    const members = within(drawer).getByRole('link', { name: 'Members' });
    expect(members).toHaveAttribute('href', '/community/tests/members');
    members.addEventListener('click', (event) => event.preventDefault());
    await userEvent.click(members);

    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Tests' })).toBeNull());
  });

  it('shows "Programs" between them when the server says that there is one to see (#1862)', async () => {
    const { unmount } = renderFor({ shows_programs: true });
    const links = within(sidebar()).getAllByRole('link');
    expect(links.map((link) => link.textContent)).toEqual(['Messages', 'Programs', 'Members']);
    expect(links[1]).toHaveAttribute('href', '/community/tests/programs');
    expect(within(await openDrawer()).getByRole('link', { name: 'Programs' })).toBeInTheDocument();
    unmount();

    renderFor({ shows_programs: false });
    expect(within(sidebar()).queryByRole('link', { name: 'Programs' })).toBeNull();
  });

  it.each([
    ['/community/tests/programs', true],
    ['/community/tests/program/notes-that-work', true],
    ['/community/tests/members', false],
    ['/community/tests', false],
  ])('marks "Programs" on the catalog and on the page of a program: %s', (url, marked) => {
    signedIn.url = url;
    renderFor({ shows_programs: true });

    expect(within(sidebar()).getByRole('link', { name: 'Programs' }).getAttribute('aria-current')).toBe(marked ? 'page' : null);
  });

  it('loads the entry and the programs of the page again when the programs of the community change (#1862)', () => {
    const reload = vi.mocked(router.reload);
    reload.mockClear();
    renderFor();

    emitSocketEvent('community.c1', 'community.programs.changed', { community_cuid: 'c1' });
    expect(reload).toHaveBeenCalledExactlyOnceWith(
      expect.objectContaining({
        only: [
          'community',
          'programs',
          'program',
          'cohorts',
          'cohortsOver',
          'cohort',
          'canManage',
          'canMakeCohort',
          'closed_gates',
          'rooms',
        ],
      }),
    );

    // A step is open or closed with its space
    emitSocketEvent('community.c1', 'community.space_tree.changed', { community_cuid: 'c1' });
    expect(reload).toHaveBeenLastCalledWith(
      expect.objectContaining({ only: ['spaceGroups', 'space', 'programs', 'program', 'freePreviews'] }),
    );
  });

  it('loads the cohorts again when one of the person changed, on a page that has them (#2063)', () => {
    const reload = vi.mocked(router.reload);
    reload.mockClear();
    signedIn.props = { cohorts: [] };
    renderFor();
    emitSocketEvent('user.u1', 'cohort.changed', { community_cuid: 'c2' });
    expect(reload).not.toHaveBeenCalled();
    emitSocketEvent('user.u1', 'cohort.changed', { community_cuid: 'c1' });
    expect(reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['cohorts', 'cohortsOver', 'cohort'] }));
    signedIn.props = {};
  });

  it('loads the props of the page that follow the space tree with its own', () => {
    const reload = vi.mocked(router.reload);
    reload.mockClear();
    render(
      <AppDataProvider>
        <CommunityShell community={{ ...community, is_member: true } as Community} spaceGroups={[]} treeProps={['page', 'pages']}>
          <p>Content</p>
        </CommunityShell>
      </AppDataProvider>,
    );

    emitSocketEvent('community.c1', 'community.space_tree.changed', { community_cuid: 'c1' });
    expect(reload).toHaveBeenCalledExactlyOnceWith(
      expect.objectContaining({ only: ['spaceGroups', 'space', 'programs', 'program', 'freePreviews', 'page', 'pages'] }),
    );
  });

  it('gives the two links one look', () => {
    renderFor();

    const messages = within(sidebar()).getByRole('link', { name: 'Messages' });
    const members = within(sidebar()).getByRole('link', { name: 'Members' });
    expect(members.className).toBe(messages.className);
  });

  it('does not show "Members" to a visitor', () => {
    signedIn.user = null;
    renderFor({ is_member: false });

    expect(screen.queryByRole('link', { name: 'Members' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Messages' })).toBeNull();
  });

  it('does not show "Members" to a signed-in person who is not a member', () => {
    renderFor({ is_member: false });

    expect(screen.queryByRole('link', { name: 'Members' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Messages' })).toBeNull();
  });

  it('shows nothing about other people in a personal community, which has one member, and leaves no gap (#1575)', async () => {
    renderFor({ visibility: 'personal' });

    const showsNobodyElse = (place: HTMLElement) => {
      expect(within(place).queryByRole('link', { name: 'Members' })).toBeNull();
      expect(within(place).queryByRole('link', { name: 'Messages' })).toBeNull();
      expect(within(place).queryByText(/^Online now/)).toBeNull();
    };
    showsNobodyElse(sidebar());
    // The spaces come first: no empty box above them
    expect(sidebar().firstElementChild?.firstElementChild).toBe(within(sidebar()).getByRole('navigation'));
    // An open drawer hides the page behind it
    showsNobodyElse(await openDrawer());
  });

  it('says "Nobody is online" only after the list came (#1589)', async () => {
    signedIn.user = { cuid: 'u1', show_online_status: false };
    vi.mocked(knowiiApiClient.communities.onlineMembers)
      .mockClear()
      .mockResolvedValueOnce({ ok: false, status: 500, message: 'No', errors: {} });
    renderFor();
    await act(async () => undefined);
    expect(knowiiApiClient.communities.onlineMembers).toHaveBeenCalled();
    expect(screen.queryByText('Nobody is online')).toBeNull();
    cleanup();

    renderFor();
    expect(await screen.findByText('Nobody is online')).toBeInTheDocument();
  });

  it('asks nobody who is online in a personal community', () => {
    signedIn.user = { cuid: 'u1', show_online_status: false };
    vi.mocked(knowiiApiClient.communities.onlineMembers).mockClear();
    renderFor({ visibility: 'personal' });
    expect(knowiiApiClient.communities.onlineMembers).not.toHaveBeenCalled();

    renderFor();
    expect(knowiiApiClient.communities.onlineMembers).toHaveBeenCalledWith('c1');
  });

  it('marks "Members" as the open page on the directory, with a marker that is not only a color', () => {
    signedIn.url = '/community/tests/members?sort=newest&query=ada';
    renderFor();

    const members = within(sidebar()).getByRole('link', { name: 'Members' });
    expect(members).toHaveAttribute('aria-current', 'page');
    expect(members).toHaveClass('font-bold');
    expect(within(sidebar()).getByRole('link', { name: 'Messages' })).not.toHaveAttribute('aria-current');
  });

  it.each(['/community/tests', '/community/tests/member/ada', '/community/tests/messages', '/community/tests/members-of-honor'])(
    'does not mark "Members" on %s',
    (url) => {
      signedIn.url = url;
      renderFor();

      const members = within(sidebar()).getByRole('link', { name: 'Members' });
      expect(members).not.toHaveAttribute('aria-current');
      expect(members).not.toHaveClass('font-bold');
    },
  );

  it('gives "Messages" and "Members" 44 px on small screens, like the entries of the spaces (Front-end rule 9)', async () => {
    renderFor({}, publicGroups);

    const drawer = await openDrawer();
    for (const name of ['Messages', 'Members', 'Open talk, visitors can read this']) {
      expect(within(drawer).getByRole('link', { name })).toHaveClass('min-h-11', 'md:min-h-0');
    }
  });

  it('gives the ring of the new content dot the color of the surface under it: the page in the sidebar, the surface in the drawer', async () => {
    const withNews: NavigationSpaceGroup[] = publicGroups.map((group) => ({
      ...group,
      spaces: (group.spaces ?? []).map((item) => ({
        ...item,
        visibility: 'members' as const,
        has_new: true,
        notification_level: 'mine' as const,
      })),
    }));
    renderFor({}, withNews);

    const dotIn = (root: HTMLElement) =>
      within(root).getByRole('link', { name: 'Open talk, New content' }).querySelector('span[aria-hidden="true"].rounded-full');
    expect(dotIn(sidebar())).toHaveClass('ring-background');
    expect(dotIn(sidebar())).not.toHaveClass('ring-surface');

    const drawer = await openDrawer();
    expect(dotIn(drawer)).toHaveClass('ring-surface');
    expect(dotIn(drawer)).not.toHaveClass('ring-background');
  });

  it('shows the globe of a public space to a member (#1579)', () => {
    renderFor({}, publicGroups);

    expect(within(sidebar()).getByRole('link', { name: 'Open talk, visitors can read this' })).toBeInTheDocument();
  });

  it.each([
    ['a visitor', null, { is_member: false }],
    ['a signed-in person who is not a member', { cuid: 'u1', show_online_status: true }, { is_member: false }],
    [
      'the owner of a personal community, whose spaces are for the owner only',
      { cuid: 'u1', show_online_status: true },
      { visibility: 'personal' as const },
    ],
  ])('shows no globe to %s', (_who, user, changes) => {
    signedIn.user = user;
    renderFor(changes, publicGroups);

    expect(within(sidebar()).getByRole('link', { name: 'Open talk' })).toBeInTheDocument();
    expect(screen.queryByText(/visitors can read this/)).toBeNull();
  });

  it('keeps the count of the unread messages on "Messages", and marks it on the pages of the messages', () => {
    signedIn.url = '/community/tests/messages/abc';
    renderFor({ unread_direct_messages: 3 });

    const messages = within(sidebar()).getByRole('link', { name: /Messages/ });
    expect(messages).toHaveTextContent('3');
    expect(messages).toHaveAccessibleName(/3 unread/);
    expect(messages).toHaveAttribute('aria-current', 'page');
    // "Members" has no count
    expect(within(sidebar()).getByRole('link', { name: 'Members' })).toHaveTextContent(/^Members$/);
  });

  it('shows "Reports" with the count of open reports to a person who decides, after "Members", and marks it on the queue and its cases', async () => {
    signedIn.url = '/community/tests/reports/m1';
    renderFor({ open_moderation_cases: 3 });

    const links = within(sidebar())
      .getAllByRole('link')
      .map((link) => link.textContent);
    expect(links.slice(0, 3)).toEqual(['Messages', 'Members', 'Reports3 open']);
    const reports = within(sidebar()).getByRole('link', { name: /Reports/ });
    expect(reports).toHaveAccessibleName(/^Reports\s*3 open$/);
    expect(reports).toHaveAttribute('href', '/community/tests/reports');
    expect(reports).toHaveAttribute('aria-current', 'page');
    expect((await axe.run(sidebar(), { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations).toEqual(
      [],
    );
  });

  it('shows "Reports" without a number when nothing is open', () => {
    renderFor({ open_moderation_cases: 0 });

    const reports = within(sidebar()).getByRole('link', { name: 'Reports' });
    expect(reports).toHaveTextContent(/^Reports$/);
    expect(reports).not.toHaveAttribute('aria-current');
  });

  it('does not show "Reports" to a person who does not decide (no count from the server), nor in a personal community', () => {
    const { unmount } = renderFor();
    expect(within(sidebar()).queryByRole('link', { name: /Reports/ })).not.toBeInTheDocument();
    unmount();

    renderFor({ open_moderation_cases: 1, visibility: 'personal' });
    expect(within(sidebar()).queryByRole('link', { name: /Reports/ })).not.toBeInTheDocument();
  });

  it('shows "Lesson comments" above "Reports", with the threads that wait, to a person who manages lessons only (#1440)', () => {
    signedIn.url = '/community/tests/lesson-comments';
    const { unmount } = renderFor({ lesson_comments_waiting: 2, open_moderation_cases: 1 });
    const links = within(sidebar())
      .getAllByRole('link')
      .map((link) => link.textContent);
    expect(links.slice(0, 4)).toEqual(['Messages', 'Members', 'Lesson comments2 waiting for an answer', 'Reports1 open']);
    const entry = within(sidebar()).getByRole('link', { name: /Lesson comments/ });
    expect(entry).toHaveAttribute('href', '/community/tests/lesson-comments');
    expect(entry).toHaveAttribute('aria-current', 'page');
    unmount();

    // Nothing waits: the entry stays, without a number
    const { unmount: unmountEmpty } = renderFor({ lesson_comments_waiting: 0 });
    expect(within(sidebar()).getByRole('link', { name: 'Lesson comments' })).toHaveTextContent(/^Lesson comments$/);
    unmountEmpty();

    renderFor();
    expect(within(sidebar()).queryByRole('link', { name: /Lesson comments/ })).not.toBeInTheDocument();
  });

  it('loads the count of the lesson comments again after a notification of this community', () => {
    const reload = vi.mocked(router.reload);
    reload.mockClear();
    const { unmount } = renderFor();
    emitSocketEvent('user.u1', 'notifications.changed', { notification_cuid: 'n1', community_cuid: 'c1' });
    unmount();
    renderFor({ lesson_comments_waiting: 1 });

    emitSocketEvent('user.u1', 'notifications.changed', { notification_cuid: 'n1', community_cuid: 'other' });
    // For the people who have the entry only
    expect(reload).not.toHaveBeenCalled();

    emitSocketEvent('user.u1', 'notifications.changed', { notification_cuid: 'n1', community_cuid: 'c1' });
    expect(reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['community'] }));
  });

  it('loads the count again when the queue of the person changes in this community, not in another one', () => {
    const reload = vi.mocked(router.reload);
    reload.mockClear();
    renderFor({ open_moderation_cases: 1 });

    emitSocketEvent('user.u1', 'moderation_cases.changed', { community_cuid: 'other' });
    expect(reload).not.toHaveBeenCalled();

    emitSocketEvent('user.u1', 'moderation_cases.changed', { community_cuid: 'c1' });
    expect(reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['community'] }));
  });
});

describe('the shell loads its props again when the access of the member may have changed', () => {
  const reload = vi.mocked(router.reload);
  let previousEcho: unknown;

  // A page of a space listens on the channel of its space, as the lists and the pages of a space do
  function SpacePage() {
    useSocket({ channel: { type: 'space', communityCuid: 'c1', spaceCuid: 's1' }, event: 'all', callback: () => undefined });
    return <p>Space content</p>;
  }

  function renderSpace(activeSpaceCuid: string | null = 's1', changes: Partial<Community> = {}, spaces: unknown[] = []) {
    return render(
      <AppDataProvider>
        <CommunityShell
          community={{ ...community, is_member: true, visibility: 'private', ...changes } as Community}
          spaceGroups={[{ cuid: 'g1', name: 'Learn', spaces }] as unknown as NavigationSpaceGroup[]}
          activeSpaceCuid={activeSpaceCuid ?? undefined}
        >
          <SpacePage />
        </CommunityShell>
      </AppDataProvider>,
    );
  }

  it('asks who reads the space after "Back", for a member who can write in it (#1581)', () => {
    const back = vi.spyOn(history, 'cameFromHistory').mockReturnValue(false);
    renderSpace().unmount();
    expect(reload).not.toHaveBeenCalled();
    back.mockReturnValue(true);
    renderSpace(null).unmount();
    renderSpace('s1', { is_member: false }).unmount();
    expect(reload).not.toHaveBeenCalled();
    renderSpace();
    expect(reload.mock.calls.map(([options]) => options?.only)).toEqual([['community', 'space', 'page', 'quiz']]);
    back.mockRestore();
  });

  it('loads the community when it changes: who can join is in the sentence on who reads (#1581)', () => {
    renderSpace();
    emitSocketEvent('community.c1', 'community.updated', {});
    expect(reload.mock.calls.map(([options]) => options?.only)).toEqual([['community']]);
  });

  it('loads the count of the lesson comments when a comment of a lesson comes or goes in the open space (#1440)', () => {
    const course = { cuid: 's1', name: 'Course', slug: 'course', emoji: '', type: 'course' };
    const comes = () =>
      emitSocketEvent('community.c1.space.s1', 'space.comment.created', { space_cuid: 's1', page_cuid: 'p1', comment_cuid: 'x' });
    // For a member without the entry, and for a manager who sees the space locked, nothing listens
    const member = renderSpace('s1', {}, [course]);
    comes();
    member.unmount();
    const locked = renderSpace('s1', { lesson_comments_waiting: 0 }, [{ ...course, locked: true }]);
    comes();
    locked.unmount();
    renderSpace('s1', { lesson_comments_waiting: 0 }, [course]);
    emitSocketEvent('community.c1.space.s1', 'space.comment.created', { space_cuid: 's1', post_cuid: 'p1', comment_cuid: 'x' });
    expect(reload).not.toHaveBeenCalled();

    emitSocketEvent('community.c1.space.s1', 'space.comment.created', { space_cuid: 's1', page_cuid: 'p1', comment_cuid: 'x' });
    expect(reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['community'] }));
  });

  // The options of the last reload: its fields and its end
  const lastReload = () => reload.mock.calls.at(-1)?.[0] as { only?: string[]; onFinish?: () => void } | undefined;

  beforeAll(() => {
    previousEcho = (window as { Echo?: unknown }).Echo;
    Object.defineProperty(window, 'Echo', { value: fakeEcho, writable: true });
    vi.spyOn(knowiiApiClient.communities, 'onlineMembers').mockResolvedValue({ ok: true, message: '', data: [] });
  });
  afterAll(() => {
    Object.defineProperty(window, 'Echo', { value: previousEcho, writable: true });
    vi.restoreAllMocks();
  });
  beforeEach(() => {
    resetFakeEcho();
    reload.mockReset();
    signedIn.user = { cuid: 'u1', show_online_status: true };
  });
  afterEach(() => {
    signedIn.user = null;
  });

  it('loads the navigation and the space again once when the live connection comes back after it ended', () => {
    renderSpace();

    emitConnectionState('connected', 'unavailable');
    expect(reload).not.toHaveBeenCalled();
    emitConnectionState('unavailable', 'connected');

    expect(reload).toHaveBeenCalledOnce();
    expect(lastReload()?.only).toEqual(SHELL_PROPS);
  });

  it('loads the props of the page that follow the space tree too, when the connection comes back and when the space is refused', () => {
    const page = (treeProps: string[]) => (
      <AppDataProvider>
        <CommunityShell community={community} spaceGroups={[]} activeSpaceCuid="s1" treeProps={treeProps}>
          <SpacePage />
        </CommunityShell>
      </AppDataProvider>
    );
    const { unmount } = render(page(['access']));

    // The event of the change came while there was no connection
    emitConnectionState('connected', 'unavailable');
    emitConnectionState('unavailable', 'connected');
    expect(lastReload()?.only).toEqual([...SHELL_PROPS, 'access']);
    unmount();

    // The present list of the page, which changes with its state
    render(page(['access'])).rerender(page(['page', 'pages']));
    emitChannelRefused('community.c1.space.s1', 403);
    expect(lastReload()?.only).toEqual([...SHELL_PROPS, 'page', 'pages']);
  });

  it('forgets the free lessons that the tab showed when the connection comes back (#1881)', () => {
    const clearHistory = vi.mocked(router.clearHistory).mockClear();
    renderSpace();
    forgetHistoryOfClosedSpaces({ component: 'SpacePages/Preview', props: { community: { cuid: 'c1' }, spaceGroups: [] } });

    emitConnectionState('connected', 'unavailable');
    expect(clearHistory).not.toHaveBeenCalled();
    emitConnectionState('unavailable', 'connected');
    expect(clearHistory).toHaveBeenCalledOnce();
    forgetHistory();
  });

  it('forgets the free lessons that the tab showed at a change of the spaces, before the answer (#1881)', () => {
    const clearHistory = vi.mocked(router.clearHistory).mockClear();
    const props = { community: { cuid: 'c1' }, spaceGroups: [] };
    renderSpace();
    emitSocketEvent('community.c1', 'community.space_tree.changed', {});
    expect(clearHistory).not.toHaveBeenCalled();

    forgetHistoryOfClosedSpaces({ component: 'SpacePages/Preview', props });
    emitSocketEvent('community.c1', 'community.space_tree.changed', {});
    expect(clearHistory).toHaveBeenCalledOnce();
    expect(lastReload()?.only).toContain('freePreviews');
    forgetHistory();
  });

  it('does not load again at the first connection', () => {
    fakeEcho.connector.pusher.connection.state = 'connecting';
    renderSpace();

    emitConnectionState('connecting', 'connected');

    expect(reload).not.toHaveBeenCalled();
  });

  it('loads the navigation and the space again once when the channel of the open space is refused', () => {
    renderSpace();

    emitChannelRefused('community.c1.space.s1', 403);

    expect(reload).toHaveBeenCalledOnce();
    expect(lastReload()?.only).toEqual(SHELL_PROPS);
  });

  describe('with many changes of the connection in a row', () => {
    const comeBack = () => {
      emitConnectionState('connected', 'unavailable');
      emitConnectionState('unavailable', 'connected');
    };
    // The reload ends, as the router does after each answer
    const endReload = () => lastReload()?.onFinish?.();

    beforeEach(() => {
      vi.useFakeTimers();
    });
    afterEach(() => {
      vi.useRealTimers();
    });

    it('loads at once, then once at the end of the gap for all the changes in between', () => {
      renderSpace();
      comeBack();
      expect(reload).toHaveBeenCalledOnce();
      endReload();

      for (let second = 1; second <= 5; second += 1) {
        vi.advanceTimersByTime(1000);
        comeBack();
      }
      vi.advanceTimersByTime(4999);
      expect(reload).toHaveBeenCalledOnce();

      // The last reload of the series still happens, once
      vi.advanceTimersByTime(1);
      expect(reload).toHaveBeenCalledTimes(2);
      endReload();
      vi.advanceTimersByTime(60_000);
      expect(reload).toHaveBeenCalledTimes(2);
    });

    it('counts a refusal of the channel of the open space in the same gap', () => {
      renderSpace();
      comeBack();
      endReload();
      emitChannelRefused('community.c1.space.s1', 403);
      expect(reload).toHaveBeenCalledOnce();

      vi.advanceTimersByTime(SHELL_RELOAD_GAP_MS);
      expect(reload).toHaveBeenCalledTimes(2);
    });

    it('loads again after a reload that was still running when the connection came back', () => {
      renderSpace();
      comeBack();
      vi.advanceTimersByTime(3000);
      comeBack();
      // Slower than the gap: two reloads never run together
      vi.advanceTimersByTime(20_000);
      expect(reload).toHaveBeenCalledOnce();

      endReload();
      expect(reload).toHaveBeenCalledTimes(2);
    });

    it('loads at once after a quiet time', () => {
      renderSpace();
      comeBack();
      endReload();
      vi.advanceTimersByTime(SHELL_RELOAD_GAP_MS);
      expect(reload).toHaveBeenCalledOnce();

      comeBack();
      expect(reload).toHaveBeenCalledTimes(2);
    });

    it('loads nothing after the page went away', () => {
      const { unmount } = renderSpace();
      comeBack();
      endReload();
      comeBack();
      unmount();

      vi.advanceTimersByTime(60_000);
      expect(reload).toHaveBeenCalledOnce();
    });

    it('loads nothing after the page went away during a reload', () => {
      const { unmount } = renderSpace();
      comeBack();
      comeBack();
      unmount();
      endReload();

      vi.advanceTimersByTime(60_000);
      expect(reload).toHaveBeenCalledOnce();
    });
  });

  it('does not load again when the channel of the open space fails for another reason than a refusal', () => {
    renderSpace();

    emitChannelRefused('community.c1.space.s1', 500);
    emitChannelRefused('community.c1.space.s1', 0);
    emitChannelRefused('community.c1.space.s1', 401);

    expect(reload).not.toHaveBeenCalled();
  });

  it('does not load again for the refusal of another channel, or when no space is open', () => {
    renderSpace(null);

    emitChannelRefused('community.c1.space.s1', 403);
    emitChannelRefused('community.c1.space.s2', 403);

    expect(reload).not.toHaveBeenCalled();
  });

  it('binds nothing for a visitor', () => {
    signedIn.user = null;
    renderSpace();

    emitConnectionState('connected', 'unavailable');
    emitConnectionState('unavailable', 'connected');

    expect(reload).not.toHaveBeenCalled();
  });
});

describe('a reload that the server refuses (#1817)', () => {
  const reload = vi.mocked(router.reload);
  const visit = vi.mocked(router.visit);
  let previousRoute: unknown;
  let previousEcho: unknown;

  type RefusedReload = {
    only?: string[];
    onSuccess?: (page?: unknown) => void;
    onHttpException?: (response: { status: number; data: unknown }) => unknown;
  };
  const reloadAt = (index: number) => reload.mock.calls.at(index)?.[0] as RefusedReload;

  function renderAt(path: string) {
    window.history.replaceState(null, '', path);
    return render(
      <AppDataProvider>
        <CommunityShell
          community={{ ...community, is_member: true, visibility: 'private', open_moderation_cases: 1 } as Community}
          spaceGroups={[]}
          activeSpaceCuid="s1"
        >
          <p>Content</p>
        </CommunityShell>
        <Toaster />
      </AppDataProvider>,
    );
  }

  const comeBack = () => {
    emitConnectionState('connected', 'unavailable');
    emitConnectionState('unavailable', 'connected');
  };

  beforeAll(() => {
    previousRoute = (globalThis as { route?: unknown }).route;
    previousEcho = (window as { Echo?: unknown }).Echo;
    Object.defineProperty(globalThis, 'route', {
      value: (name: string) => (name === 'communities.show' ? 'http://localhost:3000/community/tests' : '/other'),
      writable: true,
    });
    Object.defineProperty(window, 'Echo', { value: fakeEcho, writable: true });
    vi.spyOn(knowiiApiClient.communities, 'onlineMembers').mockResolvedValue({ ok: true, message: '', data: [] });
  });
  afterAll(() => {
    Object.defineProperty(globalThis, 'route', { value: previousRoute, writable: true });
    Object.defineProperty(window, 'Echo', { value: previousEcho, writable: true });
    vi.restoreAllMocks();
  });
  beforeEach(() => {
    resetFakeEcho();
    reload.mockReset();
    visit.mockReset();
    signedIn.user = { cuid: 'u1', show_online_status: true };
  });
  afterEach(() => {
    signedIn.user = null;
    window.history.replaceState(null, '', '/');
  });

  it.each([
    ['a plain 403', { status: 403, data: '<h1>403</h1>' }],
    ['a plain 404', { status: 404, data: '<h1>404</h1>' }],
    ['the error page', { status: 403, data: { component: 'Error', props: { status: 403 } } }],
  ])('goes to the home of the community with a message, without the frame of the router: %s', async (_what, response) => {
    renderAt('/community/tests/space/general');
    comeBack();

    let handled: unknown;
    act(() => {
      handled = reloadAt(-1).onHttpException?.(response);
    });

    expect(handled).toBe(false);
    expect(visit).toHaveBeenCalledExactlyOnceWith('http://localhost:3000/community/tests', expect.objectContaining({ replace: true }));
    expect(await screen.findByText('You no longer have access to this page.')).toBeInTheDocument();
  });

  it.each([
    ['program', 'catalog', '/community/tests/program/notes-that-work', '/community/tests/programs'],
    ['cohort', 'program', '/community/tests/program/notes-that-work/cohort/january', '/community/tests/program/notes-that-work'],
    ['cohort', 'program', '/community/tests/program/notes-that-work/cohort/january/host', '/community/tests/program/notes-that-work'],
  ])('says that the %s is gone, and goes to the %s, when it goes away while the member reads it (#1868)', async (what, _to, at, to) => {
    renderAt(at);
    comeBack();
    act(() => void reloadAt(-1).onHttpException?.({ status: 404, data: { component: 'Error', props: { status: 404 } } }));

    expect(visit).toHaveBeenCalledExactlyOnceWith(to, expect.objectContaining({ replace: true }));
    expect(await screen.findByText(`This ${what} is not here now.`)).toBeInTheDocument();
    expect(screen.queryByText('You no longer have access to this page.')).toBeNull();
  });

  it.each([
    ['post', 404, 'This post is not here any more.', 'You no longer have access to this page.'],
    ['post', 403, 'You no longer have access to this page.', 'This post is not here any more.'],
    ['event', 404, 'This event is not here any more.', 'You no longer have access to this page.'],
    ['event', 403, 'You no longer have access to this page.', 'This event is not here any more.'],
    ['page', 404, 'This page is not here any more.', 'You no longer have access to this page.'],
    ['page', 403, 'You no longer have access to this page.', 'This page is not here any more.'],
  ])('goes to the home of the community with one message when the open %s answers %i', async (item, status, words, otherWords) => {
    renderAt(`/community/tests/space/general/${item}/my-plan`);
    comeBack();
    act(() => void reloadAt(-1).onHttpException?.({ status, data: { component: 'Error', props: { status } } }));

    expect(visit).toHaveBeenCalledExactlyOnceWith('http://localhost:3000/community/tests', expect.objectContaining({ replace: true }));
    expect(await screen.findAllByText(words)).toHaveLength(1);
    expect(screen.queryByText(otherWords)).toBeNull();
  });

  it.each([
    ['the queue of the person', 'user.u1', 'moderation_cases.changed', { community_cuid: 'c1' }],
    ['a direct message', 'user.u1', 'conversation.message.created', {}],
    ['the navigation', 'community.c1', 'community.space_tree.changed', {}],
    ['the community', 'community.c1', 'community.updated', {}],
    ['the programs', 'community.c1', 'community.programs.changed', {}],
  ])('does the same for the reload after a change of %s', (_what, channel, event, payload) => {
    renderAt('/community/tests/reports');
    emitSocketEvent(channel, event, payload);

    act(() => {
      expect(reloadAt(-1).onHttpException?.({ status: 403, data: '' })).toBe(false);
    });

    expect(visit).toHaveBeenCalledOnce();
  });

  it.each(['Spaces/Locked', 'Communities/NoAccess'])('lets the router show the page %s, which is a 403 answer too', (component) => {
    renderAt('/community/tests/space/general');
    comeBack();

    expect(reloadAt(-1).onHttpException?.({ status: 403, data: { component, props: {} } })).not.toBe(false);
    expect(visit).not.toHaveBeenCalled();
  });

  it('forgets the pages of the history when the server refuses the open page, also when the home itself is refused', () => {
    const clearHistory = vi.mocked(router.clearHistory);
    clearHistory.mockClear();
    renderAt('/community/tests/space/general');
    comeBack();

    act(() => {
      reloadAt(-1).onHttpException?.({ status: 503, data: '' });
      reloadAt(-1).onHttpException?.({ status: 419, data: '' });
    });
    expect(clearHistory).not.toHaveBeenCalled();

    act(() => {
      reloadAt(-1).onHttpException?.({ status: 403, data: '' });
    });
    expect(clearHistory).toHaveBeenCalledOnce();

    window.history.replaceState(null, '', '/community/tests');
    act(() => {
      reloadAt(-1).onHttpException?.({ status: 404, data: '' });
    });
    expect(clearHistory).toHaveBeenCalledTimes(2);
  });

  it('leaves an expired page to the router', () => {
    renderAt('/community/tests/space/general');
    comeBack();

    expect(reloadAt(-1).onHttpException?.({ status: 419, data: '' })).not.toBe(false);
    expect(visit).not.toHaveBeenCalled();
  });

  it.each([
    [500, '/community/tests/space/general'],
    [503, '/community/tests/space/general'],
    [503, '/community/tests'],
  ])('keeps the page with a short message when the server fails: %i at %s', async (status, path) => {
    renderAt(path);
    comeBack();

    act(() => {
      expect(reloadAt(-1).onHttpException?.({ status, data: { component: 'Error', props: { status } } })).toBe(false);
    });

    expect(visit).not.toHaveBeenCalled();
    expect(screen.getByText('Content')).toBeInTheDocument();
    expect(await screen.findByText('This page could not refresh. It stays as it is.')).toBeInTheDocument();
  });

  it('says one time that the page could not refresh, and again after a reload that worked', async () => {
    renderAt('/community/tests/space/general');
    comeBack();
    const messages = () => screen.queryAllByText('This page could not refresh. It stays as it is.');

    act(() => {
      reloadAt(-1).onHttpException?.({ status: 503, data: '' });
      reloadAt(-1).onHttpException?.({ status: 503, data: '' });
    });
    expect(messages()).toHaveLength(1);

    act(() => {
      reloadAt(-1).onSuccess?.();
      reloadAt(-1).onHttpException?.({ status: 503, data: '' });
    });
    expect(messages()).toHaveLength(2);
  });

  it('goes to the home when a refusal follows a failure of the server', () => {
    renderAt('/community/tests/space/general');
    comeBack();
    act(() => {
      reloadAt(-1).onHttpException?.({ status: 503, data: '' });
    });
    expect(visit).not.toHaveBeenCalled();

    act(() => {
      reloadAt(-1).onHttpException?.({ status: 403, data: '' });
    });
    expect(visit).toHaveBeenCalledOnce();
  });

  it('says nothing about a failure that comes when the member is on another page', () => {
    renderAt('/community/tests/space/general');
    comeBack();
    window.history.replaceState(null, '', '/community/tests/members');

    act(() => {
      expect(reloadAt(-1).onHttpException?.({ status: 503, data: '' })).toBe(false);
    });
    expect(screen.queryByText('This page could not refresh. It stays as it is.')).toBeNull();
  });

  it('tries the home again at the next refusal when the visit to it ended without the home', () => {
    renderAt('/community/tests/space/general');
    comeBack();
    act(() => {
      reloadAt(-1).onHttpException?.({ status: 403, data: '' });
    });
    expect(visit).toHaveBeenCalledOnce();

    act(() => {
      (visit.mock.calls[0]?.[1] as { onFinish?: () => void }).onFinish?.();
      reloadAt(-1).onHttpException?.({ status: 403, data: '' });
    });
    expect(visit).toHaveBeenCalledTimes(2);
  });

  it('leaves the refusal of the home itself to the router: there is no better page', () => {
    renderAt('/community/tests');
    comeBack();

    expect(reloadAt(-1).onHttpException?.({ status: 404, data: '' })).not.toBe(false);
    expect(visit).not.toHaveBeenCalled();
  });

  it('gives one message for two refused reloads, and leaves again after a reload that worked', () => {
    renderAt('/community/tests/space/general');
    emitSocketEvent('community.c1', 'community.space_tree.changed', {});
    comeBack();

    act(() => {
      expect(reloadAt(0).onHttpException?.({ status: 403, data: '' })).toBe(false);
      expect(reloadAt(1).onHttpException?.({ status: 403, data: '' })).toBe(false);
    });
    expect(visit).toHaveBeenCalledOnce();
    expect(screen.getAllByText('You no longer have access to this page.')).toHaveLength(1);

    act(() => {
      reloadAt(1).onSuccess?.();
      reloadAt(1).onHttpException?.({ status: 403, data: '' });
    });
    expect(visit).toHaveBeenCalledTimes(2);
  });

  it('stays quiet when the member opened another page before the answer', () => {
    renderAt('/community/tests/space/general');
    comeBack();
    window.history.replaceState(null, '', '/community/tests/members');

    expect(reloadAt(-1).onHttpException?.({ status: 403, data: '' })).toBe(false);
    expect(visit).not.toHaveBeenCalled();
    expect(screen.queryByText('You no longer have access to this page.')).toBeNull();
  });

  describe('on a lesson that is free (#1881)', () => {
    const FREE = { component: 'SpacePages/Preview', props: { space: { name: 'Writing course' }, page: { type: 'lesson' } } };
    const words = () => screen.queryAllByText(sentenceText('You no longer have access to Writing course. This lesson is free.'));

    afterEach(() => {
      signedIn.component = '';
    });

    it('says one time that the access to the space ended, and stays on the lesson', () => {
      signedIn.component = 'SpacePages/Show';
      renderAt('/community/tests/space/writing/page/one');
      emitSocketEvent('community.c1', 'community.space_tree.changed', {});
      comeBack();
      act(() => {
        reloadAt(0).onSuccess?.(FREE);
        reloadAt(1).onSuccess?.(FREE);
      });

      expect(words()).toHaveLength(1);
      expect(visit).not.toHaveBeenCalled();
    });

    it.each([
      ['the reader had no access before', 'SpacePages/Preview', FREE, '/community/tests/space/writing/page/one'],
      ['the access stays', 'SpacePages/Show', { ...FREE, component: 'SpacePages/Show' }, '/community/tests/space/writing/page/one'],
      ['the reader is on another page', 'SpacePages/Show', FREE, '/community/tests'],
    ])('says nothing when %s', (_what, component, answer, path) => {
      signedIn.component = component;
      renderAt('/community/tests/space/writing/page/one');
      comeBack();
      window.history.replaceState(null, '', path);
      act(() => reloadAt(-1).onSuccess?.(answer));

      expect(words()).toHaveLength(0);
    });
  });
});
