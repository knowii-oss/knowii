import { useRef } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen } from '@testing-library/react';
import { stubListLayout } from '@/test-utils/list-layout';
import { ROOM_HEIGHT, useRoomTop } from './use-room-top';

function Page() {
  const room = useRef<HTMLDivElement>(null);
  useRoomTop(room);
  return (
    <div>
      <header>Banner</header>
      <main>
        <h1>General</h1>
        <div ref={room} data-testid="room" />
      </main>
    </div>
  );
}

const roomTop = () => screen.getByTestId('room').style.getPropertyValue('--room-top');

describe('the height of a room (#1598)', () => {
  let layout: ReturnType<typeof stubListLayout>;
  let top = 311.4;
  const start = () => {
    layout = stubListLayout(0, 0);
    vi.stubGlobal('requestAnimationFrame', (run: FrameRequestCallback) => {
      run(0);
      return 0;
    });
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(() => ({ top }) as DOMRect);
  };

  afterEach(() => {
    layout.restore();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    window.scrollY = 0;
    top = 311.4;
  });

  it('is the rest of the window under its place in the page, with a smallest height', () => {
    start();
    render(<Page />);

    expect(roomTop()).toBe('311px');
    // jsdom has no layout: the classes are what a test can see
    expect(ROOM_HEIGHT.split(' ')).toEqual([
      'h-[calc(100dvh-var(--room-top,30dvh)-1rem)]',
      'min-h-88',
      'chat-end:min-h-64',
      'md:[container:room/size]',
    ]);
  });

  it('follows what is above the room, and not the scroll of the page', () => {
    start();
    render(<Page />);

    // The title and the banner are watched, with everything around them
    expect(layout.observed().flat()).toEqual(
      expect.arrayContaining([screen.getByRole('heading'), screen.getByText('Banner'), screen.getByRole('main')]),
    );
    top = 351;
    layout.resize();
    expect(roomTop()).toBe('351px');

    top = 151;
    act(() => {
      window.scrollY = 200;
    });
    layout.resize();
    expect(roomTop()).toBe('351px');
  });
});
