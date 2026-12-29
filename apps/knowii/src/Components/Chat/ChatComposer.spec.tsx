import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { AppDataProvider, knowiiApiClient, MAX_LENGTH_CHAT_MESSAGE } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { stubPointer } from '@/test-utils/pointer';
import { ChatComposer } from './ChatComposer';
import type { ChatComposerProps } from './ChatComposer';
import { typedText } from '@/typed-texts';

afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

function renderComposer(props: Partial<ChatComposerProps> = {}) {
  const onSend = vi.fn(() => Promise.resolve(true));
  const { unmount } = render(
    <AppDataProvider>
      <Toaster />
      <ChatComposer id="composer" communityCuid="c1" label="Message General" onSend={onSend} {...props} />
    </AppDataProvider>,
  );
  return { onSend, unmount, field: screen.getByRole('textbox', { name: 'Message General' }) };
}

describe('a message that goes out from the preview (#1581)', () => {
  it('gives the focus back to the empty text', async () => {
    vi.spyOn(knowiiApiClient.markdown, 'preview').mockResolvedValue('<p>Hello</p>');
    const { onSend, field } = renderComposer();
    await userEvent.type(field, 'Hello');
    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));
    await userEvent.click(screen.getByRole('button', { name: 'Send' }));
    expect(onSend).toHaveBeenCalledOnce();
    await waitFor(() => expect(field).toHaveFocus());
    expect(field).toHaveValue('');
  });
});

describe('the button "Send" (#1582)', () => {
  it('keeps its name, and has it in the tooltip, where it is an icon', () => {
    renderComposer();

    const button = screen.getByRole('button', { name: 'Send' });
    expect(button).toHaveAttribute('title', 'Send');
    // jsdom has no layout: the word leaves the view only with little room, and comes back with the focus of the keyboard
    expect(screen.getByText('Send')).toHaveClass('compact-editor:not-group-focus-visible/send:sr-only');
    expect(screen.getByText('Send')).not.toHaveClass('sr-only');
    expect(button).toHaveClass('group/send');
  });

  it('leaves the focus in the field when a finger or a pointer presses it: the keyboard of a phone stays open', async () => {
    const { onSend, field } = renderComposer();
    await userEvent.type(field, 'Hello');
    const blurred = vi.fn();
    field.addEventListener('blur', blurred);

    await userEvent.click(screen.getByRole('button', { name: 'Send' }));

    expect(onSend).toHaveBeenCalledExactlyOnceWith('Hello');
    expect(blurred).not.toHaveBeenCalled();
    expect(field).toHaveFocus();
  });
});

it('says that a message cannot be sent, until one is sent', async () => {
  const { onSend, field } = renderComposer({ text: typedText('a'.repeat(MAX_LENGTH_CHAT_MESSAGE + 1)) });

  await userEvent.click(screen.getByRole('button', { name: 'Send' }));
  await vi.waitFor(() => expect(screen.getByRole('alert')).not.toBeEmptyDOMElement());
  expect(onSend).not.toHaveBeenCalled();

  fireEvent.change(field, { target: { value: 'Short' } });
  await userEvent.click(screen.getByRole('button', { name: 'Send' }));
  expect(onSend).toHaveBeenCalledOnce();
  await vi.waitFor(() => expect(screen.queryByRole('alert')).toBeNull());
});

describe('an edit that is on its way (#1595)', () => {
  it('stays open with its text until the server answers, for Escape and for "Cancel"', async () => {
    let answer: (saved: boolean) => void = () => undefined;
    const onCancel = vi.fn();
    const onSend = vi.fn(() => new Promise<boolean>((resolve) => (answer = resolve)));
    const { field } = renderComposer({ text: typedText('Hello'), submitLabel: 'Save', onCancel, onSend });
    await userEvent.type(field, ' all{Enter}');

    await userEvent.type(field, '{Escape}');

    expect(onCancel).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: 'Cancel' })).toBeDisabled();

    await act(async () => {
      answer(false);
      await Promise.resolve();
    });
    expect(field).toHaveValue('Hello all');
    await userEvent.type(field, '{Escape}');
    expect(await screen.findByRole('dialog', { name: 'Discard your text?' })).toBeInTheDocument();
    expect(onCancel).not.toHaveBeenCalled();
    await userEvent.click(screen.getByRole('button', { name: 'Discard' }));
    await vi.waitFor(() => expect(onCancel).toHaveBeenCalledOnce());
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('closes at once while its text is not changed', async () => {
    const onCancel = vi.fn();
    const { field } = renderComposer({ text: typedText('Hello'), submitLabel: 'Save', onCancel });
    await userEvent.type(field, '{Escape}');
    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(onCancel).toHaveBeenCalledTimes(2);
  });
});

/*
 * jsdom has no layout: the test says where the field is
 */
describe('a window that gets lower', () => {
  const HEIGHT = window.innerHeight;
  const resizeTo = (height: number) => {
    window.innerHeight = height;
    fireEvent(window, new Event('resize'));
  };
  afterEach(() => {
    window.innerHeight = HEIGHT;
  });

  // The time, for what comes soon after a change of the window and what comes later
  let time = 0;
  const scrollAfter = (ms: number) => {
    time += ms;
    fireEvent.scroll(window);
  };
  const open = (pointer: 'fine' | 'coarse', height: number) => {
    time = 0;
    vi.spyOn(performance, 'now').mockImplementation(() => time);
    const place = { top: height - 60, bottom: height - 10 };
    stubPointer(pointer);
    window.innerHeight = height;
    const shown = vi.spyOn(Element.prototype, 'scrollIntoView').mockImplementation(() => undefined);
    const { field } = renderComposer({ onCancel: () => undefined });
    vi.spyOn(field, 'getBoundingClientRect').mockImplementation(() => place as DOMRect);
    act(() => field.focus());
    shown.mockClear();
    return { field, shown, putAt: (top: number) => Object.assign(place, { top, bottom: top + 50 }) };
  };

  it.each([
    ['the keyboard of a phone', 'coarse', 740, 400],
    ['a tablet that turns, and stays high', 'coarse', 1100, 700],
    ['a low window of a computer', 'fine', 700, 400],
  ] as const)('shows the field, and the buttons of an edit with it: %s', (_case, pointer, from, to) => {
    const { field, shown } = open(pointer, from);
    resizeTo(to);
    const form = field.closest('[data-edits-message]') as HTMLElement;
    expect(within(form).getByRole('button', { name: 'Cancel' })).toBeInTheDocument();
    expect(shown.mock.contexts).toEqual([form]);
    expect(shown).toHaveBeenCalledWith({ block: 'nearest' });
  });

  it('shows the field alone in a window that is lower than the form', () => {
    const { field, shown } = open('coarse', 740);
    vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(161);
    resizeTo(160);
    expect(shown.mock.contexts).toEqual([field]);
  });

  it.each([
    ['a higher window', 'coarse', 400, 740],
    ['the same height, and another width', 'coarse', 400, 400],
    ['the address bar of a phone', 'coarse', 740, 680],
    ['a window of a computer that stays high', 'fine', 1000, 600],
    ['a window of a computer that stays a little over 480 px', 'fine', 700, 500],
  ] as const)('moves nothing for %s', (_case, pointer, from, to) => {
    const { shown } = open(pointer, from);
    resizeTo(to);
    expect(shown).not.toHaveBeenCalled();
  });

  it('counts what the window lost in small steps, from its highest', () => {
    const { shown } = open('coarse', 600);
    [740, 700, 660].forEach(resizeTo);
    expect(shown).not.toHaveBeenCalled();
    resizeTo(630);
    expect(shown).toHaveBeenCalledTimes(1);
  });

  it('shows a field that the layout of the lower window puts far down: a phone that turns with its keyboard open', () => {
    const { shown, putAt } = open('coarse', 400);
    putAt(438);
    resizeTo(190);
    expect(shown).toHaveBeenCalledTimes(1);
  });

  it('follows each further loss, also while the scroll to the field still runs', () => {
    const { shown, putAt } = open('coarse', 740);
    resizeTo(640);
    putAt(700);
    scrollAfter(60);
    resizeTo(540);
    expect(shown).toHaveBeenCalledTimes(2);
    // A row of words over the keyboard
    resizeTo(495);
    expect(shown).toHaveBeenCalledTimes(3);
  });

  it.each([
    ['the window got higher', () => resizeTo(740)],
    ['the member scrolled', () => scrollAfter(600)],
  ])('does not follow a small loss any more when %s', (_case, change) => {
    const { shown, putAt } = open('coarse', 740);
    resizeTo(400);
    putAt(340);
    change();
    shown.mockClear();
    resizeTo(window.innerHeight - 40);
    expect(shown).not.toHaveBeenCalled();
  });

  it.each([
    ['under the window', 900],
    ['above it', -80],
  ])('leaves the place of a member who scrolled away from the field: %s', (_case, top) => {
    const { shown, putAt } = open('coarse', 740);
    putAt(top);
    scrollAfter(600);
    resizeTo(400);
    expect(shown).not.toHaveBeenCalled();
  });

  it('moves nothing for a member who does not write', () => {
    const { field, shown } = open('coarse', 740);
    act(() => field.blur());
    resizeTo(660);
    act(() => field.focus());
    // What the window lost before does not count
    resizeTo(620);
    expect(shown).not.toHaveBeenCalled();
  });

  it.each(['resize', 'scroll'])('listens as long as the field is there: %s', (event) => {
    const [add, remove] = [vi.spyOn(window, 'addEventListener'), vi.spyOn(window, 'removeEventListener')];
    stubPointer('coarse');
    const { unmount } = renderComposer();
    const listeners = add.mock.calls.filter(([type]) => type === event).map(([, listener]) => listener);
    expect(listeners).not.toHaveLength(0);
    unmount();
    const gone = remove.mock.calls.filter(([type]) => type === event).map(([, listener]) => listener);
    expect(gone).toEqual(expect.arrayContaining(listeners));
  });
});

describe('the text of the field (#1582)', () => {
  it.each([
    ['after the sent text', ' and two', 'and two'],
    ['on a new line', '{Shift>}{Enter}{/Shift}two', 'two'],
    ['before the sent text', '{Home}Zero, ', 'Zero, One'],
  ])('keeps what the member typed while the message is sent: %s', async (_case, typed, left) => {
    let answer: (saved: boolean) => void = () => undefined;
    const onTypingChange = vi.fn();
    const { field } = renderComposer({ onSend: () => new Promise((resolve) => (answer = resolve)), onTypingChange });
    await userEvent.type(field, 'One{Enter}');
    await userEvent.keyboard(typed);

    await act(async () => answer(true));

    expect(field).toHaveValue(left);
    expect(field).toHaveFocus();
    expect(onTypingChange).toHaveBeenLastCalledWith(true);
  });

  it.each([
    ['goes in the text', null, 'Look:\n![A beach](/storage/uploads/a.webp)\n'],
    ['never goes over what the member typed since then', 'New words', 'New words'],
  ])('an image that ends after the field is gone %s', async (_case, typedSince, left) => {
    URL.createObjectURL = vi.fn(() => 'blob:a');
    URL.revokeObjectURL = vi.fn();
    let end: () => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.uploads, 'image').mockReturnValue(
      new Promise((resolve) => {
        end = () => resolve({ ok: true, message: '', data: { url: '/storage/uploads/a.webp' } } as never);
      }),
    );
    const text = typedText('Look:');
    const { container, unmount } = render(
      <AppDataProvider>
        <ChatComposer id="composer" communityCuid="c1" label="Message General" onSend={vi.fn()} text={text} />
      </AppDataProvider>,
    );
    const field = screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Message General' });
    await userEvent.click(field);
    field.setSelectionRange(5, 5);
    const file = new File(['a'], 'a.png', { type: 'image/png' });
    await userEvent.upload(container.querySelector('input[type=file]') as HTMLInputElement, file);
    await userEvent.type(screen.getByRole('textbox', { name: /describ|alt/i }), 'A beach');
    await userEvent.click(screen.getByRole('button', { name: /^Insert/ }));
    unmount();
    if (typedSince) {
      text.set(typedSince);
    }

    await act(async () => end());

    expect(text.get()).toBe(left);
  });

  it('is empty once the message is sent, and stays when the send is refused', async () => {
    const onTypingChange = vi.fn();
    const onSend = vi.fn(() => Promise.resolve(false));
    const { field } = renderComposer({ onSend, onTypingChange });
    await userEvent.type(field, 'One{Enter}');
    expect(field).toHaveValue('One');

    onSend.mockResolvedValue(true);
    await userEvent.keyboard('{Enter}');

    expect(field).toHaveValue('');
    expect(onTypingChange).toHaveBeenLastCalledWith(false);
  });
});

describe('the buttons of an edit (#1582)', () => {
  it('are the last row with little room, under the messages of the application; the field has its own row', () => {
    renderComposer({ onCancel: vi.fn(), submitLabel: 'Save' });

    const cancel = screen.getByRole('button', { name: 'Cancel' });
    const buttons = cancel.parentElement;
    expect(buttons).toContainElement(screen.getByRole('button', { name: 'Save' }));
    // jsdom has no layout: the hint is in row 2, and nothing is under row 3
    expect(buttons).toHaveClass('compact-editor:row-start-3');
    expect(document.getElementById('composer-hint')).toHaveClass('compact-editor:row-start-2');
    expect(buttons?.closest('[data-edits-message]')).toContainElement(screen.getByRole('textbox'));
  });

  it('are 44 px high with little room, like "Send": a finger presses them', () => {
    renderComposer({ onCancel: vi.fn(), submitLabel: 'Save' });

    // 32 px from md up only, and never with little room (a thread is narrow on a large screen too)
    expect(screen.getByRole('button', { name: 'Cancel' })).toHaveClass('h-11', 'md:h-8', 'compact-editor:h-11');
    expect(screen.getByRole('button', { name: 'Save' })).toHaveClass('compact-editor:h-11', 'compact-editor:min-w-11');
  });

  it.each([
    [
      'an edit',
      { onCancel: vi.fn(), submitLabel: 'Save' },
      ['grid-rows-[auto_minmax(0,1fr)_auto]', 'compact-editor:grid-rows-[minmax(0,1fr)_auto_auto]'],
    ],
    ['a new message', {}, ['grid-rows-[minmax(0,1fr)]']],
  ])('stay in view under a long text of %s: only the field gets lower, and scrolls', (_case, props, rows) => {
    const { field } = renderComposer(props);

    const cell = field.closest('.overflow-y-auto');
    expect(cell).toHaveClass('min-h-0', 'self-stretch');
    expect(cell?.parentElement).toHaveClass('min-h-0', ...rows);
    // The buttons are out of the part that scrolls
    screen.getAllByRole('button', { name: /^(Cancel|Save|Send)$/ }).forEach((button) => expect(cell).not.toContainElement(button));
    const composer = cell?.parentElement?.parentElement;
    expect(composer).toHaveClass('flex', 'flex-col', 'max-h-[70%]');
    expect(composer).not.toHaveClass('overflow-y-auto');
  });

  it('has no "Cancel" and no mark for a new message, whose "Send" is in the row of the field', () => {
    renderComposer();

    expect(screen.queryByRole('button', { name: 'Cancel' })).not.toBeInTheDocument();
    expect(document.querySelector('[data-edits-message]')).toBeNull();
    expect(screen.getByRole('button', { name: 'Send' }).parentElement).toHaveClass('compact-editor:row-start-1');
  });
});

describe('the end of a send (#1582)', () => {
  it('leaves the focus in the other field that the member went on to', async () => {
    let answer: (saved: boolean) => void = () => undefined;
    const { field } = renderComposer({ onSend: () => new Promise((resolve) => (answer = resolve)) });
    const other = document.body.appendChild(document.createElement('input'));
    await userEvent.type(field, 'One{Enter}');
    other.focus();

    await act(async () => answer(true));

    expect(field).toHaveValue('');
    expect(other).toHaveFocus();
    other.remove();
  });
});

describe('the field out of view (#1582)', () => {
  it('keeps its text while another form is in its place', async () => {
    const props = { id: 'composer', communityCuid: 'c1', label: 'Message General', onSend: vi.fn(() => Promise.resolve(true)) };
    const tree = (hidden: boolean) => (
      <AppDataProvider>
        <ChatComposer {...props} hidden={hidden} />
      </AppDataProvider>
    );
    const { rerender } = render(tree(false));
    await userEvent.type(screen.getByRole('textbox', { name: 'Message General' }), 'A draft');

    rerender(tree(true));
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Send' })).not.toBeInTheDocument();

    rerender(tree(false));
    expect(screen.getByRole('textbox', { name: 'Message General' })).toHaveValue('A draft');
  });
});

describe('what Enter does (#1582)', () => {
  it('with a mouse: Enter sends, Shift+Enter adds a line', async () => {
    stubPointer('fine');
    const { onSend, field } = renderComposer({ onEditLast: vi.fn() });
    expect(field).toHaveAccessibleDescription('Enter sends, Shift+Enter adds a line, Up arrow edits your last message.');
    expect(field).toHaveAttribute('enterkeyhint', 'send');

    await userEvent.type(field, 'One{Shift>}{Enter}{/Shift}two');
    expect(onSend).not.toHaveBeenCalled();
    await userEvent.type(field, '{Enter}');

    expect(onSend).toHaveBeenCalledExactlyOnceWith('One\ntwo');
  });

  it('with a finger: Enter adds a line, the button sends', async () => {
    stubPointer('coarse');
    const { onSend, field } = renderComposer({ onEditLast: vi.fn() });
    expect(field).toHaveAccessibleDescription('Enter adds a line, the button sends. On a keyboard, Ctrl+Enter or Cmd+Enter sends.');
    expect(field).toHaveAttribute('enterkeyhint', 'enter');

    await userEvent.type(field, 'One{Enter}two');
    expect(field).toHaveValue('One\ntwo');
    expect(onSend).not.toHaveBeenCalled();
    await userEvent.click(screen.getByRole('button', { name: 'Send' }));

    expect(onSend).toHaveBeenCalledExactlyOnceWith('One\ntwo');
  });

  it.each([
    ['fine', 'Control'],
    ['fine', 'Meta'],
    ['coarse', 'Control'],
    ['coarse', 'Meta'],
  ] as const)('with a %s pointer, %s+Enter sends', async (pointer, key) => {
    stubPointer(pointer);
    const { onSend, field } = renderComposer();

    await userEvent.type(field, `Hello{${key}>}{Enter}{/${key}}`);

    expect(onSend).toHaveBeenCalledExactlyOnceWith('Hello');
  });

  it('follows the pointer when it changes: a mouse is connected to a tablet', () => {
    const changePointer = stubPointer('coarse');
    const { field } = renderComposer();

    changePointer('fine');

    expect(field).toHaveAccessibleDescription('Enter sends, Shift+Enter adds a line.');
    expect(field).toHaveAttribute('enterkeyhint', 'send');
  });

  it.each([
    ['isComposing', { isComposing: true }],
    // The Enter that ends a word in Safari
    ['the key code 229', { keyCode: 229 }],
  ])('sends nothing and cancels nothing while an input method composes a word: %s', (_case, composing) => {
    stubPointer('fine');
    const onCancel = vi.fn();
    const { onSend, field } = renderComposer({ text: typedText('Hello'), onCancel });

    fireEvent.keyDown(field, { key: 'Enter', ...composing });
    fireEvent.keyDown(field, { key: 'Escape', ...composing });
    expect(onSend).not.toHaveBeenCalled();
    expect(onCancel).not.toHaveBeenCalled();

    fireEvent.keyDown(field, { key: 'Escape' });
    expect(onCancel).toHaveBeenCalledOnce();
  });

  it.each(['fine', 'coarse'] as const)(
    'with a %s pointer, picks the member of an open list of mentions, and sends nothing',
    async (pointer) => {
      stubPointer(pointer);
      vi.spyOn(knowiiApiClient.communities.members, 'search').mockResolvedValue({
        ok: true,
        message: '',
        data: [{ cuid: 'ada', username: 'ada', name: 'Ada Lovelace' }],
      });
      const { onSend, field } = renderComposer();

      await userEvent.type(field, 'Hi @ad');
      await screen.findByRole('option', { name: /ada/ });
      await userEvent.keyboard('{Enter}');

      expect(field).toHaveValue('Hi @ada ');
      expect(onSend).not.toHaveBeenCalled();
    },
  );

  it('says less of the hint with little room, and nothing with a finger: the Enter key of the phone says it', async () => {
    const changePointer = stubPointer('fine');
    renderComposer({ onEditLast: vi.fn() });
    const hint = document.getElementById('composer-hint');
    expect(hint).not.toHaveClass('compact-editor:sr-only');
    expect(screen.getByText(/Up arrow edits/)).toHaveClass('compact-editor:sr-only');

    changePointer('coarse');
    expect(hint).toHaveClass('compact-editor:sr-only');
    // What is missing shows at each width
    await userEvent.click(screen.getByRole('button', { name: 'Add a video' }));
    await userEvent.type(screen.getByRole('textbox', { name: /^Video address/ }), 'https://youtu.be/x');
    expect(hint).not.toHaveClass('compact-editor:sr-only');
    expect(hint).toHaveTextContent(/^Insert the video or remove it, then send\.$/);
    expect(hint).toContainElement(screen.getAllByRole('status').find((status) => status.textContent !== '') as HTMLElement);
  });

  it('says "saves" for an edit', () => {
    stubPointer('fine');
    const { field } = renderComposer({ onCancel: vi.fn(), submitLabel: 'Save' });

    expect(field).toHaveAccessibleDescription('Enter saves, Shift+Enter adds a line, Escape cancels.');
  });
});

describe('a reload (#1595)', () => {
  const reload = () => {
    const event = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(event);
    return event.defaultPrevented;
  };

  it('asks before it loses a message', async () => {
    const { field } = renderComposer();
    expect(reload()).toBe(false);

    await userEvent.type(field, 'Hello');
    expect(reload()).toBe(true);

    await userEvent.click(screen.getByRole('button', { name: 'Send' }));
    expect(field).toHaveValue('');
    expect(reload()).toBe(false);
  });

  it('asks nothing for an edit that changed nothing', async () => {
    const { field } = renderComposer({ text: typedText('Hello'), onCancel: vi.fn() });
    expect(reload()).toBe(false);

    await userEvent.type(field, ' there');
    expect(reload()).toBe(true);
  });

  it('leaves the focus in the description of an image that the member chose while the message was on its way (#1581)', async () => {
    let end: (isSent: boolean) => void = () => undefined;
    URL.createObjectURL = () => 'blob:a';
    URL.revokeObjectURL = () => undefined;
    const { container } = render(
      <AppDataProvider>
        <ChatComposer id="m" communityCuid="c" label="Message General" onSend={() => new Promise((resolve) => (end = resolve))} />
      </AppDataProvider>,
    );
    await userEvent.type(screen.getByRole('textbox', { name: 'Message General' }), 'Hello{Enter}');
    await userEvent.upload(
      container.querySelector('input[type=file]') as HTMLInputElement,
      new File(['x'], 'a.png', { type: 'image/png' }),
    );
    const description = screen.getByRole('textbox', { name: /^Image description/ });
    await waitFor(() => expect(description).toHaveFocus());
    await userEvent.keyboard('A tr');

    await act(async () => end(true));
    await userEvent.keyboard('ee');
    expect(description).toHaveValue('A tree');
    expect(screen.getByRole('textbox', { name: 'Message General' })).toHaveValue('');
  });
});
