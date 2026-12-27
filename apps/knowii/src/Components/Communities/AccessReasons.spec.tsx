import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { AccessGroup, AccessGroupMember, AccessReason, CommunityRole, OwnAccess } from '@knowii/common';
import { AppDataProvider, isolate, knowiiApiClient, MAX_ENDED_ACCESS_REASONS } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { accessReason } from '@/test-utils/access-reasons';
import { sentenceText } from '@/test-utils/sentence-text';
import { YourAccess } from './AccessReasons';
import { GroupMembersDialog } from './GroupMembersDialog';

vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: {}, url: '/' }) }));

const club: AccessGroup = { cuid: 'g1', name: 'Club', description: '', for_new_members: false, created_at: '' };
const mara = { cuid: 'u9', name: 'Mara Okafor' };
const members = knowiiApiClient.communities.accessGroups.members;

const person = (cuid: string, name: string, reasons: AccessReason[], ended: AccessReason[] = []): AccessGroupMember => ({
  cuid,
  name,
  username: name.toLowerCase().replace(' ', '-'),
  avatar_url: null,
  reasons,
  ended_reasons: ended,
});

async function openWith(...items: [AccessGroupMember, ...AccessGroupMember[]]) {
  vi.spyOn(members, 'list').mockResolvedValue({
    ok: true,
    message: '',
    data: {
      items,
      pagination: { limit: 20, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: items.length },
    },
  });
  render(
    <AppDataProvider>
      <GroupMembersDialog communityCuid="c1" group={club} byEmail onClose={() => undefined} />
      <Toaster />
    </AppDataProvider>,
  );
  const dialog = await screen.findByRole('dialog', { name: 'Members of Club' });
  await within(dialog).findByText(items[0].name);
  return within(dialog);
}

const linesOf = (list: HTMLElement) =>
  within(list)
    .getAllByRole('listitem')
    // Without the marks that isolate a name from the text around it
    .map((item) => item.textContent?.replace(/[\u2066-\u2069]/g, ''));

beforeEach(() => {
  vi.restoreAllMocks();
  Element.prototype.scrollIntoView = vi.fn();
});

describe('the reasons of a member of a group (#1452)', () => {
  it('says each reason in words, with who gave it, the day and the note', async () => {
    const dialog = await openWith(
      person('u1', 'Ada Lind', [
        accessReason('manual', { granted_by: mara, note: 'Guest speaker' }),
        accessReason('invitation', { granted_by: mara }),
        accessReason('invite_link', { invite_link: { cuid: 'l1', name: 'September' } }),
        accessReason('new_member'),
        accessReason('rule', { account: 'Atlas Shop' }),
      ]),
    );

    expect(linesOf(dialog.getByRole('list', { name: 'Why Ada Lind is in the group' }))).toEqual([
      'Added by Mara Okafor, 4 January 2027Guest speaker',
      'By an invitation of Mara Okafor, 4 January 2027',
      'By the invite link "September", 4 January 2027',
      'As a new member, 4 January 2027',
      'From their account at Atlas Shop, 4 January 2027',
    ]);
  });

  it('names nobody when the giver, the link or the provider is not known, and says "another way" for a hidden reason', async () => {
    const dialog = await openWith(
      person('u1', 'Ada Lind', [
        accessReason('manual', { note: 'Given before the reasons were kept' }),
        accessReason('invitation'),
        accessReason('invite_link'),
        accessReason('rule'),
        accessReason('other'),
      ]),
    );

    expect(linesOf(dialog.getByRole('list', { name: 'Why Ada Lind is in the group' }))).toEqual([
      'Given by the team, 4 January 2027Given before the reasons were kept',
      'By an invitation, 4 January 2027',
      'By an invite link, 4 January 2027',
      'From their account at the sign-in provider, 4 January 2027',
      'By another way',
    ]);
  });

  it('has no "Remove" for a person whose reasons end in another way, and says how they end', async () => {
    const dialog = await openWith(
      person('u1', 'Ada Lind', [accessReason('rule', { account: 'Atlas Shop' })]),
      person('u2', 'Ben Osei', [accessReason('other')]),
      person('u3', 'Carlos Vega', [accessReason('manual')]),
    );

    expect(dialog.getAllByRole('button', { name: /^Remove/ }).map((button) => button.getAttribute('aria-label'))).toEqual([
      'Remove Carlos Vega from the group',
    ]);
    expect(dialog.getByText('It ends when their account stops giving it.')).toBeInTheDocument();
    expect(dialog.getByText('Ask an admin to change it.')).toBeInTheDocument();
  });

  it('opens the reasons that ended, with who took them away', async () => {
    const ended = { ended_at: '2027-02-01T10:00:00+00:00', removable: false };
    const dialog = await openWith(
      person(
        'u1',
        'Ada Lind',
        [accessReason('manual')],
        [
          accessReason('invitation', { ...ended, granted_by: mara, ended_by: mara }),
          accessReason('rule', { ...ended, account: 'Atlas Shop' }),
        ],
      ),
      person(
        'u2',
        'Ben Osei',
        [accessReason('manual')],
        Array.from({ length: MAX_ENDED_ACCESS_REASONS }, () => accessReason('manual', ended)),
      ),
    );

    const summary = dialog.getByText('2 earlier reasons');
    await userEvent.click(summary);
    const list = summary.closest('details')?.querySelector('ul');
    expect(linesOf(list as HTMLElement)).toEqual([
      'By an invitation of Mara Okafor, 4 January 2027. Taken away by Mara Okafor, 1 February 2027.',
      'From their account at Atlas Shop, 4 January 2027. Ended, 1 February 2027.',
    ]);
    expect(dialog.getByText('The last 20 earlier reasons')).toBeInTheDocument();
  });

  it('asks before it removes a person who then leaves the group', async () => {
    const remove = vi.spyOn(members, 'remove').mockResolvedValue({ ok: true, message: '', data: undefined });
    const dialog = await openWith(person('u1', 'Ada Lind', [accessReason('manual')]), person('u2', 'Ben Osei', [accessReason('manual')]));

    await userEvent.click(dialog.getByRole('button', { name: 'Remove Ada Lind from the group' }));
    const question = await screen.findByRole('dialog', { name: 'Remove Ada Lind from Club?' });
    expect(question).toHaveAccessibleDescription(
      `They lose the spaces that only ${isolate('Club')} opens. What they wrote stays, and you can add them again.`,
    );
    expect(remove).not.toHaveBeenCalled();
    expect(within(question).getByRole('button', { name: 'Remove from the group' })).toHaveClass('bg-danger');
    await userEvent.click(within(question).getByRole('button', { name: 'Remove from the group' }));

    expect(await screen.findByText(sentenceText('Ada Lind removed from Club'))).toBeInTheDocument();
    expect(remove).toHaveBeenCalledWith('c1', 'g1', 'u1');
    expect(dialog.queryByText('Ada Lind')).toBeNull();
    // The focus goes to the row that takes the place
    await waitFor(() => expect(dialog.getByText('Ben Osei').closest('li')).toHaveFocus());
  });

  it('lists before the press every reason that goes, when a person with several reasons leaves the group', async () => {
    const dialog = await openWith(person('u1', 'Ada Lind', [accessReason('manual', { granted_by: mara }), accessReason('new_member')]));

    await userEvent.click(dialog.getByRole('button', { name: 'Remove Ada Lind from the group' }));

    const question = await screen.findByRole('dialog', { name: 'Remove Ada Lind from Club?' });
    expect(linesOf(within(question).getByRole('list', { name: 'What goes' }))).toEqual([
      'Added by Mara Okafor, 4 January 2027',
      'As a new member, 4 January 2027',
    ]);
    expect(within(question).queryByRole('list', { name: 'What stays' })).toBeNull();
  });

  it('says before the press that a person stays, what goes and what stays; then shows what the server left', async () => {
    const rule = accessReason('rule', { account: 'Atlas Shop' });
    const ada = person('u1', 'Ada Lind', [accessReason('manual', { granted_by: mara }), accessReason('new_member'), rule]);
    vi.spyOn(members, 'remove').mockResolvedValue({ ok: true, message: '', data: { ...ada, reasons: [rule] } });
    const dialog = await openWith(ada);

    await userEvent.click(dialog.getByRole('button', { name: 'Remove Ada Lind from the group' }));
    const question = await screen.findByRole('dialog', { name: 'Ada Lind will stay in Club' });
    expect(linesOf(within(question).getByRole('list', { name: 'What goes' }))).toEqual([
      'Added by Mara Okafor, 4 January 2027',
      'As a new member, 4 January 2027',
    ]);
    expect(linesOf(within(question).getByRole('list', { name: 'What stays' }))).toEqual([
      'From their account at Atlas Shop, 4 January 2027',
    ]);
    expect((await axe.run(question, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    // Nobody loses an access: not the red button of a removal
    expect(within(question).getByRole('button', { name: 'Take away 2 reasons' })).not.toHaveClass('bg-danger');
    await userEvent.click(within(question).getByRole('button', { name: 'Take away 2 reasons' }));

    expect(await screen.findByText(sentenceText('Ada Lind stays in Club'))).toBeInTheDocument();
    expect(linesOf(dialog.getByRole('list', { name: 'Why Ada Lind is in the group' }))).toEqual([
      'From their account at Atlas Shop, 4 January 2027',
    ]);
    expect(dialog.queryByRole('button', { name: 'Remove Ada Lind from the group' })).toBeNull();
    // The focus goes to the row of the person, who is still there
    await waitFor(() => expect(dialog.getByText('Ada Lind').closest('li')).toHaveFocus());
  });

  it('keeps a person whom another reason holds since the page loaded', async () => {
    const ada = person('u1', 'Ada Lind', [accessReason('manual')]);
    vi.spyOn(members, 'remove').mockResolvedValue({ ok: true, message: '', data: { ...ada, reasons: [accessReason('other')] } });
    const dialog = await openWith(ada);

    await userEvent.click(dialog.getByRole('button', { name: 'Remove Ada Lind from the group' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Remove from the group' }));

    expect(await screen.findByText('They have it by another way. Ask an admin.')).toBeInTheDocument();
    expect(dialog.getByText('Ada Lind')).toBeInTheDocument();
  });

  it('shows a refusal of the server in the question, and changes nothing', async () => {
    vi.spyOn(members, 'remove').mockResolvedValue({ ok: false, status: 500, message: 'The server failed', errors: {} });
    const dialog = await openWith(person('u1', 'Ada Lind', [accessReason('manual')]));

    await userEvent.click(dialog.getByRole('button', { name: 'Remove Ada Lind from the group' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Remove from the group' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('The server failed');
    expect(dialog.getByText('Ada Lind')).toBeInTheDocument();
  });
});

describe('"Your access" (#1452)', () => {
  const access: OwnAccess[] = [
    {
      group: { cuid: 'g1', name: 'Club' },
      reasons: [
        accessReason('manual', { note: 'Guest speaker' }),
        accessReason('invitation', { granted_by: mara }),
        accessReason('invite_link'),
        accessReason('new_member'),
        accessReason('rule', { account: 'Atlas Shop' }),
      ],
    },
  ];
  const show = (role: CommunityRole, shown = access) => render(<YourAccess access={shown} role={role} />);

  it('says to the person why they have each group', async () => {
    const { container } = show('member');

    const card = within(screen.getByRole('region', { name: 'Your access' }));
    expect(linesOf(card.getByRole('list', { name: 'Why you have Club' }))).toEqual([
      'The team gave it to you, 4 January 2027Guest speaker',
      'By an invitation of Mara Okafor, 4 January 2027',
      'By an invite link, 4 January 2027',
      'You got it when you joined, 4 January 2027',
      'From your account at Atlas Shop, 4 January 2027',
    ]);
    expect(card.getByText(/You keep a group while one of its reasons holds\.$/)).toBeInTheDocument();
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it.each([
    ['owner' as const, 'the owner'],
    ['admin' as const, 'an admin'],
  ])('says to the %s that they read every space without a group', (role, words) => {
    show(role);
    expect(
      screen.getByText(`You read every space, because you are ${words}. These groups count again when your role changes.`),
    ).toBeInTheDocument();
  });

  it('is not there for a person without a group', () => {
    const { container } = show('member', []);
    expect(container).toBeEmptyDOMElement();
  });
});
