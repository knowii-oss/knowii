import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useEffect, useLayoutEffect } from 'react';
import { fireEvent, render, screen } from '@testing-library/react';
import type { ListLayout } from '@/test-utils/list-layout';
import { stubListLayout } from '@/test-utils/list-layout';
import { useStickToBottom } from './use-stick-to-bottom';

let layout: ListLayout;
const resizeTo = (clientHeight: number) => layout.resize(clientHeight);

beforeEach(() => {
  layout = stubListLayout(1000, 400);
});

afterEach(() => {
  vi.restoreAllMocks();
  layout.restore();
});

let reveal: (id: string) => void;

function List({ count, kept = null, shown = true }: { count: number; kept?: string | null; shown?: boolean }) {
  const { attachList, onScroll, reveal: revealIt } = useStickToBottom(count, kept);
  useEffect(() => {
    reveal = revealIt;
  }, [revealIt]);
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

const placeKept = (top: number, height: number) =>
  vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
    const [start, size] = ['kept', 'outside'].includes(this.id) ? [top, height] : [100, 400];
    return { top: start, bottom: start + size, height: size } as DOMRect;
  });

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
    expect(layout.observed()).toEqual([[list(), ...list().children]]);

    layout.scrollHeight = 1300;
    resizeTo(400);

    expect(list().scrollTop).toBe(1300);
  });

  it('stays at the bottom when messages get higher one after the other: the scroll event of a move comes late', () => {
    render(<List count={1} />);
    scrollTo(600);

    // The list moves to the bottom, and the next images load before the event of that move
    layout.scrollHeight = 1200;
    resizeTo(400);
    layout.scrollHeight = 1800;
    fireEvent.scroll(list());
    resizeTo(400);

    expect(list().scrollTop).toBe(1800);
  });

  it('leaves the bottom when the reader scrolls up, and comes back to it with the reader', () => {
    const { rerender } = render(<List count={1} />);
    scrollTo(600);
    scrollTo(300);
    // Down again, not to the bottom
    scrollTo(400);
    rerender(<List count={2} />);
    expect(list().scrollTop).toBe(400);

    scrollTo(550);
    rerender(<List count={3} />);
    expect(list().scrollTop).toBe(1000);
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
    expect(layout.observed()).toHaveLength(0);

    rerender(<List count={1} />);
    expect(layout.observed()).toHaveLength(1);
    resizeTo(300);
    expect(list().scrollTop).toBe(1000);

    unmount();
    expect(layout.observed()).toHaveLength(0);
  });

  describe('with an element to keep in view', () => {
    // The list shows 100 to 500 px of the window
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

    it('leaves the list where the element is once it is not kept any more', () => {
      const { rerender } = render(<List count={1} />);
      scrollTo(600);
      placeKept(-200, 50);
      rerender(<List count={1} kept="kept" />);
      expect(list().scrollTop).toBe(300);
      fireEvent.scroll(list());

      rerender(<List count={1} />);

      expect(list().scrollTop).toBe(300);
    });

    it('goes back to the bottom after it when it did not take the list away: messages came meanwhile', () => {
      const { rerender } = render(<List count={1} />);
      scrollTo(600);
      placeKept(200, 50);
      rerender(<List count={1} kept="kept" />);
      layout.scrollHeight = 1400;
      rerender(<List count={2} kept="kept" />);
      expect(list().scrollTop).toBe(600);

      rerender(<List count={2} />);

      expect(list().scrollTop).toBe(1400);
    });

    it('lets the reader scroll away from it: a message that comes does not bring them back', () => {
      const { rerender } = render(<List count={1} kept="kept" />);
      scrollTo(600);
      placeKept(520, 50);
      scrollTo(200);

      rerender(<List count={2} kept="kept" />);
      resizeTo(200);

      expect(list().scrollTop).toBe(200);
    });
  });

  describe('an element to show while the list changes its size', () => {
    it('stays in view for each change of size, and the next message brings the bottom back', () => {
      const { rerender } = render(<List count={1} />);
      scrollTo(600);
      placeKept(-150, 50);

      reveal('kept');
      expect(list().scrollTop).toBe(750);
      resizeTo(300);
      expect(list().scrollTop).toBe(750);

      rerender(<List count={2} />);
      expect(list().scrollTop).toBe(1000);
    });

    it('is left alone once the reader scrolls', () => {
      render(<List count={1} />);
      scrollTo(600);
      placeKept(-150, 50);
      reveal('kept');

      scrollTo(300);
      resizeTo(300);

      expect(list().scrollTop).toBe(300);
    });
  });
});

describe('keepPlace (#1849)', () => {
  let keepPlace: () => void;
  // The place of each message in the page, by id. The list shows from 100 to 500
  let tops: Record<string, number>;
  // The position of the list at each change of the page, before the browser paints it
  let painted: number[];

  function Rows({ ids, line = null }: { ids: string[]; line?: string | null }) {
    const { attachList, onScroll, keepPlace: keep } = useStickToBottom(ids);
    useEffect(() => {
      keepPlace = keep;
    }, [keep]);
    useLayoutEffect(() => {
      painted.push(list().scrollTop);
    });
    return (
      <div role="log" aria-label="List" ref={attachList} onScroll={onScroll}>
        <ol>
          {ids.map((id) => (
            <li key={id}>
              {line === id && <p>New messages</p>}
              <article id={id}>{id}</article>
            </li>
          ))}
        </ol>
      </div>
    );
  }

  beforeEach(() => {
    painted = [];
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
      const top = this.tagName === 'ARTICLE' ? (tops[this.id] ?? 0) : 100;
      return { top, bottom: top + (this.tagName === 'ARTICLE' ? 100 : 400) } as DOMRect;
    });
  });

  it('keeps the first message in view at its place when the messages over it get higher', () => {
    tops = { a: -50, b: 90, c: 190 };
    const { rerender } = render(<Rows ids={['a', 'b', 'c']} />);
    scrollTo(300);

    keepPlace();
    tops = { a: -50, b: 160, c: 260 };
    rerender(<Rows ids={['a', 'b', 'c', 'd']} line="b" />);

    expect(list().scrollTop).toBe(370);
  });

  it('keeps the next one that shows when the first one goes away', () => {
    tops = { a: -50, b: 90, c: 190 };
    const { rerender } = render(<Rows ids={['a', 'b', 'c']} />);
    scrollTo(300);

    keepPlace();
    tops = { c: 110 };
    rerender(<Rows ids={['c', 'd']} />);

    expect(list().scrollTop).toBe(220);
  });

  it('goes to the start of the list when no message of the view stays', () => {
    tops = { a: 120, b: 220, z: 100 };
    const { rerender } = render(<Rows ids={['a', 'b']} />);
    scrollTo(300);

    keepPlace();
    rerender(<Rows ids={['z']} />);

    expect(list().scrollTop).toBe(0);
  });

  it('never shows the start of the list to a reader at the bottom, also when no message of the view stays', () => {
    tops = { a: 120, b: 220, z: 100 };
    const { rerender } = render(<Rows ids={['a', 'b']} />);
    painted = [];

    keepPlace();
    rerender(<Rows ids={['z']} />);

    expect(painted).toEqual([1000]);
    expect(list().scrollTop).toBe(1000);
  });

  it('leaves a reader at the bottom to the bottom, and counts for one change only', () => {
    tops = { a: 120, b: 220 };
    const { rerender } = render(<Rows ids={['a', 'b']} />);
    keepPlace();
    layout.scrollHeight = 1200;
    rerender(<Rows ids={['a', 'b', 'c']} />);
    expect(list().scrollTop).toBe(1200);

    scrollTo(300);
    keepPlace();
    rerender(<Rows ids={['a', 'b', 'c', 'd']} />);
    tops = { a: 400, b: 500 };
    rerender(<Rows ids={['a', 'b', 'c', 'd', 'e']} />);
    expect(list().scrollTop).toBe(300);
  });
});
