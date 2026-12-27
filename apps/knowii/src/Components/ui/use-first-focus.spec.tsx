import { useEffect, useRef, useState } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { stubPointer } from '@/test-utils/pointer';
import { ConfirmDialog } from './ConfirmDialog';
import { Dialog } from './Dialog';
import { DropdownMenu, DropdownMenuItem } from './DropdownMenu';

/*
 * A dialog that an entry of a menu opens: the menu gives its button the focus back a moment after the dialog opened
 */
function Page({ children }: { children: (open: boolean, onClose: () => void) => React.ReactNode }) {
  const [open, setOpen] = useState(false);
  return (
    <>
      <DropdownMenu trigger="..." label="More actions">
        <DropdownMenuItem>
          <button type="button" onClick={() => setOpen(true)}>
            Report
          </button>
        </DropdownMenuItem>
      </DropdownMenu>
      <button type="button">Reply</button>
      {children(open, () => setOpen(false))}
    </>
  );
}

const report = (open: boolean, onClose: () => void) => (
  <Dialog open={open} onClose={onClose} title="Report this comment">
    <input aria-label="Why" autoFocus />
  </Dialog>
);

// The menu is gone, and it gave the focus back
const settled = async () => {
  await waitFor(() => expect(screen.queryByRole('menu', { hidden: true })).toBeNull());
  await act(() => new Promise((resolve) => setTimeout(resolve, 60)));
};

async function openFromMenu(how: 'press' | 'keyboard') {
  if (how === 'press') {
    await userEvent.click(screen.getByRole('button', { name: 'More actions' }));
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Report' }));
  } else {
    screen.getByRole('button', { name: 'More actions' }).focus();
    await userEvent.keyboard('{Enter}');
    await screen.findByRole('menuitem', { name: 'Report' });
    await userEvent.keyboard('{Enter}');
  }
  const dialog = await screen.findByRole('dialog');
  await settled();
  return dialog;
}

describe('the first focus of a dialog that a menu opens', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  it.each([
    ['coarse', 'press'],
    ['coarse', 'keyboard'],
    ['fine', 'press'],
    ['fine', 'keyboard'],
  ] as const)('is in the dialog, with a %s pointer and by %s', async (pointer, how) => {
    stubPointer(pointer);
    render(<Page>{report}</Page>);

    const dialog = await openFromMenu(how);

    expect(dialog.contains(document.activeElement)).toBe(true);
    await userEvent.tab();
    expect(dialog.contains(document.activeElement)).toBe(true);
    await userEvent.keyboard('{Escape}');
    await waitFor(() => expect(screen.getByRole('button', { name: 'More actions' })).toHaveFocus());
  });

  it('is the one that the dialog chooses itself, and the page does not scroll', async () => {
    stubPointer('coarse');
    function Own({ open, onClose }: { open: boolean; onClose: () => void }) {
      const field = useRef<HTMLInputElement>(null);
      useEffect(() => {
        const timer = open ? setTimeout(() => field.current?.focus(), 0) : undefined;
        return () => clearTimeout(timer);
      }, [open]);
      return (
        <Dialog open={open} onClose={onClose} title="Report this comment">
          <input ref={field} aria-label="Why" />
        </Dialog>
      );
    }
    render(<Page>{(open, onClose) => <Own open={open} onClose={onClose} />}</Page>);
    await openFromMenu('press');
    const field = screen.getByRole('textbox', { name: 'Why' });
    expect(field).toHaveFocus();

    const focus = vi.spyOn(field, 'focus');
    await act(async () => screen.getByText('Reply').focus());

    expect(field).toHaveFocus();
    expect(focus).toHaveBeenLastCalledWith({ preventScroll: true });
  });

  it('stays in a question that opens over the dialog', async () => {
    stubPointer('coarse');
    const both = (asks: boolean) => (
      <>
        <button type="button">Reply</button>
        <Dialog open onClose={() => undefined} title="Report this comment">
          <input aria-label="Why" />
        </Dialog>
        <ConfirmDialog open={asks} onClose={() => undefined} title="Send it?" confirmLabel="Send" onConfirm={() => undefined} />
      </>
    );
    const { rerender } = render(both(false));
    await screen.findByRole('dialog', { name: 'Report this comment' });
    rerender(both(true));
    const question = await screen.findByRole('dialog', { name: 'Send it?' });
    const cancel = screen.getByRole('button', { name: 'Cancel' });
    await act(async () => cancel.focus());
    expect(cancel).toHaveFocus();

    // The dialog under the question is behind it, as the page is
    await act(async () => screen.getByLabelText('Why').focus());
    expect(question.contains(document.activeElement)).toBe(true);
  });

  it.each([
    ['a key', () => userEvent.keyboard('a')],
    ['a press', async () => void fireEvent.pointerDown(document.body)],
  ])('ends with %s of the person', async (_name, press) => {
    render(
      <>
        <Dialog open onClose={() => undefined} title="Report this comment">
          <input aria-label="Why" />
        </Dialog>
        <button type="button">Dismiss the message</button>
      </>,
    );
    await screen.findByRole('dialog');
    await press();
    const outside = screen.getByText('Dismiss the message');

    await act(async () => outside.focus());

    expect(outside).toHaveFocus();
  });
});
