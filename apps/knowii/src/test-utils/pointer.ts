import { act } from '@testing-library/react';
import { vi } from 'vitest';

/**
 * Gives the device a main pointer: a mouse (`fine`) or a finger (`coarse`). The returned function changes it, as when a
 * mouse is connected. The test calls `vi.unstubAllGlobals()` at its end.
 */
export function stubPointer(pointer: 'fine' | 'coarse'): (next: 'fine' | 'coarse') => void {
  const listeners = new Set<() => void>();
  const state = { pointer };
  vi.stubGlobal('matchMedia', (query: string) => ({
    get matches() {
      return query === `(pointer: ${state.pointer})`;
    },
    addEventListener: (_type: string, listener: () => void) => listeners.add(listener),
    removeEventListener: (_type: string, listener: () => void) => listeners.delete(listener),
  }));
  return (next) =>
    act(() => {
      state.pointer = next;
      listeners.forEach((listener) => listener());
    });
}
