import type { ReactNode } from 'react';
import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { Dialog, DropdownMenu, DropdownMenuItem, MarkdownEditor, Select } from '@/Components/ui';
import type { RoomDevices } from './room-devices';
import { useRoomKeys } from './use-room-keys';

const devices = { getState: () => ({ microphone: { on: false } }), turnOn: vi.fn(async () => undefined), turnOff: vi.fn() };
const toggle = vi.fn();

function Room({ children }: { children: ReactNode }) {
  useRoomKeys(devices as unknown as RoomDevices, true, toggle);
  return (
    <div role="dialog" aria-label="The room">
      <h2 id="room-title">Review of the week</h2>
      {children}
    </div>
  );
}
function Editor() {
  const [value, setValue] = useState('');
  return <MarkdownEditor id="text" aria-label="Text" compact value={value} onChange={setValue} renderPreview={vi.fn()} />;
}
const RULES = [
  { value: 'spam', label: 'Spam' },
  { value: 'other', label: 'Other' },
];
const rules = <Select id="rule" aria-label="Rule" options={RULES} value="spam" onChange={vi.fn()} />;
const menu = (
  <DropdownMenu label="What you can do" trigger="⋯">
    <DropdownMenuItem>
      <button>Delete</button>
    </DropdownMenuItem>
  </DropdownMenu>
);
const passes = (ms: number) => act(async () => void (await vi.advanceTimersByTimeAsync(ms)));
const holdSpace = async (target: Element) => {
  fireEvent.keyDown(target, { key: ' ' });
  await passes(1000);
};

/*
 * A key that a field, a dialog, a menu or a list uses is no key of the room (#1933)
 */
describe('the keys of a live room', () => {
  beforeEach(() => vi.useFakeTimers({ shouldAdvanceTime: true }));
  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.clearAllMocks();
  });

  describe('the space bar, held', () => {
    it.each<[string, ReactNode, () => Element]>([
      ['the button of the room', <button key="b">Camera</button>, () => screen.getByRole('button', { name: 'Camera' })],
      [
        'the large view of a shared screen',
        <div key="v" role="dialog" aria-label="Screen" data-room-view="">
          <button>Larger</button>
        </div>,
        () => screen.getByRole('button', { name: 'Larger' }),
      ],
    ])('speaks on %s', async (_, content, target) => {
      render(<Room>{content}</Room>);
      await holdSpace(target());
      expect(devices.turnOn).toHaveBeenCalledOnce();
      fireEvent.keyUp(target(), { key: ' ' });
      expect(devices.turnOff).toHaveBeenCalledOnce();
    });

    it.each<[string, ReactNode, () => Element]>([
      ['a text field', <textarea key="t" aria-label="Text" />, () => screen.getByRole('textbox')],
      [
        'a dialog over the room',
        <Dialog key="d" open onClose={vi.fn()} title="Remove Ben?">
          <button>Remove</button>
        </Dialog>,
        () => screen.getByRole('button', { name: 'Remove' }),
      ],
      ['the button of a list', rules, () => screen.getByRole('button')],
      ['the button of a menu', menu, () => screen.getByRole('button', { name: 'What you can do' })],
    ])('does not speak on %s', async (_, content, target) => {
      render(<Room>{content}</Room>);
      await holdSpace(target());
      expect(devices.turnOn).not.toHaveBeenCalled();
    });

    it('does not speak in an open list, nor when Enter opens it', async () => {
      render(<Room>{rules}</Room>);
      fireEvent.keyDown(screen.getByRole('button'), { key: 'Enter' });
      await passes(1000);
      const list = screen.getByRole('listbox');
      await holdSpace(list);
      expect(devices.turnOn).not.toHaveBeenCalled();
    });

    it('does not speak in an open menu', async () => {
      render(<Room>{menu}</Room>);
      fireEvent.keyDown(screen.getByRole('button', { name: 'What you can do' }), { key: 'ArrowDown' });
      await passes(100);
      await holdSpace(screen.getByRole('menu'));
      expect(devices.turnOn).not.toHaveBeenCalled();
    });
  });

  it('leaves Ctrl+E to a field that makes code with it, and Ctrl+D stays the microphone there', async () => {
    render(
      <Room>
        <Editor />
      </Room>,
    );
    const field = screen.getByRole('textbox');
    fireEvent.keyDown(field, { key: 'e', ctrlKey: true });
    expect(toggle).not.toHaveBeenCalled();
    fireEvent.keyDown(field, { key: 'd', ctrlKey: true });
    expect(toggle).toHaveBeenCalledExactlyOnceWith('microphone');
  });

  it('turns a device on or off once while the keys are held', () => {
    render(
      <Room>
        <button>Camera</button>
      </Room>,
    );
    fireEvent.keyDown(screen.getByRole('button'), { key: 'd', ctrlKey: true });
    fireEvent.keyDown(screen.getByRole('button'), { key: 'd', ctrlKey: true, repeat: true });
    expect(toggle).toHaveBeenCalledExactlyOnceWith('microphone');
  });

  it.each(['d', 'e'])('leaves Ctrl+%s to a text on a Mac, where it moves or deletes, and has it outside a text', (key) => {
    vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15');
    render(
      <Room>
        <input aria-label="Search" />
        <button>Camera</button>
      </Room>,
    );
    // `true`: the browser gets the key
    expect(fireEvent.keyDown(screen.getByRole('textbox'), { key, ctrlKey: true })).toBe(true);
    expect(toggle).not.toHaveBeenCalled();
    fireEvent.keyDown(screen.getByRole('button'), { key, ctrlKey: true });
    expect(toggle).toHaveBeenCalledOnce();
  });

  it('turns the camera on and off with Ctrl+E where nothing else uses it', () => {
    render(
      <Room>
        <input aria-label="Search" />
      </Room>,
    );
    fireEvent.keyDown(screen.getByRole('textbox'), { key: 'e', ctrlKey: true });
    expect(toggle).toHaveBeenCalledExactlyOnceWith('camera');
  });
});
