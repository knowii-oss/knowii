import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import { router } from '@inertiajs/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { Space, SpaceGroup } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { spaceFixture } from '@/test-utils/spaces';
import { SpaceDialog } from './SpaceDialog';

// Built at run time: a literal script URL is a lint error
const SCRIPT_URL = ['javascript', 'alert(1)'].join(':');

const spaceGroups = [
  { cuid: 'sg1', name: 'Start Here', position: 1 },
  { cuid: 'sg2', name: 'Courses', position: 2 },
  { cuid: 'sg3', name: 'Library', position: 3 },
] as SpaceGroup[];

beforeEach(() => {
  vi.restoreAllMocks();
  vi.spyOn(knowiiApiClient.communities.accessGroups, 'list').mockResolvedValue({
    ok: true,
    message: '',
    data: [
      {
        cuid: 'g1',
        name: 'Paid members',
        description: '',
        for_new_members: false,
        created_at: '',
        space_groups: [{ cuid: 'sg3', name: 'Library' }],
      },
      {
        cuid: 'g2',
        name: 'Team',
        description: '',
        for_new_members: false,
        created_at: '',
        space_groups: [{ cuid: 'sg2', name: 'Courses' }],
      },
      {
        cuid: 'g3',
        name: 'Alumni',
        description: '',
        for_new_members: false,
        created_at: '',
        space_groups: [
          { cuid: 'sg2', name: 'Courses' },
          { cuid: 'sg3', name: 'Library' },
        ],
      },
    ],
  });
});

function renderDialog(space?: Space, personalCommunity = false) {
  const onSaved = vi.fn();
  render(
    <AppDataProvider>
      <SpaceDialog
        open
        communityCuid="c1"
        spaceGroups={spaceGroups}
        space={space}
        defaultSpaceGroupCuid="sg1"
        onClose={vi.fn()}
        onSaved={onSaved}
        personalCommunity={personalCommunity}
      />
    </AppDataProvider>,
  );
  return onSaved;
}

describe('SpaceDialog access groups (#1241)', () => {
  it('needs a group for an "Access groups only" space and sends the chosen groups', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.spaces, 'create')
      .mockResolvedValue({ ok: true, message: '', data: { cuid: 's1', name: 'Lounge' } as Space });
    renderDialog();
    const dialog = await screen.findByRole('dialog', { name: 'New space' });

    await userEvent.type(within(dialog).getByLabelText('Name'), 'Lounge');
    await userEvent.click(within(dialog).getByRole('button', { name: /Who can read/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Access groups only' }));

    const groups = await within(dialog).findByRole('group', { name: 'Access groups that can read' });
    expect(await within(dialog).findByText('Choose at least one access group')).toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: 'Create' })).toBeDisabled();

    await userEvent.click(await within(groups).findByRole('checkbox', { name: 'Team' }));
    await userEvent.click(within(dialog).getByRole('button', { name: 'Create' }));

    await waitFor(() =>
      expect(create).toHaveBeenCalledWith('c1', expect.objectContaining({ visibility: 'groups', access_groups: ['g2'] })),
    );
  });

  it('sends no groups for a space that every member reads, also after a choice of groups (#1595)', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.spaces, 'create')
      .mockResolvedValue({ ok: true, message: '', data: { cuid: 's1', name: 'Lounge' } as Space });
    renderDialog();
    const dialog = await screen.findByRole('dialog', { name: 'New space' });
    await userEvent.type(within(dialog).getByLabelText('Name'), 'Lounge');
    const choose = async (visibility: RegExp) => {
      await userEvent.click(within(dialog).getByRole('button', { name: /Who can read/ }));
      await userEvent.click(await screen.findByRole('option', { name: visibility }));
    };
    await choose(/^Access groups only/);
    await userEvent.click(await within(dialog).findByRole('checkbox', { name: 'Team' }));
    await choose(/^Members/);

    await userEvent.click(within(dialog).getByRole('button', { name: 'Create' }));

    await waitFor(() => expect(create).toHaveBeenCalled());
    expect(create.mock.calls[0]?.[1]).toMatchObject({ name: 'Lounge', visibility: 'members' });
    expect(create.mock.calls[0]?.[1]).not.toHaveProperty('access_groups');
  });

  it('gives the focus to the field that the server refuses, and "Create" works again (#1393)', async () => {
    const create = vi.spyOn(knowiiApiClient.communities.spaces, 'create').mockResolvedValue({
      ok: false,
      status: 400,
      message: 'The input is not valid',
      errors: { access_groups: ['Choose a group of this community'] },
    });
    renderDialog();
    const dialog = await screen.findByRole('dialog', { name: 'New space' });
    await userEvent.type(within(dialog).getByLabelText('Name'), 'Lounge');
    await userEvent.click(within(dialog).getByRole('button', { name: /Who can read/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Access groups only' }));
    await userEvent.click(await within(dialog).findByRole('checkbox', { name: 'Team' }));
    const save = within(dialog).getByRole('button', { name: 'Create' });

    await userEvent.click(save);

    expect(await within(dialog).findByText('Choose a group of this community')).toBeInTheDocument();
    // The group of the boxes has the error: the focus goes to its first box
    const groups = within(dialog).getByRole('group', { name: 'Access groups that can read' });
    await waitFor(() => expect(within(groups).getAllByRole('checkbox')[0]).toHaveFocus());
    expect(save).toBeEnabled();
    await userEvent.click(save);
    await waitFor(() => expect(create).toHaveBeenCalledTimes(2));
  });

  it('shows the current groups of a space being edited', async () => {
    renderDialog({
      cuid: 's1',
      name: 'Lounge',
      slug: 'lounge',
      description: '',
      emoji: '',
      type: 'discussion',
      visibility: 'groups',
      posting_policy: 'members',
      position: 1,
      space_group_cuid: 'sg1',
      access_groups: [{ cuid: 'g1', name: 'Paid members' }],
    } as Space);

    expect(await screen.findByRole('checkbox', { name: 'Paid members' })).toBeChecked();
    expect(screen.getByRole('checkbox', { name: 'Team' })).not.toBeChecked();
  });
});

const groupsSpace: Space = {
  cuid: 's1',
  name: 'Lounge',
  slug: 'lounge',
  description: '',
  emoji: '',
  type: 'discussion',
  visibility: 'groups',
  posting_policy: 'members',
  position: 1,
  space_group_cuid: 'sg2',
  access_groups: [],
  created_at: new Date('2026-11-01T10:00:00Z'),
  updated_at: new Date('2026-11-01T10:00:00Z'),
};

describe('SpaceDialog access groups of the space group (#1422)', () => {
  it('shows which access groups open the space and where each one comes from', async () => {
    renderDialog({
      ...groupsSpace,
      access_groups: [
        { cuid: 'g3', name: 'Alumni' },
        { cuid: 'g1', name: 'Paid members' },
      ],
    });
    const dialog = await screen.findByRole('dialog', { name: 'Edit Lounge' });

    const list = await within(dialog).findByRole('list', { name: 'Access groups that open this space' });
    const items = within(list).getAllByRole('listitem');
    expect(items.map((item) => item.textContent)).toEqual([
      'Paid members from this space',
      'Team from its space group',
      'Alumni from this space and its space group',
    ]);
  });

  it('accepts a groups space with no group of its own when its space group has one', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.spaces, 'create')
      .mockResolvedValue({ ok: true, message: '', data: { cuid: 's2', name: 'Week one' } as Space });
    renderDialog();
    const dialog = await screen.findByRole('dialog', { name: 'New space' });

    await userEvent.type(within(dialog).getByLabelText('Name'), 'Week one');
    await userEvent.click(within(dialog).getByRole('button', { name: /Who can read/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Access groups only' }));
    // Start Here has no access group: the space needs one of its own
    expect(await within(dialog).findByText('Choose at least one access group')).toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: 'Create' })).toBeDisabled();

    // Courses is opened by Team and Alumni
    await userEvent.click(within(dialog).getByRole('button', { name: /^Space group/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Courses' }));
    await waitFor(() => expect(within(dialog).queryByText('Choose at least one access group')).not.toBeInTheDocument());
    const opening = await within(dialog).findByRole('list', { name: 'Access groups that open this space' });
    expect(within(opening).getByText('Team')).toBeInTheDocument();

    await userEvent.click(within(dialog).getByRole('button', { name: 'Create' }));
    await waitFor(() => expect(create).toHaveBeenCalledWith('c1', expect.objectContaining({ visibility: 'groups', access_groups: [] })));
  });

  it('warns, names the groups that gain and lose the space, and asks to confirm before a move', async () => {
    const update = vi
      .spyOn(knowiiApiClient.communities.spaces, 'update')
      .mockResolvedValue({ ok: true, message: '', data: { ...groupsSpace, space_group_cuid: 'sg3' } });
    renderDialog(groupsSpace);
    const dialog = await screen.findByRole('dialog', { name: 'Edit Lounge' });
    await within(dialog).findByRole('checkbox', { name: 'Team' });
    expect(within(dialog).queryByText('Moving this space changes who can read it')).not.toBeInTheDocument();

    await userEvent.click(within(dialog).getByRole('button', { name: /^Space group/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Library' }));

    expect(await within(dialog).findByText('Moving this space changes who can read it')).toBeInTheDocument();
    expect(within(dialog).getByText(/^Will gain it:/)).toHaveTextContent('Will gain it: Paid members.');
    expect(within(dialog).getByText(/^Will lose it:/)).toHaveTextContent('Will lose it: Team.');
    const save = within(dialog).getByRole('button', { name: 'Save' });
    expect(save).toBeDisabled();

    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'I understand, move the space' }));
    expect(save).toBeEnabled();
    await userEvent.click(save);

    await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', expect.objectContaining({ space_group_cuid: 'sg3' })));
  });

  it('says what stops a move when the access groups did not load, and starts again when the dialog opens again (#1595)', async () => {
    const list = vi
      .spyOn(knowiiApiClient.communities.accessGroups, 'list')
      .mockResolvedValue({ ok: false, status: 500, message: 'x', errors: {} });
    const view = (open: boolean) => (
      <AppDataProvider>
        <SpaceDialog open={open} communityCuid="c1" spaceGroups={spaceGroups} space={groupsSpace} onClose={vi.fn()} onSaved={vi.fn()} />
      </AppDataProvider>
    );
    const { rerender } = render(view(true));
    const dialog = await screen.findByRole('dialog', { name: 'Edit Lounge' });
    expect(await within(dialog).findByText('The access groups did not load.')).toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: /^Space group/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Library' }));

    expect(
      within(dialog).getByText('Load the access groups again first: they say who gains and who loses this space.'),
    ).toBeInTheDocument();
    expect(within(dialog).queryByText('Loading the access groups…')).not.toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: 'Save' })).toBeDisabled();

    await userEvent.click(within(dialog).getByRole('button', { name: 'Close' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));
    rerender(view(false));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    list.mockReturnValue(new Promise(() => undefined));
    rerender(view(true));
    const again = await screen.findByRole('dialog', { name: 'Edit Lounge' });
    expect(within(again).getByText('Loading the access groups…')).toBeInTheDocument();
    expect(within(again).queryByText('The access groups did not load.')).not.toBeInTheDocument();
  });

  it('asks to confirm again when the move changes', async () => {
    renderDialog(groupsSpace);
    const dialog = await screen.findByRole('dialog', { name: 'Edit Lounge' });
    await within(dialog).findByRole('checkbox', { name: 'Team' });

    await userEvent.click(within(dialog).getByRole('button', { name: /^Space group/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Library' }));
    await userEvent.click(await within(dialog).findByRole('checkbox', { name: 'I understand, move the space' }));
    expect(within(dialog).getByRole('button', { name: 'Save' })).toBeEnabled();

    // Back to the space group of before: nothing changes, nothing to confirm
    await userEvent.click(within(dialog).getByRole('button', { name: /^Space group/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Courses' }));
    expect(within(dialog).queryByText('Moving this space changes who can read it')).not.toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: 'Save' })).toBeEnabled();
  });

  it('does not warn for a space that every member reads', async () => {
    renderDialog({ ...groupsSpace, visibility: 'members' });
    const dialog = await screen.findByRole('dialog', { name: 'Edit Lounge' });

    await userEvent.click(within(dialog).getByRole('button', { name: /^Space group/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Courses' }));

    expect(within(dialog).queryByText('Moving this space changes who can read it')).not.toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: 'Save' })).toBeEnabled();
  });
});

describe('SpaceDialog link spaces (#1294)', () => {
  it('asks for the address of a link space, hides "Who can post" and sends the URL', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.spaces, 'create')
      .mockResolvedValue({ ok: true, message: '', data: { cuid: 's1', name: 'Shop' } as Space });
    renderDialog();
    const dialog = await screen.findByRole('dialog', { name: 'New space' });

    expect(within(dialog).queryByLabelText('Address of the page')).not.toBeInTheDocument();
    await userEvent.type(within(dialog).getByLabelText('Name'), 'Shop');
    await userEvent.click(within(dialog).getByRole('button', { name: /^Type/ }));
    await userEvent.click(await screen.findByRole('option', { name: /^Link/ }));

    expect(within(dialog).queryByRole('button', { name: /Who can post/ })).not.toBeInTheDocument();
    const url = within(dialog).getByLabelText('Address of the page');
    await userEvent.type(url, SCRIPT_URL);
    expect(await within(dialog).findByText('Use an address that starts with http:// or https://')).toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: 'Create' })).toBeDisabled();

    await userEvent.clear(url);
    await userEvent.type(url, 'https://shop.example.com');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Create' }));

    await waitFor(() =>
      expect(create).toHaveBeenCalledWith('c1', expect.objectContaining({ type: 'link', url: 'https://shop.example.com' })),
    );
  });

  it('has the switch of the comments for a course and a pages space only, on for a new course and off for a new pages space (#1440)', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.spaces, 'create')
      .mockResolvedValue({ ok: true, message: '', data: { cuid: 's1', name: 'Writing' } as Space });
    renderDialog();
    const dialog = await screen.findByRole('dialog', { name: 'New space' });
    const choose = async (type: RegExp) => {
      await userEvent.click(within(dialog).getByRole('button', { name: /^Type/ }));
      await userEvent.click(await screen.findByRole('option', { name: type }));
    };
    expect(within(dialog).queryByRole('checkbox', { name: /People can comment/ })).toBeNull();
    await userEvent.type(within(dialog).getByLabelText('Name'), 'Writing');
    await choose(/^Course/);
    const lessons = within(dialog).getByRole('checkbox', { name: 'People can comment on the lessons' });
    expect(lessons).toBeChecked();
    expect(lessons).toHaveAccessibleDescription(/nobody adds a comment, and the ones that are there stay readable/);
    await choose(/^Pages/);
    expect(within(dialog).getByRole('checkbox', { name: 'People can comment on the pages' })).not.toBeChecked();
    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'People can comment on the pages' }));
    await userEvent.click(within(dialog).getByRole('button', { name: 'Create' }));

    await waitFor(() => expect(create).toHaveBeenCalledWith('c1', expect.objectContaining({ type: 'pages', comments_enabled: true })));
  });

  it('shows and sends the switch of the comments of a course that exists (#1440)', async () => {
    const update = vi
      .spyOn(knowiiApiClient.communities.spaces, 'update')
      .mockResolvedValue({ ok: true, message: '', data: { cuid: 's1', name: 'Writing' } as Space });
    renderDialog({
      cuid: 's1',
      name: 'Writing',
      emoji: '',
      description: '',
      type: 'course',
      visibility: 'members',
      posting_policy: 'moderators',
      space_group_cuid: 'sg2',
      comments_enabled: false,
    } as Space);
    const dialog = await screen.findByRole('dialog');
    const box = within(dialog).getByRole('checkbox', { name: 'People can comment on the lessons' });
    expect(box).not.toBeChecked();
    await userEvent.click(box);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 's1', expect.objectContaining({ comments_enabled: true })));
  });

  it('does not send the switch of the comments for the other types', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.spaces, 'create')
      .mockResolvedValue({ ok: true, message: '', data: { cuid: 's1', name: 'Lounge' } as Space });
    renderDialog();
    const dialog = await screen.findByRole('dialog', { name: 'New space' });
    await userEvent.type(within(dialog).getByLabelText('Name'), 'Lounge');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Create' }));

    await waitFor(() => expect(create).toHaveBeenCalledTimes(1));
    expect(create.mock.calls[0]?.[1]).not.toHaveProperty('comments_enabled');
  });

  it('does not send a URL for the other types', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.spaces, 'create')
      .mockResolvedValue({ ok: true, message: '', data: { cuid: 's1', name: 'Lounge' } as Space });
    renderDialog();
    const dialog = await screen.findByRole('dialog', { name: 'New space' });

    await userEvent.type(within(dialog).getByLabelText('Name'), 'Lounge');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Create' }));

    await waitFor(() => expect(create).toHaveBeenCalledTimes(1));
    expect(create.mock.calls[0]?.[1]).not.toHaveProperty('url');
  });
});

describe('SpaceDialog public spaces (#1387)', () => {
  it('warns the manager who chooses "public", and says that a chat space stays for signed-in people', async () => {
    renderDialog();
    const dialog = await screen.findByRole('dialog', { name: 'New space' });

    expect(within(dialog).queryByRole('note')).not.toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: /Who can read/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Public: anyone can read' }));

    const note = within(dialog).getByRole('note');
    expect(note).toHaveTextContent(
      'Anyone on the internet can read this space, without an account, with the names and pictures of the authors.',
    );
    expect(note).not.toHaveTextContent('A chat space stays for signed-in people.');

    await userEvent.click(within(dialog).getByRole('button', { name: /^Type/ }));
    await userEvent.click(await screen.findByRole('option', { name: /^Chat/ }));
    expect(within(dialog).getByRole('note')).toHaveTextContent('A chat space stays for signed-in people.');
  });
});

describe('SpaceDialog for a space with free previews (#1881)', () => {
  const choose = async (visibility: string) => {
    await userEvent.click(screen.getByRole('button', { name: /Who can read/ }));
    await userEvent.click(await screen.findByRole('option', { name: visibility }));
  };
  const show = (more: Partial<Space>) =>
    renderDialog({ cuid: 's1', name: 'Course', type: 'course', visibility: 'groups', space_group_cuid: 'sg1', ...more } as Space);
  const words = () => screen.getByRole('status').textContent;

  it.each([
    [3, 'Members only', 'Every member can then open the whole space, so its 3 free previews go.'],
    [1, 'Public: anyone can read', 'Every member can then open the whole space, so its free preview goes.'],
    [0, 'Members only', ''],
  ])('with %i, at the choice "%s"', async (count, visibility, text) => {
    show({ free_previews_count: count });
    expect(words()).toBe('');
    await choose(visibility);
    expect(words()).toBe(text);

    // The marks stay when the manager comes back to the access groups
    await choose('Access groups only');
    expect(words()).toBe('');
  });

  it('brings the sentence into view when it appears, and not at each change after it', async () => {
    const scrolled = vi.fn();
    vi.spyOn(HTMLElement.prototype, 'scrollIntoView').mockImplementation(function (this: HTMLElement, options) {
      scrolled(this.textContent, options);
    });
    show({ free_previews_count: 1 });
    await choose('Members only');
    const sentence = 'Every member can then open the whole space, so its free preview goes.';
    expect(scrolled.mock.calls.filter(([text]) => text === sentence)).toEqual([[sentence, { block: 'nearest' }]]);
    await choose('Public: anyone can read');
    expect(scrolled.mock.calls.filter(([text]) => text === sentence)).toHaveLength(1);
    vi.restoreAllMocks();
  });

  it('counts the marks of now, which another manager can change while the dialog is open', async () => {
    const space = {
      cuid: 's1',
      name: 'Course',
      type: 'course',
      visibility: 'groups',
      space_group_cuid: 'sg1',
      free_previews_count: 1,
    } as Space;
    const dialogOf = (count: number) => (
      <AppDataProvider>
        <SpaceDialog
          open
          communityCuid="c1"
          spaceGroups={[{ ...spaceGroups[0], spaces: [{ ...space, free_previews_count: count }] } as SpaceGroup]}
          space={space}
          defaultSpaceGroupCuid="sg1"
          onClose={vi.fn()}
          onSaved={vi.fn()}
        />
      </AppDataProvider>
    );
    const { rerender } = render(dialogOf(1));
    await choose('Members only');
    rerender(dialogOf(4));

    expect(words()).toBe('Every member can then open the whole space, so its 4 free previews go.');
  });

  it('says nothing for a space that every member reads already', async () => {
    show({ visibility: 'members' });
    await choose('Public: anyone can read');
    expect(words()).toBe('');
  });
});

describe('SpaceDialog after a create (#1576)', () => {
  function renderWithToaster(space?: Space) {
    const onClose = vi.fn();
    render(
      <AppDataProvider>
        <Toaster />
        <SpaceDialog
          open
          communityCuid="c1"
          spaceGroups={spaceGroups}
          space={space}
          defaultSpaceGroupCuid="sg1"
          onClose={onClose}
          onSaved={vi.fn()}
          spaceHref={(saved) => `/community/gardeners/space/${saved.slug}`}
        />
      </AppDataProvider>,
    );
    return onClose;
  }

  it('offers "Open the space" in the toast of a new space', async () => {
    vi.spyOn(knowiiApiClient.communities.spaces, 'create').mockResolvedValue({
      ok: true,
      message: '',
      data: { cuid: 's1', name: 'Lounge', slug: 'lounge' } as Space,
    });
    const onClose = renderWithToaster();
    const dialog = await screen.findByRole('dialog', { name: 'New space' });

    await userEvent.type(within(dialog).getByLabelText('Name'), 'Lounge');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Create' }));

    await waitFor(() => expect(onClose).toHaveBeenCalledOnce());
    const region = screen.getByRole('region', { name: 'Status messages' });
    expect(within(region).getByText('Space created')).toBeInTheDocument();
    expect(within(region).getByRole('link', { name: 'Open the space' })).toHaveAttribute('href', '/community/gardeners/space/lounge');
  });

  it('offers no link after an edit', async () => {
    vi.spyOn(knowiiApiClient.communities.spaces, 'update').mockResolvedValue({
      ok: true,
      message: '',
      data: { cuid: 's1', name: 'Lounge 2', slug: 'lounge' } as Space,
    });
    renderWithToaster({
      cuid: 's1',
      name: 'Lounge',
      slug: 'lounge',
      description: '',
      emoji: '',
      type: 'discussion',
      visibility: 'members',
      posting_policy: 'members',
      space_group_cuid: 'sg1',
      position: 1,
    } as Space);
    const dialog = await screen.findByRole('dialog', { name: 'Edit Lounge' });

    await userEvent.type(within(dialog).getByLabelText('Name'), ' 2');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save' }));

    const region = screen.getByRole('region', { name: 'Status messages' });
    expect(await within(region).findByText('Space updated')).toBeInTheDocument();
    expect(within(region).queryByRole('link')).not.toBeInTheDocument();
  });
});

describe('SpaceDialog in a personal community', () => {
  it('says who can read and asks nothing: only the owner is there', async () => {
    renderDialog(undefined, true);
    const dialog = await screen.findByRole('dialog', { name: 'New space' });

    expect(within(dialog).getByText('Only you')).toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: /Who can read/ })).toBeNull();
  });

  it('asks nothing about who posts or what others get, for a new space and for one that exists (#1575)', async () => {
    renderDialog(undefined, true);
    const dialog = await screen.findByRole('dialog', { name: 'New space' });
    expect(within(dialog).queryByText('Who can post')).toBeNull();
    cleanup();

    renderDialog(spaceFixture('notes', { name: 'Notes', type: 'pages', space_group_cuid: 'sg1' }), true);
    const edit = await screen.findByRole('dialog');
    expect(within(edit).queryByText('Who can post')).toBeNull();
    expect(within(edit).queryByText('What members get by default')).toBeNull();
  });

  it.each([
    ['a personal community: its one person posts', true, 'members'],
    ['a shared community: the team plans the events (ADR 0053)', false, 'moderators'],
  ])('starts a space for events in %s', async (_where, personal, policy) => {
    const create = vi
      .spyOn(knowiiApiClient.communities.spaces, 'create')
      .mockResolvedValue({ ok: true, message: '', data: spaceFixture('events') });
    renderDialog(undefined, personal);
    const dialog = await screen.findByRole('dialog', { name: 'New space' });
    await userEvent.type(within(dialog).getByLabelText('Name'), 'Dates');
    await userEvent.click(within(dialog).getByRole('button', { name: /^Type/ }));
    await userEvent.click(await screen.findByRole('option', { name: /^Events/ }));
    await userEvent.click(within(dialog).getByRole('button', { name: 'Create' }));

    await waitFor(() => expect(create).toHaveBeenCalledWith('c1', expect.objectContaining({ type: 'events', posting_policy: policy })));
  });

  it('offers a public space in a shared community', async () => {
    renderDialog();
    const dialog = await screen.findByRole('dialog', { name: 'New space' });

    await userEvent.click(within(dialog).getByRole('button', { name: /Who can read/ }));

    expect(await screen.findByRole('option', { name: 'Public: anyone can read' })).toBeInTheDocument();
  });
});

describe('SpaceDialog: members without access (#1421, design 6.3)', () => {
  const lockable: Space = {
    cuid: 's1',
    name: 'Advanced course',
    slug: 'advanced-course',
    description: '',
    emoji: '',
    type: 'course',
    visibility: 'groups',
    posting_policy: 'members',
    position: 1,
    space_group_cuid: 'sg1',
    access_groups: [{ cuid: 'g1', name: 'Paid members' }],
    show_locked: false,
  } as Space;

  function renderLockable(space: Space | undefined, personalCommunity = false) {
    render(
      <AppDataProvider>
        <SpaceDialog
          open
          communityCuid="c1"
          spaceGroups={spaceGroups}
          space={space}
          defaultSpaceGroupCuid="sg1"
          onClose={vi.fn()}
          onSaved={vi.fn()}
          personalCommunity={personalCommunity}
          lockScreenHref={(item) => `/community/atlas/space/${item.slug}/lock-screen`}
        />
      </AppDataProvider>,
    );
  }

  it('says under the access groups that members without access do not see the space, with the link to the lock screen editor', async () => {
    renderLockable(lockable);

    const groups = await screen.findByRole('group', { name: 'Access groups that can read' });
    expect(within(groups).getByText(/^Members without access do not see this space\./)).toBeInTheDocument();
    const link = within(groups).getByRole('link', { name: 'Edit the lock screen' });
    expect(link).toHaveAttribute('href', '/community/atlas/space/advanced-course/lock-screen');
    // 44 px on small screens
    expect(link).toHaveClass('touch-target');
    const results = await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
    expect(results.violations).toEqual([]);
  });

  it('says that they see it with a lock when the switch is on', async () => {
    renderLockable({ ...lockable, show_locked: true });

    const groups = await screen.findByRole('group', { name: 'Access groups that can read' });
    expect(within(groups).getByText(/^Members without access see this space with a lock\./)).toBeInTheDocument();
    expect(within(groups).queryByText(/do not see this space/)).toBeNull();
  });

  it('says nothing for another visibility', async () => {
    renderLockable({ ...lockable, visibility: 'members' });
    await screen.findByRole('dialog');
    expect(screen.queryByText(/Members without access/)).toBeNull();
    expect(screen.queryByRole('link', { name: 'Edit the lock screen' })).toBeNull();
  });

  it('says nothing in a personal community', async () => {
    renderLockable(lockable, true);
    await screen.findByRole('group', { name: 'Access groups that can read' });
    expect(screen.queryByText(/Members without access/)).toBeNull();
  });

  it('offers the link only for a space that is saved for access groups: not while the form only chooses it', async () => {
    renderLockable({ ...lockable, visibility: 'members' });
    const dialog = await screen.findByRole('dialog');

    await userEvent.click(within(dialog).getByRole('button', { name: /Who can read/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Access groups only' }));

    const groups = await within(dialog).findByRole('group', { name: 'Access groups that can read' });
    expect(within(groups).getByText('Members without access do not see this space.')).toBeInTheDocument();
    expect(within(groups).queryByRole('link', { name: 'Edit the lock screen' })).toBeNull();
  });

  it('offers no link for a new space: it has no address yet', async () => {
    renderLockable(undefined);
    const dialog = await screen.findByRole('dialog', { name: 'New space' });

    await userEvent.click(within(dialog).getByRole('button', { name: /Who can read/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Access groups only' }));

    const groups = await within(dialog).findByRole('group', { name: 'Access groups that can read' });
    expect(within(groups).getByText('Members without access do not see this space.')).toBeInTheDocument();
    expect(within(groups).queryByRole('link')).toBeNull();
  });

  describe('"Edit the lock screen" with unsaved changes in the form', () => {
    const editorUrl = new URL('/community/atlas/space/advanced-course/lock-screen', window.location.origin);

    /**
     * The visit of the link, as the router starts it: true when a listener stopped it
     */
    function followLink(): boolean {
      const visit = {
        method: 'get',
        url: editorUrl,
        data: {},
        headers: {},
        only: [],
        except: [],
        reset: [],
        preserveState: false,
        preserveScroll: false,
        preserveUrl: false,
        replace: false,
      };
      let allowed = true;
      act(() => {
        allowed = document.dispatchEvent(new CustomEvent('inertia:before', { cancelable: true, detail: { visit } }));
      });
      return !allowed;
    }

    it('asks "Discard your changes?" first, and "Discard" opens the editor', async () => {
      const visit = vi.spyOn(router, 'visit').mockImplementation(() => undefined);
      renderLockable(lockable);
      const dialog = await screen.findByRole('dialog', { name: 'Edit Advanced course' });
      await userEvent.type(within(dialog).getByLabelText('Name'), ' 2');

      expect(followLink()).toBe(true);
      const question = await screen.findByRole('dialog', { name: 'Discard your changes?' });
      await waitFor(() => expect(within(question).getByRole('button', { name: 'Keep editing' })).toHaveFocus());
      expect(visit).not.toHaveBeenCalled();

      await userEvent.click(within(question).getByRole('button', { name: 'Discard' }));
      expect(visit).toHaveBeenCalledWith(editorUrl.href, expect.objectContaining({ method: 'get' }));
    });

    it('"Keep editing" keeps the form with its changes', async () => {
      const visit = vi.spyOn(router, 'visit').mockImplementation(() => undefined);
      renderLockable(lockable);
      const dialog = await screen.findByRole('dialog', { name: 'Edit Advanced course' });
      await userEvent.type(within(dialog).getByLabelText('Name'), ' 2');

      expect(followLink()).toBe(true);
      await userEvent.click(
        within(await screen.findByRole('dialog', { name: 'Discard your changes?' })).getByRole('button', { name: 'Keep editing' }),
      );

      await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Discard your changes?' })).toBeNull());
      expect(visit).not.toHaveBeenCalled();
      expect(screen.getByRole('dialog', { name: 'Edit Advanced course' })).toBeInTheDocument();
      expect(within(screen.getByRole('dialog', { name: 'Edit Advanced course' })).getByLabelText('Name')).toHaveValue('Advanced course 2');
    });

    it('opens the editor without a question when the form has no change', async () => {
      renderLockable(lockable);
      await screen.findByRole('dialog', { name: 'Edit Advanced course' });

      expect(followLink()).toBe(false);
      expect(screen.queryByRole('dialog', { name: 'Discard your changes?' })).toBeNull();
    });
  });
});
