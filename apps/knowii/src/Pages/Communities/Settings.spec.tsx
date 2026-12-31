import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { AccessGroup, Community, CommunityPermissions, OwnershipOffer, SpaceGroup } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { router } from '@inertiajs/react';
import * as history from '@/history-moves';
import { choiceEnds } from '@/test-utils/choice-ends';
import { MODERATION_RULES, SPAM_RULE } from '@/test-utils/moderation-rules';
import { sentenceText } from '@/test-utils/sentence-text';
import { spaceGroupFixture } from '@/test-utils/spaces';
import { Toaster } from '@/Components/ui';
import CommunitySettingsPage from './Settings';
import { INVITE_LINK_WORDS } from '@/Components/InviteLinks/invite-link-words';
import { planOf } from '@/Components/Communities/plan-fixtures';
import { storageOf } from '@/Components/Communities/storage-fixtures';

// The live events that the page listens to, and the visits that a guard can stop
const live = vi.hoisted(() => ({
  handlers: new Map<string, (payload?: object) => void>(),
  states: new Set<(states: { previous: string; current: string }) => void>(),
  before: [] as unknown[],
  left: vi.fn(),
  user: null as Record<string, unknown> | null,
}));
type BeforeListener = (event: { detail: { visit: unknown }; preventDefault: () => void }) => void;

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  usePage: () => ({ props: { auth: { user: live.user } } }),
  router: {
    // As the router: it asks the guards first, and leaves when none stops the visit
    visit: (href: string) => {
      let stopped = false;
      const visit = { url: new URL(href, window.location.origin), only: [], except: [] };
      live.before.forEach((listener) => (listener as BeforeListener)({ detail: { visit }, preventDefault: () => (stopped = true) }));
      if (!stopped) {
        live.left(href);
      }
    },
    reload: vi.fn(),
    clearHistory: vi.fn(),
    on: (_type: string, callback: unknown) => {
      live.before.push(callback);
      return () => {
        live.before = live.before.filter((listener) => listener !== callback);
      };
    },
  },
}));

vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}/${Object.values(params ?? {}).join('/')}`,
    writable: true,
  });
  Object.defineProperty(window, 'Echo', {
    value: {
      private: () => ({
        listen: (event: string, handler: (payload?: object) => void) => live.handlers.set(event, handler),
        stopListening: () => undefined,
        error: () => undefined,
        subscribed: () => undefined,
      }),
      leaveChannel: () => undefined,
      connector: {
        pusher: {
          connection: {
            state: 'connected',
            bind: (_event: string, handler: (states: { previous: string; current: string }) => void) => live.states.add(handler),
            unbind: (_event: string, handler: (states: { previous: string; current: string }) => void) => live.states.delete(handler),
          },
        },
      },
    },
    writable: true,
  });
});

const community = {
  cuid: 'c1',
  name: 'Atlas Garden',
  slug: 'atlas',
  description: '',
  visibility: 'private',
  join_policy: 'invitation',
  created_at: new Date(),
  updated_at: new Date(),
} as Community;

const free: AccessGroup = {
  cuid: 'g1',
  name: 'Free tier',
  description: '',
  entitlement_keys: [],
  for_new_members: false,
  created_at: '',
};

// Only the sections of this spec: the others need other rights
const permissions = {
  canManageJoinPolicy: true,
  canManageOnboarding: true,
  canManageIndexing: true,
  canManageAccessGroups: true,
  canManageEntitlementRules: true,
} as CommunityPermissions;

// What the server holds
let groups: AccessGroup[] = [];

beforeEach(() => {
  groups = [free];
  const api = knowiiApiClient.communities;
  const setting = () => ({
    access_groups: groups.filter((group) => group.for_new_members).map(({ cuid, name }) => ({ cuid, name, fed_by_rule: false })),
    landing_space: null,
  });
  vi.spyOn(api.accessGroups, 'list').mockImplementation(async () => ({ ok: true, message: '', data: groups }));
  vi.spyOn(api.onboarding, 'get').mockImplementation(async () => ({ ok: true, message: '', data: setting() }));
  vi.spyOn(api.onboarding, 'update').mockImplementation(async (_community, input) => {
    groups = groups.map((group) => ({ ...group, for_new_members: input.access_groups.includes(group.cuid) }));
    return { ok: true, message: '', data: setting() };
  });
  vi.spyOn(api.accessGroups.rules, 'set').mockImplementation(async (_community, cuid, keys) => {
    groups = groups.map((group) => (group.cuid === cuid ? { ...group, entitlement_keys: keys, for_new_members: false } : group));
    return { ok: true, message: '', data: { entitlement_keys: keys } };
  });
});

afterEach(() => {
  vi.restoreAllMocks();
  live.left.mockReset();
  live.user = null;
});

const renderPage = (
  changes: Partial<CommunityPermissions> = {},
  more: Pick<React.ComponentProps<typeof CommunitySettingsPage>, 'closed_gates' | 'ownershipOffer'> = {},
) =>
  render(
    <AppDataProvider>
      <CommunitySettingsPage
        community={community}
        spaceGroups={[]}
        permissions={{ ...permissions, ...changes }}
        currentRole="owner"
        {...more}
      />
    </AppDataProvider>,
  );

describe('the removal of a member in the community settings (#1480)', () => {
  it('shows what the member reads about the chosen rule: the page has no CommunityShell', async () => {
    const page = <T,>(items: T[]) => ({
      items,
      pagination: { limit: 20, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: items.length },
    });
    const bruno = {
      cuid: 'b',
      name: 'Bruno',
      username: 'bruno',
      headline: '',
      role: 'member' as const,
      member_since: '2026-11-01T10:00:00.000000Z',
      tags: [],
      in_member_list: true,
    };
    vi.spyOn(knowiiApiClient.communities.members, 'list').mockResolvedValue({ ok: true, message: '', data: page([bruno]) });
    vi.spyOn(knowiiApiClient.communities.invitations, 'list').mockResolvedValue({ ok: true, message: '', data: page([]) });
    vi.spyOn(knowiiApiClient.communities.members, 'joinBlocks').mockResolvedValue({ ok: true, message: '', data: [] });
    const user = userEvent.setup();
    render(
      <AppDataProvider>
        <CommunitySettingsPage
          community={{ ...community, moderation_rules: MODERATION_RULES }}
          spaceGroups={[]}
          permissions={
            {
              canAddCommunityMembers: true,
              canUpdateCommunityMembers: true,
              canRemoveCommunityMembers: true,
              canRemoveMembersForContent: true,
            } as CommunityPermissions
          }
          currentRole="owner"
        />
      </AppDataProvider>,
    );

    await user.click(await screen.findByRole('button', { name: 'Remove Bruno' }));
    const dialog = await screen.findByRole('dialog', { name: 'Remove Bruno?' });
    await user.click(within(dialog).getByRole('radio', { name: 'Because of what they wrote or their profile' }));
    await user.click(within(dialog).getByRole('button', { name: /Which rule does it break\?/ }));
    await user.click(await screen.findByRole('option', { name: 'Spam' }));

    expect(within(dialog).getByText(sentenceText(`What Bruno reads: ${SPAM_RULE}`))).toBeInTheDocument();
  });
});

describe('the section "New members" of the community settings (#1398, design 6.1)', () => {
  it('comes after "Who can join"', async () => {
    renderPage();

    await screen.findByRole('form', { name: 'New members' });
    const titles = screen.getAllByRole('heading', { level: 2 }).map((heading) => heading.textContent);
    expect(titles.indexOf('New members')).toBe(titles.indexOf('Who can join') + 1);
  });

  it.each([false, undefined])('is not there without the right of the server (%s), and nothing asks for the setting', async (right) => {
    const denied = { ...permissions };
    delete denied.canManageOnboarding;
    render(
      <AppDataProvider>
        <CommunitySettingsPage
          community={community}
          spaceGroups={[]}
          permissions={right === undefined ? denied : { ...denied, canManageOnboarding: right }}
          currentRole="moderator"
        />
      </AppDataProvider>,
    );

    await screen.findByText('Free tier');
    expect(screen.queryByRole('heading', { name: 'New members' })).toBeNull();
    expect(knowiiApiClient.communities.onboarding.get).not.toHaveBeenCalled();
  });

  it('a live event of the access groups loads the setting again', async () => {
    renderPage();
    await screen.findByRole('form', { name: 'New members' });
    expect(screen.getByRole('checkbox', { name: 'Free tier' })).not.toBeChecked();

    groups = [{ ...free, for_new_members: true }];
    act(() => live.handlers.get('.community.access_groups.changed')?.());

    await waitFor(() => expect(screen.getByRole('checkbox', { name: 'Free tier' })).toBeChecked());
    expect(knowiiApiClient.communities.onboarding.get).toHaveBeenCalledTimes(2);
  });

  it('a group that was deleted while the connection was away leaves the list when the connection comes back', async () => {
    renderPage();
    const setting = await screen.findByRole('form', { name: 'New members' });
    await userEvent.click(within(setting).getByRole('checkbox', { name: 'Free tier' }));

    groups = [{ ...free, cuid: 'g2', name: 'Alumni' }];
    act(() => live.states.forEach((handler) => handler({ previous: 'connected', current: 'connecting' })));
    expect(knowiiApiClient.communities.onboarding.get).toHaveBeenCalledTimes(1);
    act(() => live.states.forEach((handler) => handler({ previous: 'connecting', current: 'connected' })));

    // In "New members" and in "Access groups": each list loads on its own
    expect(await within(setting).findByRole('checkbox', { name: 'Alumni' })).not.toBeChecked();
    expect(await within(screen.getByRole('region', { name: 'Access groups' })).findByText('Alumni')).toBeInTheDocument();
    await waitFor(() => expect(screen.queryByText('Free tier')).toBeNull());
    // The spaces of the select too, and the rights of the reader
    expect(router.reload).toHaveBeenCalledWith(
      expect.objectContaining({
        only: ['community', 'permissions', 'currentRole', 'ownershipOffer', 'endedOwnershipOffer', 'spaceGroups', 'closed_gates'],
      }),
    );
    // The box of the group that went is no change of this page any more
    expect(live.before).toHaveLength(0);
  });

  it('loads the members again when the connection comes back, and once for a connection that drops many times', async () => {
    const roles = vi
      .spyOn(knowiiApiClient.communities.members, 'list')
      .mockResolvedValue({ ok: false, status: 503, message: '', errors: {} });
    vi.mocked(router.reload)
      .mockClear()
      .mockImplementationOnce((options) => options?.onFinish?.({} as never));
    render(
      <AppDataProvider>
        <CommunitySettingsPage
          community={community}
          spaceGroups={[]}
          permissions={{ ...permissions, canAddCommunityMembers: true }}
          currentRole="owner"
        />
      </AppDataProvider>,
    );
    await waitFor(() => expect(roles).toHaveBeenCalledOnce());

    for (let drop = 0; drop < 3; drop++) {
      act(() => live.states.forEach((handler) => handler({ previous: 'connected', current: 'unavailable' })));
      act(() => live.states.forEach((handler) => handler({ previous: 'unavailable', current: 'connected' })));
    }

    await waitFor(() => expect(roles).toHaveBeenCalledTimes(2));
    expect(router.reload).toHaveBeenCalledOnce();
  });

  it('another person changed the setting meanwhile: the spaces load again', async () => {
    renderPage();
    const setting = await screen.findByRole('form', { name: 'New members' });
    vi.mocked(router.reload).mockClear();
    vi.mocked(knowiiApiClient.communities.onboarding.update).mockResolvedValueOnce({
      ok: false,
      status: 409,
      message: 'No',
      errors: {},
      current: { access_groups: [], landing_space: null },
    });
    await userEvent.click(within(setting).getByRole('checkbox', { name: 'Free tier' }));
    await userEvent.click(within(setting).getByRole('button', { name: 'Save' }));

    await within(setting).findByRole('alert');
    expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['spaceGroups', 'closed_gates'] }));
  });

  describe('the question to a new owner (#1910)', () => {
    const grace = { cuid: 'g', name: 'Grace', username: 'grace', role: 'admin' };
    const ursula = { cuid: 'u', name: 'Ursula', username: 'ursula', role: 'member' };
    const offer = {
      cuid: 'q1',
      owner: { cuid: 'o', name: 'Olivia', username: 'olivia' },
      member: ursula,
      accept_member_role: false,
      created_at: '2026-12-30T09:00:00.000000Z',
      ends_at: '2027-01-06T09:00:00.000000Z',
    } as OwnershipOffer;
    const RIGHTS = ['community', 'permissions', 'currentRole', 'ownershipOffer', 'endedOwnershipOffer', 'closed_gates'];
    const membersOf = (person: typeof grace) =>
      vi.spyOn(knowiiApiClient.communities.members, 'list').mockResolvedValue({
        ok: true,
        message: '',
        data: { items: [person], pagination: { nextOffset: null } },
      } as never);
    const membersChanged = () => [...live.handlers].find(([event]) => event.endsWith('community.members.changed'))?.[1]();

    it('reads the page of now after the question, by name, and keeps a change of "New members" (#1580)', async () => {
      membersOf(grace);
      vi.spyOn(knowiiApiClient.communities, 'askNewOwner').mockResolvedValue({ ok: true, message: '', data: offer });
      renderPage({ canTransferOwnership: true });
      const setting = await screen.findByRole('form', { name: 'New members' });
      await userEvent.click(within(setting).getByRole('checkbox', { name: 'Free tier' }));
      vi.mocked(router.reload).mockClear();

      await userEvent.click(screen.getByRole('button', { name: 'Ask a member' }));
      const dialog = await screen.findByRole('dialog', { name: /^Ask a member to become the owner of/ });
      await userEvent.click(await within(dialog).findByRole('combobox', { name: 'New owner (a member of the community)' }));
      await userEvent.click(await screen.findByRole('option', { name: /^Grace/ }));
      await choiceEnds();
      await userEvent.type(within(dialog).getByLabelText('Your password, to confirm'), 'secret');
      await userEvent.click(within(dialog).getByRole('button', { name: 'Send the question' }));

      // By name, so that no guard asks
      await waitFor(() => expect(router.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: RIGHTS })));
      expect(within(setting).getByRole('checkbox', { name: 'Free tier' })).toBeChecked();
    });

    it.each([
      ['an instance with plans', {}, true],
      ['an instance without plans', undefined, false],
    ])('says what the owner can become after a yes of a plain member: %s', async (_case, closed_gates, canBecomeMember) => {
      membersOf(ursula);
      renderPage({ canTransferOwnership: true }, closed_gates ? { closed_gates } : {});
      await userEvent.click(await screen.findByRole('button', { name: 'Ask a member' }));
      const dialog = await screen.findByRole('dialog', { name: /^Ask a member to become the owner of/ });
      await userEvent.click(await within(dialog).findByRole('combobox', { name: 'New owner (a member of the community)' }));
      await userEvent.click(await screen.findByRole('option', { name: /^Ursula/ }));
      expect(within(dialog).queryByText(/or a member when the team has no free place/) !== null).toBe(canBecomeMember);
    });

    it.each([
      ['this page', offer],
      ['another tab', null],
    ])(
      'reads the rights of the owner again when the members change: a member can say yes to a question of %s',
      async (_from, ownershipOffer) => {
        membersOf(ursula);
        renderPage({ canTransferOwnership: true }, { ownershipOffer });
        await userEvent.click(
          within(await screen.findByRole('form', { name: 'New members' })).getByRole('checkbox', { name: 'Free tier' }),
        );
        expect(screen.getByRole('button', { name: ownershipOffer ? 'Take the question back' : 'Ask a member' })).toBeInTheDocument();
        vi.mocked(router.reload).mockClear();
        live.left.mockClear();

        await act(async () => membersChanged());
        expect(router.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: RIGHTS }));
        const options = vi.mocked(router.reload).mock.calls[0]?.[0];
        // No network, or the server restarts: the page stays, and nothing covers it
        expect(options?.onNetworkError?.(new Error('offline'))).toBe(false);
        expect(options?.onHttpException?.({ status: 503, data: null } as never)).toBe(false);
        // Another page is the answer: the router shows it
        expect(options?.onHttpException?.({ status: 409, data: null } as never)).toBeUndefined();
        expect(live.left).not.toHaveBeenCalled();
        // A member does not open the settings. No question about a change that they cannot save any more
        const get = vi.spyOn(knowiiApiClient.communities, 'get');
        get.mockResolvedValue({ ok: true, message: '', data: { ...community, is_member: true, owner: grace } } as never);
        let shown: unknown;
        await act(async () => {
          shown = options?.onHttpException?.({ status: 403, data: null } as never);
        });
        expect(shown).toBe(false);
        if (ownershipOffer) {
          // The history of the tab keeps no page of the settings
          expect(router.clearHistory).toHaveBeenCalledOnce();
          // The page of a question that was open says who owns the community, what the person is now, and where to go. Not who was asked: the
          // question that got the yes can be a newer one
          expect(live.left).not.toHaveBeenCalled();
          expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Grace is the owner of Atlas Garden now');
          expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
          expect(screen.getByText(/^You are a member now/)).toBeInTheDocument();
          expect(screen.getByRole('link', { name: 'Go to Atlas Garden' })).toHaveAttribute('href', '/communities.show/atlas');
          expect(screen.queryByRole('form')).not.toBeInTheDocument();
        } else {
          expect(live.left).toHaveBeenCalledExactlyOnceWith('/communities.show/atlas');
        }
      },
    );

    it.each([
      ['is not in the community any more', { ok: true, message: '', data: { ...community, is_member: false, owner: grace } }],
      ['has no connection', { ok: false, message: 'We could not load the community. Try again.' }],
    ])('leads a former owner who %s to the page of the community', async (_who, answer) => {
      membersOf(ursula);
      renderPage({ canTransferOwnership: true }, { ownershipOffer: offer });
      vi.mocked(router.reload).mockClear();
      live.left.mockClear();
      await act(async () => membersChanged());
      vi.spyOn(knowiiApiClient.communities, 'get').mockResolvedValue(answer as never);
      await act(async () => {
        vi.mocked(router.reload).mock.calls[0]?.[0]?.onHttpException?.({ status: 403, data: null } as never);
      });
      expect(live.left).toHaveBeenCalledExactlyOnceWith('/communities.show/atlas');
      expect(screen.queryByText(/is the owner of/)).not.toBeInTheDocument();
    });

    const settings = (props: Partial<React.ComponentProps<typeof CommunitySettingsPage>>) => (
      <AppDataProvider>
        <Toaster />
        <CommunitySettingsPage community={community} spaceGroups={[]} permissions={permissions} currentRole="owner" {...props} />
      </AppDataProvider>
    );

    it('reads who owns the community again when the question gets its answer (#1910)', () => {
      membersOf(ursula);
      live.user = { cuid: 'o' };
      render(settings({ permissions: { ...permissions, canTransferOwnership: true }, ownershipOffer: offer }));
      const answered = (community_cuid: string) => {
        vi.mocked(router.reload).mockClear();
        act(() => live.handlers.get('.ownership_offer.changed')?.({ community_cuid }));
        return vi.mocked(router.reload).mock.calls.map(([options]) => options?.only);
      };
      expect(answered('another')).toEqual([]);
      expect(answered(community.cuid)).toEqual([
        expect.arrayContaining(['permissions', 'currentRole', 'ownershipOffer', 'endedOwnershipOffer']),
      ]);
    });

    it('says a no of the member, one time, and offers the next question', async () => {
      membersOf(ursula);
      const owner = { permissions: { ...permissions, canTransferOwnership: true } };
      const { rerender } = render(settings({ ...owner, ownershipOffer: offer }));
      const ended = { member: 'Ursula', said_no: true };
      rerender(settings({ ...owner, ownershipOffer: null, endedOwnershipOffer: ended }));
      const messages = screen.getByRole('region', { name: 'Status messages' });
      expect(await within(messages).findByText(/said no to your question/)).toHaveTextContent('Ursula said no to your question.');
      expect(screen.getByRole('button', { name: 'Ask a member' })).toBeInTheDocument();
      rerender(settings({ ...owner, ownershipOffer: null, endedOwnershipOffer: { ...ended } }));
      expect(within(messages).getAllByText(/said no/)).toHaveLength(1);
    });

    it('says after a yes who owns the community and that the person is an admin, with the focus of the button that is gone', async () => {
      membersOf(ursula);
      const { rerender } = render(settings({ permissions: { ...permissions, canTransferOwnership: true }, ownershipOffer: offer }));
      screen.getByRole('button', { name: 'Take the question back' }).focus();
      rerender(settings({ community: { ...community, owner: ursula as never }, permissions, currentRole: 'admin', ownershipOffer: null }));

      const words = 'Ursula is the owner of Atlas Garden now. You are an admin.';
      const notice = within(screen.getByTestId('handover')).getByText(words);
      expect(notice.closest('[data-focus-place]')).toHaveFocus();
      expect(within(screen.getByRole('region', { name: 'Status messages' })).getByText(words)).toBeInTheDocument();
      expect(screen.queryByText('Transfer the ownership')).not.toBeInTheDocument();
    });

    it('leaves the focus where the person writes when the yes comes', () => {
      membersOf(ursula);
      const page = (props: Parameters<typeof settings>[0]) => (
        <>
          <input aria-label="Another field" />
          {settings(props)}
        </>
      );
      const { rerender } = render(page({ permissions: { ...permissions, canTransferOwnership: true }, ownershipOffer: offer }));
      const field = screen.getByRole('textbox', { name: 'Another field' });
      field.focus();
      rerender(page({ community: { ...community, owner: ursula as never }, permissions, currentRole: 'admin', ownershipOffer: null }));
      expect(screen.getByTestId('handover')).toBeInTheDocument();
      expect(field).toHaveFocus();
    });

    it('names the owner that the server gives, also after a second question, and follows the role of now', () => {
      membersOf(ursula);
      const { rerender } = render(settings({ permissions: { ...permissions, canTransferOwnership: true }, ownershipOffer: offer }));
      // The question to Ursula was taken back in another tab, and Grace said yes
      const owned = { ...community, owner: grace as never };
      rerender(settings({ community: owned, permissions, currentRole: 'admin', ownershipOffer: null }));
      expect(screen.getByTestId('handover')).toHaveTextContent('Grace is the owner of Atlas Garden now. You are an admin.');
      rerender(settings({ community: owned, permissions, currentRole: 'moderator', ownershipOffer: null }));
      expect(screen.getByTestId('handover')).toHaveTextContent('Grace is the owner of Atlas Garden now. You are a moderator.');
      // Grace gives it back
      rerender(settings({ permissions: { ...permissions, canTransferOwnership: true }, currentRole: 'owner', ownershipOffer: null }));
      expect(screen.queryByTestId('handover')).not.toBeInTheDocument();
    });

    it.each([
      [{ member: 'Ursula', said_no: true }, 'Ursula said no to your question. You can ask again.'],
      [{ member: 'Ursula', said_no: false }, 'Your question to Ursula ended without an answer. You can ask again.'],
      [{ member: null, said_no: true }, 'The member said no to your last question. You can ask again.'],
      [{ member: null, said_no: false }, 'Your last question ended without an answer. You can ask again.'],
    ])('says how the last question ended, and only a no comes as a message: %o', (ended, words) => {
      membersOf(ursula);
      const owner = { permissions: { ...permissions, canTransferOwnership: true } };
      const { rerender } = render(settings({ ...owner, ownershipOffer: offer }));
      rerender(settings({ ...owner, ownershipOffer: null, endedOwnershipOffer: ended }));
      expect(document.getElementById('owner')?.closest('div.md\\:grid')).toHaveTextContent(words);
      expect(screen.getByRole('region', { name: 'Status messages' }).textContent.includes('question')).toBe(ended.said_no);
    });

    it('reads the community again when the time of a pause of the joins is over', () => {
      membersOf(ursula);
      vi.useFakeTimers();
      render(settings({ community: { ...community, joins_paused_until: new Date(Date.now() + 10_000).toISOString() } as Community }));
      vi.mocked(router.reload).mockClear();
      act(() => void vi.advanceTimersByTime(30_000));
      vi.useRealTimers();
      expect(vi.mocked(router.reload).mock.calls.map(([options]) => options?.only)).toEqual([['community']]);
    });

    it('says that the community is deleted, before the page of the communities opens', () => {
      membersOf(ursula);
      render(settings({}));
      live.left.mockClear();
      act(() => live.handlers.get('.community.deleted')?.());
      expect(screen.getByRole('region', { name: 'Status messages' })).toHaveTextContent('Atlas Garden is deleted.');
      expect(live.left).toHaveBeenCalledOnce();
    });

    it('says nothing when the owner takes the question back', () => {
      membersOf(ursula);
      const owner = { permissions: { ...permissions, canTransferOwnership: true } };
      const { rerender } = render(settings({ ...owner, ownershipOffer: offer }));
      rerender(settings({ ...owner, ownershipOffer: null }));
      expect(screen.queryByText(/is the owner of|said no|without an answer/)).not.toBeInTheDocument();
    });

    it('reads the members again while the dialog is open', async () => {
      const list = membersOf(ursula);
      renderPage({ canTransferOwnership: true });
      await userEvent.click(await screen.findByRole('button', { name: 'Ask a member' }));
      await screen.findByRole('combobox', { name: 'New owner (a member of the community)' });
      list.mockClear();

      await act(async () => membersChanged());
      await waitFor(() => expect(list).toHaveBeenCalledWith(community.cuid, 100, 0));
    });

    it.each([
      ['with', '2026-12-01T10:00:00.000000Z', true],
      ['without', null, false],
    ])('asks an owner %s a second factor for what they have', async (_case, two_factor_confirmed_at, isAsked) => {
      live.user = { two_factor_enabled: true, two_factor_confirmed_at };
      membersOf(ursula);
      renderPage({ canTransferOwnership: true });
      await userEvent.click(await screen.findByRole('button', { name: 'Ask a member' }));
      await screen.findByLabelText('Your password, to confirm');
      expect(screen.queryByLabelText('The code of your authenticator app or a recovery code') !== null).toBe(isAsked);
    });

    it('reads only the places for an admin, who does not transfer the community', async () => {
      renderPage({ canTransferOwnership: false }, { closed_gates: {} });
      await screen.findByRole('form', { name: 'New members' });
      expect(screen.queryByText('Transfer the ownership')).not.toBeInTheDocument();
      vi.mocked(router.reload).mockClear();
      await act(async () => membersChanged());
      expect(router.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['closed_gates'] }));
    });
  });

  it('a deleted community leaves the page without a question, also with changes that are not saved', async () => {
    renderPage();
    await screen.findByRole('form', { name: 'New members' });
    await userEvent.click(screen.getByRole('checkbox', { name: 'Free tier' }));
    expect(live.before).toHaveLength(1);

    act(() => live.handlers.get('.community.deleted')?.());

    expect(live.left).toHaveBeenCalledTimes(1);
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('a save shows the mark in "Access groups", and a rule saved there takes the group out of "New members"', async () => {
    renderPage();
    const setting = await screen.findByRole('form', { name: 'New members' });
    const manager = screen.getByRole('region', { name: 'Access groups' });

    await userEvent.click(within(setting).getByRole('checkbox', { name: 'Free tier' }));
    await userEvent.click(within(setting).getByRole('button', { name: 'Save' }));
    expect(await within(manager).findByText('Every new member')).toBeInTheDocument();
    expect(within(setting).getByText('Saved')).toBeInTheDocument();

    await userEvent.click(within(manager).getByRole('button', { name: 'Entitlement rules of Free tier' }));
    const dialog = await screen.findByRole('dialog', { name: 'Entitlement rules of Free tier' });
    await userEvent.type(within(dialog).getByLabelText('Product codes from the sign-in provider, one per line'), 'example.free');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(screen.getByRole('checkbox', { name: 'Free tier' })).toBeDisabled());
    expect(screen.getByRole('checkbox', { name: 'Free tier' })).not.toBeChecked();
    expect(screen.queryByText('Every new member')).toBeNull();
  });
});

it.each([
  ['with plans', { closed_gates: {} }, 1],
  ['without plans', {}, 0],
])('asks for the places again when somebody gets a role, %s (#1910)', async (_, gates, times) => {
  const page = <T,>(items: T[]) => ({
    items,
    pagination: { limit: 20, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: items.length },
  });
  const bruno = {
    cuid: 'b',
    name: 'Bruno',
    username: 'bruno',
    headline: '',
    role: 'member' as const,
    member_since: '2026-11-01T10:00:00.000000Z',
    tags: [],
    in_member_list: true,
  };
  vi.spyOn(knowiiApiClient.communities.members, 'list').mockResolvedValue({ ok: true, message: '', data: page([bruno]) });
  vi.spyOn(knowiiApiClient.communities.invitations, 'list').mockResolvedValue({ ok: true, message: '', data: page([]) });
  vi.spyOn(knowiiApiClient.communities.members, 'updateRole').mockResolvedValue({
    ok: true,
    message: '',
    data: { ...bruno, role: 'moderator' },
  });
  render(
    <AppDataProvider>
      <CommunitySettingsPage
        community={community}
        spaceGroups={[]}
        permissions={{ canAddCommunityMembers: true, canUpdateCommunityMembers: true } as CommunityPermissions}
        currentRole="owner"
        {...gates}
      />
    </AppDataProvider>,
  );
  vi.mocked(router.reload).mockClear();
  await userEvent.click(await screen.findByRole('button', { name: 'Role of Bruno: Member' }));
  await userEvent.click(await screen.findByRole('option', { name: 'Moderator' }));

  expect(await screen.findByRole('button', { name: 'Role of Bruno: Moderator' })).toBeInTheDocument();
  expect(vi.mocked(router.reload).mock.calls.map(([options]) => options?.only)).toEqual(
    Array.from({ length: times }, () => ['closed_gates']),
  );
});

it('loads the community again after a change of another manager', () => {
  renderPage();
  vi.mocked(router.reload).mockClear();
  act(() => [...live.handlers].find(([event]) => event.endsWith('community.updated'))?.[1]());

  expect(router.reload).toHaveBeenCalledExactlyOnceWith(
    expect.objectContaining({ only: ['community', 'permissions', 'closed_gates'], onHttpException: expect.any(Function) }),
  );
});

describe('the storage in the community settings (#1909)', () => {
  it('has the card for the people who see the storage, and nothing for the others', async () => {
    const read = vi.spyOn(knowiiApiClient.communities, 'storage').mockResolvedValue({ ok: true, message: '', data: storageOf() });
    const { unmount } = renderPage({ canViewStorage: true });
    await waitFor(() => expect(screen.getByRole('region', { name: 'Storage' })).toHaveTextContent('3.0 GB of 10 GB used'));
    unmount();
    read.mockClear();

    renderPage({ canViewStorage: false });
    expect(screen.queryByRole('region', { name: 'Storage' })).not.toBeInTheDocument();
    expect(read).not.toHaveBeenCalled();
  });
});

describe('the settings after "Back" (#1575)', () => {
  const READ_AGAIN = 'community,permissions,currentRole,ownershipOffer,endedOwnershipOffer,spaceGroups,closed_gates';
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it.each([
    ['read the spaces and the owner again: the first space can be there now, and a member can have said yes', true, 1],
    ['read nothing again at a usual visit', false, 0],
  ])('%s', (_what, fromHistory, times) => {
    vi.spyOn(history, 'cameFromHistory').mockReturnValue(fromHistory);
    vi.mocked(router.reload).mockClear();
    renderPage({ canManageSpaces: true });

    expect(vi.mocked(router.reload).mock.calls.filter(([options]) => options?.only?.join() === READ_AGAIN)).toHaveLength(times);
  });
});

describe('the settings of a personal community (#1575)', () => {
  // What the server says to its owner
  const ownerOfOne = { canUpdateCommunity: true, canManageSpaces: true, canDeleteCommunity: true } as CommunityPermissions;
  const renderAs = (visibility: Community['visibility']) =>
    render(
      <AppDataProvider>
        <CommunitySettingsPage community={{ ...community, visibility }} permissions={ownerOfOne} currentRole="owner" spaceGroups={[]} />
      </AppDataProvider>,
    );

  it('have no switch for the direct messages, and keep the details, the spaces and the deletion', () => {
    renderAs('personal');

    expect(screen.queryByText('Direct messages')).toBeNull();
    expect(screen.getByLabelText('Name')).toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'Spaces' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Delete/ })).toBeInTheDocument();
  });

  it('have the switch in a shared community', () => {
    renderAs('private');
    expect(screen.getByText('Direct messages')).toBeInTheDocument();
  });
});

describe('the plan in the community settings (#1910)', () => {
  it('says in place of "Add a space" that no space is free, and asks again after each change of the spaces', () => {
    const words = 'All 10 spaces are in use. They stay as they are. For one more, you need a larger plan.';
    const page = (closed?: React.ComponentProps<typeof CommunitySettingsPage>['closed_gates']) => (
      <AppDataProvider>
        <CommunitySettingsPage
          community={community}
          permissions={{ ...permissions, canManageSpaces: true }}
          currentRole="owner"
          spaceGroups={[spaceGroupFixture([]) as SpaceGroup]}
          {...(closed === undefined ? {} : { closed_gates: closed })}
        />
      </AppDataProvider>
    );
    const { rerender } = render(page({ spaces: { message: words, plan_url: '/atlas/plan' } }));
    const spaces = within(screen.getByRole('region', { name: 'Spaces' }));
    expect(spaces.getByText(words)).toBeInTheDocument();
    expect(spaces.getByRole('link', { name: 'See the plans' })).toHaveAttribute('href', '/atlas/plan');
    expect(spaces.queryByRole('button', { name: 'Add a space' })).toBeNull();

    vi.mocked(router.reload).mockClear();
    act(() => [...live.handlers].find(([event]) => event.endsWith('space_tree.changed'))?.[1]());
    expect(router.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['spaceGroups', 'closed_gates'] }));

    // A place is free again, and an instance without plans
    for (const open of [null, undefined]) {
      rerender(page(open));
      expect(spaces.queryByText(words)).toBeNull();
      expect(spaces.getByRole('button', { name: 'Add a space' })).toBeInTheDocument();
    }
  });

  it('during a pause of the joins, the setting and the invite links say its end, and a press reads the community again (#1910)', async () => {
    vi.spyOn(knowiiApiClient.communities.inviteLinks, 'list').mockResolvedValue({ ok: true, message: '', data: [] });
    vi.spyOn(knowiiApiClient.communities, 'endJoinPause').mockResolvedValue({ ok: true, message: '', data: community });
    render(
      <AppDataProvider>
        <CommunitySettingsPage
          community={{ ...community, joins_paused_until: '2031-01-06T13:05:27Z' }}
          permissions={{ ...permissions, canManageInviteLinks: true }}
          currentRole="owner"
          spaceGroups={[]}
        />
      </AppDataProvider>,
    );
    const ends = /Nobody new can join until Mon 6 Jan 2031, /;
    expect(within(screen.getByRole('region', { name: 'Invite links' })).getByText(ends)).toBeInTheDocument();
    const setting = within(screen.getByRole('region', { name: 'Who can join' }));
    expect(setting.getByText(ends)).toBeInTheDocument();
    vi.mocked(router.reload).mockClear();
    await userEvent.click(setting.getByRole('button', { name: 'End the pause' }));

    expect(router.reload).toHaveBeenCalledExactlyOnceWith({ only: ['community', 'closed_gates'] });
  });

  it('says that the community is full at the members and at the links, and asks again when somebody comes or goes', async () => {
    const words =
      'All 5 places for members are in use. Nobody new can join, and everybody who is in stays. For more, you need a larger plan.';
    const lists = knowiiApiClient.communities;
    const none = { ok: true as const, message: '', data: { items: [], pagination: { nextOffset: null } as never } };
    vi.spyOn(lists.members, 'list').mockResolvedValue(none);
    vi.spyOn(lists.invitations, 'list').mockResolvedValue(none);
    vi.spyOn(lists.inviteLinks, 'list').mockResolvedValue({ ok: true, message: '', data: [] });
    vi.spyOn(lists.memberTags, 'list').mockResolvedValue({ ok: true, message: '', data: [] });
    const page = (closed?: React.ComponentProps<typeof CommunitySettingsPage>['closed_gates']) => (
      <AppDataProvider>
        <CommunitySettingsPage
          community={community}
          permissions={{ ...permissions, canAddCommunityMembers: true, canManageInviteLinks: true }}
          currentRole="owner"
          spaceGroups={[]}
          {...(closed === undefined ? {} : { closed_gates: closed })}
        />
      </AppDataProvider>
    );
    const somebodyComes = () => act(async () => [...live.handlers].find(([event]) => event.endsWith('community.members.changed'))?.[1]());
    const { rerender } = render(page({ members: { message: words, plan_url: '/atlas/plan' } }));
    await screen.findByText('No pending invitations');

    expect(within(screen.getByRole('region', { name: 'Members' })).getByText(words)).toBeInTheDocument();
    // The team is another number of the plan
    const team = 'All 3 places for admins and moderators are in use. Everybody keeps the role. For more, you need a larger plan.';
    rerender(page({ team: { message: team, plan_url: '/atlas/plan' } }));
    expect(within(screen.getByRole('region', { name: 'Members' })).getByText(team)).toBeInTheDocument();
    expect(screen.queryByText(words)).toBeNull();
    expect(screen.queryByText(INVITE_LINK_WORDS.fullCommunity)).toBeNull();
    rerender(page({ members: { message: words, plan_url: '/atlas/plan' } }));
    expect(within(screen.getByRole('region', { name: 'Invite links' })).getByText(INVITE_LINK_WORDS.fullCommunity)).toBeInTheDocument();

    vi.mocked(router.reload).mockClear();
    await somebodyComes();
    expect(router.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['closed_gates'] }));

    // A place is free again: the page still asks, because the next person can take it
    rerender(page(null));
    expect(screen.queryByText(words)).toBeNull();
    expect(screen.queryByText(INVITE_LINK_WORDS.fullCommunity)).toBeNull();
    vi.mocked(router.reload).mockClear();
    await somebodyComes();
    expect(router.reload).toHaveBeenCalledTimes(1);

    // An instance without plans asks nothing
    rerender(page());
    vi.mocked(router.reload).mockClear();
    await somebodyComes();
    expect(router.reload).not.toHaveBeenCalled();
  });

  it('says at each of the two choices what the plan does not give, and nothing without the key', () => {
    const page = (closed?: React.ComponentProps<typeof CommunitySettingsPage>['closed_gates']) => (
      <AppDataProvider>
        <CommunitySettingsPage
          community={{ ...community, visibility: 'public', join_policy: 'open' }}
          permissions={{ ...permissions, canUpdateCommunity: true }}
          currentRole="owner"
          spaceGroups={[]}
          {...(closed === undefined ? {} : { closed_gates: closed })}
        />
      </AppDataProvider>
    );
    const choices = { Private: 'The words about a private community.', 'By invitation': 'The words about invitations.' };
    const { rerender } = render(page({ private: { message: choices.Private }, invitation: { message: choices['By invitation'] } }));
    for (const [name, words] of Object.entries(choices)) {
      expect(screen.getByRole('radio', { name: new RegExp(`^${name}`) })).toHaveAccessibleDescription(expect.stringContaining(words));
      expect(screen.getByRole('radio', { name: new RegExp(`^${name}`) })).toHaveAttribute('aria-disabled', 'true');
    }

    for (const open of [null, undefined]) {
      rerender(page(open));
      for (const [name, words] of Object.entries(choices)) {
        expect(screen.queryByText(words)).toBeNull();
        expect(screen.getByRole('radio', { name: new RegExp(`^${name}`) })).not.toHaveAttribute('aria-disabled');
      }
    }
  });

  it('reads the community and what its plan does not give again after its own change', async () => {
    const saved = { ...community, visibility: 'public', join_policy: 'open' } as Community;
    vi.spyOn(knowiiApiClient.communities, 'updateJoinPolicy').mockResolvedValue({ ok: true, message: '', data: saved });
    const update = vi.spyOn(knowiiApiClient.communities, 'update').mockResolvedValue({ ok: true, message: '', data: saved });
    renderPage({ canUpdateCommunity: true });
    vi.mocked(router.reload).mockClear();

    await userEvent.click(screen.getByRole('radio', { name: /^Open/ }));
    await userEvent.click(await screen.findByRole('button', { name: 'Open the community' }));
    await waitFor(() => expect(router.reload).toHaveBeenCalledExactlyOnceWith({ only: ['community', 'closed_gates'] }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

    vi.mocked(router.reload).mockClear();
    await userEvent.click(screen.getByRole('radio', { name: /^Public/ }));
    await userEvent.click(within(screen.getByRole('region', { name: 'Community details' })).getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(update).toHaveBeenCalledOnce());
    await waitFor(() => expect(router.reload).toHaveBeenCalledExactlyOnceWith({ only: ['community', 'closed_gates'] }));
  });

  it('reads what the plan does not give again when the server refuses a choice, and the refusal stays', async () => {
    const message = 'A private community is in the plan Oak.';
    const refusal = (field: string, words: string) => ({
      ok: false as const,
      status: 403,
      message: words,
      errors: { [field]: [words] },
      isRule: true as const,
      isOfPlan: true as const,
    });
    vi.spyOn(knowiiApiClient.communities, 'update').mockResolvedValue(refusal('visibility', message));
    vi.spyOn(knowiiApiClient.communities, 'updateJoinPolicy').mockResolvedValue(
      refusal('join_policy', 'By invitation is in the plan Oak.'),
    );
    const page = (more: object) => (
      <AppDataProvider>
        <CommunitySettingsPage
          community={{ ...community, visibility: 'public', join_policy: 'open' }}
          permissions={{ ...permissions, canUpdateCommunity: true }}
          currentRole="owner"
          spaceGroups={[]}
          {...more}
        />
      </AppDataProvider>
    );
    const { rerender } = render(page({}));
    vi.mocked(router.reload).mockClear();
    const again = expect.objectContaining({ only: ['closed_gates'] });

    await userEvent.click(screen.getByRole('radio', { name: /^Private/ }));
    await userEvent.click(within(screen.getByRole('region', { name: 'Community details' })).getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(router.reload).toHaveBeenCalledExactlyOnceWith(again));

    await userEvent.click(screen.getByRole('radio', { name: /^By invitation/ }));
    await waitFor(() => expect(router.reload).toHaveBeenCalledTimes(2));
    expect(router.reload).toHaveBeenLastCalledWith(again);

    rerender(page({ closed_gates: { private: { message } } }));
    expect(screen.getAllByRole('alert').map((alert) => alert.textContent)).toEqual([
      `Your changes are not saved. ${message}`,
      'By invitation is in the plan Oak.',
    ]);
  });

  it('has the card above the storage for the people who read the plan, and no word and no request without the key', async () => {
    const read = vi.spyOn(knowiiApiClient.communities, 'plan').mockResolvedValue({ ok: true, message: '', data: planOf() });
    vi.spyOn(knowiiApiClient.communities, 'storage').mockResolvedValue({ ok: true, message: '', data: storageOf() });
    const { unmount } = renderPage({ canViewPlan: true, canViewStorage: true });
    const plan = await screen.findByRole('region', { name: 'Plan' });
    expect(await within(plan).findByText('Acorn')).toBeInTheDocument();
    expect(plan.compareDocumentPosition(screen.getByRole('region', { name: 'Storage' }))).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    unmount();
    read.mockClear();

    // An instance without plans, and a moderator
    const { container } = renderPage({ canViewStorage: true });
    expect(await screen.findByRole('region', { name: 'Storage' })).toBeInTheDocument();
    expect(container).not.toHaveTextContent(/\bplans?\b/i);
    expect(read).not.toHaveBeenCalled();
  });
});
