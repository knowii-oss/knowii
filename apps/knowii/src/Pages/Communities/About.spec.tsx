import { beforeAll, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import type { Community, CommunityMember, CommunityPermissions, CommunityRole, GettingStarted, OwnAccess } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { accessReason } from '@/test-utils/access-reasons';
import { badgeWith } from '@/test-utils/badges';
import { gettingStartedFixture } from '@/test-utils/getting-started';
import { TEAM_SECTION_ID } from '@/Components/Communities/membership-texts';
import CommunityAboutPage from './About';

const shared = vi.hoisted(() => ({ features: ['programs'], auth: { user: null as { cuid?: string; time_zone: string } | null } }));
vi.mock('@inertiajs/react', () => ({
  usePage: () => ({ props: shared }),
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router: { visit: vi.fn(), reload: vi.fn(), replaceProp: vi.fn() },
}));

vi.mock('ziggy-js', () => ({
  useRoute: () => (name: string, params?: Record<string, string>) => `/${name}/${Object.values(params ?? {}).join('/')}`,
}));

vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children, pageActions }: { children: React.ReactNode; pageActions?: React.ReactNode }) => (
    <div>
      <div data-testid="page-actions">{pageActions}</div>
      {children}
    </div>
  ),
}));

vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({ children, treeProps }: { children: React.ReactNode; treeProps?: string[] }) => (
    <div data-testid="shell" data-tree-props={treeProps?.join()}>
      {children}
    </div>
  ),
}));

const listeners = new Map<string, () => void>();

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}/${Object.values(params ?? {}).join('/')}`,
    writable: true,
  });
  Object.defineProperty(window, 'Echo', {
    value: {
      private: () => ({
        listen: (event: string, handler: () => void) => listeners.set(event, handler),
        stopListening: () => undefined,
        error: () => undefined,
        subscribed: () => undefined,
      }),
      leaveChannel: () => undefined,
    },
    writable: true,
  });
});

const community = {
  cuid: 'c1',
  name: 'Tests',
  slug: 'tests',
  description: 'A place to learn',
  visibility: 'private',
  moderator_permissions: { manage_spaces: false, manage_members: true, pin_posts: true, delete_content: false },
  member_count: 12,
  created_at: new Date('2026-11-01T10:00:00Z'),
  updated_at: new Date('2026-11-01T10:00:00Z'),
} as Community;

const team: CommunityMember[] = [
  {
    cuid: 'o',
    name: 'Olivia',
    username: 'olivia',
    headline: 'Founder, grows food on a balcony',
    role: 'owner',
    member_since: null,
    tags: [],
    in_member_list: true,
  },
  {
    cuid: 'm',
    name: 'Margaret',
    username: 'margaret',
    headline: '',
    role: 'moderator',
    member_since: null,
    tags: [],
    in_member_list: true,
  },
];

const none: CommunityPermissions = {
  canManageCommunity: false,
  canManageSpaces: false,
  canManageModeratorPermissions: false,
  canUpdateCommunity: false,
  canDeleteCommunity: false,
  canAddCommunityMembers: false,
  canUpdateCommunityMembers: false,
  canRemoveCommunityMembers: false,
  canManageAccessGroups: false,
  canManageAccessGroupMembers: false,
  canViewAccessGroups: false,
  canManageMemberTags: false,
  canAssignMemberTags: false,
  canViewMemberTags: false,
};

function renderPage(
  currentRole: CommunityRole,
  permissions: Partial<CommunityPermissions> = {},
  changes: Partial<Community> = {},
  gettingStarted: GettingStarted | null = null,
  access: OwnAccess[] = [],
  isFull = false,
  pausedUntil: string | null = null,
  askedToOwnBy: string | null = null,
) {
  return render(
    <AppDataProvider>
      <CommunityAboutPage
        askedToOwnBy={askedToOwnBy}
        community={{ ...community, ...changes }}
        spaceGroups={[]}
        team={team}
        permissions={{ ...none, ...permissions }}
        currentRole={currentRole}
        access={access}
        gettingStarted={gettingStarted}
        is_full={isFull}
        joins_paused_until={pausedUntil}
      />
    </AppDataProvider>,
  );
}

describe('CommunityAboutPage', () => {
  it('reads the free places again when somebody joins or leaves, for the words about a way back (#1910)', () => {
    renderPage('member', {}, { join_policy: 'open' });
    for (const event of ['community.members.changed', 'community.updated']) {
      vi.mocked(router.reload).mockClear();
      [...listeners].find(([name]) => name.endsWith(event))?.[1]();
      expect(router.reload).toHaveBeenCalledExactlyOnceWith({
        only: ['community', 'team', 'permissions', 'currentRole', 'is_full', 'joins_paused_until'],
      });
    }
  });

  it('says the end of a pause in the time zone of the account (#1910)', () => {
    shared.auth.user = { time_zone: 'Asia/Tokyo' };
    const { container } = renderPage('member', {}, { join_policy: 'open' }, null, [], false, '2031-01-06T13:05:27Z');
    shared.auth.user = null;
    expect(container).toHaveTextContent('Nobody new can join until Mon 6 Jan 2031, 22:05 Japan Standard Time.');
  });

  it('reads the end of a pause again when its time is over (#1910)', () => {
    vi.useFakeTimers();
    renderPage('member', {}, { join_policy: 'open' }, null, [], false, new Date(Date.now() + 10_000).toISOString());
    vi.mocked(router.reload).mockClear();
    vi.advanceTimersByTime(30_000);
    vi.useRealTimers();
    expect(router.reload).toHaveBeenCalledExactlyOnceWith({ only: ['is_full', 'joins_paused_until'] });
  });

  it.each([
    [false, /^Nobody new can join until Mon 6 Jan 2031, \d\d:\d\d .+\. To come back before then, you need an invitation\.$/],
    [true, /^You can join again when there is a place, but not before Mon 6 Jan 2031, \d\d:\d\d .+\.$/],
  ])('says before a leave, on the page and in the question, that nobody new can join for now; full: %s (#1910)', async (isFull, words) => {
    renderPage('member', {}, { join_policy: 'open' }, null, [], isFull, '2031-01-06T13:05:27Z');
    const wayBack = (text: string | null) => /(Nobody new|You can join again).*$/.exec(text ?? '')?.[0];
    expect(wayBack(screen.getByRole('region', { name: 'Leave the community' }).querySelector('p')!.textContent)).toMatch(words);
    await userEvent.click(screen.getByRole('button', { name: 'Leave this community' }));

    expect(wayBack(screen.getByRole('dialog').querySelector('p')!.textContent)).toMatch(words);
    expect(screen.queryByText(/at any time/)).toBeNull();
  });

  it.each([
    ['private', 'Private'],
    ['public', 'Public'],
  ] as const)('says "%s" in a word, without a color of its own (#1602)', (visibility, word) => {
    renderPage('member', {}, { visibility });

    const details = screen.getByText('Visibility').parentElement!;
    expect(details).toHaveTextContent(new RegExp(`^Visibility${word}`));
    expect(details.innerHTML).not.toMatch(/text-(success|warning|secondary|danger)/);
  });

  it('shows the details, the team and what moderators can do (#1135)', () => {
    renderPage('member');

    expect(screen.getByText('A place to learn')).toBeInTheDocument();
    expect(screen.getByText('12')).toBeInTheDocument();
    expect(
      screen.getByText('Not shown in a list of communities. Each space says who can read it, and "Who can join" says how people join.'),
    ).toBeInTheDocument();
    const teamList = screen.getByRole('list', { name: 'Team' });
    // The page Help opens this part (`tests/Fixtures/help-links.json`)
    expect(document.getElementById('team-title')).toHaveTextContent('Team');
    // The page Help leads to this part (#1580)
    expect(document.getElementById(TEAM_SECTION_ID)).toHaveTextContent('Team');
    expect(within(teamList).getByRole('link', { name: 'Olivia' })).toHaveAttribute('href', '/members.show/tests/olivia');
    // A long name and a long username break, and the role keeps its place: jsdom has no layout, the class is what a test can see
    expect(within(teamList).getByRole('link', { name: 'Olivia' })).toHaveClass('wrap-anywhere');
    expect(within(teamList).getByText('@olivia')).toHaveClass('wrap-anywhere');
    const role = within(teamList).getByText('Moderator').parentElement;
    expect(role).toHaveClass('rounded-md', 'border');
    expect(role?.parentElement).toHaveClass('shrink-0');
    // A title of a card is never cut (`CardHeader`)
    expect(document.getElementById('team-title')?.parentElement).toHaveClass('wrap-anywhere');
    expect(document.getElementById('team-title')?.closest('.truncate')).toBeNull();
    // With large text on a phone, the role goes under the name, and one wide card does not make the others wide
    expect(role?.closest('li')).toHaveClass('flex-wrap');
    expect(screen.getByRole('region', { name: 'What you can do' }).parentElement?.parentElement).toHaveClass('grid-cols-1');
    const rights = screen.getByRole('region', { name: 'What moderators can do' });
    expect(within(rights).getAllByText('Yes')).toHaveLength(2);
    expect(within(rights).getAllByText('No')).toHaveLength(2);
    // The words say it: a color of a state is for a state (#1602)
    expect(rights.querySelector('[class*="text-success"]')).toBeNull();
  });

  it('does not show the headline of a member of the team: the second line stays the username (#1688)', () => {
    renderPage('member');

    const teamList = screen.getByRole('list', { name: 'Team' });
    expect(within(teamList).getByText('@olivia')).toBeInTheDocument();
    expect(screen.queryByText(/grows food on a balcony/)).not.toBeInTheDocument();
  });

  it('shows the section "Getting started" under the first card to a member who hid the card (#1398)', () => {
    renderPage('member', {}, {}, gettingStartedFixture({ profile: true }, { card: { state: 'hidden' } }));

    const regions = screen.getAllByRole('region');
    expect(regions[0]).toHaveAccessibleName('About Tests');
    expect(regions[1]).toHaveAccessibleName('Getting started');
    expect(within(regions[1] as HTMLElement).getByText('1 of 3 steps done.')).toBeInTheDocument();
  });

  it('loads "Your access", the team and the own role again with the navigation, also what an ended connection missed', () => {
    renderPage('member');
    // CommunityShell.spec.tsx has the live event and the connection that comes back
    expect(screen.getByTestId('shell')).toHaveAttribute(
      'data-tree-props',
      'access,team,permissions,currentRole,is_full,joins_paused_until',
    );
  });

  it('says to the member which groups they have and why (#1452)', () => {
    renderPage('member', {}, {}, null, [
      { group: { cuid: 'g1', name: 'Club' }, state: 'holds', at: null, once: false, reasons: [accessReason('new_member')] },
    ]);

    const card = screen.getByRole('region', { name: 'Your access' });
    expect(within(card).getByRole('list', { name: 'Why you have Club' })).toHaveTextContent('You got it when you joined, 4 January 2027');
  });

  it('has no "Your access" for a member without a group (#1452)', () => {
    renderPage('member');

    expect(screen.queryByRole('region', { name: 'Your access' })).toBeNull();
  });

  it('drops the status line of a community when the page shows another one (#1398)', async () => {
    Element.prototype.scrollIntoView = () => undefined;
    const card = gettingStartedFixture({}, { card: { state: 'hidden' } });
    vi.spyOn(knowiiApiClient.communities.gettingStarted, 'update').mockResolvedValue({ ok: true, message: '', data: card });
    const page = (shown: Community, gettingStarted: GettingStarted | null) => (
      <AppDataProvider>
        <CommunityAboutPage
          community={shown}
          spaceGroups={[]}
          team={team}
          permissions={none}
          currentRole="member"
          access={[]}
          gettingStarted={gettingStarted}
        />
      </AppDataProvider>
    );
    const { rerender } = render(page(community, card));
    await userEvent.click(screen.getByRole('button', { name: 'Show on the community home' }));
    rerender(page(community, null));
    expect(await screen.findByText(/^Shown on the/)).toBeInTheDocument();

    rerender(page({ ...community, cuid: 'c2', slug: 'kitchen', name: 'Kitchen' }, null));
    expect(screen.queryByRole('region', { name: 'Getting started' })).toBeNull();
  });

  it('shows no section "Getting started" to anyone else (#1398)', () => {
    renderPage('member');

    expect(screen.queryByRole('region', { name: 'Getting started' })).toBeNull();
  });

  it('gives a member no settings control (#1135)', () => {
    renderPage('member');

    expect(screen.queryByRole('link', { name: /Settings/ })).not.toBeInTheDocument();
    const you = screen.getByRole('region', { name: 'What you can do' });
    expect(within(you).getAllByRole('listitem')).toHaveLength(1);
  });

  it('lists the rights of a moderator and links to the settings when they manage members (#1135)', () => {
    renderPage('moderator', { canAddCommunityMembers: true, canUpdateCommunityMembers: true, canRemoveCommunityMembers: true });

    const you = screen.getByRole('region', { name: 'What you can do' });
    expect(within(you).getByText('Invite members and change the roles below your own')).toBeInTheDocument();
    expect(within(you).getByText('Pin posts')).toBeInTheDocument();
    expect(within(you).queryByText('Delete the posts and comments of other members')).not.toBeInTheDocument();
    expect(within(you).getByRole('link', { name: 'Open the settings' })).toHaveAttribute('href', '/communities.settings/tests');
    expect(within(you).getByRole('link', { name: 'Open the settings' })).toHaveClass('max-w-full', 'whitespace-normal');
    expect(within(screen.getByTestId('page-actions')).getByRole('link', { name: 'Settings' })).toBeInTheDocument();
  });

  it('lists every control of the owner (#1135)', () => {
    renderPage('owner', {
      canManageCommunity: true,
      canManageSpaces: true,
      canManageModeratorPermissions: true,
      canUpdateCommunity: true,
      canDeleteCommunity: true,
      canAddCommunityMembers: true,
    });

    const you = screen.getByRole('region', { name: 'What you can do' });
    expect(within(you).getByText('Invite members and give any role')).toBeInTheDocument();
    expect(within(you).getByText('Delete the posts and comments of other members')).toBeInTheDocument();
    expect(within(you).getByText('Delete the community')).toBeInTheDocument();
  });

  it('shows the owner of a personal community nothing about other people (#1575)', () => {
    renderPage(
      'owner',
      { canManageCommunity: true, canManageSpaces: true, canUpdateCommunity: true, canDeleteCommunity: true },
      { visibility: 'personal', description: '', member_count: 1 },
    );

    expect(screen.getByText('Only you. A place for your own notes and resources.')).toBeInTheDocument();
    expect(screen.queryByRole('region', { name: 'Team' })).toBeNull();
    expect(screen.queryByRole('region', { name: 'What moderators can do' })).toBeNull();
    expect(screen.queryByText('Members')).toBeNull();
    expect(screen.queryByText('No description yet.')).toBeNull();
    // One part, one column
    expect(screen.getByRole('region', { name: 'What you can do' }).parentElement).not.toHaveClass('@3xl:grid-cols-2');
    const you = within(screen.getByRole('region', { name: 'What you can do' }));
    expect(you.getAllByRole('listitem').map((item) => item.textContent)).toEqual([
      'Read and write in every space',
      'Create, edit, move and delete spaces',
      'Pin posts',
      'Change the details of the community',
      'Delete the community',
    ]);
  });

  it('says that a shared community has no description yet', () => {
    renderPage('member', {}, { description: '' });
    expect(screen.getByText('No description yet.')).toBeInTheDocument();
  });

  it('names no program on an instance without programs (#1908)', () => {
    const owner = () => {
      renderPage('owner', { canManageSpaces: true });
      return document.body.textContent;
    };
    expect(owner()).toMatch(/spaces and programs.*spaces and programs/);
    cleanup();
    shared.features = [];
    expect(owner()).not.toMatch(/program/i);
    shared.features = ['programs'];
  });

  it('lets a member leave after a confirmation, then opens the dashboard (#1338)', async () => {
    const leave = vi.spyOn(knowiiApiClient.communities.members, 'leave').mockResolvedValue({ ok: true, message: '', data: undefined });
    renderPage('member');

    // Inside its card with large text on a phone
    expect(screen.getByRole('button', { name: 'Leave this community' })).toHaveClass('max-w-full', 'whitespace-normal');
    // The role of the reader is a label, as in the team (#1602)
    expect(badgeWith('Member').closest('div')).toHaveTextContent('Your role');
    await userEvent.click(screen.getByRole('button', { name: 'Leave this community' }));
    const dialog = await screen.findByRole('dialog', { name: 'Leave Tests?' });
    expect(leave).not.toHaveBeenCalled();
    const button = within(dialog).getByRole('button', { name: 'Leave' });
    await userEvent.click(button);

    await waitFor(() => expect(leave).toHaveBeenCalledWith('c1'));
    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/dashboard/', expect.objectContaining({ preserveState: false })));
    // The dashboard loads: the question stays busy (#1577)
    expect(button).toHaveAttribute('aria-busy', 'true');
    // The visit ended without another page (no network): the question can be used again
    const options = vi.mocked(router.visit).mock.lastCall?.[1] as { onFinish: () => void };
    act(() => options.onFinish());
    expect(button).not.toHaveAttribute('aria-busy', 'true');
  });

  it('reads the question to this person again when it changes (#1910)', () => {
    shared.auth.user = { cuid: 'u1', time_zone: 'UTC' };
    renderPage('member');
    shared.auth.user = null;
    vi.mocked(router.reload).mockClear();
    const changed = [...listeners].find(([name]) => name.endsWith('ownership_offer.changed'))?.[1] as (payload: object) => void;
    changed({ community_cuid: community.cuid });
    expect(router.reload).toHaveBeenCalledExactlyOnceWith({ only: ['askedToOwnBy'] });
  });

  it.each([null, 'Olivia'])('names the question that ends with the leave (#1910): %s', async (askedToOwnBy) => {
    renderPage('member', {}, {}, null, [], false, null, askedToOwnBy);
    await userEvent.click(screen.getByRole('button', { name: 'Leave this community' }));
    const words = (await screen.findByRole('dialog', { name: 'Leave Tests?' })).textContent;
    const question = 'Olivia asks you to become the owner. This question ends when you leave.';
    expect(words?.includes(question)).toBe(askedToOwnBy !== null);
  });

  it('keeps the member on the page when leaving fails (#1338)', async () => {
    vi.mocked(router.visit).mockClear();
    vi.spyOn(knowiiApiClient.communities.members, 'leave').mockResolvedValue({ ok: false, status: 422, message: 'No', errors: {} });
    renderPage('admin');

    await userEvent.click(screen.getByRole('button', { name: 'Leave this community' }));
    const dialog = await screen.findByRole('dialog', { name: 'Leave Tests?' });
    await userEvent.click(within(dialog).getByRole('button', { name: 'Leave' }));

    await waitFor(() => expect(within(dialog).getByRole('button', { name: 'Leave' })).toBeEnabled());
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('No');
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('says that a member of an open community can join again, in the card and in the dialog (#1578)', async () => {
    renderPage('member', {}, { join_policy: 'open' });

    const card = screen.getByRole('region', { name: 'Leave the community' });
    expect(within(card).getByText(/You can join again at any time\./)).toBeInTheDocument();
    expect(within(card).getByText(/You also leave its group conversations\./)).toBeInTheDocument();
    expect(within(card).queryByText(/new invitation/)).toBeNull();

    await userEvent.click(screen.getByRole('button', { name: 'Leave this community' }));
    const dialog = await screen.findByRole('dialog', { name: 'Leave Tests?' });
    expect(dialog).toHaveAccessibleDescription(
      'You lose access to the community, to its access groups and to your course progress. You also leave its group conversations. What you wrote stays. You can join again at any time.',
    );
  });

  it('never says "at any time" where a person who comes back finds no place, in the card and in the dialog (#1910)', async () => {
    renderPage('member', {}, { join_policy: 'open' }, null, [], true);

    expect(
      within(screen.getByRole('region', { name: 'Leave the community' })).getByText(/You can join again when there is a place\./),
    ).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Leave this community' }));
    expect(await screen.findByRole('dialog', { name: 'Leave Tests?' })).toHaveAccessibleDescription(
      /You can join again when there is a place\.$/,
    );
    expect(screen.queryByText(/at any time/)).toBeNull();
  });

  it.each([
    ['holds', true, true],
    ['starts', true, true],
    // These days are over already: the leave takes nothing away
    ['ended', true, false],
    ['had', true, false],
    ['holds', false, false],
  ] as const)('says whether the access of the member comes back: %s, for a number of days %s', async (state, once, isSaid) => {
    const access: OwnAccess[] = [{ group: { cuid: 'g1', name: 'Club' }, state, at: '2027-02-03T22:59:59+00:00', once, reasons: [] }];
    renderPage('member', {}, { join_policy: 'open' }, null, access);
    const words = 'You can join again at any time. Your access for a number of days does not come back, because each person gets it once.';

    expect(screen.queryAllByText((_text, element) => element?.tagName === 'P' && !!element.textContent?.endsWith(words))).toHaveLength(
      isSaid ? 1 : 0,
    );
    await userEvent.click(screen.getByRole('button', { name: 'Leave this community' }));
    const description = (await screen.findByRole('dialog', { name: 'Leave Tests?' })).getAttribute('aria-describedby') ?? '';
    expect(document.getElementById(description)?.textContent?.endsWith(words)).toBe(isSaid);
  });

  it('says that a member of a community by invitation needs a new invitation to come back (#1578)', async () => {
    renderPage('member', {}, { join_policy: 'invitation' });

    const card = screen.getByRole('region', { name: 'Leave the community' });
    expect(within(card).getByText(/To come back, you need a new invitation\./)).toBeInTheDocument();
    expect(within(card).getByText(/You also leave its group conversations\./)).toBeInTheDocument();
    expect(within(card).queryByText(/join again/)).toBeNull();

    await userEvent.click(screen.getByRole('button', { name: 'Leave this community' }));
    const dialog = await screen.findByRole('dialog', { name: 'Leave Tests?' });
    expect(dialog).toHaveAccessibleDescription(
      'You lose access to the community, to its access groups and to your course progress. You also leave its group conversations. What you wrote stays. To come back, you need a new invitation.',
    );
  });

  it('gives the owner no way to leave (#1338)', () => {
    renderPage('owner', { canDeleteCommunity: true });

    expect(screen.queryByRole('button', { name: 'Leave this community' })).not.toBeInTheDocument();
    expect(screen.queryByRole('region', { name: 'Leave the community' })).not.toBeInTheDocument();
  });
});
