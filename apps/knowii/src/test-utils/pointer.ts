import { act } from '@testing-library/react';
import { vi } from 'vitest';

export interface Screen {
  /**
   * The main pointer of the device: a mouse (`fine`) or a finger (`coarse`)
   */
  pointer: 'fine' | 'coarse';
  /**
   * The width of the window, for the queries `(min-width: ...px)`
   */
  width: number;
}

/**
 * Gives the page a pointer and a width. The returned function changes them, as when a mouse is connected or the window gets
 * wider. The test calls `vi.unstubAllGlobals()` at its end.
 */
export function stubScreen(screen: Screen): (next: Partial<Screen>) => void {
  const listeners = new Map<(event: { matches: boolean }) => void, string>();
  let now = screen;
  const matches = (query: string) => {
    const minWidth = /^\(min-width: (\d+)px\)$/.exec(query)?.[1];
    return minWidth === undefined ? query === `(pointer: ${now.pointer})` : now.width >= Number(minWidth);
  };
  vi.stubGlobal('matchMedia', (query: string) => ({
    get matches() {
      return matches(query);
    },
    addEventListener: (_type: string, listener: (event: { matches: boolean }) => void) => listeners.set(listener, query),
    removeEventListener: (_type: string, listener: (event: { matches: boolean }) => void) => listeners.delete(listener),
  }));
  return (next) =>
    act(() => {
      now = { ...now, ...next };
      new Map(listeners).forEach((query, listener) => listener({ matches: matches(query) }));
    });
}

/**
 * The pointer alone, on a small screen
 */
export function stubPointer(pointer: Screen['pointer']): (next: Screen['pointer']) => void {
  const change = stubScreen({ pointer, width: 360 });
  return (next) => change({ pointer: next });
}
