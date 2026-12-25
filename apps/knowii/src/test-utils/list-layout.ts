import { act } from '@testing-library/react';
import { vi } from 'vitest';

export interface ListLayout {
  /**
   * The height of what the lists hold: a number, or a function of the element
   */
  scrollHeight: number | ((element: HTMLElement) => number);
  clientHeight: number;
  /**
   * What the running observers watch, one list of elements per observer
   */
  observed: () => Element[][];
  /**
   * Says to the observers that a size changed: `clientHeight` first, when it is given
   */
  resize: (clientHeight?: number) => void;
  restore: () => void;
}

/**
 * jsdom has no layout: gives sizes to the lists that scroll, and a ResizeObserver that runs when the test says so. The test
 * calls `restore()` at its end. A position is not limited to the end of the list, as it is in a
 * browser.
 */
export function stubListLayout(scrollHeight: ListLayout['scrollHeight'], clientHeight: number): ListLayout {
  const originalObserver = globalThis.ResizeObserver;
  const observers = new Set<{ targets: Element[]; run: () => void }>();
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
  const layout: ListLayout = {
    scrollHeight,
    clientHeight,
    observed: () => [...observers].map((observer) => observer.targets),
    resize: (height = layout.clientHeight) => {
      layout.clientHeight = height;
      act(() => observers.forEach((observer) => observer.run()));
    },
    restore: () => {
      globalThis.ResizeObserver = originalObserver;
      heights.forEach((spy) => spy.mockRestore());
    },
  };
  const heights = [
    vi.spyOn(HTMLElement.prototype, 'scrollHeight', 'get').mockImplementation(function (this: HTMLElement) {
      return typeof layout.scrollHeight === 'number' ? layout.scrollHeight : layout.scrollHeight(this);
    }),
    vi.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockImplementation(() => layout.clientHeight),
  ];
  return layout;
}

/**
 * Gives each message of a list its place too: under the messages before it, less the scroll of the list. Restore it with
 * `vi.restoreAllMocks()`
 */
export function stubMessagePlaces(list: () => HTMLElement, heightOf: (message: Element) => number, listHeight: number): void {
  vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
    if (this.tagName !== 'ARTICLE' || !list().contains(this)) {
      return { top: 0, bottom: listHeight } as DOMRect;
    }
    const messages = [...list().querySelectorAll('article')];
    const above = messages.slice(0, messages.indexOf(this)).reduce((sum, item) => sum + heightOf(item), 0);
    const top = above - list().scrollTop;
    return { top, bottom: top + heightOf(this) } as DOMRect;
  });
}
