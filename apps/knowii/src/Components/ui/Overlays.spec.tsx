import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Dialog, DialogCloseButton } from './Dialog';
import { Drawer } from './Drawer';
import { DropdownMenu, DropdownMenuItem, dropdownMenuItemClasses } from './DropdownMenu';
import { Select } from './Select';
import { Button } from './Button';

function DialogHarness() {
  const [open, setOpen] = useState(false);
  return (
    <>
      <Button onClick={() => setOpen(true)}>Open</Button>
      <Dialog
        open={open}
        onClose={() => setOpen(false)}
        title="New community"
        description="Provide the details"
        footer={<Button onClick={() => setOpen(false)}>Cancel</Button>}
      >
        <input aria-label="Name" autoFocus />
      </Dialog>
    </>
  );
}

describe('Dialog: the space of its sticky actions (#1577)', () => {
  it('tells the browser how high the actions are, so that a field with the focus stays above them', async () => {
    const observed: { target: Element; run: () => void }[] = [];
    const disconnect = vi.fn();
    const original = globalThis.ResizeObserver;
    globalThis.ResizeObserver = class {
      constructor(private readonly callback: ResizeObserverCallback) {}
      observe(target: Element) {
        observed.push({ target, run: () => this.callback([], this) });
      }
      unobserve() {
        // Not needed here
      }
      disconnect = disconnect;
    };
    const height = vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(60);
    try {
      const dialog = (footer?: React.ReactNode) => (
        <Dialog open onClose={() => undefined} title="Title" footer={footer}>
          Content
        </Dialog>
      );
      const { rerender } = render(dialog(<Button>Save</Button>));
      await screen.findByRole('dialog');
      const footer = document.querySelector('[data-slot="dialog-footer"]');
      const watch = observed.find((entry) => entry.target === footer);
      expect(watch).toBeDefined();
      watch?.run();
      expect(document.querySelector('[data-slot="dialog-scroller"]')).toHaveStyle({ '--dialog-actions': '72px' });

      disconnect.mockClear();
      rerender(dialog());
      expect(disconnect).toHaveBeenCalled();
      expect(document.querySelector<HTMLElement>('[data-slot="dialog-scroller"]')?.style.getPropertyValue('--dialog-actions')).toBe('');
    } finally {
      height.mockRestore();
      globalThis.ResizeObserver = original;
    }
  });
});

describe('Dialog: the place of the messages on a phone (styles.spec.ts)', () => {
  const WINDOW = 640;
  let run: () => void;
  // The height of a panel by the first letter of its title, and of its actions
  let heights: Record<string, number>;
  const original = globalThis.ResizeObserver;

  beforeEach(() => {
    const observers = new Set<() => void>();
    run = () => observers.forEach((observer) => observer());
    globalThis.ResizeObserver = class {
      private readonly call: () => void;
      constructor(callback: ResizeObserverCallback) {
        this.call = () => callback([], this);
      }
      observe() {
        observers.add(this.call);
      }
      unobserve() {
        // Not needed here
      }
      disconnect() {
        observers.delete(this.call);
      }
    };
    heights = { Long: WINDOW + 300, Question: 250 };
    vi.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockReturnValue(WINDOW);
    vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockImplementation(function (this: HTMLElement) {
      const name = Object.keys(heights).find((title) => this.closest('[role="dialog"]')?.textContent.includes(title)) ?? '';
      return this.matches('[data-slot="dialog-footer"]') ? (name === 'Long' ? 77 : 130) : (heights[name] ?? 0);
    });
  });
  afterEach(() => {
    vi.restoreAllMocks();
    globalThis.ResizeObserver = original;
  });

  const dialog = (title: string, open = true) => (
    <Dialog open={open} onClose={() => undefined} title={title} footer={<Button>Done</Button>}>
      Content
    </Dialog>
  );
  const panel = (title: string) => screen.getByText(title).closest('[data-slot="dialog-panel"]');
  const actions = () => document.documentElement.style.getPropertyValue('--dialog-on-top');

  it.each([
    ['at the top for a question', 250, false],
    ['at the top for a dialog that ends under them', WINDOW - 112, false],
    ['above the actions of a dialog that has its title in their place', WINDOW - 111, true],
    ['above the actions of a dialog that is as high as the window', WINDOW, true],
    ['above the actions of a dialog that is higher', WINDOW + 1, true],
  ])('puts them %s', async (_what, height, reachesTop) => {
    heights = { Long: height };
    render(dialog('Long'));
    await screen.findByRole('dialog');
    run();

    expect(panel('Long')?.hasAttribute('data-reaches-top')).toBe(reachesTop);
    expect(actions()).toBe('77px');
  });

  it('follows the height of the dialog while it is open', async () => {
    heights = { Long: 300 };
    render(dialog('Long'));
    await screen.findByRole('dialog');
    run();
    expect(panel('Long')).not.toHaveAttribute('data-reaches-top');

    heights = { Long: 900 };
    run();
    expect(panel('Long')).toHaveAttribute('data-reaches-top');
    heights = { Long: 300 };
    run();
    expect(panel('Long')).not.toHaveAttribute('data-reaches-top');
  });

  it('lets the dialog on top decide, and the one under it again as soon as the one on top closes', async () => {
    render(dialog('Long'));
    await screen.findByRole('dialog');
    const question = render(dialog('Question'));
    await screen.findByText('Question');
    run();
    expect(document.querySelectorAll('[data-reaches-top]')).toHaveLength(0);
    expect(actions()).toBe('130px');

    // The start of the close, before the panel is gone
    panel('Question')?.setAttribute('data-leave', '');
    await waitFor(() => expect(panel('Long')).toHaveAttribute('data-reaches-top'));
    expect(actions()).toBe('77px');

    question.unmount();
    expect(panel('Long')).toHaveAttribute('data-reaches-top');
    expect(actions()).toBe('77px');
  });

  it('puts them above the actions of a high dialog that opens over a short one', async () => {
    render(dialog('Question'));
    await screen.findByRole('dialog');
    const high = render(dialog('Long'));
    await screen.findByText('Long');
    run();
    expect(panel('Long')).toHaveAttribute('data-reaches-top');

    high.unmount();
    expect(document.querySelectorAll('[data-reaches-top]')).toHaveLength(0);
    expect(actions()).toBe('130px');
  });
});

describe('Dialog', () => {
  it('has the mark that puts the messages at the top on a phone while it is open, without actions too (styles.spec.ts)', async () => {
    render(
      <Dialog open onClose={() => undefined} title="Title">
        Content
      </Dialog>,
    );
    await screen.findByRole('dialog');
    expect(document.querySelector('[data-slot="dialog-panel"]')).toHaveTextContent('TitleContent');
    expect(document.documentElement.matches(":root:has([data-slot='dialog-panel']:not([data-leave]))")).toBe(true);
  });

  // jsdom has no layout: the classes are what a test can see
  it('has sticky actions, but not in a very low window, where they would cover half of it', async () => {
    render(
      <Dialog open onClose={() => undefined} title="Title" footer={<Button>Save</Button>}>
        Content
      </Dialog>,
    );
    await screen.findByRole('dialog');
    const footer = document.querySelector('[data-slot="dialog-footer"]');
    expect(footer).toHaveClass('[@media(height>=17rem)]:sticky', '[@media(height>=17rem)]:bottom-0');
    expect(footer).not.toHaveClass('sticky');
    expect(document.querySelector('[data-slot="dialog-scroller"]')).toHaveClass('[@media(height>=17rem)]:scroll-pb-(--dialog-actions)');
  });

  it('has its actions in one row on a phone, and wraps them when their words do not fit, the last one on top (#1581)', async () => {
    render(
      <Dialog open onClose={() => undefined} title="Title" footer={<Button>Save</Button>}>
        Content
      </Dialog>,
    );
    await screen.findByRole('dialog');
    const footer = document.querySelector('[data-slot="dialog-footer"]');
    expect(footer).toHaveClass('flex', 'flex-wrap-reverse', 'justify-end', 'max-sm:*:grow', 'sm:flex-nowrap');
    expect(footer?.className).not.toMatch(/flex-col/);
  });

  it('opens as a named modal dialog and focuses the autofocus field', async () => {
    render(<DialogHarness />);
    await userEvent.click(screen.getByRole('button', { name: 'Open' }));

    const dialog = await screen.findByRole('dialog', { name: 'New community' });
    expect(dialog).toHaveAccessibleDescription('Provide the details');
    await waitFor(() => expect(screen.getByRole('textbox', { name: 'Name' })).toHaveFocus());
  });

  it('closes with Escape and gives the focus back to the trigger', async () => {
    render(<DialogHarness />);
    const trigger = screen.getByRole('button', { name: 'Open' });
    await userEvent.click(trigger);
    await screen.findByRole('dialog');

    await userEvent.keyboard('{Escape}');
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() => expect(trigger).toHaveFocus());
  });

  it('keeps the focus when its owner refuses to close: Escape, and a click outside the panel', async () => {
    const onClose = vi.fn();
    render(
      <Dialog open onClose={onClose} title="Send the message" footer={<Button loading>Send</Button>}>
        <input aria-label="Name" />
      </Dialog>,
    );
    const button = await screen.findByRole('button', { name: /Send/ });
    act(() => button.focus());

    await userEvent.keyboard('{Escape}');
    expect(onClose).toHaveBeenCalledOnce();
    expect(button).toHaveFocus();

    await userEvent.click(document.querySelector('[class*="bg-black/70"]') as HTMLElement);
    expect(onClose).toHaveBeenCalledTimes(2);
    expect(button).toHaveFocus();
  });

  it('does not scroll when its owner refuses to close: a long dialog stays where the person reads', async () => {
    render(
      <Dialog open onClose={() => undefined} title="Send the message">
        <input aria-label="Name" />
      </Dialog>,
    );
    const field = await screen.findByRole('textbox', { name: 'Name' });
    act(() => field.focus());
    const focus = vi.spyOn(field, 'focus');

    await userEvent.click(document.querySelector('[class*="bg-black/70"]') as HTMLElement);

    expect(field).toHaveFocus();
    expect(focus).toHaveBeenCalled();
    expect(focus.mock.calls.every(([options]) => options?.preventScroll === true)).toBe(true);
  });

  it('calls onAfterClose once it is closed', async () => {
    const onAfterClose = vi.fn();
    const { rerender } = render(
      <Dialog open onClose={() => undefined} onAfterClose={onAfterClose} title="Title">
        Content
      </Dialog>,
    );
    await screen.findByRole('dialog');
    expect(onAfterClose).not.toHaveBeenCalled();

    rerender(
      <Dialog open={false} onClose={() => undefined} onAfterClose={onAfterClose} title="Title">
        Content
      </Dialog>,
    );
    await waitFor(() => expect(onAfterClose).toHaveBeenCalledOnce());
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  });

  it('breaks a long word in its title and in its description (#1824)', () => {
    const word = 'N'.repeat(100);
    render(
      <Dialog open onClose={() => undefined} title={`Title ${word}`} description={`Text ${word}`}>
        <p>Body</p>
      </Dialog>,
    );

    expect(screen.getByText(`Title ${word}`)).toHaveClass('wrap-anywhere');
    expect(screen.getByText(`Text ${word}`)).toHaveClass('wrap-anywhere');
  });

  it.each([
    ['nothing', undefined],
    ['null', null],
    ['false', false],
    ['an empty text', ''],
    ['a list of nothing', [null, false]],
  ])('has no body, so no empty band, with %s as its children (#1577)', async (_name, children) => {
    render(
      <Dialog open onClose={() => undefined} title="Title" footer={<Button>Cancel</Button>}>
        {children}
      </Dialog>,
    );
    const dialog = await screen.findByRole('dialog');
    expect(dialog.querySelector('[data-slot="dialog-body"]')).toBeNull();
    expect(dialog.querySelector('[data-slot="dialog-footer"]')).not.toHaveClass('border-t');
  });

  it('has a body with content', async () => {
    render(
      <Dialog open onClose={() => undefined} title="Title" footer={<Button>Cancel</Button>}>
        {0}
      </Dialog>,
    );
    const dialog = await screen.findByRole('dialog');
    expect(dialog.querySelector('[data-slot="dialog-body"]')).toHaveTextContent('0');
    expect(dialog.querySelector('[data-slot="dialog-footer"]')).toHaveClass('border-t');
    // Its actions are 44 px high on a touch screen
    expect(dialog.querySelector('[data-slot="dialog-footer"]')).toHaveClass('[&_:is(a,button)]:touch-target');
  });

  it('closes with the close button', async () => {
    const onClose = vi.fn();
    render(
      <Dialog open onClose={onClose} title="Title">
        Content
      </Dialog>,
    );
    await userEvent.click(await screen.findByRole('button', { name: 'Close' }));
    expect(onClose).toHaveBeenCalled();
  });
});

// jsdom has no layout: the test gives the places. A screen of 640 px, with the sticky actions from 520 px
describe('Dialog: an error that shows is above the sticky actions (#1577)', () => {
  const FOOTER_TOP = 520;
  const rect = (top: number, bottom: number) => ({ top, bottom, height: bottom - top }) as DOMRect;

  async function showErrorAt(top: number, bottom: number, footerTop = FOOTER_TOP) {
    vi.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (this: Element) {
      if (this.getAttribute('role') === 'alert') {
        return rect(top, bottom);
      }
      return this.getAttribute('data-slot') === 'dialog-footer' ? rect(footerTop, footerTop + 120) : rect(0, 640);
    });
    const dialog = (error: string | null) => (
      <Dialog open onClose={() => undefined} title="Title" footer={<Button>Save</Button>}>
        <p>A long form</p>
        {error !== null && <p role="alert">{error}</p>}
      </Dialog>
    );
    const { rerender } = render(dialog(null));
    await screen.findByRole('dialog');
    const scroller = document.querySelector('[data-slot="dialog-scroller"]') as HTMLElement;
    scroller.scrollTop = 100;
    rerender(dialog('Choose a rule.'));
    // The observer of the page runs after the change
    await act(async () => Promise.resolve());
    return scroller.scrollTop;
  }

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('scrolls an error that the actions cover to a place above them', async () => {
    expect(await showErrorAt(540, 560)).toBe(100 + 560 - FOOTER_TOP + 12);
  });

  it('scrolls down to an error above the visible part', async () => {
    expect(await showErrorAt(-50, -30)).toBe(100 - 50 - 12);
  });

  it('shows the start of an error that is higher than the free part', async () => {
    expect(await showErrorAt(400, 1200)).toBe(100 + 400 - 12);
  });

  it('scrolls an error into the window when the actions are under it: they are not sticky in a very low window', async () => {
    expect(await showErrorAt(700, 720, 800)).toBe(100 + 720 - 640 + 12);
  });

  it('does not move for an error that is in view', async () => {
    expect(await showErrorAt(300, 320)).toBe(100);
  });
});

/**
 * A dialog with a text field: it has unsaved changes once the text is not empty (#1563)
 */
function UnsavedHarness({ onClose, guard = true }: { onClose: () => void; guard?: boolean }) {
  const [open, setOpen] = useState(false);
  const [text, setText] = useState('');
  return (
    <>
      <Button onClick={() => setOpen(true)}>Open</Button>
      <Dialog
        open={open}
        onClose={() => {
          setOpen(false);
          onClose();
        }}
        title="New post"
        hasUnsavedChanges={guard && text !== ''}
        footer={<DialogCloseButton>Cancel</DialogCloseButton>}
      >
        <input aria-label="Title" autoFocus />
        <textarea aria-label="Text" value={text} onChange={(event) => setText(event.target.value)} />
      </Dialog>
    </>
  );
}

async function openAndType(onClose: () => void, guard = true) {
  render(<UnsavedHarness onClose={onClose} guard={guard} />);
  await userEvent.click(screen.getByRole('button', { name: 'Open' }));
  const dialog = await screen.findByRole('dialog', { name: 'New post' });
  const text = within(dialog).getByRole('textbox', { name: 'Text' });
  await userEvent.type(text, 'A long post');
  return { dialog, text };
}

describe('Dialog with unsaved changes (#1563)', () => {
  it('asks on Escape and does not close', async () => {
    const onClose = vi.fn();
    await openAndType(onClose);

    await userEvent.keyboard('{Escape}');

    const question = await screen.findByRole('dialog', { name: 'Discard your text?' });
    expect(question).toHaveAccessibleDescription('You have changes that are not saved. If you close now, they are lost.');
    await waitFor(() => expect(within(question).getByRole('button', { name: 'Keep writing' })).toHaveFocus());
    // The dialog stays, hidden from assistive technology while the question is open
    expect(screen.getByRole('dialog', { name: 'New post', hidden: true }).closest('[aria-hidden="true"]')).not.toBeNull();
    expect(onClose).not.toHaveBeenCalled();
  });

  it('keeps the dialog and gives the focus back to the form after "Keep writing"', async () => {
    const onClose = vi.fn();
    const { text } = await openAndType(onClose);
    await userEvent.keyboard('{Escape}');
    const question = await screen.findByRole('dialog', { name: 'Discard your text?' });

    await userEvent.click(within(question).getByRole('button', { name: 'Keep writing' }));

    // At once, while the question fades out: the next key goes to the text
    expect(text).toHaveFocus();
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Discard your text?' })).not.toBeInTheDocument());
    expect(text).toHaveFocus();
    expect(text).toHaveValue('A long post');
    expect(onClose).not.toHaveBeenCalled();
  });

  it('means "Keep writing" with Escape on the question', async () => {
    const onClose = vi.fn();
    const { text } = await openAndType(onClose);
    await userEvent.keyboard('{Escape}');
    const question = await screen.findByRole('dialog', { name: 'Discard your text?' });
    await waitFor(() => expect(within(question).getByRole('button', { name: 'Keep writing' })).toHaveFocus());

    await userEvent.keyboard('{Escape}');

    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Discard your text?' })).not.toBeInTheDocument());
    await waitFor(() => expect(text).toHaveFocus());
    expect(screen.getByRole('dialog', { name: 'New post' })).toBeInTheDocument();
    expect(onClose).not.toHaveBeenCalled();
  });

  it('calls onClose once after "Discard"', async () => {
    const onClose = vi.fn();
    await openAndType(onClose);
    await userEvent.keyboard('{Escape}');
    const question = await screen.findByRole('dialog', { name: 'Discard your text?' });

    await userEvent.click(within(question).getByRole('button', { name: 'Discard' }));

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(onClose).toHaveBeenCalledOnce();
  });

  it('asks on a click outside the panel, like Escape', async () => {
    const onClose = vi.fn();
    await openAndType(onClose);

    // The backdrop is outside the panel
    const backdrop = document.querySelector('[class*="bg-black/70"]');
    expect(backdrop).not.toBeNull();
    await userEvent.click(backdrop as HTMLElement);

    expect(await screen.findByRole('dialog', { name: 'Discard your text?' })).toBeInTheDocument();
    expect(onClose).not.toHaveBeenCalled();
  });

  it('asks on the close button and on a DialogCloseButton', async () => {
    const onClose = vi.fn();
    const { dialog } = await openAndType(onClose);

    await userEvent.click(within(dialog).getByRole('button', { name: 'Close' }));
    let question = await screen.findByRole('dialog', { name: 'Discard your text?' });
    await userEvent.click(within(question).getByRole('button', { name: 'Keep writing' }));
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Discard your text?' })).not.toBeInTheDocument());

    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
    question = await screen.findByRole('dialog', { name: 'Discard your text?' });
    expect(onClose).not.toHaveBeenCalled();
    await userEvent.click(within(question).getByRole('button', { name: 'Discard' }));
    await waitFor(() => expect(onClose).toHaveBeenCalledOnce());
  });

  it('closes at once with Escape when there are no unsaved changes, as before', async () => {
    const onClose = vi.fn();
    await openAndType(onClose, false);

    await userEvent.keyboard('{Escape}');

    expect(onClose).toHaveBeenCalledOnce();
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(screen.queryByRole('dialog', { name: 'Discard your text?' })).not.toBeInTheDocument();
  });

  it('closes at once on a click outside the panel when there are no unsaved changes', async () => {
    const onClose = vi.fn();
    await openAndType(onClose, false);

    await userEvent.click(document.querySelector('[class*="bg-black/70"]') as HTMLElement);

    expect(onClose).toHaveBeenCalledOnce();
  });
});

describe('Dialog while its form is on its way (#1595)', () => {
  const show = (sending: boolean) => {
    const onClose = vi.fn();
    render(
      <Dialog open onClose={onClose} title="New post" sending={sending} footer={<DialogCloseButton>Cancel</DialogCloseButton>}>
        <input aria-label="Title" autoFocus />
      </Dialog>,
    );
    return onClose;
  };

  it.each([
    [true, 0],
    [false, 1],
  ])('closes with no key and no button before the answer (sending: %s)', async (sending, count) => {
    const onClose = show(sending);
    const title = await screen.findByLabelText('Title');
    await waitFor(() => expect(title).toHaveFocus());

    await userEvent.keyboard('{Escape}');
    expect(onClose).toHaveBeenCalledTimes(count);
    await userEvent.click(screen.getByRole('button', { name: 'Close' }));
    expect(onClose).toHaveBeenCalledTimes(count * 2);
    const cancel = screen.getByRole('button', { name: 'Cancel' });
    expect(cancel.hasAttribute('disabled')).toBe(sending);
    await userEvent.click(cancel);
    expect(onClose).toHaveBeenCalledTimes(count * 3);
  });
});

describe('a reload while a dialog holds a text (#1595)', () => {
  it.each([
    ['asks', { hasUnsavedChanges: true }, true],
    ['asks nothing without a change', { hasUnsavedChanges: false }, false],
    ['asks nothing when the browser keeps the text', { hasUnsavedChanges: true, keepsText: true }, false],
    ['asks nothing when the dialog is closed', { hasUnsavedChanges: true, open: false }, false],
  ])('%s', (_what, props, asks) => {
    const { unmount } = render(<Dialog open onClose={() => undefined} title="New post" {...props} />);
    const reload = () => {
      const event = new Event('beforeunload', { cancelable: true });
      window.dispatchEvent(event);
      return event.defaultPrevented;
    };

    expect(reload()).toBe(asks);
    unmount();
    expect(reload()).toBe(false);
  });
});

describe('Drawer', () => {
  it('is a named dialog with a close button', async () => {
    const onClose = vi.fn();
    render(
      <Drawer open onClose={onClose} title="Menu" side="right">
        <a href="/dashboard">Dashboard</a>
      </Drawer>,
    );
    expect(await screen.findByRole('dialog', { name: 'Menu' })).toBeInTheDocument();
    const close = screen.getByRole('button', { name: 'Close menu' });
    // 44 px (#1873)
    expect(close).toHaveClass('size-11');
    await userEvent.click(close);
    expect(onClose).toHaveBeenCalled();
  });
});

describe('DropdownMenu', () => {
  it('opens with the keyboard, moves with the arrows and activates an entry', async () => {
    const onEdit = vi.fn();
    const onLogout = vi.fn();
    render(
      <DropdownMenu label="User menu" trigger={<span>AL</span>}>
        <DropdownMenuItem>
          <button type="button" className={dropdownMenuItemClasses} onClick={onEdit}>
            Edit profile
          </button>
        </DropdownMenuItem>
        <DropdownMenuItem>
          <button type="button" className={dropdownMenuItemClasses} onClick={onLogout}>
            Log out
          </button>
        </DropdownMenuItem>
      </DropdownMenu>,
    );

    const trigger = screen.getByRole('button', { name: 'User menu' });
    trigger.focus();
    await userEvent.keyboard('{Enter}');

    expect(await screen.findByRole('menu')).toBeInTheDocument();
    expect(screen.getAllByRole('menuitem')).toHaveLength(2);
    // The entry that Enter takes has an outline, not only a fill (#1602)
    expect(screen.getByRole('menuitem', { name: 'Edit profile' })).toHaveAttribute('data-focus');
    expect(screen.getByRole('menuitem', { name: 'Edit profile' })).toHaveClass(
      'data-focus:outline-2',
      'data-focus:-outline-offset-2',
      'data-focus:outline-primary',
    );
    // A menu without a header starts with its first entry, not with a line
    expect(screen.queryByRole('separator')).toBeNull();

    await userEvent.keyboard('{ArrowDown}');
    await userEvent.keyboard('{Enter}');
    expect(onLogout).toHaveBeenCalledOnce();
    expect(onEdit).not.toHaveBeenCalled();
    await waitFor(() => expect(screen.queryByRole('menu')).not.toBeInTheDocument());
  });
});

describe('Select', () => {
  it('shows the active option with an outline, not only with a fill (#1602)', async () => {
    render(<SelectHarness />);
    screen.getByRole('button', { name: /Level/ }).focus();
    await userEvent.keyboard('{ArrowDown}');

    const option = await screen.findByRole('option', { name: 'Beginner' });
    await waitFor(() => expect(option).toHaveAttribute('data-focus'));
    expect(option).toHaveClass('data-focus:outline-2', 'data-focus:-outline-offset-2', 'data-focus:outline-primary');
  });

  const options = [
    { value: 'beginner', label: 'Beginner' },
    { value: 'expert', label: 'Expert' },
  ] as const;

  function SelectHarness() {
    const [value, setValue] = useState<'beginner' | 'expert' | null>(null);
    return (
      <>
        <label htmlFor="level">Level</label>
        <Select id="level" options={options} value={value} onChange={setValue} placeholder="Select a level" />
      </>
    );
  }

  it('shows the placeholder, then the chosen option', async () => {
    render(<SelectHarness />);
    const button = screen.getByRole('button', { name: /Level/ });
    expect(button).toHaveTextContent('Select a level');

    await userEvent.click(button);
    // A label can be the name of a group or of a person: it has its own direction
    expect(screen.getByText('Beginner')).toHaveAttribute('dir', 'auto');
    await userEvent.click(await screen.findByRole('option', { name: 'Expert' }));

    await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument());
    expect(button).toHaveTextContent('Expert');
  });

  it('can be used with the keyboard only', async () => {
    render(<SelectHarness />);
    const button = screen.getByRole('button', { name: /Level/ });
    button.focus();
    await userEvent.keyboard('{ArrowDown}');
    expect(await screen.findByRole('listbox')).toBeInTheDocument();
    await userEvent.keyboard('{ArrowDown}');
    await userEvent.keyboard('{Enter}');
    await waitFor(() => expect(button).toHaveTextContent('Expert'));
  });

  it('opens its list with an arrow key, and chooses nothing while the key stays down', async () => {
    render(<SelectHarness />);
    const button = screen.getByRole('button', { name: /Level/ });
    button.focus();
    fireEvent.keyDown(button, { key: 'ArrowDown' });
    const list = await screen.findByRole('listbox');
    const activeOption = () => document.getElementById(list.getAttribute('aria-activedescendant') ?? '');
    await waitFor(() => expect(activeOption()).toHaveTextContent('Beginner'));

    // The key is still down: the active option moves to the end of the list and stays there
    fireEvent.keyDown(list, { key: 'ArrowDown', repeat: true });
    await waitFor(() => expect(activeOption()).toHaveTextContent('Expert'));
    fireEvent.keyDown(list, { key: 'ArrowDown', repeat: true });
    await waitFor(() => expect(activeOption()).toHaveTextContent('Expert'));
    expect(screen.getByRole('listbox')).toBeInTheDocument();
    expect(button).toHaveTextContent('Select a level');

    await userEvent.keyboard('{Enter}');
    await waitFor(() => expect(button).toHaveTextContent('Expert'));
  });

  it('opens its list with Enter, and never sends the form', async () => {
    const send = vi.fn((event: React.FormEvent) => event.preventDefault());
    render(
      <form onSubmit={send}>
        <SelectHarness />
        <button type="submit">Save</button>
      </form>,
    );
    const button = screen.getByRole('button', { name: /Level/ });
    button.focus();
    await userEvent.keyboard('{Enter}');
    const list = await screen.findByRole('listbox');
    expect(send).not.toHaveBeenCalled();

    // The key is still down: the list stays open, and nothing is chosen
    fireEvent.keyDown(list, { key: 'Enter', repeat: true });
    expect(screen.getByRole('listbox')).toBeInTheDocument();
    expect(button).toHaveTextContent('Select a level');

    // A second Enter chooses the option of the list, and closes it
    await userEvent.keyboard('{Enter}');
    await waitFor(() => expect(button).toHaveTextContent('Beginner'));
    await waitFor(() => expect(button).toHaveFocus());
    await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument());

    // A key that stays down does not open the list again and again
    fireEvent.keyDown(button, { key: 'Enter', repeat: true });
    expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
    expect(send).not.toHaveBeenCalled();
  });
});
