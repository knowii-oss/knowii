import { useState } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { ConfirmDialog } from './ConfirmDialog';
import { Dialog } from './Dialog';
import { Drawer } from './Drawer';
import { RETURN_DELAY_MS, useReturnFocus } from './use-return-focus';

function Harness({ open }: { open: boolean }) {
  useReturnFocus(open);
  return (
    <>
      <button type="button">Open</button>
      <button type="button">Other</button>
      {open && (
        <div role="dialog" aria-label="Panel">
          <button type="button">Inside</button>
        </div>
      )}
    </>
  );
}

afterEach(() => {
  vi.useRealTimers();
});

describe('useReturnFocus (#1301)', () => {
  it('gives the focus back to the trigger when the dialog leaves it on the body', () => {
    vi.useFakeTimers();
    const { rerender } = render(<Harness open={false} />);
    screen.getByRole('button', { name: 'Open' }).focus();

    rerender(<Harness open />);
    screen.getByRole('button', { name: 'Inside' }).focus();

    rerender(<Harness open={false} />);
    (document.activeElement as HTMLElement | null)?.blur();
    act(() => vi.advanceTimersByTime(300));

    expect(screen.getByRole('button', { name: 'Open' })).toHaveFocus();
  });

  it('leaves the focus alone when it already went somewhere else', () => {
    vi.useFakeTimers();
    const { rerender } = render(<Harness open={false} />);
    screen.getByRole('button', { name: 'Open' }).focus();
    rerender(<Harness open />);

    rerender(<Harness open={false} />);
    screen.getByRole('button', { name: 'Other' }).focus();
    act(() => vi.advanceTimersByTime(300));

    expect(screen.getByRole('button', { name: 'Other' })).toHaveFocus();
  });

  it.each([
    ['a drawer', Drawer],
    ['a dialog', Dialog],
  ])('keeps the focus in a question that a press in %s opens', async (_name, Panel) => {
    function Page() {
      const [open, setOpen] = useState(false);
      const [asks, setAsks] = useState(false);
      return (
        <>
          <button type="button" onClick={() => setOpen(true)}>
            Spaces
          </button>
          <Panel open={open} onClose={() => setOpen(false)} title="Spaces">
            <button
              type="button"
              onClick={() => {
                setAsks(true);
                setOpen(false);
              }}
            >
              Guides
            </button>
          </Panel>
          <ConfirmDialog open={asks} onClose={() => setAsks(false)} title="Discard your changes?" cancelLabel="Keep editing" />
        </>
      );
    }
    render(<Page />);
    await userEvent.click(screen.getByRole('button', { name: 'Spaces' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Guides' }));
    const question = await screen.findByRole('dialog', { name: 'Discard your changes?' });
    const focus = vi.spyOn(HTMLElement.prototype, 'focus');
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Guides' })).toBeNull());
    await act(() => new Promise((resolve) => setTimeout(resolve, RETURN_DELAY_MS)));

    expect(question).toContainElement(document.activeElement as HTMLElement);
    // The page behind the question does not move
    expect(focus).toHaveBeenLastCalledWith({ preventScroll: true });
    focus.mockRestore();
    await userEvent.keyboard('{Escape}');
    await waitFor(() => expect(screen.getByRole('button', { name: 'Spaces' })).toHaveFocus());
  });
});
