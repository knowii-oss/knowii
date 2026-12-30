import { useRef, useState } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { ConfirmDialog } from './ConfirmDialog';
import { Dialog } from './Dialog';
import { Drawer } from './Drawer';
import { useFocusAfterRender } from './use-focus-after-render';
import { RETURN_DELAY_MS, useFocusAfterEmptyBox, useReturnFocus } from './use-return-focus';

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
    const guides = await screen.findByRole('button', { name: 'Guides' });
    // Before the press: the question can have the focus before this test sees it
    const focus = vi.spyOn(HTMLElement.prototype, 'focus');
    await userEvent.click(guides);
    const question = await screen.findByRole('dialog', { name: 'Discard your changes?' });
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Guides' })).toBeNull());
    await act(() => new Promise((resolve) => setTimeout(resolve, RETURN_DELAY_MS)));

    expect(question).toContainElement(document.activeElement as HTMLElement);
    // The page behind the question does not move
    expect(focus).toHaveBeenLastCalledWith({ preventScroll: true });
    focus.mockRestore();
    await userEvent.keyboard('{Escape}');
    await waitFor(() => expect(screen.getByRole('button', { name: 'Spaces' })).toHaveFocus());
  });

  // The code that waits for the end of a window moves the focus then. On a busy machine, the panel can leave the page in the same turn
  // or later, and its opener must not take the focus
  describe('a dialog that closed and gives the focus to another place', () => {
    function Page({ when }: { when: 'same turn' | 'before' | 'after' }) {
      const [open, setOpen] = useState(false);
      const focusAfterRender = useFocusAfterRender();
      const goTo = () => focusAfterRender(() => document.getElementById('step'));
      return (
        <>
          <button type="button" onClick={() => setOpen(true)}>
            Publish
          </button>
          <button type="button" id="step">
            Step b
          </button>
          <Dialog
            open={open}
            onClose={() => setOpen(false)}
            title="Publish it?"
            onAfterClose={() => {
              if (when === 'before') {
                document.getElementById('step')?.focus();
              } else if (when === 'same turn') {
                goTo();
              } else {
                window.setTimeout(goTo, 0);
              }
            }}
          >
            <button type="button" onClick={() => setOpen(false)}>
              Go back
            </button>
          </Dialog>
        </>
      );
    }

    it.each(['before', 'same turn', 'after'] as const)('leaves it there: %s', async (when) => {
      render(<Page when={when} />);
      await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
      await userEvent.click(await screen.findByRole('button', { name: 'Go back' }));
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      await act(() => new Promise((done) => setTimeout(done, RETURN_DELAY_MS + 50)));

      expect(screen.getByRole('button', { name: 'Step b' })).toHaveFocus();
    });
  });

  describe('when the opener leaves the page with the box of an empty list', () => {
    interface ListProps {
      open: boolean;
      items: string[];
      isMarked?: boolean;
    }

    function EmptyList({ open, items, isMarked = true }: ListProps) {
      useReturnFocus(open);
      return (
        <>
          <a href="#side">Side column</a>
          <section {...(isMarked && { 'data-focus-place': '' })} tabIndex={-1} aria-label="Posts">
            {items.length === 0 && <button type="button">Write the first post</button>}
            {items.map((item) => (
              <article key={item} data-list-item>
                <a href={`#${item}`}>{item}</a>
              </article>
            ))}
          </section>
          {open && (
            <div role="dialog" aria-label="New post">
              <button type="button">Post</button>
            </div>
          )}
        </>
      );
    }

    function openAndClose({ items, isMarked = true }: { items: string[]; isMarked?: boolean }) {
      vi.useFakeTimers();
      const view = render(<EmptyList open={false} items={[]} isMarked={isMarked} />);
      screen.getByRole('button', { name: 'Write the first post' }).focus();
      view.rerender(<EmptyList open items={[]} isMarked={isMarked} />);
      screen.getByRole('button', { name: 'Post' }).focus();
      view.rerender(<EmptyList open={false} items={items} isMarked={isMarked} />);
      return view;
    }

    it('goes to the first item of the list, also when the library gave it to another control', () => {
      openAndClose({ items: ['Hello'] });
      screen.getByRole('link', { name: 'Side column' }).focus();
      act(() => vi.advanceTimersByTime(RETURN_DELAY_MS));

      expect(screen.getByRole('link', { name: 'Hello' })).toHaveFocus();
    });

    it('waits for a list that loads again after the dialog closed', async () => {
      const view = openAndClose({ items: [] });
      act(() => vi.advanceTimersByTime(RETURN_DELAY_MS));
      expect(screen.getByRole('button', { name: 'Write the first post' })).toHaveFocus();

      vi.useRealTimers();
      view.rerender(<EmptyList open={false} items={['Hello']} />);
      await waitFor(() => expect(screen.getByRole('link', { name: 'Hello' })).toHaveFocus());
    });

    it('goes to the list itself when it has no item to open', () => {
      const view = openAndClose({ items: ['Hello'] });
      view.container.querySelector('[data-list-item]')?.removeAttribute('data-list-item');
      act(() => vi.advanceTimersByTime(RETURN_DELAY_MS));

      expect(screen.getByRole('region', { name: 'Posts' })).toHaveFocus();
    });

    it('tries again while the page cannot take the focus', () => {
      const view = openAndClose({ items: ['Hello'] });
      const link = screen.getByRole('link', { name: 'Hello' });
      // jsdom gives the focus to an inert element: the browser does not
      const focus = vi.spyOn(link, 'focus').mockImplementation(() => undefined);
      act(() => vi.advanceTimersByTime(RETURN_DELAY_MS));
      expect(link).not.toHaveFocus();

      focus.mockRestore();
      act(() => vi.advanceTimersByTime(100));
      expect(link).toHaveFocus();
      view.unmount();
    });

    it('leaves the focus alone once the person does something', () => {
      openAndClose({ items: ['Hello'] });
      const side = screen.getByRole('link', { name: 'Side column' });
      act(() => {
        side.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', bubbles: true }));
        side.focus();
      });
      act(() => vi.advanceTimersByTime(RETURN_DELAY_MS));

      expect(side).toHaveFocus();
    });

    it('leaves the focus alone after a press of the pointer', () => {
      openAndClose({ items: ['Hello'] });
      const side = screen.getByRole('link', { name: 'Side column' });
      act(() => {
        side.dispatchEvent(new Event('pointerdown', { bubbles: true }));
        side.focus();
      });
      act(() => vi.advanceTimersByTime(RETURN_DELAY_MS));

      expect(side).toHaveFocus();
    });

    it('leaves the focus on another control while the opener is still there', () => {
      openAndClose({ items: [] });
      const side = screen.getByRole('link', { name: 'Side column' });
      act(() => side.focus());
      act(() => vi.advanceTimersByTime(RETURN_DELAY_MS));

      expect(side).toHaveFocus();
    });

    it('leaves the focus in the next dialog', () => {
      openAndClose({ items: ['Hello'] });
      const next = document.createElement('div');
      next.setAttribute('role', 'dialog');
      next.innerHTML = '<button type="button">Next</button>';
      document.body.append(next);
      act(() => screen.getByRole('button', { name: 'Next' }).focus());
      act(() => vi.advanceTimersByTime(RETURN_DELAY_MS));

      expect(screen.getByRole('button', { name: 'Next' })).toHaveFocus();
      next.remove();
    });

    it('waits for a dialog that fades for longer than the first look', () => {
      openAndClose({ items: ['Hello'] });
      const fading = document.createElement('div');
      fading.setAttribute('role', 'dialog');
      fading.innerHTML = '<button type="button">Fading</button>';
      document.body.append(fading);
      act(() => screen.getByRole('button', { name: 'Fading' }).focus());
      act(() => vi.advanceTimersByTime(RETURN_DELAY_MS + 100));
      expect(screen.getByRole('button', { name: 'Fading' })).toHaveFocus();

      fading.remove();
      act(() => vi.advanceTimersByTime(100));
      expect(screen.getByRole('link', { name: 'Hello' })).toHaveFocus();
    });

    it('takes the focus back when the library moves it later', () => {
      openAndClose({ items: ['Hello'] });
      act(() => vi.advanceTimersByTime(RETURN_DELAY_MS));
      expect(screen.getByRole('link', { name: 'Hello' })).toHaveFocus();

      act(() => screen.getByRole('link', { name: 'Side column' }).focus());

      expect(screen.getByRole('link', { name: 'Hello' })).toHaveFocus();
    });

    it('ends after five seconds, and with the page', () => {
      const view = openAndClose({ items: ['Hello'] });
      act(() => vi.advanceTimersByTime(5000));
      const side = screen.getByRole('link', { name: 'Side column' });
      act(() => side.focus());
      expect(side).toHaveFocus();
      view.unmount();

      const { unmount } = openAndClose({ items: ['Hello'] });
      const withWatch = vi.getTimerCount();
      unmount();
      // The timers of the watch: the first look and the end
      expect(withWatch - vi.getTimerCount()).toBe(2);
    });

    it('does not move the focus in a list that has no mark', () => {
      openAndClose({ items: ['Hello'], isMarked: false });
      const side = screen.getByRole('link', { name: 'Side column' });
      side.focus();
      act(() => vi.advanceTimersByTime(RETURN_DELAY_MS));

      expect(side).toHaveFocus();
    });
  });
});

describe('useFocusAfterEmptyBox (#1575)', () => {
  function LiveList({ items }: { items: string[] }) {
    const list = useRef<HTMLElement>(null);
    useFocusAfterEmptyBox(list, items.length === 0);
    return (
      <>
        <a href="#side">Side column</a>
        <section ref={list} tabIndex={-1} aria-label="Posts">
          {items.length === 0 ? <button type="button">Write the first post</button> : items.map((item) => <p key={item}>{item}</p>)}
        </section>
      </>
    );
  }

  it('gives the focus to the list when a live update takes the box and its button away', () => {
    const { rerender } = render(<LiveList items={[]} />);
    screen.getByRole('button', { name: 'Write the first post' }).focus();
    const focus = vi.spyOn(screen.getByRole('region', { name: 'Posts' }), 'focus');
    rerender(<LiveList items={['Hello']} />);
    expect(screen.getByRole('region', { name: 'Posts' })).toHaveFocus();
    // The page does not move under a person who reads
    expect(focus).toHaveBeenCalledExactlyOnceWith({ preventScroll: true });
  });

  it('leaves the focus where it is when it was not in the box', () => {
    const { rerender } = render(<LiveList items={[]} />);
    const side = screen.getByRole('link', { name: 'Side column' });
    side.focus();
    rerender(<LiveList items={['Hello']} />);
    expect(side).toHaveFocus();
  });

  it('takes no focus when nothing had it', () => {
    const { rerender } = render(<LiveList items={[]} />);
    screen.getByRole('link', { name: 'Side column' }).focus();
    (document.activeElement as HTMLElement).blur();
    rerender(<LiveList items={['Hello']} />);
    expect(document.body).toHaveFocus();
  });
});

describe('the windows of the toolkit', () => {
  const files = import.meta.glob<string>(['./*.tsx', '!./*.spec.tsx', '!./*.stories.tsx'], {
    eager: true,
    query: '?raw',
    import: 'default',
  });
  const usesDialog = (code: string) => /import \{[^}]*\bDialog\b[^}]*\} from '@headlessui\/react'/.test(code);

  it('all open in PanelRoot: the dialog of Headless UI alone takes the focus from the place that the page gave it', () => {
    const direct = Object.entries(files).filter(([, code]) => usesDialog(code));
    expect(direct.map(([file]) => file)).toEqual(['./PanelRoot.tsx']);
  });
});
