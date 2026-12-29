import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Button } from './Button';
import { ConfirmDialog } from './ConfirmDialog';
import { Dialog } from './Dialog';

/*
 * A dialog in a very low window (a large zoom, a phone on its side). jsdom has no layout: this spec sets the place of the
 * scroll as the browser does at a focus
 */
const scroller = () => document.querySelector<HTMLElement>('[data-slot="dialog-scroller"]') as HTMLElement;
const nextPicture = () => new Promise((resolve) => requestAnimationFrame(() => setTimeout(resolve, 0)));

let isLow = true;

describe('openAtTitle', () => {
  beforeEach(() => {
    isLow = true;
    vi.stubGlobal('matchMedia', (query: string) => ({
      matches: query === '(height < 17rem)' && isLow,
      addEventListener: () => undefined,
      removeEventListener: () => undefined,
    }));
    const focus = HTMLElement.prototype.focus;
    vi.spyOn(HTMLElement.prototype, 'focus').mockImplementation(function (this: HTMLElement, options?: FocusOptions) {
      focus.call(this, options);
      const area = this.closest<HTMLElement>('[data-slot="dialog-scroller"]');
      if (area && !options?.preventScroll) {
        area.scrollTop = 400;
      }
    });
  });
  afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
  });

  const ask = (children?: React.ReactNode, hasRequiredField = false) =>
    render(
      <ConfirmDialog
        open
        onClose={() => undefined}
        title="Delete Spare?"
        confirmLabel="Delete the group"
        hasRequiredField={hasRequiredField}
        onConfirm={() => undefined}
      >
        {children}
      </ConfirmDialog>,
    );

  it('shows the title of a question, and the safe button has the focus', async () => {
    ask();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Cancel' })).toHaveFocus());
    await nextPicture();

    expect(scroller().scrollTop).toBe(0);
    expect(screen.getByRole('button', { name: 'Cancel' })).toHaveFocus();
  });

  it('moves nothing later: the next focus goes where the person goes', async () => {
    ask();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Cancel' })).toHaveFocus());
    await nextPicture();
    screen.getByRole('button', { name: 'Delete the group' }).focus();
    await nextPicture();

    expect(scroller().scrollTop).toBe(400);
  });

  it('shows the title also when a field has the first focus, and the first key brings the field into view', async () => {
    const scrolled = vi.spyOn(HTMLElement.prototype, 'scrollIntoView').mockImplementation(() => undefined);
    ask(<input aria-label="Name of the group" autoFocus />, true);
    const field = screen.getByRole('textbox');
    await waitFor(() => expect(field).toHaveFocus());
    await nextPicture();
    expect(scroller().scrollTop).toBe(0);
    expect(field).toHaveFocus();
    expect(scrolled.mock.contexts).not.toContain(field);

    await userEvent.keyboard('ab');
    expect(scrolled.mock.contexts.filter((element) => element === field)).toHaveLength(1);
    expect(scrolled).toHaveBeenCalledWith({ block: 'nearest' });
  });

  it('leaves the scroll to the browser in a higher window, where the actions are sticky', async () => {
    isLow = false;
    render(
      <Dialog open onClose={() => undefined} title="Title" footer={<Button autoFocus>Done</Button>}>
        Text
      </Dialog>,
    );
    await waitFor(() => expect(screen.getByRole('button', { name: 'Done' })).toHaveFocus());
    await nextPicture();

    expect(scroller().scrollTop).toBe(400);
  });
});
