import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { DeleteContentDialogProps } from './DeleteContentDialog';
import { DeleteContentDialog } from './DeleteContentDialog';
import { WithModerationRules } from '@/test-utils/moderation-rules';

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };

// jsdom has no scrollIntoView: the first field with an error scrolls into view
beforeEach(() => {
  Element.prototype.scrollIntoView = vi.fn();
});

function renderDialog(changes: Partial<DeleteContentDialogProps> = {}) {
  const onDelete = vi.fn<DeleteContentDialogProps['onDelete']>().mockResolvedValue(undefined);
  const onClose = vi.fn();
  render(
    <DeleteContentDialog
      open
      title="Delete this post?"
      description="This cannot be undone."
      authorName="Bruno"
      busy={false}
      onClose={onClose}
      onDelete={onDelete}
      {...changes}
    />,
    { wrapper: WithModerationRules },
  );
  return { onDelete, onClose, user: userEvent.setup() };
}

const send = () => screen.getByRole('button', { name: 'Delete' });

async function choose(user: ReturnType<typeof userEvent.setup>, rule: string) {
  await user.click(screen.getByRole('button', { name: /Which rule does it break\?/ }));
  await user.click(await screen.findByRole('option', { name: rule }));
}

describe('DeleteContentDialog (#1394, reports design decision 15)', () => {
  it("one's own content: the short question, with the focus on Cancel, no rule and no note", async () => {
    const { onDelete, user } = renderDialog({ authorName: null });

    expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
    expect(screen.queryByText(/Which rule/)).not.toBeInTheDocument();
    expect(screen.queryByText(/will read/)).not.toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Cancel' })).toHaveFocus());

    await user.click(send());
    expect(onDelete).toHaveBeenCalledExactlyOnceWith(null);
  });

  it('names the button that changes nothing with other words, for an event that can be cancelled too', async () => {
    const { onClose, onDelete, user } = renderDialog({ title: 'Delete this event?', cancelLabel: 'Keep the event' });

    expect(screen.queryByRole('button', { name: 'Cancel' })).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Keep the event' }));
    expect(onClose).toHaveBeenCalled();
    expect(onDelete).not.toHaveBeenCalled();
  });

  it('puts the focus on the button that changes nothing for the content of another person too', async () => {
    renderDialog();

    await waitFor(() => expect(screen.getByRole('button', { name: 'Cancel' })).toHaveFocus());
  });

  it('breaks a long name without spaces (#1824)', () => {
    const name = 'N'.repeat(100);
    renderDialog({ authorName: name });

    expect(screen.getByText(new RegExp(`${name} will read`)).parentElement).toHaveClass('wrap-anywhere');
  });

  it('the content of another person: says that the author reads the note, and requires the rule', async () => {
    const { onDelete, user } = renderDialog();
    expect(screen.getByText('Bruno will read the rule and your note in their account. They will not read your name.')).toBeInTheDocument();

    await user.click(send());

    expect(screen.getByRole('alert')).toHaveTextContent('Choose the rule that it breaks.');
    expect(onDelete).not.toHaveBeenCalled();
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);

    await choose(user, 'Spam');
    await user.click(send());
    expect(onDelete).toHaveBeenCalledExactlyOnceWith({ ground: 'policy_spam', note: null });
  });

  it('requires the note with two rules', async () => {
    const { onDelete, user } = renderDialog();
    await choose(user, 'Illegal content');
    const note = screen.getByRole('textbox', { name: 'Note to Bruno (they see it) (required)' });

    await user.click(send());
    expect(screen.getByRole('alert')).toHaveTextContent('Name the law or the rule, and say why.');

    await user.type(note, 'Article 5');
    await user.click(send());
    expect(onDelete).toHaveBeenCalledExactlyOnceWith({ ground: 'policy_illegal', note: 'Article 5' });
  });

  it('shows the errors of the server next to their fields', async () => {
    const onDelete = vi.fn<DeleteContentDialogProps['onDelete']>().mockResolvedValue({ note: 'The note is not good.' });
    const { user } = renderDialog({ onDelete });
    await choose(user, 'Spam');
    await user.click(send());
    expect(await screen.findByText('The note is not good.')).toBeInTheDocument();
  });

  it('gives the focus to the first field with an error, in the middle of the screen, away from the buttons', async () => {
    const { user } = renderDialog();
    await user.click(send());
    const rule = screen.getByRole('button', { name: /Which rule does it break\?/ });
    expect(rule).toHaveFocus();

    await choose(user, 'Illegal content');
    await user.click(send());

    const note = screen.getByRole('textbox');
    expect(note).toHaveFocus();
    expect(vi.mocked(Element.prototype.scrollIntoView).mock.contexts.at(-1)).toBe(note);
    expect(Element.prototype.scrollIntoView).toHaveBeenLastCalledWith({ block: 'center' });
  });

  it('is empty again when it opens for the content of another person', async () => {
    const dialog = (open: boolean, authorName: string) => (
      <DeleteContentDialog
        open={open}
        title="Delete this post?"
        description="This cannot be undone."
        authorName={authorName}
        busy={false}
        onClose={vi.fn()}
        onDelete={vi.fn()}
      />
    );
    const user = userEvent.setup();
    const { rerender } = render(dialog(true, 'Bruno'), { wrapper: WithModerationRules });
    await choose(user, 'Illegal content');
    await user.type(screen.getByRole('textbox'), 'About Bruno');

    rerender(dialog(false, 'Bruno'));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    rerender(dialog(true, 'Cleo'));

    expect(await screen.findByRole('textbox', { name: 'Note to Cleo (they see it)' })).toHaveValue('');
    expect(screen.getByRole('button', { name: /Which rule does it break\?/ })).not.toHaveTextContent('Illegal content');
  });

  it('asks before it closes with a typed note', async () => {
    const { onClose, user } = renderDialog();
    await user.type(screen.getByRole('textbox'), 'Only links');
    await user.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(await screen.findByText('Discard your text?')).toBeInTheDocument();
    expect(onClose).not.toHaveBeenCalled();
  });
});
