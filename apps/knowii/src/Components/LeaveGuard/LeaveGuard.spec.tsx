import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { LeaveGuard, visitLeavesPage } from './LeaveGuard';

type BeforeCallback = (event: { detail: { visit: Visit }; preventDefault: () => void }) => void;
interface Visit {
  method: string;
  url: URL;
  only: string[];
  except: string[];
}

const inertia = vi.hoisted(() => ({
  listeners: [] as BeforeCallback[],
  visit: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
  router: {
    on: (_type: string, callback: BeforeCallback) => {
      inertia.listeners.push(callback);
      return () => {
        inertia.listeners = inertia.listeners.filter((listener) => listener !== callback);
      };
    },
    visit: inertia.visit,
  },
}));

const here = () => new URL(window.location.href);

/**
 * An Inertia visit as the router starts it: true when a listener stopped it
 */
function startVisit(changes: Partial<Visit> = {}): boolean {
  const visit: Visit = {
    method: 'get',
    url: new URL('/community/atlas/members', window.location.origin),
    only: [],
    except: [],
    ...changes,
  };
  let prevented = false;
  act(() => {
    for (const listener of inertia.listeners) {
      listener({ detail: { visit }, preventDefault: () => (prevented = true) });
    }
  });
  return prevented;
}

function unload(): boolean {
  const event = new Event('beforeunload', { cancelable: true });
  window.dispatchEvent(event);
  return event.defaultPrevented;
}

afterEach(() => {
  inertia.listeners = [];
  inertia.visit.mockReset();
});

describe('LeaveGuard (#1421, design 6.4 point 7)', () => {
  it('asks "Discard your changes?" before a visit to another page, with the focus on "Keep editing"', async () => {
    const { baseElement } = render(<LeaveGuard when={true} />);

    expect(startVisit()).toBe(true);

    const question = await screen.findByRole('dialog', { name: 'Discard your changes?' });
    expect(question).toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Keep editing' })).toHaveFocus());
    const results = await axe.run(baseElement, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
    expect(results.violations).toEqual([]);
  });

  it('"Keep editing" stays on the page; "Discard" goes on with the visit, without a second question', async () => {
    render(<LeaveGuard when={true} />);

    startVisit();
    await userEvent.click(await screen.findByRole('button', { name: 'Keep editing' }));
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Discard your changes?' })).toBeNull());
    expect(inertia.visit).not.toHaveBeenCalled();

    startVisit();
    await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));
    expect(inertia.visit).toHaveBeenCalledWith(`${window.location.origin}/community/atlas/members`, expect.any(Object));
    // The visit of "Discard" passes
    expect(startVisit()).toBe(false);
  });

  it('lets the reload of the navigation and a reload of the same address pass, and asks for a request that sends data', () => {
    render(<LeaveGuard when={true} />);

    expect(startVisit({ only: ['spaceGroups', 'space'], url: here() })).toBe(false);
    expect(startVisit({ except: ['lockScreen'], url: here() })).toBe(false);
    expect(startVisit({ url: here() })).toBe(false);
    expect(startVisit({ method: 'post', url: new URL('/logout', window.location.origin) })).toBe(true);
  });

  it('asks the standard question of the browser on a reload or a closed tab, only with changes', () => {
    const { rerender, unmount } = render(<LeaveGuard when={true} />);
    expect(unload()).toBe(true);

    rerender(<LeaveGuard when={false} />);
    expect(unload()).toBe(false);
    expect(startVisit()).toBe(false);

    rerender(<LeaveGuard when={true} />);
    unmount();
    expect(unload()).toBe(false);
    expect(inertia.listeners).toEqual([]);
  });

  it('tells a visit that leaves the page from one that keeps it', () => {
    const current = window.location;
    const at = (path: string) => new URL(path, current.origin);

    expect(visitLeavesPage({ method: 'get', url: at('/elsewhere'), only: [], except: [] }, current)).toBe(true);
    expect(visitLeavesPage({ method: 'get', url: at(`${current.pathname}?page=2`), only: [], except: [] }, current)).toBe(true);
    expect(visitLeavesPage({ method: 'get', url: at(current.pathname), only: [], except: [] }, current)).toBe(false);
    expect(visitLeavesPage({ method: 'get', url: at('/elsewhere'), only: ['space'], except: [] }, current)).toBe(false);
  });
});
