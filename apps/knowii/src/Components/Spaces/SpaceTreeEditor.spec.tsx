import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { Space, SpaceGroup } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { router } from '@inertiajs/react';
import { Toaster } from '@/Components/ui';
import { badgeWith } from '@/test-utils/badges';
import { SpaceTreeEditor } from './SpaceTreeEditor';

vi.mock('@inertiajs/react', () => ({
  router: { visit: vi.fn(), on: () => () => undefined },
  Link: ({ children, ...props }: React.ComponentProps<'a'>) => <a {...props}>{children}</a>,
}));

const now = new Date();
const groups: SpaceGroup[] = [
  {
    cuid: 'start',
    name: 'Start Here',
    position: 0,
    created_at: now,
    updated_at: now,
    spaces: [
      {
        cuid: 'welcome',
        name: 'Welcome',
        slug: 'welcome',
        description: '',
        emoji: '👋',
        type: 'pages',
        visibility: 'public',
        posting_policy: 'moderators',
        position: 0,
        space_group_cuid: 'start',
        created_at: now,
        updated_at: now,
      },
      {
        cuid: 'intros',
        name: 'Introductions',
        slug: 'introductions',
        description: '',
        emoji: '',
        type: 'discussion',
        visibility: 'members',
        posting_policy: 'members',
        position: 1,
        space_group_cuid: 'start',
        created_at: now,
        updated_at: now,
      },
    ],
  },
  { cuid: 'learn', name: 'Learn', position: 1, created_at: now, updated_at: now, spaces: [] },
];

const spaceHref = (space: Space) => `/space/${space.slug}`;

function renderEditor(onChanged = vi.fn()) {
  render(
    <AppDataProvider>
      <SpaceTreeEditor communityCuid="community" spaceHref={spaceHref} spaceGroups={groups} onChanged={onChanged} />
      <Toaster />
    </AppDataProvider>,
  );
  return onChanged;
}

describe('SpaceTreeEditor', () => {
  beforeEach(() => {
    vi.restoreAllMocks();
  });

  it('shows the groups and spaces in order, and marks the moves that are not possible', () => {
    renderEditor();

    expect(screen.getAllByRole('heading', { level: 3 }).map((heading) => heading.textContent)).toEqual(['Start Here', 'Learn']);
    // aria-disabled, not disabled: the buttons at the ends of a list can keep the focus (#1564)
    for (const name of ['Move Start Here up', 'Move Learn down', 'Move Welcome up', 'Move Introductions down']) {
      const button = screen.getByRole('button', { name });
      expect(button).toHaveAttribute('aria-disabled', 'true');
      expect(button).toBeEnabled();
    }
    expect(screen.getByRole('button', { name: 'Move Welcome down' })).not.toHaveAttribute('aria-disabled');
    expect(within(screen.getByRole('list', { name: 'Spaces of Start Here' })).getAllByRole('listitem')).toHaveLength(2);
    expect(screen.getByText('No spaces to show in this group')).toBeInTheDocument();
    // The owner and the admins post too (#1594)
    expect(screen.getAllByText(/ · Team posts$/)).toHaveLength(1);
  });

  // jsdom has no layout: the class is what a test can see. At 360 px, the name breaks and the page does not scroll sideways
  it('breaks a long name of a space', () => {
    renderEditor();

    expect(screen.getByText('Introductions')).toHaveClass('wrap-anywhere');
  });

  it('moves a space down with the keyboard and saves the new order', async () => {
    const reorder = vi.spyOn(knowiiApiClient.communities.spaces, 'reorder').mockResolvedValue({ ok: true, message: '', data: [] });
    const onChanged = renderEditor();

    screen.getByRole('button', { name: 'Move Welcome down' }).focus();
    await userEvent.keyboard('{Enter}');

    expect(reorder).toHaveBeenCalledWith('community', 'start', ['intros', 'welcome']);
    await waitFor(() => expect(onChanged).toHaveBeenCalled());
  });

  it('keeps the focus on the pressed move button while the move runs and after the tree reloads (#1564)', async () => {
    let finish: (value: { ok: true; message: string; data: [] }) => void = () => undefined;
    const reorder = vi.spyOn(knowiiApiClient.communities.spaces, 'reorder').mockReturnValue(
      new Promise((resolve) => {
        finish = resolve;
      }),
    );
    const onChanged = vi.fn();
    const { rerender } = render(
      <AppDataProvider>
        <SpaceTreeEditor communityCuid="community" spaceHref={spaceHref} spaceGroups={groups} onChanged={onChanged} />
      </AppDataProvider>,
    );

    const down = screen.getByRole('button', { name: 'Move Welcome down' });
    down.focus();
    await userEvent.keyboard('{Enter}');

    // While busy: every move button is aria-disabled, the pressed one keeps the focus, and a second press does nothing
    expect(down).toHaveFocus();
    expect(down).toHaveAttribute('aria-disabled', 'true');
    expect(screen.getByRole('button', { name: 'Move Learn up' })).toHaveAttribute('aria-disabled', 'true');
    await userEvent.keyboard('{Enter}');
    await userEvent.click(screen.getByRole('button', { name: 'Move Learn up' }));
    expect(reorder).toHaveBeenCalledTimes(1);
    down.focus();

    finish({ ok: true, message: '', data: [] });
    await waitFor(() => expect(onChanged).toHaveBeenCalled());
    expect(down).toHaveFocus();

    // The tree reloads in the new order: React moves the list items, and the focus goes back to the pressed button
    const [start, learn] = groups;
    if (!start || !learn) {
      throw new Error('Missing test data');
    }
    const reordered: SpaceGroup[] = [{ ...start, spaces: [...(start.spaces ?? [])].reverse() }, learn];
    // Chrome drops the focus of a node that React moves; jsdom keeps it, so the test drops it
    down.blur();
    rerender(
      <AppDataProvider>
        <SpaceTreeEditor communityCuid="community" spaceHref={spaceHref} spaceGroups={reordered} onChanged={onChanged} />
      </AppDataProvider>,
    );
    expect(within(screen.getByRole('list', { name: 'Spaces of Start Here' })).getAllByRole('listitem')[1]).toHaveTextContent('Welcome');
    const atBottom = screen.getByRole('button', { name: 'Move Welcome down' });
    expect(atBottom).toHaveFocus();
    expect(atBottom).toHaveAttribute('aria-disabled', 'true');

    // At the bottom, the button does nothing
    await userEvent.keyboard('{Enter}');
    expect(reorder).toHaveBeenCalledTimes(1);
    expect(atBottom).toHaveFocus();
  });

  describe('when the plan has no space left (#1910)', () => {
    const closed = {
      message: 'All 2 spaces are in use. They stay as they are. For one more, you need a larger plan.',
      plan_url: '/tests/plan',
    };
    const editor = (more: Partial<React.ComponentProps<typeof SpaceTreeEditor>> = {}) => (
      <AppDataProvider>
        <main>
          <SpaceTreeEditor communityCuid="community" spaceHref={spaceHref} spaceGroups={groups} onChanged={vi.fn()} {...more} />
        </main>
        <Toaster />
      </AppDataProvider>
    );

    it('says it once in place of "Add a space", and everything that is there still changes', async () => {
      render(editor({ closed }));

      expect(screen.getAllByText(closed.message)).toHaveLength(1);
      expect(screen.getByRole('link', { name: 'See the plans' })).toHaveAttribute('href', '/tests/plan');
      expect(screen.queryByRole('button', { name: 'Add a space' })).toBeNull();
      // A space group is no space
      for (const name of ['Add a space group', 'Edit Welcome', 'Delete Welcome', 'Move Welcome down', 'Rename Learn']) {
        expect(screen.getByRole('button', { name })).toBeEnabled();
      }
      expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    });

    it('offers no first space without a place for one', () => {
      render(editor({ closed: { message: 'New spaces are in the plan Birch.' }, spaceGroups: [] }));

      expect(screen.getByText('New spaces are in the plan Birch.')).toBeInTheDocument();
      expect(screen.getByText('No spaces yet')).toBeInTheDocument();
      expect(screen.queryByText(/^Add the first space/)).toBeNull();
      expect(screen.queryByRole('button')).toBeNull();
    });

    it('gives the focus to the group of the new space when it took the last place', async () => {
      vi.spyOn(knowiiApiClient.communities.spaces, 'create').mockResolvedValue({
        ok: true,
        message: '',
        data: { slug: 'lounge' } as Space,
      });
      const { rerender } = render(editor());
      const add = within(screen.getByRole('region', { name: 'Space group Learn' })).getByRole('button', { name: 'Add a space' });
      add.focus();
      await userEvent.keyboard('{Enter}');
      const dialog = within(await screen.findByRole('dialog', { name: 'New space' }));
      await userEvent.type(dialog.getByLabelText('Name'), 'Lounge');
      await userEvent.click(dialog.getByRole('button', { name: 'Create' }));

      // The page reads the spaces again before the dialog is gone
      rerender(editor({ closed }));
      expect(add).not.toBeInTheDocument();
      await waitFor(() => expect(screen.getByRole('region', { name: 'Space group Learn' })).toHaveFocus(), { timeout: 2000 });
    });

    it('gives the focus to the section when another manager took the last place', () => {
      const { rerender } = render(editor());
      screen.getAllByRole('button', { name: 'Add a space' })[0]?.focus();
      rerender(editor({ closed }));

      expect(screen.getByRole('region', { name: 'Spaces' })).toHaveFocus();
    });

    it('gives the focus to the section when the notice goes with the focus on its link', () => {
      const { rerender } = render(editor({ closed }));
      screen.getByRole('link', { name: 'See the plans' }).focus();
      rerender(editor());

      expect(screen.getByRole('region', { name: 'Spaces' })).toHaveFocus();
    });

    it('says the notice to a person who does not see it come', () => {
      const { rerender } = render(editor());
      const said = within(screen.getByRole('region', { name: 'Spaces' })).getByRole('status');
      expect(said).toBeEmptyDOMElement();
      rerender(editor({ closed }));

      expect(said).toHaveTextContent(closed.message);
    });

    it('reads the page again when the plan refuses the first space, and gives the focus to the section', async () => {
      const words = 'New spaces are in the plan Birch.';
      vi.spyOn(knowiiApiClient.communities.spaces, 'create').mockResolvedValue({
        ok: false,
        status: 403,
        message: words,
        errors: {},
        isRule: true,
        isOfPlan: true,
      });
      const onChanged = vi.fn();
      const { rerender } = render(editor({ onChanged, spaceGroups: [] }));
      await userEvent.click(screen.getByRole('button', { name: 'Add your first space' }));
      const dialog = within(await screen.findByRole('dialog', { name: 'Your first space' }));
      await userEvent.click(dialog.getByRole('button', { name: 'Add the space' }));

      expect(await dialog.findByRole('alert')).toHaveTextContent(words);
      expect(onChanged).toHaveBeenCalledOnce();
      rerender(editor({ onChanged, spaceGroups: [], closed: { message: words } }));
      fireEvent.click(dialog.getByRole('button', { name: 'Cancel' }));
      expect(document.querySelector('#first-space-form [role="alert"]')).toHaveTextContent(words);
      await waitFor(() => expect(screen.getByRole('region', { name: 'Spaces' })).toHaveFocus(), { timeout: 2000 });
      expect(screen.queryByRole('button', { name: 'Add your first space' })).toBeNull();

      rerender(editor({ onChanged, spaceGroups: [] }));
      await userEvent.click(screen.getByRole('button', { name: 'Add your first space' }));
      expect(within(await screen.findByRole('dialog', { name: 'Your first space' })).queryByRole('alert')).toBeNull();
    });

    it('reads the spaces again after a refusal, and keeps the dialog with its words', async () => {
      const refused = {
        ok: false as const,
        status: 403,
        message: closed.message,
        errors: {},
        isRule: true as const,
        isOfPlan: true as const,
      };
      vi.spyOn(knowiiApiClient.communities.spaces, 'create').mockResolvedValue({ ...refused, planUrl: '/tests/plan' });
      const onChanged = vi.fn();
      const { rerender } = render(editor({ onChanged }));
      await userEvent.click(screen.getAllByRole('button', { name: 'Add a space' })[0] as HTMLElement);
      const dialog = within(await screen.findByRole('dialog', { name: 'New space' }));
      await userEvent.type(dialog.getByLabelText('Name'), 'Lounge');
      await userEvent.click(dialog.getByRole('button', { name: 'Create' }));

      expect(await dialog.findByRole('alert')).toHaveTextContent(closed.message);
      expect(onChanged).toHaveBeenCalledOnce();
      rerender(editor({ onChanged, closed }));
      expect(dialog.getByLabelText('Name')).toHaveValue('Lounge');
      expect(dialog.getByRole('alert')).toHaveTextContent(closed.message);

      // The words stay as long as the person sees the dialog, and the next one starts without them
      await userEvent.click(dialog.getByRole('button', { name: 'Cancel' }));
      fireEvent.click(await screen.findByRole('button', { name: 'Discard' }));
      expect(document.querySelector('#space-form [role="alert"]')).toHaveTextContent(closed.message);
      await waitFor(() => expect(document.querySelector('#space-form')).toBeNull());
      rerender(editor({ onChanged }));
      await userEvent.click(screen.getAllByRole('button', { name: 'Add a space' })[0] as HTMLElement);
      expect(within(await screen.findByRole('dialog', { name: 'New space' })).queryByRole('alert')).toBeNull();
    });
  });

  it('moves a space group and saves the new order', async () => {
    const reorder = vi.spyOn(knowiiApiClient.communities.spaceGroups, 'reorder').mockResolvedValue({ ok: true, message: '', data: [] });
    renderEditor();

    await userEvent.click(screen.getByRole('button', { name: 'Move Learn up' }));

    expect(reorder).toHaveBeenCalledWith('community', ['learn', 'start']);
  });

  it('names the replays in the question before the delete of a space of events (#1937)', async () => {
    const [start] = groups;
    const events = { ...(start?.spaces?.[0] as Space), cuid: 'calls', name: 'Calls', type: 'events' as const };
    render(
      <AppDataProvider>
        <SpaceTreeEditor
          communityCuid="community"
          spaceHref={spaceHref}
          spaceGroups={[{ ...(start as SpaceGroup), spaces: [events] }]}
          onChanged={vi.fn()}
        />
      </AppDataProvider>,
    );
    await userEvent.click(screen.getByRole('button', { name: 'Delete Calls' }));

    expect(await screen.findByRole('dialog', { name: 'Delete Calls?' })).toHaveAccessibleDescription(
      'The space, its events and their replays are deleted. This cannot be undone.',
    );
  });

  it('gives the focus to the space that takes the place of a deleted one, and to its group after the last one (#1577)', async () => {
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(knowiiApiClient.communities.spaces, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    const [start] = groups;
    const editor = (spaceGroups: SpaceGroup[]) => (
      <AppDataProvider>
        <SpaceTreeEditor communityCuid="community" spaceHref={spaceHref} spaceGroups={spaceGroups} onChanged={vi.fn()} />
      </AppDataProvider>
    );
    const deleteSpace = async (name: string) => {
      await userEvent.click(screen.getByRole('button', { name: `Delete ${name}` }));
      const dialog = await screen.findByRole('dialog', { name: `Delete ${name}?` });
      expect(dialog).toHaveAccessibleDescription('The space and all its content are deleted. This cannot be undone.');
      await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));
    };
    const { rerender } = render(editor(groups));

    await deleteSpace('Welcome');
    const next = screen.getByText('Introductions').closest('li');
    await waitFor(() => expect(next).toHaveFocus());
    // The tree of the server comes after: the focus stays
    const one = [{ ...start, spaces: (start?.spaces ?? []).slice(1) } as SpaceGroup];
    rerender(editor(one));
    expect(next).toHaveFocus();

    await deleteSpace('Introductions');
    await waitFor(() =>
      expect(screen.getByRole('button', { name: 'Rename Start Here' }).closest('[aria-label="Space group Start Here"]')).toHaveFocus(),
    );
  });

  it('gives the focus to the title after the delete of the only group (#1577)', async () => {
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(knowiiApiClient.communities.spaceGroups, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    render(
      <AppDataProvider>
        <SpaceTreeEditor communityCuid="community" spaceHref={spaceHref} spaceGroups={groups.slice(1)} onChanged={vi.fn()} />
      </AppDataProvider>,
    );
    await userEvent.click(screen.getByRole('button', { name: 'Delete Learn' }));
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete' }));

    await waitFor(() => expect(screen.getByRole('heading', { name: 'Spaces' })).toHaveFocus());
  });

  it('says "its space" for a group with one space (#1577)', async () => {
    const [start] = groups;
    render(
      <AppDataProvider>
        <SpaceTreeEditor
          communityCuid="community"
          spaceHref={spaceHref}
          spaceGroups={[{ ...start, spaces: (start?.spaces ?? []).slice(1) } as SpaceGroup]}
          onChanged={vi.fn()}
        />
      </AppDataProvider>,
    );
    await userEvent.click(screen.getByRole('button', { name: 'Delete Start Here' }));
    expect(await screen.findByRole('dialog', { name: 'Delete Start Here?' })).toHaveAccessibleDescription(
      'Move or delete its space first.',
    );
  });

  it('asks before it deletes a space, and does not reload when the deletion fails', async () => {
    const remove = vi
      .spyOn(knowiiApiClient.communities.spaces, 'delete')
      .mockResolvedValue({ ok: false, status: 403, message: 'Not allowed', errors: {} });
    const onChanged = renderEditor();

    await userEvent.click(screen.getByRole('button', { name: 'Delete Welcome' }));
    const dialog = await screen.findByRole('dialog', { name: 'Delete Welcome?' });
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenCalledWith('community', 'welcome');
    expect(onChanged).not.toHaveBeenCalled();
    expect(await screen.findByText('Not allowed')).toBeInTheDocument();
    // The error is in the dialog, and the dialog stays open, so the member can cancel
    expect(within(dialog).getByRole('alert')).toHaveTextContent('Not allowed');
    expect(screen.getByRole('dialog', { name: 'Delete Welcome?' })).toBeInTheDocument();
  });

  it('says how many spaces a group still has, and offers no delete (#1577)', async () => {
    const remove = vi.spyOn(knowiiApiClient.communities.spaceGroups, 'delete');
    renderEditor();

    await userEvent.click(screen.getByRole('button', { name: 'Delete Start Here' }));
    const dialog = await screen.findByRole('dialog', { name: 'Delete Start Here?' });

    expect(dialog).toHaveAccessibleDescription('Move or delete its 2 spaces first.');
    expect(within(dialog).queryByRole('button', { name: 'Delete' })).not.toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: 'Cancel' })).not.toBeInTheDocument();
    await userEvent.click(within(dialog).getAllByRole('button', { name: 'Close' })[1] as HTMLElement);
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(remove).not.toHaveBeenCalled();
  });

  it('deletes an empty group after the question (#1577)', async () => {
    Element.prototype.scrollIntoView = vi.fn();
    const remove = vi
      .spyOn(knowiiApiClient.communities.spaceGroups, 'delete')
      .mockResolvedValue({ ok: true, message: '', data: undefined });
    const onChanged = renderEditor();

    await userEvent.click(screen.getByRole('button', { name: 'Delete Learn' }));
    const dialog = await screen.findByRole('dialog', { name: 'Delete Learn?' });
    expect(dialog).toHaveAccessibleDescription('The group "Learn" is deleted. This cannot be undone.');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenCalledWith('community', 'learn');
    await waitFor(() => expect(onChanged).toHaveBeenCalled());
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    // The group before it, because no group follows
    await waitFor(() => expect(screen.getByLabelText('Space group Start Here')).toHaveFocus());
  });
});

describe('SpaceTreeEditor: the spaces shown locked (#1421, design 6.3)', () => {
  it('marks a space that members without access see with a lock, in words, and no other space', async () => {
    const [first, ...rest] = groups;
    const marked: SpaceGroup[] = [
      {
        ...(first as SpaceGroup),
        spaces: (first?.spaces ?? []).map((space) =>
          space.cuid === 'intros' ? { ...space, visibility: 'groups' as const, show_locked: true } : space,
        ),
      },
      ...rest,
    ];
    render(
      <AppDataProvider>
        <SpaceTreeEditor communityCuid="community" spaceHref={spaceHref} spaceGroups={marked} onChanged={vi.fn()} />
      </AppDataProvider>,
    );

    const rows = within(screen.getByRole('list', { name: 'Spaces of Start Here' })).getAllByRole('listitem');
    expect(badgeWith('Shown locked', rows[1])).toHaveClass('border-border-strong');
    expect(rows[0]).not.toHaveTextContent('Shown locked');
    expect(screen.getAllByText('Shown locked')).toHaveLength(1);
    const results = await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
    expect(results.violations).toEqual([]);
  });

  it('offers the first space, and no space group before it (#1575)', async () => {
    const create = vi.spyOn(knowiiApiClient.communities.spaces, 'create').mockResolvedValue({
      ok: true,
      message: '',
      data: { ...((groups[0] as SpaceGroup).spaces as Space[])[0], slug: 'general' } as Space,
    });
    render(
      <AppDataProvider>
        <SpaceTreeEditor communityCuid="community" spaceHref={spaceHref} spaceGroups={[]} onChanged={vi.fn()} />
      </AppDataProvider>,
    );
    expect(screen.getByText('No spaces yet')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Add a space group' })).toBeNull();

    await userEvent.click(screen.getByRole('button', { name: 'Add your first space' }));
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Add the space' }));

    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/space/general', expect.anything()));
    expect(create).toHaveBeenCalledWith('community', expect.objectContaining({ name: 'General' }));
  });

  it('says "Only you" for each space of a personal community, and nothing about a team (#1575)', () => {
    render(
      <AppDataProvider>
        <SpaceTreeEditor communityCuid="community" spaceHref={spaceHref} spaceGroups={groups} onChanged={vi.fn()} personalCommunity />
      </AppDataProvider>,
    );
    expect(screen.getAllByText(/ · Only you$/)).toHaveLength(2);
    expect(screen.queryByText(/Members only|Team posts/)).toBeNull();
  });

  it('starts with pages called "Notes" in a personal community (#1575)', async () => {
    render(
      <AppDataProvider>
        <SpaceTreeEditor communityCuid="community" spaceHref={spaceHref} spaceGroups={[]} onChanged={vi.fn()} personalCommunity />
      </AppDataProvider>,
    );
    await userEvent.click(screen.getByRole('button', { name: 'Add your first space' }));
    expect(within(await screen.findByRole('dialog')).getByLabelText('Name')).toHaveValue('Notes');
  });

  it.each(['the button', 'the dialog'])(
    'keeps the focus in the section when the first space of another person comes, from %s',
    async (from) => {
      const editor = (spaceGroups: SpaceGroup[]) => (
        <AppDataProvider>
          <SpaceTreeEditor communityCuid="community" spaceHref={spaceHref} spaceGroups={spaceGroups} onChanged={vi.fn()} />
        </AppDataProvider>
      );
      const { rerender } = render(editor([]));
      screen.getByRole('button', { name: 'Add your first space' }).focus();
      if (from === 'the dialog') {
        await userEvent.keyboard('{Enter}');
        await screen.findByRole('dialog');
      }
      rerender(editor(groups));
      if (from === 'the dialog') {
        await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Cancel' }));
      }
      await waitFor(() => expect(screen.getByRole('region', { name: 'Spaces' })).toHaveFocus());
    },
  );

  it('offers a space group once there is one (#1575)', () => {
    renderEditor();
    expect(screen.getByRole('button', { name: 'Add a space group' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Add your first space' })).toBeNull();
  });
});
