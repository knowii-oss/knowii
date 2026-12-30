import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { LeaveGuard, leaveWithoutQuestion, visitLeavesPage } from './LeaveGuard';

type Listener = (event: { detail: { visit: Visit }; defaultPrevented: boolean; preventDefault: () => void }) => void;
interface Visit {
  method: string;
  url: URL;
  data: Record<string, unknown>;
  headers: Record<string, string>;
  replace: boolean;
  preserveState: boolean;
  preserveScroll: boolean;
  preserveUrl: boolean;
  only: string[];
  except: string[];
  reset: string[];
  errorBag: string | null;
  forceFormData: boolean;
  queryStringArrayFormat: 'brackets' | 'indices';
  async: boolean;
  showProgress: boolean;
  fresh: boolean;
}

const inertia = vi.hoisted(() => ({
  listeners: [] as Array<{ type: string; callback: unknown }>,
  visit: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
  router: {
    on: (type: string, callback: unknown) => {
      const entry = { type, callback };
      inertia.listeners.push(entry);
      return () => {
        inertia.listeners = inertia.listeners.filter((listener) => listener !== entry);
      };
    },
    visit: inertia.visit,
  },
}));

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };

function visitOf(changes: Partial<Visit> = {}): Visit {
  return {
    method: 'get',
    url: new URL('/community/atlas/members', window.location.origin),
    data: {},
    headers: {},
    replace: false,
    preserveState: true,
    preserveScroll: false,
    preserveUrl: false,
    only: [],
    except: [],
    reset: [],
    errorBag: null,
    forceFormData: false,
    queryStringArrayFormat: 'brackets',
    async: false,
    showProgress: true,
    fresh: false,
    ...changes,
  };
}

/**
 * A visit of the router as it starts: true when a listener stopped it
 */
function startVisit(visit: Visit = visitOf()): boolean {
  let prevented = false;
  act(() => {
    for (const listener of inertia.listeners.filter((entry) => entry.type === 'before')) {
      (listener.callback as Listener)({ detail: { visit }, defaultPrevented: prevented, preventDefault: () => (prevented = true) });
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
  it('stops a plain link and asks "Discard your changes?", with the focus on "Keep editing"', async () => {
    const { baseElement } = render(<LeaveGuard when={true} />);

    expect(startVisit()).toBe(true);

    expect(await screen.findByRole('dialog', { name: 'Discard your changes?' })).toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Keep editing' })).toHaveFocus());
    expect((await axe.run(baseElement, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('leaveWithoutQuestion() passes, and the next visit is asked again', () => {
    render(<LeaveGuard when={true} />);
    let stopped: boolean | null = null;
    inertia.visit.mockImplementationOnce(() => {
      stopped = startVisit();
    });

    leaveWithoutQuestion('/dashboard', { preserveState: false });

    expect(inertia.visit).toHaveBeenCalledWith('/dashboard', { preserveState: false });
    expect(stopped).toBe(false);
    expect(startVisit()).toBe(true);
  });

  it('asks one question for two forms with changes on one page, and "Discard" leaves both (#1580)', async () => {
    render(
      <>
        <LeaveGuard when={true} />
        <LeaveGuard when={true} />
      </>,
    );
    let stopped: boolean | null = null;
    inertia.visit.mockImplementationOnce(() => {
      stopped = startVisit();
    });

    expect(startVisit()).toBe(true);
    expect(await screen.findAllByRole('dialog', { name: 'Discard your changes?', hidden: true })).toHaveLength(1);
    await userEvent.click(screen.getByRole('button', { name: 'Discard' }));

    expect(inertia.visit).toHaveBeenCalledOnce();
    expect(stopped).toBe(false);
  });

  it('"Keep editing" stays on the page: no visit runs', async () => {
    render(<LeaveGuard when={true} />);

    startVisit();
    await userEvent.click(await screen.findByRole('button', { name: 'Keep editing' }));

    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Discard your changes?' })).toBeNull());
    expect(inertia.visit).not.toHaveBeenCalled();
  });

  it('tells the page that the person chose "Discard", and not "Keep editing"', async () => {
    const onDiscard = vi.fn();
    render(<LeaveGuard when={true} onDiscard={onDiscard} />);

    startVisit();
    await userEvent.click(await screen.findByRole('button', { name: 'Keep editing' }));
    expect(onDiscard).not.toHaveBeenCalled();
    startVisit();
    await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));

    expect(onDiscard).toHaveBeenCalledOnce();
  });

  it('"Discard" goes on with the same plain link, with its options, and without a second question', async () => {
    render(<LeaveGuard when={true} />);

    startVisit(visitOf({ preserveState: true, replace: true }));
    await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));

    expect(inertia.visit).toHaveBeenCalledTimes(1);
    expect(inertia.visit).toHaveBeenCalledWith(
      `${window.location.origin}/community/atlas/members`,
      expect.objectContaining({ method: 'get', preserveState: true, replace: true, only: [], except: [] }),
    );
    // The visit of "Discard" passes
    expect(startVisit()).toBe(false);
  });

  it('"Discard" sends a visit with another method as it was: its method, its data and its headers', async () => {
    render(<LeaveGuard when={true} />);

    const post = visitOf({
      method: 'post',
      url: new URL('/invite', window.location.origin),
      data: { choice: 'join' },
      headers: { 'X-Example': 'yes' },
      preserveScroll: true,
    });
    expect(startVisit(post)).toBe(true);
    await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));

    expect(inertia.visit).toHaveBeenCalledWith(
      `${window.location.origin}/invite`,
      expect.objectContaining({ method: 'post', data: { choice: 'join' }, headers: { 'X-Example': 'yes' }, preserveScroll: true }),
    );
  });

  it('"Log out" stops before it starts, and after "Discard" stays a POST to the address of the log out', async () => {
    render(<LeaveGuard when={true} />);

    expect(startVisit(visitOf({ method: 'post', url: new URL('/logout', window.location.origin) }))).toBe(true);
    expect(inertia.visit).not.toHaveBeenCalled();

    await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));

    expect(inertia.visit).toHaveBeenCalledWith(`${window.location.origin}/logout`, expect.objectContaining({ method: 'post' }));
  });

  it('"Discard" on "Log out" leaves with one question: the full load of the next page gets no question of the browser', async () => {
    render(<LeaveGuard when={true} />);

    startVisit(visitOf({ method: 'post', url: new URL('/logout', window.location.origin) }));
    await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));

    // The answer of the log out loads the next page in full: the browser unloads this page while the visit ends
    expect(unload()).toBe(false);
    const options = inertia.visit.mock.calls[0]?.[1] as { onFinish?: () => void } | undefined;
    act(() => options?.onFinish?.());
    expect(unload()).toBe(false);
  });

  it('"Keep editing" on "Log out" keeps the session and the page: no visit runs, and the question of the browser stays', async () => {
    render(<LeaveGuard when={true} />);

    expect(startVisit(visitOf({ method: 'post', url: new URL('/logout', window.location.origin) }))).toBe(true);
    await userEvent.click(await screen.findByRole('button', { name: 'Keep editing' }));

    expect(inertia.visit).not.toHaveBeenCalled();
    expect(unload()).toBe(true);
    // The next "Log out" asks again
    expect(startVisit(visitOf({ method: 'post', url: new URL('/logout', window.location.origin) }))).toBe(true);
  });

  it.each(['onCancel', 'onNetworkError'] as const)(
    'asks the question of the browser again when the visit of "Discard" ends without leaving (%s)',
    async (callback) => {
      render(<LeaveGuard when={true} />);

      startVisit();
      await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));
      expect(unload()).toBe(false);

      const options = inertia.visit.mock.calls[0]?.[1] as Record<string, (() => void) | undefined> | undefined;
      act(() => {
        options?.[callback]?.();
        options?.['onFinish']?.();
      });
      expect(unload()).toBe(true);
      expect(startVisit()).toBe(true);
    },
  );

  it('asks again, with both questions, after new changes that follow a "Discard"', async () => {
    const { rerender } = render(<LeaveGuard when={true} />);

    startVisit();
    await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));
    rerender(<LeaveGuard when={false} />);
    rerender(<LeaveGuard when={true} />);

    expect(unload()).toBe(true);
  });

  it('lets the partial reload of the navigation pass, and asks for a full visit of the same address, which mounts the page again', () => {
    render(<LeaveGuard when={true} />);
    const here = new URL(window.location.href);

    expect(startVisit(visitOf({ only: ['spaceGroups', 'space'], url: here }))).toBe(false);
    expect(startVisit(visitOf({ except: ['lockScreen'], url: here }))).toBe(false);
    expect(startVisit(visitOf({ url: here, preserveState: false }))).toBe(true);
  });

  it('does not ask about a link to the open page that keeps its state: the tab of the open page (#1580)', () => {
    render(<LeaveGuard when={true} />);
    const here = new URL(window.location.href);

    expect(startVisit(visitOf({ preserveState: true, url: here }))).toBe(false);
    expect(startVisit(visitOf({ preserveState: true, url: new URL('/other', window.location.origin) }))).toBe(true);
    expect(startVisit(visitOf({ preserveState: true, method: 'post', url: here }))).toBe(true);
  });

  it('does not ask about a request whose answer comes back to the page, and asks about a link to the same address (#1580)', () => {
    const { rerender } = render(
      <LeaveGuard when={true} comesBack={['/user/password', `${window.location.origin}/user/profile-information`]} />,
    );
    const to = (method: string, path: string) => startVisit(visitOf({ method, url: new URL(path, window.location.origin) }));

    expect(to('put', '/user/password')).toBe(false);
    expect(to('put', '/user/profile-information')).toBe(false);
    expect(to('get', '/user/password')).toBe(true);
    expect(to('put', '/user')).toBe(true);
    expect(to('put', '/user/password/new')).toBe(true);
    expect(to('post', '/logout')).toBe(true);
    // The question of the browser does not know where the page goes
    expect(unload()).toBe(true);

    // Another list
    rerender(<LeaveGuard when={true} comesBack={['/user']} />);
    expect(to('put', '/user')).toBe(false);
    expect(to('put', '/user/password')).toBe(true);
  });

  it('goes on by itself when the save works while the question is open: nothing is lost any more (#1580)', async () => {
    const onDiscard = vi.fn();
    const { rerender } = render(<LeaveGuard when onDiscard={onDiscard} />);
    expect(startVisit()).toBe(true);
    await screen.findByRole('button', { name: 'Discard' });
    expect(inertia.visit).not.toHaveBeenCalled();

    rerender(<LeaveGuard when={false} onDiscard={onDiscard} />);

    await waitFor(() => expect(inertia.visit).toHaveBeenCalledTimes(1));
    expect(onDiscard).not.toHaveBeenCalled();
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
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

  it('tells a visit that leaves the page from a partial reload', () => {
    expect(visitLeavesPage({ only: [], except: [] })).toBe(true);
    expect(visitLeavesPage({ only: ['space'], except: [] })).toBe(false);
    expect(visitLeavesPage({ only: [], except: ['lockScreen'] })).toBe(false);
  });
});
