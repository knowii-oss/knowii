import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { useStickToBottom } from './use-stick-to-bottom';

// jsdom has no layout: the list gets its sizes here, and the test says when it changes size
const layout = { scrollHeight: 1000, clientHeight: 400 };
const originalObserver = globalThis.ResizeObserver;
const observers = new Set<{ targets: Element[]; run: () => void }>();

function resizeTo(clientHeight: number): void {
  layout.clientHeight = clientHeight;
  act(() => observers.forEach((observer) => observer.run()));
}

beforeEach(() => {
  layout.scrollHeight = 1000;
  layout.clientHeight = 400;
  observers.clear();
  globalThis.ResizeObserver = class {
    private readonly entry: { targets: Element[]; run: () => void };
    constructor(callback: ResizeObserverCallback) {
      this.entry = { targets: [], run: () => callback([], this) };
    }
    observe(target: Element) {
      this.entry.targets.push(target);
      observers.add(this.entry);
    }
    unobserve() {
      // Not needed here
    }
    disconnect() {
      observers.delete(this.entry);
    }
  };
  vi.spyOn(HTMLElement.prototype, 'scrollHeight', 'get').mockImplementation(() => layout.scrollHeight);
  vi.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockImplementation(() => layout.clientHeight);
});

afterEach(() => {
  vi.restoreAllMocks();
  globalThis.ResizeObserver = originalObserver;
});

function List({ count, kept = null, shown = true }: { count: number; kept?: string | null; shown?: boolean }) {
  const { attachList, onScroll } = useStickToBottom(count, kept);
  return shown ? (
    <div role="log" aria-label="List" ref={attachList} onScroll={onScroll}>
      <p id="kept">Kept</p>
    </div>
  ) : null;
}

const list = () => screen.getByRole('log', { name: 'List' });

function scrollTo(top: number): void {
  list().scrollTop = top;
  fireEvent.scroll(list());
}

describe('useStickToBottom (#1582)', () => {
  it('starts at the bottom, and stays there when a message comes', () => {
    const { rerender } = render(<List count={1} />);
    expect(list().scrollTop).toBe(1000);

    layout.scrollHeight = 1200;
    rerender(<List count={2} />);
    expect(list().scrollTop).toBe(1200);
  });

  it('stays at the bottom when the list changes size: the keyboard of a phone opens', () => {
    render(<List count={1} />);
    // The browser gives the last position that shows the end of the list
    scrollTo(600);

    resizeTo(200);

    expect(list().scrollTop).toBe(1000);
  });

  it('stays at the bottom when a message gets higher: an image loads', () => {
    render(<List count={1} />);
    const [observer] = [...observers];
    expect(observer?.targets).toEqual([list(), ...list().children]);

    layout.scrollHeight = 1300;
    resizeTo(400);

    expect(list().scrollTop).toBe(1300);
  });

  it('keeps the place of a reader of older messages, when a message comes and when the list changes size', () => {
    const { rerender } = render(<List count={1} />);
    scrollTo(500);

    resizeTo(200);
    expect(list().scrollTop).toBe(500);

    layout.scrollHeight = 1200;
    rerender(<List count={2} />);
    expect(list().scrollTop).toBe(500);
  });

  it('starts at the bottom again when the list goes and comes back, and watches one list only', () => {
    const { rerender, unmount } = render(<List count={1} />);
    scrollTo(100);
    rerender(<List count={1} shown={false} />);
    expect(observers.size).toBe(0);

    rerender(<List count={1} />);
    expect(observers.size).toBe(1);
    resizeTo(300);
    expect(list().scrollTop).toBe(1000);

    unmount();
    expect(observers.size).toBe(0);
  });

  describe('with an element to keep in view', () => {
    // The list shows 100 to 500 px of the window
    const placeKept = (top: number, height: number) =>
      vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
        const [start, size] = ['kept', 'outside'].includes(this.id) ? [top, height] : [100, 400];
        return { top: start, bottom: start + size, height: size } as DOMRect;
      });

    it.each([
      ['above the list', 40, 50, 440],
      ['under the list', 480, 50, 530],
      ['in view already', 200, 50, 500],
      ['higher than the list: its start shows', 300, 600, 700],
    ])('scrolls the list only, as little as possible: %s', (_case, top, height, expected) => {
      const { rerender } = render(<List count={1} />);
      scrollTo(500);
      placeKept(top, height);

      rerender(<List count={1} kept="kept" />);

      expect(list().scrollTop).toBe(expected);
    });

    it('does not scroll for an element outside the list', () => {
      const { rerender } = render(
        <>
          <p id="outside">Outside</p>
          <List count={1} />
        </>,
      );
      scrollTo(300);
      placeKept(40, 50);

      rerender(
        <>
          <p id="outside">Outside</p>
          <List count={1} kept="outside" />
        </>,
      );

      expect(list().scrollTop).toBe(300);
    });

    it('keeps it in view when the list changes size, also from the bottom', () => {
      render(<List count={1} kept="kept" />);
      placeKept(480, 50);
      scrollTo(600);

      resizeTo(200);

      expect(list().scrollTop).toBe(630);
    });

    it('lets the reader scroll away from it: a message that comes does not bring them back', () => {
      const { rerender } = render(<List count={1} kept="kept" />);
      placeKept(520, 50);
      scrollTo(200);

      rerender(<List count={2} kept="kept" />);
      resizeTo(200);

      expect(list().scrollTop).toBe(200);
    });
  });
});
