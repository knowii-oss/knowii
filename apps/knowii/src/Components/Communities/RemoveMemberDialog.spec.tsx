import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { RemoveMemberDialogProps } from './RemoveMemberDialog';
import { RemoveMemberDialog } from './RemoveMemberDialog';
import { WithModerationRules } from '@/test-utils/moderation-rules';

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };

// jsdom has no scrollIntoView: the first field with an error scrolls into view
beforeEach(() => {
  Element.prototype.scrollIntoView = vi.fn();
});

function renderDialog(changes: Partial<RemoveMemberDialogProps> = {}) {
  const onRemove = vi.fn<RemoveMemberDialogProps['onRemove']>().mockResolvedValue(undefined);
  const onClose = vi.fn();
  render(<RemoveMemberDialog open name="Bruno" mayRemoveForContent busy={false} onClose={onClose} onRemove={onRemove} {...changes} />, {
    wrapper: WithModerationRules,
  });
  return { onRemove, onClose, user: userEvent.setup() };
}

const because = () => screen.getByRole('radio', { name: 'Because of what they wrote or their profile' });
const another = () => screen.getByRole('radio', { name: 'For another reason' });
const remove = () => screen.getByRole('button', { name: 'Remove' });

async function chooseSpam(user: ReturnType<typeof userEvent.setup>) {
  await user.click(screen.getByRole('button', { name: /Which rule does it break\?/ }));
  await user.click(await screen.findByRole('option', { name: 'Spam' }));
}

describe('RemoveMemberDialog (#1394, reports design decision 15)', () => {
  it('chooses nothing in advance, and asks why before it sends', async () => {
    const { onRemove, user } = renderDialog();
    expect(because()).not.toBeChecked();
    expect(another()).not.toBeChecked();

    await user.click(remove());

    expect(screen.getByRole('alert')).toHaveTextContent('Choose why you remove them.');
    expect(onRemove).not.toHaveBeenCalled();
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('breaks a long name without spaces in the title and in the text (#1824)', async () => {
    const name = 'N'.repeat(100);
    const { user } = renderDialog({ name });
    await user.click(because());

    expect(screen.getByRole('heading', { name: `Remove ${name}?` })).toHaveClass('wrap-anywhere');
    expect(screen.getByText(new RegExp(`${name} will read`)).closest('form')).toHaveClass('wrap-anywhere');
  });

  it('for another reason: no rule, no note', async () => {
    const { onRemove, user } = renderDialog();
    await user.click(another());
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument();

    await user.click(remove());

    expect(onRemove).toHaveBeenCalledExactlyOnceWith(null);
  });

  it('because of what they wrote: says before the send that the member reads the note, and requires both fields', async () => {
    const { onRemove, user } = renderDialog();
    await user.click(because());

    expect(screen.getByText('Bruno will read the rule and your note in their account. They will not read your name.')).toBeInTheDocument();
    const note = screen.getByRole('textbox', { name: 'Note to Bruno (they see it) (required)' });
    await user.click(remove());
    expect(screen.getByText('Choose the rule that they broke.')).toBeInTheDocument();
    expect(note).toHaveAccessibleDescription(/Say what they wrote, or what in their profile breaks the rule\./);
    expect(onRemove).not.toHaveBeenCalled();
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);

    await chooseSpam(user);
    await user.click(remove());
    expect(onRemove).not.toHaveBeenCalled();

    await user.type(note, 'Only links');
    await user.click(remove());
    expect(onRemove).toHaveBeenCalledExactlyOnceWith({ ground: 'policy_spam', note: 'Only links' });
  });

  it('shows the errors of the server next to their fields', async () => {
    const onRemove = vi.fn<RemoveMemberDialogProps['onRemove']>().mockResolvedValue({ note: 'The note is not good.' });
    const { user } = renderDialog({ onRemove });
    await user.click(because());
    await chooseSpam(user);
    await user.type(screen.getByRole('textbox'), 'Only links');

    await user.click(remove());

    expect(await screen.findByText('The note is not good.')).toBeInTheDocument();
  });

  it('gives the focus to the first field with an error, in the middle of the screen, away from the buttons', async () => {
    const { user } = renderDialog();
    await user.click(remove());
    expect(because()).toHaveFocus();

    await user.click(because());
    await chooseSpam(user);
    await user.click(remove());

    const note = screen.getByRole('textbox');
    expect(note).toHaveFocus();
    expect(vi.mocked(Element.prototype.scrollIntoView).mock.contexts.at(-1)).toBe(note);
    expect(Element.prototype.scrollIntoView).toHaveBeenLastCalledWith({ block: 'center' });
  });

  it('shows the other reason only, chosen, when the server says that the person may not use the first one', async () => {
    const { onRemove, user } = renderDialog({ mayRemoveForContent: false });
    expect(screen.getAllByRole('radio')).toEqual([another()]);
    expect(another()).toBeChecked();
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);

    await user.click(remove());

    expect(onRemove).toHaveBeenCalledExactlyOnceWith(null);
  });

  it('is empty again when it opens for another member', async () => {
    const dialog = (open: boolean, name: string) => (
      <RemoveMemberDialog open={open} name={name} mayRemoveForContent busy={false} onClose={vi.fn()} onRemove={vi.fn()} />
    );
    const user = userEvent.setup();
    const { rerender } = render(dialog(true, 'Bruno'), { wrapper: WithModerationRules });
    await user.click(because());
    await chooseSpam(user);
    await user.type(screen.getByRole('textbox'), 'About Bruno');

    rerender(dialog(false, 'Bruno'));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    rerender(dialog(true, 'Cleo'));

    expect(await screen.findByRole('dialog', { name: 'Remove Cleo?' })).toBeInTheDocument();
    expect(because()).not.toBeChecked();
    await user.click(because());
    expect(screen.getByRole('textbox')).toHaveValue('');
    expect(screen.getByRole('button', { name: /Which rule does it break\?/ })).not.toHaveTextContent('Spam');
  });

  it('asks before it closes with a typed note', async () => {
    const { onClose, user } = renderDialog();
    await user.click(because());
    await user.type(screen.getByRole('textbox'), 'Only links');

    await user.click(screen.getByRole('button', { name: 'Cancel' }));

    expect(await screen.findByText('Discard your text?')).toBeInTheDocument();
    expect(onClose).not.toHaveBeenCalled();
  });

  it('sends once while it is busy', async () => {
    const { onRemove } = renderDialog({ busy: true });
    await waitFor(() => expect(screen.getByRole('button', { name: /Remove/ })).toHaveAttribute('aria-busy', 'true'));
    expect(onRemove).not.toHaveBeenCalled();
  });
});
