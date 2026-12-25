import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { AppDataProvider } from '@knowii/common';
import { ChatComposer } from './ChatComposer';
import type { ChatComposerProps } from './ChatComposer';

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
