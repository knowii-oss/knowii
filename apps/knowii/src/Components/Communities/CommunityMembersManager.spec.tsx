import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type {
  AccessGroup,
  CommunityInvitation,
  CommunityJoinBlock,
  CommunityMember,
  CommunityRole,
  MemberTag,
  Paginated,
} from '@knowii/common';
import { AppDataProvider, canActOnRole, grantableRoles, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { INVITATION_WORDS } from './invitation-words';
import { CommunityMembersManager } from './CommunityMembersManager';
import { badgesWith, badgeWith } from '@/test-utils/badges';
import { WithModerationRules } from '@/test-utils/moderation-rules';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (_name: string, params: Record<string, string>) => `/community/${params['communitySlug']}/member/${params['username']}`,
    writable: true,
  });
});

const member = (cuid: string, name: string, role: CommunityRole): CommunityMember => ({
  cuid,
  name,
  username: name.toLowerCase(),
  // The entries of the member list hold the headline (#1688). The member management does not show it
  headline: `The headline of ${name}`,
  role,
  member_since: '2026-11-01T10:00:00.000000Z',
  tags: [],
  in_member_list: true,
});

const members = [
  member('o', 'Olivia', 'owner'),
  member('a', 'Alan', 'admin'),
  member('m', 'Margaret', 'moderator'),
  member('u', 'Ursula', 'member'),
];

const page = <T,>(items: T[], nextOffset: number | null = null): Paginated<T> => ({
  items,
  pagination: {
    limit: 20,
    offset: 0,
    previousOffset: null,
    nextOffset,
    currentPage: 1,
    pageCount: 1,
    totalCount: items.length,
  } as Paginated<T>['pagination'],
});

const invitation: CommunityInvitation = {
  cuid: 'i1',
  email: 'grace@example.com',
  role: 'moderator',
  created_at: new Date().toISOString(),
  expires_at: new Date().toISOString(),
  is_expired: false,
  bounced_at: null,
  bounce_type: null,
  hidden_from_member_list: false,
  access_groups: [],
  access_days: null,
  member_tags: [],
};

const allRights = {
  canAddCommunityMembers: true,
  canUpdateCommunityMembers: true,
  canRemoveCommunityMembers: true,
  canRemoveMembersForContent: true,
};

function renderManager(
  currentRole: CommunityRole,
  permissions: Omit<typeof allRights, 'canRemoveMembersForContent'> = allRights,
  more: Partial<React.ComponentProps<typeof CommunityMembersManager>> = {},
) {
  const manager = (refreshKey: number, changes: typeof more = {}) => (
    <AppDataProvider>
      <CommunityMembersManager
        communityCuid="c1"
        communitySlug="tests"
        currentRole={currentRole}
        permissions={permissions}
        refreshKey={refreshKey}
        {...more}
        {...changes}
      />
      <Toaster />
    </AppDataProvider>
  );
  const { rerender } = render(manager(0), { wrapper: WithModerationRules });
  // Another manager changed the members or the invitations
  return { changeElsewhere: (changes?: typeof more) => act(async () => rerender(manager(1, changes))) };
}

beforeEach(() => {
  vi.restoreAllMocks();
  // jsdom has no scrollIntoView: the first field with an error scrolls into view
  Element.prototype.scrollIntoView = vi.fn();
  vi.spyOn(knowiiApiClient.communities.members, 'list').mockResolvedValue({ ok: true, message: '', data: page(members) });
  vi.spyOn(knowiiApiClient.communities.invitations, 'list').mockResolvedValue({ ok: true, message: '', data: page([invitation]) });
  vi.spyOn(knowiiApiClient.communities.members, 'joinBlocks').mockResolvedValue({ ok: true, message: '', data: [] });
});

describe('role hierarchy helpers (#1242)', () => {
  it('acts only on lower roles and gives only lower roles', () => {
    expect(canActOnRole('owner', 'admin')).toBe(true);
    expect(canActOnRole('admin', 'admin')).toBe(false);
    expect(canActOnRole('admin', 'owner')).toBe(false);
    expect(canActOnRole('moderator', 'member')).toBe(true);
    expect(grantableRoles('owner')).toEqual(['admin', 'moderator', 'member']);
    expect(grantableRoles('admin')).toEqual(['moderator', 'member']);
    expect(grantableRoles('moderator')).toEqual(['member']);
    expect(grantableRoles('member')).toEqual([]);
  });
});

describe('CommunityMembersManager', () => {
  it('gives the focus to the email address when the home of the community sends the owner there (#1575)', async () => {
    window.location.hash = '#invitation-email';
    renderManager('owner');
    expect(screen.getByLabelText('Invite by email')).toHaveFocus();
    // The lists load after it, and leave the focus there
    await screen.findByText('Pending invitations');
    expect(screen.getByLabelText('Invite by email')).toHaveFocus();
    window.location.hash = '';
  });

  it('says with a label that an invitation expired, and says nothing on another one (#1602)', async () => {
    const old = { ...invitation, cuid: 'i-old', email: 'old@example.com', is_expired: true };
    vi.spyOn(knowiiApiClient.communities.invitations, 'list').mockResolvedValue({ ok: true, message: '', data: page([invitation, old]) });
    renderManager('owner');

    const row = (await screen.findByText('old@example.com')).closest('li') as HTMLElement;
    expect(badgeWith('Expired', row)).toHaveClass('border-border-strong');
    expect(badgesWith('Expired')).toHaveLength(1);
  });

  it('says over the form that nobody new can join, and at the invitations that nobody can accept one (#1910)', async () => {
    const message =
      'All 5 places for members are in use. Nobody new can join, and everybody who is in stays. For more, you need a larger plan.';
    renderManager('owner', allRights, { full: { message, plan_url: '/tests/plan' } });
    await screen.findByText('grace@example.com');

    const part = within(screen.getByRole('region', { name: 'Members' }));
    expect(part.getByText(message)).toBeInTheDocument();
    expect(part.getByRole('link', { name: /^See the plans/ })).toHaveAttribute('href', '/tests/plan');
    // To invite somebody still works
    expect(part.getByRole('button', { name: 'Invite' })).toBeEnabled();
    expect(within(screen.getByRole('region', { name: 'Pending invitations' })).getByText(INVITATION_WORDS.pendingFull)).toBeInTheDocument();
  });

  describe('an invitation of a full community', () => {
    const create = () => vi.spyOn(knowiiApiClient.communities.invitations, 'create');
    const aTurn = () => act(() => new Promise<void>((resolve) => setTimeout(resolve, 20)));
    const fill = async () => {
      renderManager('owner', allRights, { full: { message: 'Full' } });
      await screen.findByText('grace@example.com');
      await userEvent.type(screen.getByLabelText('Invite by email'), 'ada@example.com');
      await userEvent.click(screen.getByRole('button', { name: 'Invite' }));
      return within(await screen.findByRole('dialog', { name: INVITATION_WORDS.fullQuestion }));
    };

    it('asks first: "Cancel" sends nothing, and the address stays', async () => {
      const sends = create();
      const dialog = await fill();
      expect(dialog.getByText(INVITATION_WORDS.fullText)).toBeInTheDocument();
      await userEvent.click(dialog.getByRole('button', { name: 'Cancel' }));

      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      expect(sends).not.toHaveBeenCalled();
      expect(screen.getByLabelText('Invite by email')).toHaveValue('ada@example.com');
      await waitFor(() => expect(screen.getByRole('button', { name: 'Invite' })).toHaveFocus());
    });

    it('goes out after a yes, and the focus goes to the field for the next one', async () => {
      const sends = create().mockResolvedValue({ ok: true, message: '', data: { ...invitation, email: 'ada@example.com' } });
      const dialog = await fill();
      await userEvent.click(dialog.getByRole('button', { name: 'Invite' }));

      expect(await screen.findByText('Invitation sent to ada@example.com')).toBeInTheDocument();
      expect(sends).toHaveBeenCalledOnce();
      expect(sends).toHaveBeenCalledWith('c1', expect.objectContaining({ email: 'ada@example.com', role: 'member' }));
      await waitFor(() => expect(screen.getByLabelText('Invite by email')).toHaveFocus());
      expect(screen.getByLabelText('Invite by email')).toHaveValue('');

      // "Cancel" of the next question gives the focus back to its own button
      await userEvent.type(screen.getByLabelText('Invite by email'), 'grete@example.com');
      await userEvent.click(screen.getByRole('button', { name: 'Invite' }));
      await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Cancel' }));
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      await aTurn();
      expect(screen.getByRole('button', { name: 'Invite' })).toHaveFocus();
    });

    it('shows a refused address at its field, with the address in it', async () => {
      create().mockResolvedValue({ ok: false, status: 400, message: 'No', errors: { email: ['This person is a member already.'] } });
      const dialog = await fill();
      await userEvent.click(dialog.getByRole('button', { name: 'Invite' }));

      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      expect(screen.getByLabelText('Invite by email')).toHaveAccessibleDescription('This person is a member already.');
      await waitFor(() => expect(screen.getByLabelText('Invite by email')).toHaveFocus());
      expect(screen.getByLabelText('Invite by email')).toHaveValue('ada@example.com');
    });
  });

  it('says nothing at the invitations of a full community when there is none, or when there is a place', async () => {
    vi.spyOn(knowiiApiClient.communities.invitations, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: page<CommunityInvitation>([]),
    });
    renderManager('owner', allRights, { full: { message: 'Full' } });
    expect(await screen.findByText('No pending invitations')).toBeInTheDocument();
    expect(screen.queryByText(INVITATION_WORDS.pendingFull)).toBeNull();
    expect(screen.queryByRole('link', { name: /^See the plans/ })).toBeNull();
  });

  describe('a team without a free place (#1910)', () => {
    const words = 'All 3 places for admins and moderators are in use. Everybody keeps the role. For more, you need a larger plan.';
    const refusal = { ok: false as const, status: 403, message: words, isOfPlan: true as const, planUrl: '/tests/plan' };
    const choose = async (list: string, role: string) => {
      await userEvent.click(screen.getByRole('button', { name: list }));
      await userEvent.click(await screen.findByRole('option', { name: role }));
    };

    it('stands in one box with the members, over the form', async () => {
      const members = 'All 5 places for members are in use. Nobody new can join, and everybody who is in stays.';
      renderManager('owner', allRights, {
        full: { message: `${members} For more, you need a larger plan.`, plan_url: '/tests/plan' },
        fullTeam: { message: words, plan_url: '/tests/plan' },
      });
      await screen.findByText('grace@example.com');
      const part = within(screen.getByRole('region', { name: 'Members' }));
      expect(part.getByText(members)).toBeInTheDocument();
      expect(part.getByText(words)).toBeInTheDocument();
      // Beside a form: what the person wrote stays when they look at the plans
      expect(part.getAllByRole('link', { name: 'See the plans (in a new tab)' })).toHaveLength(1);
      expect(part.getByRole('link', { name: /^See the plans/ })).toHaveAttribute('target', '_blank');
      expect(part.getByRole('button', { name: 'Invite' })).toBeEnabled();
    });

    it('says at the invitations with a role what the person gets, and nothing when all of them are for members', async () => {
      const list = vi.spyOn(knowiiApiClient.communities.invitations, 'list');
      const withRole = (role: CommunityInvitation['role']) =>
        list.mockResolvedValue({
          ok: true,
          message: '',
          data: page([
            { ...invitation, role: 'member' },
            { ...invitation, cuid: 'i2', email: 'edsger@example.com', role },
          ]),
        });
      for (const role of ['moderator', 'admin'] as const) {
        withRole(role);
        renderManager('owner', allRights, { fullTeam: { message: words } });
        await screen.findByText('edsger@example.com');
        expect(
          within(screen.getByRole('region', { name: 'Pending invitations' })).getByText(INVITATION_WORDS.fullTeam),
        ).toBeInTheDocument();
        expect(screen.queryByText(INVITATION_WORDS.pendingFull)).toBeNull();
        cleanup();
      }

      // Only the members are full, or there is a place
      renderManager('owner', allRights, { full: { message: 'Full' } });
      await screen.findByText('edsger@example.com');
      expect(screen.queryByText(INVITATION_WORDS.fullTeam)).toBeNull();
      cleanup();
      renderManager('owner');
      await screen.findByText('edsger@example.com');
      expect(screen.queryByText(INVITATION_WORDS.fullTeam)).toBeNull();
      cleanup();

      withRole('member');
      renderManager('owner', allRights, { fullTeam: { message: words } });
      await screen.findByText('edsger@example.com');
      expect(screen.queryByText(INVITATION_WORDS.fullTeam)).toBeNull();
    });

    it('keeps the role after a refusal, and leads to the plans', async () => {
      const onPlacesChanged = vi.fn();
      const update = vi
        .spyOn(knowiiApiClient.communities.members, 'updateRole')
        .mockResolvedValue({ ...refusal, errors: { role: [words] } });
      renderManager('owner', allRights, { onPlacesChanged });
      await screen.findByText('Ursula');
      await choose('Role of Ursula: Member', 'Moderator');

      // An error is an alert, and stays until the person closes it
      await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent(words));
      expect(screen.getByRole('link', { name: 'See the plans' })).toHaveAttribute('href', '/tests/plan');
      expect(screen.getByRole('button', { name: 'Role of Ursula: Member' })).toBeInTheDocument();
      // The page is older than the last place
      expect(onPlacesChanged).toHaveBeenCalledTimes(1);

      // Another refusal is not about the places
      update.mockResolvedValue({ ok: false, status: 403, message: 'Not your right', errors: {} });
      await choose('Role of Ursula: Member', 'Moderator');
      expect(await screen.findByText('Not your right')).toBeInTheDocument();
      expect(screen.getAllByRole('link', { name: 'See the plans' })).toHaveLength(1);
      expect(onPlacesChanged).toHaveBeenCalledTimes(1);
    });

    it('asks for the places again after a new role, and after one that is taken away: every choice stays in the lists', async () => {
      const onPlacesChanged = vi.fn();
      vi.spyOn(knowiiApiClient.communities.members, 'updateRole').mockImplementation(async (_community, cuid, role) => ({
        ok: true,
        message: '',
        data: { ...(members.find((one) => one.cuid === cuid) as CommunityMember), role },
      }));
      renderManager('owner', allRights, { onPlacesChanged, fullTeam: { message: words } });
      await screen.findByText('Ursula');
      await choose('Role of Ursula: Member', 'Moderator');
      expect(await screen.findByRole('button', { name: 'Role of Ursula: Moderator' })).toBeInTheDocument();
      expect(onPlacesChanged).toHaveBeenCalledTimes(1);

      // Somebody of the team can change the role or leave the team, also in a full one
      await choose('Role of Alan: Admin', 'Moderator');
      expect(await screen.findByRole('button', { name: 'Role of Alan: Moderator' })).toBeInTheDocument();
      await choose('Role of Margaret: Moderator', 'Member');
      expect(await screen.findByRole('button', { name: 'Role of Margaret: Member' })).toBeInTheDocument();
      expect(onPlacesChanged).toHaveBeenCalledTimes(3);
      expect(screen.getByRole('button', { name: 'Remove Ursula' })).toBeEnabled();
      expect(screen.getByRole('button', { name: /^Cancel the invitation/ })).toBeEnabled();
      expect(screen.getByRole('link', { name: INVITATION_WORDS.importLink })).toBeInTheDocument();
    });

    it('asks before a role is taken away in a team over its number, because nobody can give it back', async () => {
      const update = vi.spyOn(knowiiApiClient.communities.members, 'updateRole').mockImplementation(async (_community, cuid, role) => ({
        ok: true,
        message: '',
        data: { ...(members.find((one) => one.cuid === cuid) as CommunityMember), role },
      }));
      renderManager('owner', allRights, { fullTeam: { message: words, is_over: true } });
      await screen.findByText('Ursula');
      await choose('Role of Margaret: Moderator', 'Member');
      const question = await screen.findByRole('dialog', { name: 'Take the role away from Margaret?' });
      expect(question).toHaveAccessibleDescription(
        'They become a member. You cannot give it back on this plan, because the team has more people than places.',
      );
      expect(update).not.toHaveBeenCalled();

      await userEvent.click(within(question).getByRole('button', { name: 'Cancel' }));
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      expect(screen.getByRole('button', { name: 'Role of Margaret: Moderator' })).toBeInTheDocument();
      expect(update).not.toHaveBeenCalled();

      await choose('Role of Margaret: Moderator', 'Member');
      await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Take the role away' }));
      expect(await screen.findByRole('button', { name: 'Role of Margaret: Member' })).toBeInTheDocument();
      expect(update).toHaveBeenCalledExactlyOnceWith(expect.any(String), 'm', 'member');
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

      // They stay in the team: no question
      await choose('Role of Alan: Admin', 'Moderator');
      expect(await screen.findByRole('button', { name: 'Role of Alan: Moderator' })).toBeInTheDocument();
      expect(screen.queryByRole('dialog')).toBeNull();
      // Nor for a person who had no role
      await choose('Role of Ursula: Member', 'Member');
      expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('says it at the list of the roles in the form, with the way to the plans, and keeps the address', async () => {
      const create = vi
        .spyOn(knowiiApiClient.communities.invitations, 'create')
        .mockResolvedValue({ ...refusal, errors: { role: [words] } });
      const onPlacesChanged = vi.fn();
      renderManager('owner', allRights, { onPlacesChanged });
      expect(screen.getByLabelText('Role')).not.toHaveAttribute('aria-describedby');
      await userEvent.type(screen.getByLabelText('Invite by email'), 'edsger@example.com');
      await userEvent.click(screen.getByRole('button', { name: 'Invite' }));

      const alert = await screen.findByRole('alert');
      expect(alert).toHaveTextContent(words);
      const more = within(alert).getByRole('link', { name: 'See the plans (in a new tab)' });
      expect(more).toHaveAttribute('href', '/tests/plan');
      const list = screen.getByLabelText('Role');
      expect(list).toHaveAccessibleDescription(words);
      expect(list).toBeInvalid();
      expect(screen.getByLabelText('Invite by email')).toHaveValue('edsger@example.com');
      expect(screen.getAllByText(words)).toHaveLength(1);
      expect(onPlacesChanged).not.toHaveBeenCalled();

      create.mockResolvedValue({ ok: false, status: 400, message: '', errors: { email: ['Already invited'] } });
      await userEvent.click(screen.getByRole('button', { name: 'Invite' }));
      expect(await screen.findByText('Already invited')).toBeInTheDocument();
      expect(screen.getByLabelText('Role')).toBeValid();
      expect(screen.getByLabelText('Role')).not.toHaveAttribute('aria-describedby');
      expect(screen.queryByText(words)).toBeNull();

      // Another choice takes the sentence away
      create.mockResolvedValue({ ...refusal, errors: { role: [words] } });
      await userEvent.click(screen.getByRole('button', { name: 'Invite' }));
      expect(await screen.findByText(words)).toBeInTheDocument();
      await userEvent.click(screen.getByLabelText('Role'));
      await userEvent.click(await screen.findByRole('option', { name: 'Moderator' }));
      await waitFor(() => expect(screen.queryByText(words)).toBeNull());
    });

    it('says only what to do at the role when the number is over the form already', async () => {
      vi.spyOn(knowiiApiClient.communities.invitations, 'create').mockResolvedValue({ ...refusal, errors: { role: [words] } });
      renderManager('owner', allRights, { fullTeam: { message: words, plan_url: '/tests/plan' } });
      await userEvent.type(screen.getByLabelText('Invite by email'), 'edsger@example.com');
      await userEvent.click(screen.getByRole('button', { name: 'Invite' }));

      expect(await screen.findByText('The team has no free place. Choose the role Member.')).toBeInTheDocument();
      expect(screen.getByLabelText('Role')).toHaveAccessibleDescription('The team has no free place. Choose the role Member.');
      expect(screen.getAllByText(words)).toHaveLength(1);
      expect(screen.getAllByRole('link', { name: /^See the plans/ })).toHaveLength(1);
    });

    it('says the number one time also when the box comes after the refusal', async () => {
      vi.spyOn(knowiiApiClient.communities.invitations, 'create').mockResolvedValue({ ...refusal, errors: { role: [words] } });
      const { changeElsewhere } = renderManager('owner');
      await userEvent.type(screen.getByLabelText('Invite by email'), 'edsger@example.com');
      await userEvent.click(screen.getByRole('button', { name: 'Invite' }));
      expect(await screen.findByText(words)).toBeInTheDocument();

      await changeElsewhere({ fullTeam: { message: words, plan_url: '/tests/plan' } });
      expect(screen.getAllByText(words)).toHaveLength(1);
      expect(screen.getAllByRole('link', { name: /^See the plans/ })).toHaveLength(1);
      expect(screen.getByLabelText('Role')).toHaveAccessibleDescription('The team has no free place. Choose the role Member.');
    });

    it.each([
      ['with the box', { message: words }],
      ['without the box', undefined],
    ])('%s: a refusal of the role that is not about the plan keeps its own words, also after one of the plan', async (_, fullTeam) => {
      const create = vi
        .spyOn(knowiiApiClient.communities.invitations, 'create')
        .mockResolvedValue({ ...refusal, errors: { role: [words] } });
      renderManager('owner', allRights, { fullTeam });
      await userEvent.type(screen.getByLabelText('Invite by email'), 'edsger@example.com');
      await userEvent.click(screen.getByRole('button', { name: 'Invite' }));
      await waitFor(() => expect(screen.getByLabelText('Role')).toBeInvalid());

      create.mockResolvedValue({ ok: false, status: 400, message: '', errors: { role: ['You cannot give this role'] } });
      await userEvent.click(screen.getByRole('button', { name: 'Invite' }));
      expect(await screen.findByText('You cannot give this role')).toBeInTheDocument();
      expect(screen.getByLabelText('Role')).toHaveAccessibleDescription('You cannot give this role');
      expect(screen.queryByText(INVITATION_WORDS.roleNeedsPlace)).toBeNull();
      expect(screen.queryAllByText(words)).toHaveLength(fullTeam ? 1 : 0);
    });
  });

  it('asks for the places again after a removal, and not after one that failed', async () => {
    const onPlacesChanged = vi.fn();
    const remove = vi
      .spyOn(knowiiApiClient.communities.members, 'remove')
      .mockResolvedValueOnce({ ok: false, status: 500, message: 'Not removed', errors: {} })
      .mockResolvedValueOnce({ ok: true, message: '', data: undefined });
    renderManager('owner', allRights, { onPlacesChanged });
    await userEvent.click(await screen.findByRole('button', { name: 'Remove Ursula' }));
    const dialog = await screen.findByRole('dialog', { name: 'Remove Ursula?' });
    await userEvent.click(within(dialog).getByRole('radio', { name: 'For another reason' }));
    const confirm = () => userEvent.click(within(dialog).getByRole('button', { name: 'Remove' }));
    await confirm();
    await waitFor(() => expect(remove).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(within(dialog).getByRole('button', { name: 'Remove' })).toBeEnabled());
    expect(onPlacesChanged).not.toHaveBeenCalled();
    await confirm();
    await waitFor(() => expect(onPlacesChanged).toHaveBeenCalledTimes(1));
    expect(remove).toHaveBeenCalledTimes(2);
  });

  it('leaves the focus where it is without that address', async () => {
    renderManager('owner');
    await screen.findByText('Pending invitations');
    expect(document.body).toHaveFocus();
  });

  const failure = { ok: false as const, status: 500, message: 'The server failed', errors: {} };

  it('shows a placeholder while the members and the invitations load, never the text of an empty list (#1588)', async () => {
    vi.spyOn(knowiiApiClient.communities.members, 'list').mockReturnValue(new Promise(() => undefined));
    vi.spyOn(knowiiApiClient.communities.invitations, 'list').mockReturnValue(new Promise(() => undefined));
    renderManager('admin');

    const labels = [screen.getByText('Loading the members'), screen.getByText('Loading the pending invitations')];
    for (const label of labels) {
      expect(label.closest('[role="status"]')).toBeInTheDocument();
      // Assistive technology may ignore what a busy element holds
      expect(label.closest('[aria-busy="true"]')).toBeNull();
    }
    expect(screen.queryByText('No members yet')).not.toBeInTheDocument();
    expect(screen.queryByText('No pending invitations')).not.toBeInTheDocument();
  });

  it('says that the members did not load, and loads them again with "Try again" (#1588)', async () => {
    const list = vi.spyOn(knowiiApiClient.communities.members, 'list').mockResolvedValue(failure);
    renderManager('admin');

    const card = screen.getByText('Members', { selector: '#members-title' }).closest('[aria-labelledby="members-title"]') as HTMLElement;
    expect(await within(card).findByRole('alert')).toHaveTextContent('The members did not load.');
    expect(within(card).queryByText('No members yet')).not.toBeInTheDocument();
    // The card says it: no toast says it a second time
    expect(screen.queryByText('The server failed')).not.toBeInTheDocument();

    const button = within(card).getByRole('button', { name: 'Try again' });
    await userEvent.click(button);
    // It failed again: the words change in between, so they are said again
    await waitFor(() => expect(list).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(within(card).getByRole('alert')).toHaveTextContent('The members did not load.'));
    expect(button).toHaveFocus();

    list.mockResolvedValue({ ok: true, message: '', data: page(members) });
    await userEvent.click(button);
    expect(await within(card).findByText('Olivia')).toBeInTheDocument();
    await waitFor(() => expect(document.getElementById('members-title')).toHaveFocus());
  });

  it('keeps the members on the screen when a later load fails (#1588)', async () => {
    renderManager('admin');
    await screen.findByText('Olivia');
    const list = vi.spyOn(knowiiApiClient.communities.members, 'list').mockResolvedValue(failure);

    await userEvent.type(screen.getByRole('searchbox', { name: 'Search the members' }), 'a');
    // The toast comes with the answer: only then the page shows what the failure did
    expect(await screen.findByText('The server failed')).toBeInTheDocument();
    expect(list).toHaveBeenCalled();

    expect(screen.getByText('Olivia')).toBeInTheDocument();
    expect(screen.queryByText('The members did not load.')).not.toBeInTheDocument();
  });

  it('keeps the pending invitations on the screen when a later load fails, and a toast says so (#1588)', async () => {
    const { changeElsewhere } = renderManager('admin');
    await screen.findByText('grace@example.com');
    vi.spyOn(knowiiApiClient.communities.invitations, 'list').mockResolvedValue({ ...failure, message: 'No invitations now' });

    await changeElsewhere();

    expect(await screen.findByText('No invitations now')).toBeInTheDocument();
    expect(screen.getByText('grace@example.com')).toBeInTheDocument();
    expect(screen.queryByText('The pending invitations did not load.')).not.toBeInTheDocument();
  });

  it('says that the pending invitations did not load, and loads them again with "Try again" (#1588)', async () => {
    const list = vi.spyOn(knowiiApiClient.communities.invitations, 'list').mockResolvedValue(failure);
    renderManager('admin');

    expect(await screen.findByText('The pending invitations did not load.')).toHaveAttribute('role', 'alert');
    expect(screen.queryByText('No pending invitations')).not.toBeInTheDocument();
    expect(screen.queryByText('The server failed')).not.toBeInTheDocument();

    list.mockResolvedValue({ ok: true, message: '', data: page([invitation]) });
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }));
    expect(await screen.findByText('grace@example.com')).toBeInTheDocument();
    await waitFor(() => expect(document.getElementById('invitations-title')).toHaveFocus());
  });

  it('lists the members with their role, and offers controls only below the role of an admin (#1242)', async () => {
    renderManager('admin');

    const list = await screen.findByRole('list', { name: 'Members' });
    await within(list).findByText('Olivia');

    expect(within(list).getByRole('link', { name: 'Ursula' })).toHaveAttribute('href', '/community/tests/member/ursula');
    expect(within(list).queryByRole('button', { name: 'Remove Olivia' })).not.toBeInTheDocument();
    expect(within(list).queryByRole('button', { name: 'Remove Alan' })).not.toBeInTheDocument();
    expect(within(list).getByRole('button', { name: 'Remove Margaret' })).toBeInTheDocument();
    expect(within(list).getByRole('button', { name: 'Remove Ursula' })).toBeInTheDocument();
    expect(within(list).queryByRole('button', { name: /Role of Alan/ })).not.toBeInTheDocument();
    expect(within(list).getByRole('button', { name: 'Role of Ursula: Member' })).toHaveTextContent('Member');
    // A role that an admin cannot change is a label, as on each other page (#1602)
    expect(badgeWith('Owner', list)).toHaveClass('border-border-strong');
    expect(badgeWith('Admin', list)).toHaveClass('border-border-strong');
  });

  it('marks a member who hides from the member list, and no other member (#1466)', async () => {
    vi.spyOn(knowiiApiClient.communities.members, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: page([...members, { ...member('q', 'Quinn', 'member'), in_member_list: false }]),
    });
    renderManager('admin');

    const list = await screen.findByRole('list', { name: 'Members' });
    await within(list).findByText('Quinn');

    const entryOf = (name: string) => within(list).getByRole('link', { name }).closest('li') as HTMLElement;
    expect(within(entryOf('Quinn')).getByText('Hidden from the list')).toBeInTheDocument();
    expect(within(entryOf('Ursula')).queryByText('Hidden from the list')).not.toBeInTheDocument();
    expect(within(list).getAllByText('Hidden from the list')).toHaveLength(1);
  });

  it('does not show the headline of a member: the second line stays the username (#1688)', async () => {
    renderManager('admin');

    const list = await screen.findByRole('list', { name: 'Members' });
    expect(await within(list).findByText('@ursula')).toBeInTheDocument();
    expect(screen.queryByText(/The headline of/)).not.toBeInTheDocument();
  });

  it('changes a role (#1242)', async () => {
    const update = vi
      .spyOn(knowiiApiClient.communities.members, 'updateRole')
      .mockResolvedValue({ ok: true, message: '', data: member('u', 'Ursula', 'moderator') });
    renderManager('owner');

    await userEvent.click(await screen.findByRole('button', { name: /Role of Ursula/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Moderator' }));

    await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 'u', 'moderator'));
  });

  it('removes a member after a confirmation (#1242)', async () => {
    const remove = vi.spyOn(knowiiApiClient.communities.members, 'remove').mockResolvedValue({ ok: true, message: '', data: undefined });
    renderManager('owner');

    await userEvent.click(await screen.findByRole('button', { name: 'Remove Margaret' }));
    const dialog = await screen.findByRole('dialog', { name: 'Remove Margaret?' });
    // The question says what the removal does, the group conversations included (ADR 0028 point 6)
    expect(dialog).toHaveAccessibleDescription(
      'They lose access to the community. What they wrote stays. They also leave its group conversations. They cannot join again by themselves, even when the community is open: you can invite them again, or let them join again.',
    );
    await userEvent.click(within(dialog).getByRole('radio', { name: 'For another reason' }));
    await userEvent.click(within(dialog).getByRole('button', { name: 'Remove' }));

    await waitFor(() => expect(remove).toHaveBeenCalledWith('c1', 'm', {}));
    await waitFor(() => expect(screen.queryByRole('link', { name: 'Margaret' })).not.toBeInTheDocument());
  });

  it.each([
    ['the next row', () => members, 'Margaret'],
    ['the row before, for the last one', () => members, 'Ursula'],
    ['the title of the list, for the only one', () => members.filter((item) => item.name === 'Ursula'), 'Ursula'],
  ])('gives the focus after a removal to %s', async (_where, shown, name) => {
    const items = shown();
    vi.spyOn(knowiiApiClient.communities.members, 'list').mockResolvedValue({ ok: true, message: '', data: page(items) });
    vi.spyOn(knowiiApiClient.communities.members, 'remove').mockResolvedValue({ ok: true, message: '', data: undefined });
    renderManager('owner');
    const index = items.findIndex((item) => item.name === name);
    const neighbour = items[index + 1] ?? items[index - 1];

    await userEvent.click(await screen.findByRole('button', { name: `Remove ${name}` }));
    const dialog = await screen.findByRole('dialog', { name: `Remove ${name}?` });
    await userEvent.click(within(dialog).getByRole('radio', { name: 'For another reason' }));
    await userEvent.click(within(dialog).getByRole('button', { name: 'Remove' }));

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() =>
      expect(neighbour ? screen.getByRole('link', { name: neighbour.name }).closest('li') : screen.getByText('Members')).toHaveFocus(),
    );
  });

  it('offers no removal because of what the member wrote without the right of the server (#1394)', async () => {
    renderManager('moderator', { canAddCommunityMembers: true, canUpdateCommunityMembers: true, canRemoveCommunityMembers: true });

    await userEvent.click(await screen.findByRole('button', { name: 'Remove Ursula' }));
    const dialog = await screen.findByRole('dialog', { name: 'Remove Ursula?' });

    expect(within(dialog).getAllByRole('radio')).toEqual([within(dialog).getByRole('radio', { name: 'For another reason' })]);
  });

  it('removes a member because of what they wrote with the rule and the note, and shows the errors of the fields (#1394)', async () => {
    const remove = vi
      .spyOn(knowiiApiClient.communities.members, 'remove')
      .mockResolvedValueOnce({ ok: false, status: 400, message: 'Invalid', errors: { note: ['The note is not good.'] } })
      .mockResolvedValue({ ok: true, message: '', data: undefined });
    renderManager('owner');

    await userEvent.click(await screen.findByRole('button', { name: 'Remove Margaret' }));
    const dialog = await screen.findByRole('dialog', { name: 'Remove Margaret?' });
    await userEvent.click(within(dialog).getByRole('radio', { name: 'Because of what they wrote or their profile' }));
    await userEvent.click(within(dialog).getByRole('button', { name: /Which rule does it break\?/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Harassment and hate' }));
    await userEvent.type(within(dialog).getByRole('textbox'), 'Insults');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Remove' }));
    expect(await within(dialog).findByText('The note is not good.')).toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Remove' }));

    expect(remove).toHaveBeenLastCalledWith('c1', 'm', { ground: 'policy_harassment', note: 'Insults' });
    await waitFor(() => expect(screen.queryByRole('link', { name: 'Margaret' })).not.toBeInTheDocument());
  });

  it('invites by email with a role lower than its own, and shows server field errors (#1242)', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.invitations, 'create')
      .mockResolvedValueOnce({
        ok: false,
        status: 400,
        message: 'Invalid',
        errors: { email: ['This person is already a member of the community'] },
      })
      .mockResolvedValueOnce({ ok: true, message: '', data: { ...invitation, email: 'ada@example.com', role: 'member' } });
    renderManager('moderator', allRights);

    await userEvent.type(await screen.findByLabelText('Invite by email'), 'ada@example.com');
    // A moderator only gives the member role
    await userEvent.click(screen.getByRole('button', { name: /^Role(?! of)/ }));
    expect(screen.getAllByRole('option').map((option) => option.textContent)).toEqual(['Member']);
    await userEvent.keyboard('{Escape}');

    await userEvent.click(screen.getByRole('button', { name: 'Invite' }));
    expect(await screen.findByText('This person is already a member of the community')).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Invite' }));
    await waitFor(() =>
      expect(create).toHaveBeenLastCalledWith('c1', {
        email: 'ada@example.com',
        role: 'member',
        access_groups: [],
        member_tags: [],
        access_days: null,
      }),
    );
    await waitFor(() => expect(screen.getByLabelText('Invite by email')).toHaveValue(''));
  });

  it('puts the focus back in the email field after an invitation is sent with the keyboard (#1618)', async () => {
    vi.spyOn(knowiiApiClient.communities.invitations, 'create').mockResolvedValue({
      ok: true,
      message: '',
      data: { ...invitation, email: 'ada@example.com', role: 'member' },
    });
    renderManager('owner');

    const email = await screen.findByLabelText('Invite by email');
    await userEvent.type(email, 'ada@example.com');
    const invite = screen.getByRole('button', { name: 'Invite' });
    act(() => invite.focus());
    await userEvent.keyboard('{Enter}');

    await waitFor(() => expect(email).toHaveValue(''));
    expect(email).toHaveFocus();
  });

  it('refuses an invalid email address before calling the API (#1242)', async () => {
    const create = vi.spyOn(knowiiApiClient.communities.invitations, 'create');
    renderManager('owner');

    await userEvent.type(await screen.findByLabelText('Invite by email'), 'not an email');
    await userEvent.click(screen.getByRole('button', { name: 'Invite' }));

    expect(await screen.findByText('Enter a valid email address')).toBeInTheDocument();
    expect(create).not.toHaveBeenCalled();
  });

  it('lists the pending invitations and cancels the ones below its role (#1242)', async () => {
    const cancel = vi
      .spyOn(knowiiApiClient.communities.invitations, 'cancel')
      .mockResolvedValue({ ok: true, message: '', data: undefined });
    renderManager('admin');

    const list = await screen.findByRole('list', { name: 'Pending invitations' });
    expect(within(list).getByText('grace@example.com')).toBeInTheDocument();
    await userEvent.click(within(list).getByRole('button', { name: 'Cancel the invitation to grace@example.com' }));

    await waitFor(() => expect(cancel).toHaveBeenCalledWith('c1', 'i1'));
    await waitFor(() => expect(screen.getByText('No pending invitations')).toBeInTheDocument());
  });

  it('shows the report of the mail provider on a pending invitation, in words (#1478)', async () => {
    vi.spyOn(knowiiApiClient.communities.invitations, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: page([
        { ...invitation, cuid: 'i2', email: 'hard@example.com', bounced_at: '2026-11-23T10:00:00.000000Z', bounce_type: 'hard' },
        { ...invitation, cuid: 'i3', email: 'soft@example.com', bounced_at: '2026-11-23T10:00:00.000000Z', bounce_type: 'soft' },
        { ...invitation, cuid: 'i4', email: 'fine@example.com' },
      ]),
    });
    renderManager('admin');

    const list = await screen.findByRole('list', { name: 'Pending invitations' });
    const rows = within(list).getAllByRole('listitem');
    expect(rows[0]).toHaveTextContent(INVITATION_WORDS.bounceHard);
    expect(rows[1]).toHaveTextContent(INVITATION_WORDS.bounceSoft);
    expect(rows[2]).not.toHaveTextContent(INVITATION_WORDS.bounceHard);
    expect(rows[2]).not.toHaveTextContent(INVITATION_WORDS.bounceSoft);
    expect(INVITATION_WORDS.bounceHard).toBe('This address could not be reached. Check it, then invite again.');
    expect(INVITATION_WORDS.bounceSoft).toBe('The email to this address did not arrive yet. Invite again later.');
  });

  it('shows on a pending invitation, in words, that it carries the choice to be hidden from the member list (#1795)', async () => {
    vi.spyOn(knowiiApiClient.communities.invitations, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: page([
        { ...invitation, cuid: 'i2', email: 'hidden@example.com', hidden_from_member_list: true },
        { ...invitation, cuid: 'i3', email: 'shown@example.com' },
      ]),
    });
    renderManager('admin');

    const list = await screen.findByRole('list', { name: 'Pending invitations' });
    const rows = within(list).getAllByRole('listitem');
    expect(rows[0]).toHaveTextContent(INVITATION_WORDS.pendingHidden);
    expect(rows[1]).not.toHaveTextContent(INVITATION_WORDS.pendingHidden);
    expect(INVITATION_WORDS.pendingHidden).toBe('Hidden from the member list at the join');
  });

  it('shows no invitation form and no controls without the rights (#1242)', async () => {
    renderManager('moderator', { canAddCommunityMembers: false, canUpdateCommunityMembers: false, canRemoveCommunityMembers: false });

    await screen.findByRole('link', { name: 'Ursula' });
    expect(screen.queryByLabelText('Invite by email')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Remove/ })).not.toBeInTheDocument();
    expect(screen.queryByRole('list', { name: 'Pending invitations' })).not.toBeInTheDocument();
  });
});

describe('removed members (#1486)', () => {
  const block: CommunityJoinBlock = { cuid: 'r1', name: 'Rita', username: 'rita', removed_at: new Date().toISOString() };

  it('lists the removed members, and lets a manager say "May join again"', async () => {
    vi.spyOn(knowiiApiClient.communities.members, 'joinBlocks').mockResolvedValue({ ok: true, message: '', data: [block] });
    const lift = vi
      .spyOn(knowiiApiClient.communities.members, 'liftJoinBlock')
      .mockResolvedValue({ ok: true, message: '', data: undefined });
    renderManager('admin');

    const list = await screen.findByRole('list', { name: 'Removed members' });
    expect(within(list).getByText('Rita')).toBeInTheDocument();
    expect(screen.getByText(/cannot join the community by themselves, even when it is open/)).toBeInTheDocument();

    screen.getByRole('button', { name: 'May join again: Rita' }).focus();
    await userEvent.keyboard('{Enter}');

    await waitFor(() => expect(lift).toHaveBeenCalledWith('c1', 'r1'));
    await waitFor(() => expect(screen.queryByRole('list', { name: 'Removed members' })).toBeNull());
  });

  it('shows nothing without a removed member', async () => {
    renderManager('admin');

    await screen.findByRole('link', { name: 'Ursula' });
    expect(screen.queryByText('Removed members')).toBeNull();
  });

  it('does not even ask for the list without the right to remove members', async () => {
    const list = vi.spyOn(knowiiApiClient.communities.members, 'joinBlocks');
    renderManager('moderator', { ...allRights, canRemoveCommunityMembers: false });

    await screen.findByRole('link', { name: 'Ursula' });
    expect(list).not.toHaveBeenCalled();
  });
});

describe('the member tags of the member list (#1389)', () => {
  const founder = {
    cuid: 't1',
    name: 'Founder',
    color: 'purple',
    visibility: 'members',
    members_count: null,
    created_at: '2026-11-22T10:00:00.000000Z',
  } as const;

  it('shows the tags of each member, and the button of their tags only with the right to assign them', async () => {
    vi.spyOn(knowiiApiClient.communities.members, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: page([member('o', 'Olivia', 'owner'), { ...member('u', 'Ursula', 'member'), tags: [founder] }]),
    });
    renderManager('owner', { ...allRights, canAssignMemberTags: false } as typeof allRights);

    const list = await screen.findByRole('list', { name: 'Members' });
    const ursula = (await within(list).findByRole('link', { name: 'Ursula' })).closest('li') as HTMLElement;
    expect(within(ursula).getByRole('list', { name: 'Tags' })).toHaveTextContent('Founder');
    expect(within(list).queryByRole('button', { name: 'Tags of Ursula' })).not.toBeInTheDocument();
  });

  it('opens the tags of one member, and the row follows a change', async () => {
    vi.spyOn(knowiiApiClient.communities.memberTags, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: [{ ...founder, members_count: 0 }],
    });
    vi.spyOn(knowiiApiClient.communities.memberTags.members, 'add').mockResolvedValue({
      ok: true,
      message: '',
      data: { cuid: 'u', name: 'Ursula', username: 'ursula', avatar_url: null },
    });
    const onMemberTagsChanged = vi.fn();
    render(
      <AppDataProvider>
        <CommunityMembersManager
          communityCuid="c1"
          communitySlug="tests"
          currentRole="owner"
          permissions={{ ...allRights, canAssignMemberTags: true }}
          onMemberTagsChanged={onMemberTagsChanged}
        />
      </AppDataProvider>,
    );

    const list = await screen.findByRole('list', { name: 'Members' });
    await userEvent.click(await within(list).findByRole('button', { name: 'Tags of Ursula' }));
    const dialog = await screen.findByRole('dialog', { name: 'Tags of Ursula' });
    await userEvent.click(await within(dialog).findByRole('checkbox', { name: /Founder/ }));

    const ursula = within(list).getByRole('link', { name: 'Ursula' }).closest('li') as HTMLElement;
    await waitFor(() => expect(within(ursula).getByRole('list', { name: 'Tags' })).toHaveTextContent('Founder'));
    expect(onMemberTagsChanged).toHaveBeenCalled();
  });
});

describe('CommunityMembersManager: the groups and the tags of an invitation (#1390)', () => {
  const tag = (cuid: string, name: string, visibility: MemberTag['visibility']): MemberTag => ({
    cuid,
    name,
    color: 'purple',
    visibility,
    members_count: 0,
    created_at: '2026-11-22T10:00:00.000000Z',
  });
  const group = (cuid: string, name: string): AccessGroup => ({
    cuid,
    name,
    description: '',
    for_new_members: false,
    created_at: '2026-11-22T10:00:00.000000Z',
  });
  const grantRights = { ...allRights, canManageAccessGroupMembers: true, canAssignMemberTags: true };

  beforeEach(() => {
    vi.spyOn(knowiiApiClient.communities.accessGroups, 'list').mockResolvedValue({ ok: true, message: '', data: [group('g1', 'Paid')] });
    vi.spyOn(knowiiApiClient.communities.memberTags, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: [tag('t1', 'Founder', 'members'), tag('t2', 'Onboarded', 'managers')],
    });
  });

  it('sends the chosen groups and tags with the invitation, then empties the picker', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.invitations, 'create')
      .mockResolvedValue({ ok: true, message: '', data: { ...invitation, email: 'ada@example.com', role: 'member' } });
    render(
      <AppDataProvider>
        <CommunityMembersManager communityCuid="c1" communitySlug="tests" currentRole="owner" permissions={grantRights} />
      </AppDataProvider>,
    );

    await userEvent.type(await screen.findByLabelText('Invite by email'), 'ada@example.com');
    await userEvent.click(await screen.findByRole('button', { name: 'Access groups and tags' }));
    const dialog = await screen.findByRole('dialog', { name: 'Access groups and tags' });
    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'Paid' }));
    await userEvent.click(within(dialog).getByRole('radio', { name: 'For a number of days' }));
    await userEvent.click(within(dialog).getByRole('checkbox', { name: /^Onboarded ?\(managers only\)$/ }));
    await userEvent.click(within(dialog).getByRole('button', { name: 'Done' }));
    // The dialog gives the focus back to its button after its leave transition: wait for it, so that the late return
    // never meets the focus that the send puts in the email field
    const pickerButton = await screen.findByRole('button', { name: 'Access groups and tags (2)' });
    await waitFor(() => expect(pickerButton).toHaveFocus());

    await userEvent.click(screen.getByRole('button', { name: 'Invite' }));

    await waitFor(() =>
      expect(create).toHaveBeenLastCalledWith('c1', {
        email: 'ada@example.com',
        role: 'member',
        access_groups: ['g1'],
        member_tags: ['t2'],
        access_days: 30,
      }),
    );
    expect(await screen.findByRole('button', { name: 'Access groups and tags' })).toBeInTheDocument();
    await waitFor(() => expect(screen.getByLabelText('Invite by email')).toHaveFocus());
  });

  it('shows the groups of a pending invitation as text, its tags as badges and the carried choice in words (#1795)', async () => {
    vi.spyOn(knowiiApiClient.communities.invitations, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: page([
        {
          ...invitation,
          access_groups: [{ cuid: 'g1', name: 'Paid' }],
          access_days: 30,
          member_tags: [tag('t2', 'Onboarded', 'managers')],
          hidden_from_member_list: true,
        },
      ]),
    });
    render(
      <AppDataProvider>
        <CommunityMembersManager communityCuid="c1" communitySlug="tests" currentRole="owner" permissions={grantRights} />
      </AppDataProvider>,
    );

    const list = await screen.findByRole('list', { name: 'Pending invitations' });
    expect(await within(list).findByText('Access groups: Paid, for 30 days')).toBeInTheDocument();
    expect(within(within(list).getByRole('list', { name: 'Tags' })).getByText('Onboarded')).toBeInTheDocument();
    expect(within(list).getByText(INVITATION_WORDS.pendingHidden)).toBeInTheDocument();

    const results = await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
    expect(results.violations).toEqual([]);
  });

  it('loads 20 more pending invitations, says how many, and puts the focus on the first new row', async () => {
    // jsdom has no layout: the focus helper scrolls the row into view
    Element.prototype.scrollIntoView = vi.fn();
    const first = Array.from({ length: 20 }, (_, index) => ({ ...invitation, cuid: `i${index}`, email: `p${index}@example.com` }));
    const list = vi
      .spyOn(knowiiApiClient.communities.invitations, 'list')
      .mockResolvedValueOnce({ ok: true, message: '', data: page(first, 20) })
      .mockResolvedValueOnce({ ok: true, message: '', data: page([{ ...invitation, cuid: 'i20', email: 'p20@example.com' }]) });
    render(
      <AppDataProvider>
        <CommunityMembersManager communityCuid="c1" communitySlug="tests" currentRole="owner" permissions={allRights} />
      </AppDataProvider>,
    );

    await userEvent.click(await screen.findByRole('button', { name: 'Load more' }));
    await waitFor(() => expect(list).toHaveBeenLastCalledWith('c1', 20, 20));
    expect(await screen.findByText('1 more loaded')).toBeInTheDocument();
    await waitFor(() => expect(screen.getByText('p20@example.com').closest('li')).toHaveFocus());
    expect(screen.queryByRole('button', { name: 'Load more' })).not.toBeInTheDocument();
  });

  it('shows no picker when the community has no group and no tag', async () => {
    vi.spyOn(knowiiApiClient.communities.accessGroups, 'list').mockResolvedValue({ ok: true, message: '', data: [] });
    vi.spyOn(knowiiApiClient.communities.memberTags, 'list').mockResolvedValue({ ok: true, message: '', data: [] });
    render(
      <AppDataProvider>
        <CommunityMembersManager communityCuid="c1" communitySlug="tests" currentRole="owner" permissions={grantRights} />
      </AppDataProvider>,
    );

    expect(await screen.findByLabelText('Invite by email')).toBeInTheDocument();
    await act(async () => {
      await Promise.resolve();
    });
    expect(screen.queryByRole('button', { name: /Access groups and tags/ })).not.toBeInTheDocument();
  });
});
