import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ApiResult, Community, CommunityMember, InviteLink, Space, SpaceEvent, SpaceGroup } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { CommunityMembersManager } from '@/Components/Communities/CommunityMembersManager';
import { InviteLinksManager } from '@/Components/Communities/InviteLinksManager';
import { MemberTagsDialog } from '@/Components/Communities/MemberTagsDialog';
import { MemberTagsManager } from '@/Components/Communities/MemberTagsManager';
import { NewMembersSetting } from '@/Components/Communities/NewMembersSetting';
import { EventAnswersDialog } from '@/Components/Events/EventAnswersDialog';
import { InviteLinkUsesDialog } from '@/Components/InviteLinks/InviteLinkUsesDialog';
import { CourseMaterials } from '@/Components/SpacePages/CourseMaterials';
import { SpaceDialog } from '@/Components/Spaces/SpaceDialog';
import { Toaster } from '@/Components/ui';
import InvitationImportsPage from '@/Pages/Communities/InvitationImports/Index';
import { pageProps } from '@/Pages/Communities/InvitationImports/fixtures';
import TransferOwnershipForm from '@/Pages/Communities/Partials/TransferOwnershipForm';

/*
 * A list that did not load is not an empty list (#1595): its place says so, with "Try again", and never "no ... yet". A new list gets a
 * row here.
 */

vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@inertiajs/react', () => ({
  router: { on: () => () => undefined, visit: vi.fn(), reload: vi.fn() },
  usePage: () => ({ props: { auth: { user: { cuid: 'ada1' } } }, url: '/' }),
  Link: ({ children, href }: { children: ReactNode; href: string }) => <a href={href}>{children}</a>,
}));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: ReactNode }) => <main>{children}</main> }));

const { accessGroups, events, inviteLinks, invitationImports, invitations, materials, members, memberTags, onboarding } =
  knowiiApiClient.communities;
const nothing = () => undefined;
const good = <T,>(data: T): ApiResult<T> => ({ ok: true, message: '', data });
const page = (items: unknown[] = []) => ({
  items,
  pagination: { limit: 20, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: items.length },
});
const RIGHTS = { canManageAccessGroupMembers: true, canAssignMemberTags: true };
const forGroups = {
  cuid: 's1',
  name: 'Lounge',
  type: 'discussion',
  visibility: 'groups',
  posting_policy: 'members',
  space_group_cuid: 'sg1',
  access_groups: [{ cuid: 'g1', name: 'Paid members' }],
} as unknown as Space;

interface List {
  /** The request that fails first */
  load: () => { mockResolvedValue: (value: never) => unknown; mock: { calls: unknown[] } };
  empty: unknown;
  view: ReactNode;
  open?: () => Promise<void>;
  message: string;
  /** What only an empty list says */
  none: string | RegExp;
}

const LISTS: Record<string, List> = {
  'the access groups of a space': {
    load: () => vi.spyOn(accessGroups, 'list'),
    empty: [],
    view: (
      <SpaceDialog
        open
        communityCuid="c"
        spaceGroups={[{ cuid: 'sg1', name: 'Start', position: 1 }] as SpaceGroup[]}
        space={forGroups}
        onClose={nothing}
        onSaved={nothing}
      />
    ),
    message: 'The access groups did not load.',
    none: 'No access groups yet',
  },
  'the members who can own the community': {
    load: () => vi.spyOn(members, 'list'),
    empty: page(),
    view: <TransferOwnershipForm communityCuid="c" communityName="Tests" onTransferred={nothing} twoFactor={false} />,
    open: () => userEvent.click(screen.getByRole('button', { name: 'Transfer the ownership' })),
    message: 'The members of the community did not load.',
    none: /You are the only person in this community/,
  },
  'the invitation files': {
    load: () => vi.spyOn(invitationImports, 'list'),
    empty: page(),
    view: <InvitationImportsPage {...pageProps} />,
    message: 'The imports did not load.',
    none: 'No import yet',
  },
  'the invite links': {
    load: () => vi.spyOn(inviteLinks, 'list'),
    empty: [],
    view: <InviteLinksManager communityCuid="c" permissions={RIGHTS} />,
    message: 'The invite links did not load.',
    none: 'No invite link yet',
  },
  'the setting for new members': {
    load: () => vi.spyOn(accessGroups, 'list'),
    empty: [],
    view: <NewMembersSetting communityCuid="c" spaceGroups={[]} />,
    message: 'The setting for new members did not load.',
    none: 'No access groups yet',
  },
  'the member tags': {
    load: () => vi.spyOn(memberTags, 'list'),
    empty: [],
    view: <MemberTagsManager communityCuid="c" permissions={{ canManageMemberTags: true }} />,
    message: 'The member tags did not load.',
    none: 'No member tags yet',
  },
  'the materials of a course, for a manager': {
    load: () => vi.spyOn(materials, 'list'),
    empty: [],
    view: <CourseMaterials communityCuid="c" spaceCuid="s" targets={[{ pageCuid: null }]} canManage />,
    message: 'The materials did not load.',
    none: 'No materials yet',
  },
  'the tags that a member can get': {
    load: () => vi.spyOn(memberTags, 'list'),
    empty: [],
    view: (
      <MemberTagsDialog
        communityCuid="c"
        member={{ cuid: 'u', name: 'Ursula', username: 'ursula', tags: [] } as unknown as CommunityMember}
        onClose={nothing}
        onChange={nothing}
      />
    ),
    message: 'The member tags did not load.',
    none: 'No member tags yet',
  },
  'the people who joined through a link': {
    load: () => vi.spyOn(inviteLinks, 'uses'),
    empty: page(),
    view: <InviteLinkUsesDialog communityCuid="c" link={{ cuid: 'l1', name: 'Newsletter' } as InviteLink} open onClose={nothing} />,
    message: 'The people who joined did not load.',
    none: 'Nobody joined through this link, or they left',
  },
  'the answers of an event': {
    load: () => vi.spyOn(events.answers, 'list'),
    empty: { ...page(), counts: { yes: 0, no: 0, replay: 0 } },
    view: (
      <EventAnswersDialog
        open
        community={{ cuid: 'c', slug: 'tests' } as Community}
        space={{ cuid: 's' } as Space}
        event={{ cuid: 'e1', capacity: null, replay_expected: false } as SpaceEvent}
        onClose={nothing}
        onGone={nothing}
      />
    ),
    message: 'The answers did not load.',
    none: 'Nobody answered Yes yet',
  },
};

const show = (view: ReactNode) =>
  render(
    <AppDataProvider>
      {view}
      <Toaster />
    </AppDataProvider>,
  );

beforeEach(() => {
  vi.restoreAllMocks();
  Element.prototype.scrollIntoView = vi.fn();
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
  vi.spyOn(accessGroups, 'list').mockResolvedValue(good([]));
  vi.spyOn(memberTags, 'list').mockResolvedValue(good([]));
  vi.spyOn(onboarding, 'get').mockResolvedValue(good({ access_groups: [], landing_space: null }));
  vi.spyOn(inviteLinks, 'list').mockResolvedValue(good([]));
  vi.spyOn(members, 'list').mockResolvedValue(good(page()) as never);
  vi.spyOn(members, 'joinBlocks').mockResolvedValue(good([]));
  vi.spyOn(invitations, 'list').mockResolvedValue(good(page()) as never);
});

const failure = { ok: false, status: 500, message: 'We could not load it. Try again.', errors: {} } as never;

describe.each(Object.entries(LISTS))('%s that did not load', (_name, { load, empty, view, open, message, none }) => {
  it('says so with "Try again", never that there is none, and loads again', async () => {
    const request = load();
    request.mockResolvedValue(failure);
    show(view);
    await open?.();

    // Once, in its place: a message that goes away would leave nothing
    expect(await screen.findByText(message)).toHaveAttribute('role', 'alert');
    expect(screen.queryByText(none)).not.toBeInTheDocument();
    expect(screen.queryByText('We could not load it. Try again.')).not.toBeInTheDocument();

    const asked = request.mock.calls.length;
    const retry = screen.getByRole('button', { name: 'Try again' });
    await userEvent.click(retry);
    await waitFor(() => expect(request.mock.calls.length).toBeGreaterThan(asked));
    // It failed again, and the button is there for the next press
    expect(await screen.findByText(message)).toBeInTheDocument();
    expect(retry).toHaveFocus();

    request.mockResolvedValue(good(empty) as never);
    await userEvent.click(retry);
    expect(await screen.findByText(none)).toBeInTheDocument();
    expect(screen.queryByText(message)).not.toBeInTheDocument();
    // The button is gone, and the focus is not lost with it
    await waitFor(() => expect(document.body).not.toHaveFocus());
  });
});

describe('the access groups and the member tags that an invitation can give', () => {
  const VIEWS: [string, ReactNode][] = [
    ['an invite link', <InviteLinksManager key="links" communityCuid="c" permissions={RIGHTS} />],
    [
      'an invitation by email',
      <CommunityMembersManager
        key="members"
        communityCuid="c"
        communitySlug="tests"
        currentRole="owner"
        permissions={{ ...RIGHTS, canAddCommunityMembers: true, canUpdateCommunityMembers: true, canRemoveCommunityMembers: true }}
        refreshKey={0}
      />,
    ],
  ];
  const MISSING: [string, boolean, boolean][] = [
    ['The access groups did not load.', true, false],
    ['The member tags did not load.', false, true],
    ['The access groups and the member tags did not load.', true, true],
  ];

  it.each(VIEWS.flatMap(([name, view]) => MISSING.map((missing) => [name, view, ...missing] as const)))(
    'are named as missing when they did not load: %s, "%s"',
    async (_name, view, words, groupsFail, tagsFail) => {
      if (groupsFail) {
        vi.spyOn(accessGroups, 'list').mockResolvedValue(failure);
      }
      if (tagsFail) {
        vi.spyOn(memberTags, 'list').mockResolvedValue(failure);
      }
      show(view);

      expect(await screen.findByText(words)).toHaveAttribute('role', 'alert');
      vi.spyOn(accessGroups, 'list').mockResolvedValue(good([]));
      vi.spyOn(memberTags, 'list').mockResolvedValue(good([]));
      await userEvent.click(screen.getByRole('button', { name: 'Try again' }));
      // The place is free again: not "Loading again." either
      await waitFor(() => expect(screen.queryByText('Loading again.')).not.toBeInTheDocument());
      expect(screen.queryByText(words)).not.toBeInTheDocument();
      expect(document.body).not.toHaveFocus();
    },
  );
});

describe('a list on the screen whose next load fails', () => {
  it('stays, and a message says why', async () => {
    const tag = { cuid: 't1', name: 'Founder', color: 'gray', visibility: 'managers', members_count: 0, created_at: '' } as const;
    const list = vi.spyOn(memberTags, 'list').mockResolvedValue(good([tag]));
    const tags = (key: number) => (
      <AppDataProvider>
        <MemberTagsManager communityCuid="c" permissions={{ canManageMemberTags: true }} refreshKey={key} />
        <Toaster />
      </AppDataProvider>
    );
    const { rerender } = render(tags(0));
    expect(await screen.findByRole('button', { name: /Edit.*Founder/ })).toBeInTheDocument();

    list.mockResolvedValue(failure);
    rerender(tags(1));

    expect(await screen.findByText('We could not load it. Try again.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Edit.*Founder/ })).toBeInTheDocument();
    expect(screen.queryByText('The member tags did not load.')).not.toBeInTheDocument();
  });
});

describe('the materials of a course that did not load, for a reader', () => {
  it('show nothing: the card is away when there is none', async () => {
    const list = vi.spyOn(materials, 'list').mockResolvedValue(failure);
    show(<CourseMaterials communityCuid="c" spaceCuid="s" targets={[{ pageCuid: null }]} canManage={false} />);

    await waitFor(() => expect(list).toHaveBeenCalled());
    await Promise.resolve();
    expect(screen.queryByText('Materials')).not.toBeInTheDocument();
  });
});
