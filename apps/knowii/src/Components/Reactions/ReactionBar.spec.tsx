import { createRef } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { AppDataProvider, knowiiApiClient, REFUSAL_WORDS } from '@knowii/common';
import { Dialog, Toaster } from '@/Components/ui';
import type { ReactionBarHandle } from './ReactionBar';
import { ReactionBar } from './ReactionBar';
import type { EmojiData } from '@/Components/Emoji/EmojiPicker';
import answers from '../../../../../tests/Fixtures/reaction-answers.json';

const target = { communityCuid: 'c', spaceCuid: 's', postCuid: 'p' };

const emojiData: EmojiData = {
  groups: [
    {
      key: 'smileys',
      name: 'Smileys and emotion',
      emoji: [
        ['😀', 'grinning face', 'happy smile'],
        ['🦄', 'unicorn', 'fantasy horse'],
      ],
    },
    { key: 'people', name: 'People and body', emoji: [['👋', 'waving hand', 'hello wave', ['👋🏻', '👋🏼', '👋🏽', '👋🏾', '👋🏿']]] },
  ],
};
const loadEmojiData = () => Promise.resolve(emojiData);

function renderBar(initial = [{ emoji: '👍', count: 2, reacted: true }], canReact = true) {
  const bar = createRef<ReactionBarHandle>();
  render(
    <AppDataProvider>
      <button type="button">Before</button>
      <ReactionBar
        ref={bar}
        target={target}
        initialReactions={initial}
        canReact={canReact}
        itemLabel="this post"
        loadEmojiData={loadEmojiData}
      />
    </AppDataProvider>,
  );
  return bar;
}

describe('ReactionBar', () => {
  beforeEach(() => {
    window.localStorage.clear();
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(knowiiApiClient.users, 'frequentEmoji').mockResolvedValue({ ok: true, message: '', data: ['🦄'] });
  });
  afterEach(() => vi.restoreAllMocks());

  it('shows the reactions as toggle buttons with their state and count', () => {
    renderBar([
      { emoji: '👍', count: 2, reacted: true },
      { emoji: '😄', count: 1, reacted: false },
      { emoji: '', count: 9, reacted: false },
    ]);
    const group = screen.getByRole('group', { name: 'Reactions to this post' });
    const mine = within(group).getByRole('button', { name: '👍: 2 reactions, including yours' });
    const other = within(group).getByRole('button', { name: '😄: 1 reaction' });
    expect(mine).toHaveAttribute('aria-pressed', 'true');
    expect(other).toHaveAttribute('aria-pressed', 'false');
    // Forced colors take the fill and the color of the line away: the line of your own is then thicker (#1602)
    expect(mine).toHaveClass('border-secondary-text', 'forced-colors:border-2');
    expect(other).not.toHaveClass('forced-colors:border-2');
    // The button that adds one comes first, so that the picker has its room
    expect(within(group).getAllByRole('button')[0]).toHaveAccessibleName('Add a reaction to this post');
  });

  it('keeps "Reply" for a person who cannot react, also without a reaction (#1584)', () => {
    render(
      <AppDataProvider>
        <ReactionBar target={target} initialReactions={[]} canReact={false} itemLabel="this post">
          <button type="button">Reply</button>
        </ReactionBar>
      </AppDataProvider>,
    );

    expect(screen.getByRole('button', { name: 'Reply' })).toBeInTheDocument();
    expect(screen.queryByRole('group')).toBeNull();
  });

  it('tells its page the summary of the server after a change, and nothing when the server refuses (#1849)', async () => {
    const after = [{ emoji: '👍', count: 1, reacted: false }];
    const toggle = vi.spyOn(knowiiApiClient.communities.reactions, 'toggle').mockResolvedValue({ ok: true, message: '', data: after });
    const onChanged = vi.fn();
    render(
      <AppDataProvider>
        <ReactionBar
          target={target}
          initialReactions={[{ emoji: '👍', count: 2, reacted: true }]}
          canReact
          onChanged={onChanged}
          itemLabel="this post"
        />
      </AppDataProvider>,
    );

    await userEvent.click(screen.getByRole('button', { name: /^👍/ }));
    expect(onChanged).toHaveBeenCalledExactlyOnceWith(after);

    toggle.mockResolvedValue({ ok: false, status: 500, message: 'No', errors: {} });
    await userEvent.click(screen.getByRole('button', { name: /^👍/ }));
    expect(onChanged).toHaveBeenCalledOnce();
  });

  describe('the quick reactions for a mouse (#1584)', () => {
    const quick = () => document.querySelector('[data-slot="quick-reactions"]') as HTMLElement;
    const names = () => Array.from(quick().querySelectorAll('button')).map((button) => button.title);

    it('are the ones that nobody used yet, and add one with a click, with the focus where it was', async () => {
      const toggle = vi.spyOn(knowiiApiClient.communities.reactions, 'toggle').mockResolvedValue({
        ok: true,
        message: '',
        data: [
          { emoji: '👍', count: 2, reacted: true },
          { emoji: '🎉', count: 1, reacted: true },
        ],
      });
      renderBar();
      expect(names()).toEqual(['Love', 'Insightful', 'Funny', 'Celebrate']);
      screen.getByRole('button', { name: 'Before' }).focus();

      await userEvent.click(within(quick()).getByTitle('Celebrate'));

      expect(toggle).toHaveBeenCalledWith(target, '🎉');
      expect(await screen.findByRole('button', { name: '🎉: 1 reaction, including yours' })).toBeInTheDocument();
      expect(names()).toEqual(['Love', 'Insightful', 'Funny']);
      expect(screen.getByRole('button', { name: 'Before' })).toHaveFocus();
    });

    // jsdom has no layout and no pointer: the classes are what a test can see
    it('show for a mouse only while it is on the item, and never take a row of their own', () => {
      renderBar();
      expect(quick()).toHaveClass('hidden', 'pointer-fine:md:flex', 'opacity-0', 'group-hover/item:opacity-100');
      expect(quick()).toHaveClass('min-w-0', 'flex-1', 'h-7', 'overflow-hidden');
    });

    it('are not for the keyboard and not for a screen reader, which find them first in the picker', async () => {
      renderBar();
      expect(quick()).toHaveAttribute('aria-hidden', 'true');
      expect(screen.queryByRole('button', { name: 'Love' })).toBeNull();
      screen.getByRole('button', { name: /^👍/ }).focus();
      await userEvent.tab();
      expect(quick()).not.toContainElement(document.activeElement as HTMLElement);

      await userEvent.click(screen.getByRole('button', { name: 'Add a reaction to this post' }));
      expect(quick()).toBeNull();
    });

    it('are not for a person who cannot react', () => {
      renderBar(undefined, false);
      expect(quick()).toBeNull();
    });
  });

  it('removes the reaction of the member at once, then keeps the server summary', async () => {
    const toggle = vi
      .spyOn(knowiiApiClient.communities.reactions, 'toggle')
      .mockResolvedValue({ ok: true, message: '', data: [{ emoji: '👍', count: 1, reacted: false }] });
    renderBar();

    screen.getByRole('button', { name: /^👍/ }).focus();
    await userEvent.keyboard('{Enter}');

    expect(toggle).toHaveBeenCalledWith(target, '👍');
    expect(await screen.findByRole('button', { name: '👍: 1 reaction' })).toHaveAttribute('aria-pressed', 'false');
  });

  it('goes back when the server refuses', async () => {
    vi.spyOn(knowiiApiClient.communities.reactions, 'toggle').mockResolvedValue({ ok: false, status: 403, message: 'No', errors: {} });
    renderBar();

    await userEvent.click(screen.getByRole('button', { name: /^👍/ }));

    expect(await screen.findByRole('button', { name: '👍: 2 reactions, including yours' })).toBeInTheDocument();
  });

  it('says that the server cannot be reached when there is no answer', async () => {
    vi.spyOn(knowiiApiClient.communities.reactions, 'toggle').mockResolvedValue({
      ok: false,
      status: 0,
      message: REFUSAL_WORDS.noAnswer,
      errors: {},
    });
    render(
      <AppDataProvider>
        <ReactionBar target={target} initialReactions={[{ emoji: '👍', count: 2, reacted: true }]} canReact itemLabel="this post" />
        <Toaster />
      </AppDataProvider>,
    );

    await userEvent.click(screen.getByRole('button', { name: /^👍/ }));

    expect(await screen.findByText('Could not reach the server. Check your connection, then try again.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '👍: 2 reactions, including yours' })).toBeInTheDocument();
  });

  it('adds any emoji with the keyboard: search, arrows, Enter; the focus goes back to the button (#1204)', async () => {
    const toggle = vi
      .spyOn(knowiiApiClient.communities.reactions, 'toggle')
      .mockResolvedValue({ ok: true, message: '', data: [{ emoji: '🦄', count: 1, reacted: true }] });
    renderBar([]);

    const trigger = screen.getByRole('button', { name: 'Add a reaction to this post' });
    trigger.focus();
    await userEvent.keyboard('{Enter}');

    const picker = await screen.findByRole('dialog', { name: 'Choose a reaction' });
    const search = within(picker).getByRole('combobox', { name: 'Search an emoji' });
    expect(search).toHaveFocus();
    expect(trigger).toHaveAttribute('aria-expanded', 'true');

    await userEvent.keyboard('horse');
    expect(await within(picker).findByRole('option', { name: 'unicorn' })).toHaveAttribute('aria-selected', 'true');
    await userEvent.keyboard('{Enter}');

    expect(toggle).toHaveBeenCalledWith(target, '🦄');
    expect(await screen.findByRole('button', { name: '🦄: 1 reaction, including yours' })).toBeInTheDocument();
    expect(screen.queryByRole('dialog', { name: 'Choose a reaction' })).not.toBeInTheDocument();
    expect(trigger).toHaveFocus();
  });

  it('shows the quick reactions and the frequently used emoji first, and moves in the grid with the arrows (#1204)', async () => {
    const toggle = vi.spyOn(knowiiApiClient.communities.reactions, 'toggle').mockResolvedValue({ ok: true, message: '', data: [] });
    renderBar([]);

    await userEvent.click(screen.getByRole('button', { name: 'Add a reaction to this post' }));
    const picker = await screen.findByRole('dialog', { name: 'Choose a reaction' });

    expect(within(picker).getByRole('group', { name: 'Quick reactions' })).toBeInTheDocument();
    expect(
      within(within(picker).getByRole('group', { name: 'Frequently used' })).getByRole('option', { name: 'unicorn' }),
    ).toBeInTheDocument();
    expect(within(picker).getByRole('option', { name: 'Like' })).toHaveAttribute('aria-selected', 'true');

    // Right: Love; Down: 8 options later (the 5 quick reactions, the frequent unicorn, then the group)
    await userEvent.keyboard('{ArrowRight}');
    expect(within(picker).getByRole('option', { name: 'Love' })).toHaveAttribute('aria-selected', 'true');
    await userEvent.keyboard('{ArrowDown}{Enter}');

    expect(toggle).toHaveBeenCalledWith(target, '👋');
  });

  it('applies the chosen skin tone and remembers it (#1204)', async () => {
    const toggle = vi.spyOn(knowiiApiClient.communities.reactions, 'toggle').mockResolvedValue({ ok: true, message: '', data: [] });
    renderBar([]);

    await userEvent.click(screen.getByRole('button', { name: 'Add a reaction to this post' }));
    const picker = await screen.findByRole('dialog', { name: 'Choose a reaction' });
    await userEvent.click(within(picker).getByRole('radio', { name: 'Medium skin tone' }));
    expect(window.localStorage.getItem('knowii:emoji-skin-tone')).toBe('3');

    await userEvent.type(within(picker).getByRole('combobox', { name: 'Search an emoji' }), 'wave{Enter}');

    expect(toggle).toHaveBeenCalledWith(target, '👋🏽');
  });

  it('closes the picker with Escape and gives the focus back (#1204)', async () => {
    renderBar([]);
    const trigger = screen.getByRole('button', { name: 'Add a reaction to this post' });

    await userEvent.click(trigger);
    await screen.findByRole('dialog', { name: 'Choose a reaction' });
    await userEvent.keyboard('{Escape}');

    expect(screen.queryByRole('dialog', { name: 'Choose a reaction' })).not.toBeInTheDocument();
    expect(trigger).toHaveFocus();
  });

  it('closes the picker when Tab leaves it, and keeps the focus on the next control (#1567)', async () => {
    renderBar();
    const trigger = screen.getByRole('button', { name: 'Add a reaction to this post' });

    await userEvent.click(trigger);
    const picker = await screen.findByRole('dialog', { name: 'Choose a reaction' });
    // The search field, then the chosen skin tone, then the next control of the bar
    await userEvent.tab();
    expect(within(picker).getByRole('radio', { name: 'Default skin tone' })).toHaveFocus();
    await userEvent.tab();

    expect(screen.queryByRole('dialog', { name: 'Choose a reaction' })).not.toBeInTheDocument();
    expect(trigger).toHaveAttribute('aria-expanded', 'false');
    expect(screen.getByRole('button', { name: /^👍/ })).toHaveFocus();
  });

  it('stays open when Shift+Tab goes to its button, and closes when the focus goes on before it (#1567)', async () => {
    renderBar();
    const trigger = screen.getByRole('button', { name: 'Add a reaction to this post' });

    await userEvent.click(trigger);
    await screen.findByRole('dialog', { name: 'Choose a reaction' });
    await userEvent.tab({ shift: true });

    expect(trigger).toHaveFocus();
    expect(trigger).toHaveAttribute('aria-expanded', 'true');
    expect(screen.getByRole('dialog', { name: 'Choose a reaction' })).toBeInTheDocument();

    await userEvent.tab({ shift: true });

    expect(screen.queryByRole('dialog', { name: 'Choose a reaction' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Before' })).toHaveFocus();
  });

  it('closes with Enter or a click on its button, without opening again (#1567)', async () => {
    renderBar();
    const trigger = screen.getByRole('button', { name: 'Add a reaction to this post' });

    await userEvent.click(trigger);
    await screen.findByRole('dialog', { name: 'Choose a reaction' });
    await userEvent.tab({ shift: true });
    await userEvent.keyboard('{Enter}');
    expect(screen.queryByRole('dialog', { name: 'Choose a reaction' })).not.toBeInTheDocument();
    expect(trigger).toHaveFocus();

    await userEvent.click(trigger);
    await screen.findByRole('dialog', { name: 'Choose a reaction' });
    await userEvent.click(trigger);
    expect(screen.queryByRole('dialog', { name: 'Choose a reaction' })).not.toBeInTheDocument();
    expect(trigger).toHaveAttribute('aria-expanded', 'false');
  });

  it('closes with Escape on an emoji or a group button, and gives the focus back (#1567)', async () => {
    renderBar([]);
    const trigger = screen.getByRole('button', { name: 'Add a reaction to this post' });

    await userEvent.click(trigger);
    let picker = await screen.findByRole('dialog', { name: 'Choose a reaction' });
    within(picker).getByRole('option', { name: 'Like' }).focus();
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByRole('dialog', { name: 'Choose a reaction' })).not.toBeInTheDocument();
    expect(trigger).toHaveFocus();

    await userEvent.click(trigger);
    picker = await screen.findByRole('dialog', { name: 'Choose a reaction' });
    (await within(picker).findByRole('button', { name: 'Smileys and emotion' })).focus();
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByRole('dialog', { name: 'Choose a reaction' })).not.toBeInTheDocument();
    expect(trigger).toHaveFocus();
  });

  it('closes only the picker on Escape in a dialog (#1567)', async () => {
    const onDialogClose = vi.fn();
    const onDocumentKeyDown = vi.fn();
    render(
      <AppDataProvider>
        <Dialog open onClose={onDialogClose} title="The post">
          <ReactionBar target={target} initialReactions={[]} canReact itemLabel="this post" loadEmojiData={loadEmojiData} />
        </Dialog>
      </AppDataProvider>,
    );
    const dialog = await screen.findByRole('dialog', { name: 'The post' });
    const trigger = within(dialog).getByRole('button', { name: 'Add a reaction to this post' });

    await userEvent.click(trigger);
    const picker = await within(dialog).findByRole('dialog', { name: 'Choose a reaction' });
    within(picker).getByRole('option', { name: 'Like' }).focus();
    document.addEventListener('keydown', onDocumentKeyDown);
    await userEvent.keyboard('{Escape}');
    document.removeEventListener('keydown', onDocumentKeyDown);

    expect(within(dialog).queryByRole('dialog', { name: 'Choose a reaction' })).not.toBeInTheDocument();
    expect(onDocumentKeyDown).not.toHaveBeenCalled();
    expect(onDialogClose).not.toHaveBeenCalled();
    expect(trigger).toHaveFocus();
  });

  it('stays open with its search text when the window loses the focus (#1567)', async () => {
    renderBar([]);

    await userEvent.click(screen.getByRole('button', { name: 'Add a reaction to this post' }));
    const picker = await screen.findByRole('dialog', { name: 'Choose a reaction' });
    const search = within(picker).getByRole('combobox', { name: 'Search an emoji' });
    await userEvent.keyboard('horse');
    // A switch to another application: the focus goes nowhere in the page (no new target)
    fireEvent.focusOut(search, { relatedTarget: null });
    fireEvent.blur(window);

    expect(screen.getByRole('dialog', { name: 'Choose a reaction' })).toBeInTheDocument();
    expect(search).toHaveValue('horse');
  });

  it('refuses a 21st different emoji without calling the server (#1204)', async () => {
    const toggle = vi.spyOn(knowiiApiClient.communities.reactions, 'toggle');
    const twenty = ['😀', '😃', '😄', '😁', '😆', '😅', '🤣', '😂', '🙂', '🙃', '🫠', '😉', '😊', '😇', '🥰', '😍', '🤩', '😘', '😗', '😚'];
    renderBar(twenty.map((emoji) => ({ emoji, count: 1, reacted: false })));

    await userEvent.click(screen.getByRole('button', { name: 'Add a reaction to this post' }));
    await userEvent.type(await screen.findByRole('combobox', { name: 'Search an emoji' }), 'unicorn{Enter}');

    expect(toggle).not.toHaveBeenCalled();
  });

  it('lists who reacted when the menu of the item asks for it (#1584)', async () => {
    vi.spyOn(knowiiApiClient.communities.reactions, 'whoReacted').mockResolvedValue({
      ok: true,
      message: '',
      data: [
        {
          emoji: '👍',
          members: [
            { cuid: 'a', name: 'Ada', username: 'ada' },
            { cuid: 'b', name: 'Bob', username: 'bob' },
          ],
        },
      ],
    });
    const bar = renderBar();
    // The row has no button for it: it stays short
    expect(screen.queryByRole('button', { name: /who reacted/ })).toBeNull();

    act(() => bar.current?.showWhoReacted());

    const dialog = await screen.findByRole('dialog', { name: 'Reactions' });
    expect(within(dialog).getByText('Ada, Bob')).toHaveClass('wrap-anywhere');
  });

  // WARNING: aligned with ReactionTest.php, which compares these answers with the ones of the server
  describe('with the answers of the server', () => {
    const serverSays = (name: keyof typeof answers) => {
      const call = vi.fn().mockResolvedValue(new Response(JSON.stringify(answers[name])));
      vi.stubGlobal('fetch', call);
      return call;
    };
    afterEach(() => vi.unstubAllGlobals());

    it('takes the last reaction back, without a message', async () => {
      const call = serverSays('the last reaction is taken back');
      const onChanged = vi.fn();
      render(
        <AppDataProvider>
          <ReactionBar
            target={target}
            initialReactions={[{ emoji: '👍', count: 1, reacted: true }]}
            canReact
            onChanged={onChanged}
            itemLabel="this post"
          />
          <Toaster />
        </AppDataProvider>,
      );

      await userEvent.click(screen.getByRole('button', { name: /^👍/ }));

      await waitFor(() => expect(onChanged).toHaveBeenCalledExactlyOnceWith([]));
      expect(call).toHaveBeenCalledOnce();
      expect(screen.queryByRole('button', { name: /^👍/ })).toBeNull();
      expect(screen.queryByText('Failed to save the reaction.')).toBeNull();
    });

    it('lists who reacted', async () => {
      serverSays('who reacted');
      const bar = renderBar();
      act(() => bar.current?.showWhoReacted());
      expect(await within(await screen.findByRole('dialog', { name: 'Reactions' })).findByText('Ada')).toBeInTheDocument();
    });
  });

  it('shows nothing to people who cannot react when there is no reaction', () => {
    renderBar([], false);
    expect(screen.queryByRole('group')).not.toBeInTheDocument();
  });
});

describe('ReactionBar live updates (#1180)', () => {
  it('shows the new summary when the item is loaded again', () => {
    const { rerender } = render(
      <AppDataProvider>
        <ReactionBar target={target} initialReactions={[{ emoji: '👍', count: 2, reacted: true }]} canReact itemLabel="this post" />
      </AppDataProvider>,
    );
    expect(screen.getByText('2')).toBeInTheDocument();

    rerender(
      <AppDataProvider>
        <ReactionBar target={target} initialReactions={[{ emoji: '👍', count: 5, reacted: true }]} canReact itemLabel="this post" />
      </AppDataProvider>,
    );

    expect(screen.getByText('5')).toBeInTheDocument();
  });
});
