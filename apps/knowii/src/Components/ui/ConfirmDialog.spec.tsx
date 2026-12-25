import { useState } from 'react';
import { describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { Button } from './Button';
import type { ConfirmDialogProps } from './ConfirmDialog';
import { ACTION_FAILED, ConfirmDialog } from './ConfirmDialog';

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };

/**
 * A list with one object to delete. The object is null once the question closes, as in the lists of the application
 */
function Harness({ onConfirm, ...props }: Partial<ConfirmDialogProps>) {
  const [target, setTarget] = useState<string | null>(null);
  return (
    <>
      <Button onClick={() => setTarget('Garden')}>Open</Button>
      <ConfirmDialog
        open={target !== null}
        onClose={() => setTarget(null)}
        title={`Delete ${target ?? ''}?`}
        description="Its content is deleted."
        cannotBeUndone
        confirmLabel="Delete the garden"
        onConfirm={
          onConfirm &&
          (async () => {
            const error = await onConfirm();
            if (error === undefined) {
              setTarget(null);
            }
            return error;
          })
        }
        {...props}
      />
    </>
  );
}

async function open(props: Partial<ConfirmDialogProps> = {}) {
  render(<Harness {...props} />);
  await userEvent.click(screen.getByRole('button', { name: 'Open' }));
  return screen.findByRole('dialog', { name: 'Delete Garden?' });
}

describe('ConfirmDialog (#1577)', () => {
  it('names the object, says what goes, names the action, and puts the focus on Cancel', async () => {
    const dialog = await open({ onConfirm: vi.fn() });

    expect(dialog).toHaveAccessibleDescription('Its content is deleted. This cannot be undone.');
    expect(within(dialog).getByRole('button', { name: 'Delete the garden' })).toBeEnabled();
    await waitFor(() => expect(within(dialog).getByRole('button', { name: 'Cancel' })).toHaveFocus());
    expect(dialog.querySelector('[data-slot="dialog-body"]')).toBeNull();
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('says that nothing undoes the action only when it is so', async () => {
    const dialog = await open({ onConfirm: vi.fn(), cannotBeUndone: false });
    expect(dialog).toHaveAccessibleDescription('Its content is deleted.');
  });

  it('gives the focus back to the control that opened it, and keeps its words while it closes', async () => {
    const onConfirm = vi.fn();
    const dialog = await open({ onConfirm });
    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));

    expect(screen.queryByText('Delete ?')).not.toBeInTheDocument();
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() => expect(screen.getByRole('button', { name: 'Open' })).toHaveFocus());
    expect(onConfirm).not.toHaveBeenCalled();
  });

  it('is busy until the action ends: one call, no close, and the focus stays on the button', async () => {
    let finish: () => void = () => undefined;
    const onConfirm = vi.fn(() => new Promise<void>((resolve) => (finish = resolve)));
    const dialog = await open({ onConfirm });
    const confirm = within(dialog).getByRole('button', { name: 'Delete the garden' });

    await userEvent.click(confirm);
    expect(confirm).toHaveAttribute('aria-busy', 'true');
    expect(confirm).toHaveFocus();
    await userEvent.click(confirm);
    await userEvent.keyboard('{Escape}');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Close' }));
    expect(onConfirm).toHaveBeenCalledOnce();
    expect(screen.getByRole('dialog', { name: 'Delete Garden?' })).toBeInTheDocument();

    await act(async () => finish());
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  });

  it('keeps the focus on the button when Escape comes while the action runs, also after a refusal', async () => {
    let finish: (error: string) => void = () => undefined;
    const onConfirm = vi.fn(() => new Promise<string>((resolve) => (finish = resolve)));
    const dialog = await open({ onConfirm });
    const confirm = within(dialog).getByRole('button', { name: 'Delete the garden' });
    await userEvent.click(confirm);

    await userEvent.keyboard('{Escape}');
    expect(dialog).toBeInTheDocument();
    expect(confirm).toHaveFocus();
    await userEvent.keyboard('{Escape}');
    expect(confirm).toHaveFocus();

    await act(async () => finish('Not allowed'));
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Not allowed');
    expect(confirm).toHaveFocus();
    // The action is over: Escape closes, and the focus goes back to the control that opened the question
    await userEvent.keyboard('{Escape}');
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() => expect(screen.getByRole('button', { name: 'Open' })).toHaveFocus());
  });

  it('runs the action once when Enter comes twice in the field, and "Cancel" is off meanwhile', async () => {
    let finish: () => void = () => undefined;
    const onConfirm = vi.fn(() => new Promise<void>((resolve) => (finish = resolve)));
    const dialog = await open({ onConfirm, hasRequiredField: true, children: <input aria-label="Name" autoFocus /> });

    await userEvent.type(within(dialog).getByRole('textbox', { name: 'Name' }), 'Garden{Enter}');
    expect(within(dialog).getByRole('button', { name: 'Cancel' })).toBeDisabled();
    await userEvent.type(within(dialog).getByRole('textbox', { name: 'Name' }), '{Enter}');
    expect(onConfirm).toHaveBeenCalledOnce();

    await act(async () => finish());
  });

  it('runs nothing on a second press while it fades out', async () => {
    const onConfirm = vi.fn();
    const question = (isOpen: boolean) => (
      <ConfirmDialog open={isOpen} onClose={vi.fn()} title="Remove it?" confirmLabel="Remove" onConfirm={onConfirm} />
    );
    const { rerender } = render(question(true));
    const button = await screen.findByRole('button', { name: 'Remove' });

    rerender(question(false));
    expect(button).toBeInTheDocument();
    fireEvent.click(button);
    expect(onConfirm).not.toHaveBeenCalled();
  });

  it('forgets the old error when the person confirms again', async () => {
    const onConfirm = vi.fn<() => Promise<string>>().mockResolvedValueOnce('Not allowed');
    onConfirm.mockReturnValueOnce(new Promise<string>(() => undefined));
    const dialog = await open({ onConfirm });
    const button = within(dialog).getByRole('button', { name: 'Delete the garden' });

    await userEvent.click(button);
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Not allowed');
    await userEvent.click(button);
    expect(button).toHaveAttribute('aria-busy', 'true');
    expect(within(dialog).queryByRole('alert')).not.toBeInTheDocument();
  });

  it('shows a general error when the action ends with an exception, and can run again', async () => {
    const log = vi.spyOn(console, 'error').mockImplementation(() => undefined);
    const dialog = await open({ onConfirm: () => Promise.reject(new Error('broken')) });
    const button = within(dialog).getByRole('button', { name: 'Delete the garden' });

    await userEvent.click(button);
    expect(await within(dialog).findByRole('alert')).toHaveTextContent(ACTION_FAILED);
    expect(button).not.toHaveAttribute('aria-busy', 'true');
    expect(log).toHaveBeenCalledOnce();
    log.mockRestore();
  });

  it('shows the error in the dialog, stays open, and forgets the error once it closes', async () => {
    const dialog = await open({ onConfirm: () => Promise.resolve('Not allowed') });
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete the garden' }));

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Not allowed');
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);

    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await userEvent.click(screen.getByRole('button', { name: 'Open' }));
    expect(within(await screen.findByRole('dialog')).queryByRole('alert')).not.toBeInTheDocument();
  });

  it('gives the first focus to a field that the person must fill, and Enter in it confirms', async () => {
    const onConfirm = vi.fn();
    const dialog = await open({ onConfirm, hasRequiredField: true, children: <input aria-label="Name" autoFocus /> });
    const field = within(dialog).getByRole('textbox', { name: 'Name' });
    await waitFor(() => expect(field).toHaveFocus());

    await userEvent.type(field, 'Garden{Enter}');
    expect(onConfirm).toHaveBeenCalledOnce();
  });

  it('does not confirm with Enter while the confirm button is off', async () => {
    const onConfirm = vi.fn();
    const dialog = await open({
      onConfirm,
      hasRequiredField: true,
      confirmDisabled: true,
      children: <input aria-label="Name" autoFocus />,
    });
    await userEvent.type(within(dialog).getByRole('textbox', { name: 'Name' }), 'Gar{Enter}');
    expect(onConfirm).not.toHaveBeenCalled();
  });

  it('does not send the form of the page that holds it', async () => {
    const onSubmit = vi.fn();
    const onConfirm = vi.fn();
    render(
      <form onSubmit={onSubmit}>
        <ConfirmDialog open onClose={vi.fn()} title="Remove it?" confirmLabel="Remove" onConfirm={onConfirm}>
          <input aria-label="Why" />
        </ConfirmDialog>
      </form>,
    );
    await userEvent.click(await screen.findByRole('button', { name: 'Remove' }));
    expect(onConfirm).toHaveBeenCalledOnce();
    expect(onSubmit).not.toHaveBeenCalled();
  });

  it('only closes when the action is not possible', async () => {
    const dialog = await open({ description: 'Move its spaces first.', cannotBeUndone: false });
    expect(dialog).toHaveAccessibleDescription('Move its spaces first.');
    expect(within(dialog).queryByRole('button', { name: 'Cancel' })).not.toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: 'Delete the garden' })).not.toBeInTheDocument();
    // The cross of the header, and the button
    expect(within(dialog).getAllByRole('button', { name: 'Close' })).toHaveLength(2);
    await waitFor(() => expect(within(dialog).getAllByRole('button', { name: 'Close' })[1]).toHaveFocus());
  });
});
