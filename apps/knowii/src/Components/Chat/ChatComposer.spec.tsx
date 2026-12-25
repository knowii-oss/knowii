import { afterEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { stubPointer } from '@/test-utils/pointer';
import { ChatComposer } from './ChatComposer';
import type { ChatComposerProps } from './ChatComposer';

afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

function renderComposer(props: Partial<ChatComposerProps> = {}) {
  const onSend = vi.fn(() => Promise.resolve(true));
  render(
    <AppDataProvider>
      <ChatComposer id="composer" communityCuid="c1" label="Message General" onSend={onSend} {...props} />
    </AppDataProvider>,
  );
  return { onSend, field: screen.getByRole('textbox', { name: 'Message General' }) };
}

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

  it('sends nothing while an input method composes a word', () => {
    stubPointer('fine');
    const { onSend, field } = renderComposer({ initialValue: 'Hello' });

    fireEvent.keyDown(field, { key: 'Enter', isComposing: true });

    expect(onSend).not.toHaveBeenCalled();
  });

  it.each(['fine', 'coarse'] as const)(
    'with a %s pointer, picks the member of an open list of mentions, and sends nothing',
    async (pointer) => {
      stubPointer(pointer);
      vi.spyOn(knowiiApiClient.communities.members, 'search').mockResolvedValue([{ cuid: 'ada', username: 'ada', name: 'Ada Lovelace' }]);
      const { onSend, field } = renderComposer();

      await userEvent.type(field, 'Hi @ad');
      await screen.findByRole('option', { name: /ada/ });
      await userEvent.keyboard('{Enter}');

      expect(field).toHaveValue('Hi @ada ');
      expect(onSend).not.toHaveBeenCalled();
    },
  );

  it('says less of the hint with little room, and nothing with a finger: the Enter key of the phone says it', () => {
    const changePointer = stubPointer('fine');
    renderComposer({ onEditLast: vi.fn() });
    const hint = document.getElementById('composer-hint');
    expect(hint).not.toHaveClass('compact-editor:sr-only');
    expect(screen.getByText(/Up arrow edits/)).toHaveClass('compact-editor:sr-only');

    changePointer('coarse');
    expect(hint).toHaveClass('compact-editor:sr-only');
  });

  it('says "saves" for an edit', () => {
    stubPointer('fine');
    const { field } = renderComposer({ onCancel: vi.fn(), submitLabel: 'Save' });

    expect(field).toHaveAccessibleDescription('Enter saves, Shift+Enter adds a line, Escape cancels.');
  });
});
