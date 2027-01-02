import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import axe from 'axe-core';
import type { Paginated, UserProgram } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { userProgramOf } from '@/test-utils/programs';
import MyProgramsPage from './Mine';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { reload: vi.fn(), on: vi.fn(() => () => undefined) },
}));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));
Element.prototype.scrollIntoView = () => undefined;

let previousRoute: unknown;
beforeAll(() => {
  previousRoute = (globalThis as { route?: unknown }).route;
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${[name, ...Object.values(params ?? {})].join('/')}`,
    writable: true,
  });
});
afterAll(() => {
  Object.defineProperty(globalThis, 'route', { value: previousRoute, writable: true });
});
beforeEach(() => vi.restoreAllMocks());

const CHOIR = { cuid: 'c2', name: 'Evening Choir', slug: 'choir' };
const COMPLETED = { next: null, done: 7, completed_at: new Date('2026-12-24T10:00:00Z') };
const pageOf = (items: UserProgram[], total = items.length, offset = 0): Paginated<UserProgram> =>
  ({
    items,
    pagination: {
      limit: 20,
      offset,
      previousOffset: null,
      nextOffset: offset + items.length < total ? offset + items.length : null,
      currentPage: 1,
      pageCount: 1,
      totalCount: total,
    },
  }) as Paginated<UserProgram>;
const viewOf = (
  programs: Paginated<UserProgram>,
  communities: React.ComponentProps<typeof MyProgramsPage>['communities'] = [],
  showCommunity = true,
) => (
  <AppDataProvider>
    <MyProgramsPage programs={programs} showCommunity={showCommunity} communities={communities} />
    <Toaster />
  </AppDataProvider>
);
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;
const mine = knowiiApiClient.users.programs;

describe('"Your programs" (#1868)', () => {
  it('has one press to go on for each program, of every community, and the completed ones closed below', async () => {
    const gone: UserProgram = { is_here: false, cuid: 'p3', community: CHOIR, started_at: new Date('2026-10-03T10:00:00Z') };
    render(
      viewOf(
        pageOf([
          gone,
          userProgramOf(),
          userProgramOf({ cuid: 'p2', title: 'Read music', community: CHOIR }),
          userProgramOf({ cuid: 'p4', title: 'One good page', ...COMPLETED }),
        ]),
      ),
    );

    expect(screen.getByRole('heading', { level: 1, name: 'Your programs' })).toBeInTheDocument();
    const list = within(screen.getByRole('list', { name: 'Your programs' }));
    expect(list.getAllByRole('listitem')).toHaveLength(3);
    // The first one that can go on has the main action
    expect(list.getByRole('link', { name: 'Continue' })).toHaveAttribute('href', '/programs.continue/tests/notes-that-work');
    expect(list.getByRole('link', { name: 'Continue: Read music' })).toHaveAttribute('href', '/programs.continue/choir/notes-that-work');
    expect(list.getByRole('region', { name: 'Read music' })).toHaveTextContent('In Evening Choir');
    expect(list.getByRole('button', { name: 'Leave' })).toBeInTheDocument();
    const fold = screen.getByText('Completed (1)');
    expect(fold.closest('details')).not.toHaveAttribute('open');
    await userEvent.click(fold);
    expect(screen.getByRole('list', { name: 'Completed programs' })).toHaveTextContent('One good page');
    expect(await violations()).toEqual([]);
  });

  it('opens "Completed" when nothing runs, and says no community to a person who is in one', () => {
    render(viewOf(pageOf([userProgramOf(COMPLETED)]), [], false));

    expect(screen.getByText('Completed (1)').closest('details')).toHaveAttribute('open');
    expect(screen.queryByText('Tests')).toBeNull();
    expect(screen.queryByRole('list', { name: 'Your programs' })).toBeNull();
  });

  it('says what a program is to a person who started none, with the way to the programs of their communities', async () => {
    const garden = { cuid: 'c1', name: 'Tests', slug: 'tests', programs_count: 2 };
    const { rerender } = render(viewOf(pageOf([]), [garden, { ...CHOIR, programs_count: 1 }]));
    expect(screen.getByText('You did not start a program yet')).toBeInTheDocument();
    const places = within(screen.getByRole('region', { name: 'Your communities with programs' }));
    expect(places.getAllByRole('link').map((link) => [link.textContent, link.getAttribute('href')])).toEqual([
      ['Tests2 programs', '/programs.index/tests'],
      ['Evening Choir1 program', '/programs.index/choir'],
    ]);
    expect(await violations()).toEqual([]);

    rerender(viewOf(pageOf([]), [garden]));
    expect(screen.queryByRole('region', { name: 'Your communities with programs' })).toBeNull();
    expect(screen.getByRole('link')).toHaveAttribute('href', '/programs.index/tests');

    rerender(viewOf(pageOf([]), []));
    // Nowhere to start a program: the way on is the list of the communities
    expect(screen.getByRole('link', { name: 'See your communities' })).toHaveAttribute('href', '/dashboard');
    expect(screen.getByText(/None of your communities has one yet/)).toBeInTheDocument();
  });

  it('loads more: the focus goes to the first new program, also when "Completed" holds it, and a mark starts the list again', async () => {
    const first = pageOf([userProgramOf()], 3);
    const { rerender } = render(viewOf(first));
    vi.spyOn(mine, 'list').mockResolvedValueOnce({
      ok: true,
      message: '',
      data: pageOf([userProgramOf(), userProgramOf({ cuid: 'p2', title: 'Read music' })], 3, 0),
    });
    await userEvent.click(screen.getByRole('button', { name: 'Load more' }));
    await waitFor(() => expect(screen.getByRole('link', { name: 'Read music' })).toHaveFocus());
    expect(mine.list).toHaveBeenCalledWith(1);
    expect(screen.getByText('1 more loaded')).toHaveAttribute('role', 'status');
    // The one that is there already shows once
    expect(within(screen.getByRole('list', { name: 'Your programs' })).getAllByRole('listitem')).toHaveLength(2);

    vi.mocked(mine.list).mockResolvedValueOnce({
      ok: true,
      message: '',
      data: pageOf([userProgramOf({ cuid: 'p4', ...COMPLETED })], 3, 2),
    });
    await userEvent.click(screen.getByRole('button', { name: 'Load more' }));
    await waitFor(() => expect(screen.getByText('Completed (1)')).toHaveFocus());
    expect(screen.queryByRole('button', { name: 'Load more' })).toBeNull();

    rerender(viewOf(pageOf([userProgramOf({ done: 4 })], 3)));
    expect(screen.queryByText('Read music')).toBeNull();
    expect(screen.getByRole('button', { name: 'Load more' })).toBeInTheDocument();
  });

  describe('when the person comes back to the tab', () => {
    const wait = (ms: number) => vi.advanceTimersByTime(ms);
    const comeBack = () => act(() => void window.dispatchEvent(new Event('focus')));
    beforeEach(() => vi.useFakeTimers({ toFake: ['performance'] }));
    afterEach(() => vi.useRealTimers());

    it('loads the list again, at most once in 10 seconds: the managers can have taken a program back', () => {
      render(viewOf(pageOf([userProgramOf()])));
      comeBack();
      wait(9_999);
      comeBack();
      expect(router.reload).not.toHaveBeenCalled();

      wait(1);
      comeBack();
      comeBack();
      expect(router.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['programs', 'communities', 'cohorts'] }));
      // Nobody asked for it: an answer that failed keeps the page
      const [options] = vi.mocked(router.reload).mock.calls[0] ?? [];
      expect(options?.onHttpException?.({} as never)).toBe(false);
      expect(options?.onNetworkError?.({} as never)).toBe(false);

      wait(10_000);
      act(() => void document.dispatchEvent(new Event('visibilitychange')));
      expect(router.reload).toHaveBeenCalledTimes(2);

      // The tab goes away
      wait(10_000);
      const state = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden');
      act(() => void document.dispatchEvent(new Event('visibilitychange')));
      expect(router.reload).toHaveBeenCalledTimes(2);
      state.mockRestore();
    });

    it('keeps the rows of a "Load more" that came during the read', async () => {
      const row = (cuid: string, title: string) => userProgramOf({ cuid, title });
      render(viewOf(pageOf([row('p1', 'One')], 4)));
      const more = (items: UserProgram[], offset: number) => ({ ok: true as const, message: '', data: pageOf(items, 4, offset) });
      let answer: (result: ReturnType<typeof more>) => void = () => undefined;
      vi.spyOn(mine, 'list').mockResolvedValueOnce(more([row('p2', 'Two')], 1));
      await userEvent.click(screen.getByRole('button', { name: 'Load more' }));
      await screen.findByRole('link', { name: 'Two' });
      vi.mocked(mine.list)
        .mockImplementationOnce(() => new Promise((resolve) => (answer = resolve)))
        .mockResolvedValueOnce(more([row('p3', 'Three')], 2));
      wait(10_000);
      comeBack();
      await userEvent.click(screen.getByRole('button', { name: 'Load more' }));
      await screen.findByRole('link', { name: 'Three' });
      await act(async () => answer(more([row('p1', 'One'), row('p2', 'Two')], 0)));
      expect(screen.getByRole('link', { name: 'Three' })).toBeInTheDocument();
    });

    it('waits for "Load more": its answer would put the rows of before back', async () => {
      let answer: (result: Awaited<ReturnType<typeof mine.list>>) => void = () => undefined;
      const list = vi.spyOn(mine, 'list').mockImplementation(() => new Promise((resolve) => (answer = resolve)));
      render(viewOf(pageOf([userProgramOf()], 3)));
      await userEvent.click(screen.getByRole('button', { name: 'Load more' }));
      wait(10_000);
      comeBack();
      expect(router.reload).not.toHaveBeenCalled();
      await act(async () => answer({ ok: true, message: '', data: pageOf([userProgramOf({ cuid: 'p2', title: 'Read music' })], 3, 1) }));
      expect(await screen.findByRole('link', { name: 'Read music' })).toBeInTheDocument();
      expect(list).toHaveBeenCalledOnce();
    });

    it('keeps the pages of "Load more" and the focus', async () => {
      const [first, second] = [userProgramOf(), userProgramOf({ cuid: 'p2', title: 'Read music' })];
      render(viewOf(pageOf([first], 3)));
      vi.spyOn(mine, 'list').mockResolvedValueOnce({ ok: true, message: '', data: pageOf([second], 3, 1) });
      await userEvent.click(screen.getByRole('button', { name: 'Load more' }));
      const link = await screen.findByRole('link', { name: 'Read music' });
      await waitFor(() => expect(link).toHaveFocus());

      const gone: UserProgram = { is_here: false, cuid: first.cuid, community: CHOIR, started_at: new Date('2026-10-03T10:00:00Z') };
      vi.mocked(mine.list).mockResolvedValueOnce({ ok: true, message: '', data: pageOf([gone, second], 3) });
      wait(10_000);
      comeBack();

      expect(await screen.findByText('This program is not here now.')).toBeInTheDocument();
      expect(mine.list).toHaveBeenLastCalledWith(0, 20);
      expect(router.reload).not.toHaveBeenCalled();
      expect(link).toHaveFocus();
      expect(screen.getByRole('button', { name: 'Load more' })).toBeInTheDocument();
    });
  });

  it('keeps the list and says so when more do not load', async () => {
    vi.spyOn(mine, 'list').mockResolvedValue({
      ok: false,
      status: 500,
      message: 'We could not load your programs. Try again.',
      errors: {},
    });
    render(viewOf(pageOf([userProgramOf()], 2)));
    await userEvent.click(screen.getByRole('button', { name: 'Load more' }));

    expect(await screen.findByText('We could not load your programs. Try again.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Load more' })).toBeInTheDocument();
  });
});
