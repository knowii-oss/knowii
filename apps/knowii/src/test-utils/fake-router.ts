import { act } from '@testing-library/react';
import { vi } from 'vitest';

type Listener = (event: { detail: { visit: { async: boolean } } }) => void;

const listeners = new Set<Listener>();

/**
 * The parts of the Inertia router that the address of a chat uses, without an application: `replace` writes the address in
 * the history of the browser. `main.spec.tsx` has the real router. In a spec:
 * `vi.mock('@inertiajs/react', async (original) => ({ ...(await original<object>()), router: (await import('@/test-utils/fake-router')).fakeRouter }))`
 */
export const fakeRouter = {
  replace: vi.fn(({ url }: { url: string }) => window.history.replaceState({ page: {} }, '', url)),
  visit: vi.fn(),
  cancelAll: vi.fn(),
  decryptHistory: vi.fn(() => Promise.resolve({})),
  on: vi.fn((_event: string, listener: Listener) => {
    listeners.add(listener);
    return vi.fn(() => listeners.delete(listener));
  }),
};

/**
 * A visit of the same page that keeps it on the screen: a link to it, with or without a thread
 */
export const visitSamePage = (url: string) =>
  act(async () => {
    window.history.pushState({ page: {} }, '', url);
    listeners.forEach((listener) => listener({ detail: { visit: { async: false } } }));
  });

/**
 * "Back" or "Forward": jsdom moves in its history a little later, as a browser does. The entries have different addresses
 */
export const goInHistory = (steps: number) =>
  act(async () => {
    const before = window.location.href;
    window.history.go(steps);
    await vi.waitUntil(() => window.location.href !== before);
    // The listeners run after the change of the address
    await new Promise((resolve) => setTimeout(resolve, 0));
  });
