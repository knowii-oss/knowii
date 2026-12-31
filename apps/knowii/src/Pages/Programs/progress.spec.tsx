import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import type { ApiResult, Program, ProgramStep } from '@knowii/common';
import { AppDataProvider, knowiiApiClient, REFUSAL_WORDS, refusalWords } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { closedStepOf, followedOf, programOf, PROGRAM_COMMUNITY, programStepOf } from '@/test-utils/programs';
import * as history from '@/history-moves';
import ProgramPage from './Show';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { reload: vi.fn(), visit: vi.fn(), replaceProp: vi.fn(), on: vi.fn() },
}));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));
vi.mock('@/Components/Spaces/CommunityShell', () => ({ CommunityShell: ({ children }: { children: React.ReactNode }) => <>{children}</> }));

// jsdom has no scrolling: the focus helper scrolls the element that gets the focus into view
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

/*
 * The progress of a person on the page of a program (#1864, design 4). The server is a small one: it holds what is done
 */
const { programs } = knowiiApiClient.communities;
const LINK = { type: 'link', url: 'https://example.com/video' } as const;
const steps = [
  programStepOf('a', { title: 'Write one note', minutes: 12 }),
  programStepOf('b', { title: 'Link two notes', type: 'page' }),
  programStepOf('c', { title: 'The video', type: 'link', target: LINK, minutes: 15 }),
  closedStepOf('d', { title: 'Read the guide', type: 'page' }),
  programStepOf('e', { title: 'On a tablet', required: false }),
];
const doneOf = (all: ProgramStep[], cuids: string[]) => all.map((step) => ({ ...step, done: cuids.includes(step.cuid) }));
const good = <T,>(data: T): ApiResult<T> => ({ ok: true, message: 'Done', data });
// What the client gives for each refusal: its own words, never the text of the server (#1595)
const refusal = (status: number) => ({ ok: false as const, status, message: refusalWords(status, NOT_DONE), errors: {} });
const NOT_DONE = 'We could not do this. Try again.';
const LOST = 'Could not reach the server. Check your connection, then try again.';
const bad = { ok: false as const, status: 422, message: 'This program is not published', errors: {} };

const pageOf = (program: Program) => (
  <AppDataProvider>
    <ProgramPage community={PROGRAM_COMMUNITY} spaceGroups={[]} program={program} />
    <Toaster />
  </AppDataProvider>
);
const show = (program: Program) => render(pageOf(program));
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;
// The name of a step is in its row and in the name of its button
const rowOf = (title: string) => {
  const rows = screen.getAllByRole('listitem', { hidden: true });
  return rows.find((row) => within(row).queryAllByText(title).length > 0) as HTMLElement;
};
const markOf = (title: string) => screen.getByRole('button', { name: `Mark as done: ${title}` });
const undoOf = (title: string) => screen.getByRole('button', { name: `Undo: ${title}` });

beforeEach(() => {
  vi.restoreAllMocks();
  vi.mocked(router.reload).mockReset();
  vi.mocked(router.visit).mockReset();
  vi.mocked(router.replaceProp).mockReset();
  window.history.replaceState(null, '', '/programs.show/tests/notes-that-work');
  vi.unstubAllGlobals();
});

describe('before the start (#1864)', () => {
  it('offers the start, how long the first step takes, and says who sees the progress', async () => {
    show(followedOf(programOf(steps), { started_at: null }));

    expect(screen.getByRole('button', { name: 'Start this program' })).toBeInTheDocument();
    expect(screen.getByText(/The first step takes/)).toHaveTextContent('The first step takes 12 min. Only you see your progress.');
    expect(screen.queryByRole('link', { name: /Open the first step/ })).toBeNull();
    // The path is to read: no control, no mark
    expect(screen.queryByRole('button', { name: /Mark as done/ })).toBeNull();
    expect(screen.queryByText('Leave this program')).toBeNull();
    expect(router.reload).not.toHaveBeenCalled();
    expect(await violations()).toEqual([]);
  });

  it('gives the time to read why the start did not work', async () => {
    vi.spyOn(programs, 'start').mockResolvedValue(refusal(403));
    show(followedOf(programOf(steps), { started_at: null }));
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'], shouldAdvanceTime: true });
    try {
      fireEvent.click(screen.getByRole('button', { name: 'Start this program' }));
      expect(await screen.findByText(REFUSAL_WORDS.notAllowed)).toBeInTheDocument();
      // A message with a life starts its own clock in an effect: that would come first
      await act(() => Promise.resolve());
      act(() => vi.advanceTimersByTime(60_000));
      expect(screen.getByText(REFUSAL_WORDS.notAllowed)).toBeInTheDocument();
    } finally {
      vi.useRealTimers();
    }
  });

  it('counts what the person did already, and shows it on the rows without a control', async () => {
    show(followedOf(programOf(doneOf(steps, ['a'])), { started_at: null }));

    expect(screen.getByText('You did 1 of these 4 steps already.')).toBeInTheDocument();
    expect(screen.getByText(/The next step takes/)).toBeInTheDocument();
    expect(rowOf('Write one note')).toHaveTextContent('(done)');
    expect(rowOf('Link two notes')).not.toHaveTextContent('(done)');
    expect(within(screen.getByRole('list', { name: 'Steps' })).queryByRole('button')).toBeNull();
    expect(await violations()).toEqual([]);
  });

  it('starts, and the server opens the first step', async () => {
    const start = vi.spyOn(programs, 'start').mockResolvedValue(good(followedOf(programOf(steps))));
    show(followedOf(programOf(steps), { started_at: null }));

    await userEvent.dblClick(screen.getByRole('button', { name: 'Start this program' }));

    expect(start).toHaveBeenCalledTimes(1);
    expect(start).toHaveBeenCalledWith('c1', 'p1');
    expect(router.visit).toHaveBeenCalledWith('/programs.continue/tests/notes-that-work', expect.anything());
  });

  it('stays on the page when the first step is a web address, and the focus goes to its button', async () => {
    const program = programOf([steps[2] as ProgramStep, steps[0] as ProgramStep]);
    vi.spyOn(programs, 'start').mockResolvedValue(good(followedOf(program)));
    show(followedOf(program, { started_at: null }));

    await userEvent.click(screen.getByRole('button', { name: 'Start this program' }));

    const next = await screen.findByRole('link', { name: 'Continue (opens in a new tab)' });
    expect(router.visit).not.toHaveBeenCalled();
    expect(next).toHaveAttribute('href', LINK.url);
    await waitFor(() => expect(next).toHaveFocus());
  });

  it('says that the program is not started for a person who is signed out, with the way to the sign-in', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('')));
    vi.spyOn(programs, 'start').mockResolvedValue(refusal(401));
    show(followedOf(programOf(steps), { started_at: null }));
    await userEvent.click(screen.getByRole('button', { name: 'Start this program' }));
    expect(await screen.findByText('The program is not started: you are signed out.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login');
  });

  it('says why a start did not work, and the button is there again', async () => {
    vi.spyOn(programs, 'start').mockResolvedValue(bad);
    show(followedOf(programOf(steps), { started_at: null }));

    await userEvent.click(screen.getByRole('button', { name: 'Start this program' }));

    expect(await screen.findByText(bad.message)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Start this program' })).toBeEnabled();
  });
});

describe('a program without an open step', () => {
  const locked = closedStepOf('c', {
    title: 'Read the guide',
    locked_space: { cuid: 'x', name: 'Advanced', slug: 'advanced', emoji: '', type: 'course', space_group_cuid: 'g', locked: true },
  });
  const closed = [closedStepOf('b'), locked];

  it.each([
    ['before the start', null],
    ['after it', new Date('2026-12-21T10:00:00Z')],
  ])('has one button, the way in, %s', async (_when, started_at) => {
    const { rerender } = show(followedOf(programOf(closed), { started_at }));
    const action = () => document.querySelector('[data-program-action]') as HTMLElement;

    expect(within(action()).getByRole('link', { name: 'How to get access' })).toHaveAttribute('href', '/spaces.show/tests/advanced');
    expect(action()).toHaveTextContent('For the space Advanced');
    expect(screen.queryByRole('button', { name: 'Start this program' })).toBeNull();
    expect(screen.queryByText('You did everything that is open for you.')).toBeNull();
    expect(screen.queryByText('Did a step? Press its number.')).toBeNull();
    expect(screen.queryByText('0 of 2 steps done')).toBeNull();
    expect(await violations()).toEqual([]);

    rerender(pageOf(followedOf(programOf([closedStepOf('b')]), { started_at })));
    expect(within(action()).getAllByRole('link')).toHaveLength(1);
    expect(within(action()).getByRole('link', { name: 'Ask the team' })).toHaveAttribute('href', '/communities.about/tests');
  });

  it('keeps what the person did in it after the start', () => {
    show(followedOf(programOf(doneOf(closed, ['b']))));

    expect(screen.getByText('You did everything that is open for you.')).toBeInTheDocument();
    expect(screen.getByText('1 of 2 steps done')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'How to get access' })).toBeInTheDocument();
  });

  it('has no action for a program without a step to do', () => {
    show(followedOf(programOf([closedStepOf('b', { required: false })]), { started_at: null }));

    expect(document.querySelector('[data-program-action]')).toBeEmptyDOMElement();
    expect(screen.queryByRole('link', { name: 'Ask the team' })).toBeNull();
  });

  it('can start with an open optional step, and never says that nothing was all of it', () => {
    const all = [...closed, programStepOf('e', { title: 'On a tablet', required: false })];
    const { rerender } = show(followedOf(programOf(all), { started_at: null }));
    expect(screen.getByRole('button', { name: 'Start this program' })).toBeInTheDocument();

    rerender(pageOf(followedOf(programOf(all))));
    expect(screen.getByText('0 of 2 steps done')).toBeInTheDocument();
    expect(screen.queryByText('You did everything that is open for you.')).toBeNull();
    expect(screen.getByText('Did a step? Press its number.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'How to get access' })).toBeInTheDocument();

    // No space shows itself locked: there is no way to name, and the open step is what the person can do
    rerender(pageOf(followedOf(programOf([closedStepOf('b'), programStepOf('e', { title: 'On a tablet', required: false })]))));
    expect(screen.getByText('0 of 1 step done')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Ask the team' })).toBeNull();
  });
});

describe('a started program (#1864)', () => {
  it('goes on for the person who started it when nobody can start it any more', () => {
    show({ ...followedOf(programOf(doneOf(steps, ['a']))), can_start: false });

    expect(screen.getByRole('link', { name: 'Continue' })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /Open the first step/ })).toBeNull();
  });

  it('continues at the next step, says how far the person is, and marks each open step at its number', async () => {
    show(followedOf(programOf(doneOf(steps, ['a']))));

    expect(screen.getByRole('link', { name: 'Continue' })).toHaveAttribute('href', '/programs.continue/tests/notes-that-work');
    expect(screen.getByText('Next:').parentElement).toHaveTextContent('Next: Link two notes, Page, 10 min');
    expect(screen.getByText('1 of 4 steps done')).toBeInTheDocument();
    expect(rowOf('Link two notes')).toHaveAttribute('aria-current', 'step');
    expect(rowOf('Link two notes')).toHaveTextContent('Next');
    expect(rowOf('Write one note')).toHaveTextContent('(done)');
    expect(undoOf('Write one note')).toBeInTheDocument();
    expect(markOf('Link two notes')).toBeInTheDocument();
    // A closed step has no control: a lock and words
    expect(within(rowOf('Read the guide')).queryByRole('button')).toBeNull();
    expect(screen.getByText('Only you see your progress.')).toBeInTheDocument();
    // The person did a step already: they know what the number does
    expect(screen.queryByText('Did a step? Press its number.')).toBeNull();
    expect(await violations()).toEqual([]);
  });

  it('answers a press at once, and the numbers wait for the server', async () => {
    let answer: (result: ApiResult<Program>) => void = () => undefined;
    const mark = vi.spyOn(programs, 'markStep').mockReturnValue(new Promise((resolve) => (answer = resolve)));
    show(followedOf(programOf(steps)));
    expect(screen.getByText('Did a step? Press its number.')).toBeInTheDocument();

    await userEvent.click(markOf('Write one note'));
    const undo = undoOf('Write one note');
    const unmark = vi.spyOn(programs, 'unmarkStep').mockResolvedValue(bad);
    expect(undo).toHaveFocus();
    expect(screen.getByText('0 of 4 steps done')).toBeInTheDocument();
    // A second press before the answer changes nothing
    await userEvent.click(undo);
    expect(mark).toHaveBeenCalledTimes(1);

    const after = followedOf(programOf(doneOf(steps, ['a'])));
    await act(async () => answer(good(after)));
    expect(screen.getByText('1 of 4 steps done')).toBeInTheDocument();
    expect(undoOf('Write one note')).toHaveFocus();
    // The changes go one after the other: a second one would leave now
    expect(unmark).not.toHaveBeenCalled();
    // The history of the tab holds it too
    expect(router.replaceProp).toHaveBeenCalledWith('program', after);
  });

  it('takes the second click of a double click for nothing', async () => {
    const mark = vi.spyOn(programs, 'markStep').mockResolvedValue(good(followedOf(programOf(doneOf(steps, ['a'])))));
    const unmark = vi.spyOn(programs, 'unmarkStep');
    show(followedOf(programOf(steps)));

    await userEvent.dblClick(markOf('Write one note'));

    expect(mark).toHaveBeenCalledTimes(1);
    expect(unmark).not.toHaveBeenCalled();
  });

  it('sends two quick marks one after the other, so the last answer holds both', async () => {
    const answers: ((result: ApiResult<Program>) => void)[] = [];
    const mark = vi.spyOn(programs, 'markStep').mockImplementation(() => new Promise((resolve) => answers.push(resolve)));
    show(followedOf(programOf(steps)));

    await userEvent.click(markOf('Write one note'));
    await userEvent.click(markOf('Link two notes'));
    expect(undoOf('Link two notes')).toBeInTheDocument();
    expect(mark).toHaveBeenCalledTimes(1);

    await act(async () => answers[0]?.(good(followedOf(programOf(doneOf(steps, ['a']))))));
    await waitFor(() => expect(mark).toHaveBeenCalledTimes(2));
    expect(undoOf('Link two notes')).toBeInTheDocument();
    await act(async () => answers[1]?.(good(followedOf(programOf(doneOf(steps, ['a', 'b']))))));
    expect(await screen.findByText('2 of 4 steps done')).toBeInTheDocument();
  });

  it('gives the number back when a mark did not work', async () => {
    vi.spyOn(programs, 'markStep').mockResolvedValue(bad);
    show(followedOf(programOf(steps)));

    await userEvent.click(markOf('Write one note'));

    expect(await screen.findByText(bad.message)).toBeInTheDocument();
    expect(markOf('Write one note')).toHaveFocus();
    expect(screen.getByText('0 of 4 steps done')).toBeInTheDocument();
  });

  it('says what did not happen, and what to do, when the server does not answer', async () => {
    vi.spyOn(programs, 'markStep').mockResolvedValue({ ok: false, status: 0, message: 'Could not mark the step', errors: {} });
    show(followedOf(programOf(steps)));

    await userEvent.click(markOf('Write one note'));

    expect(await screen.findByText('Step 1 is not marked as done.')).toBeInTheDocument();
    expect(screen.getByText(LOST)).toBeInTheDocument();
    // Nobody knows whether the mark arrived: the page shows what it knows
    expect(markOf('Write one note')).toBeInTheDocument();
  });

  it('says what to press after a web address opened in a new tab, on its row and until its mark', async () => {
    vi.spyOn(programs, 'markStep').mockResolvedValue(good(followedOf(programOf(doneOf(steps, ['c'])))));
    show(followedOf(programOf(steps)));

    const link = within(rowOf('The video')).getByRole('link');
    link.addEventListener('click', (event) => event.preventDefault());
    await userEvent.click(link);

    expect(rowOf('The video')).toHaveTextContent('Did it? Press its number.');
    expect(screen.getAllByText(/Press its number/)).toHaveLength(1);
    await userEvent.click(markOf('The video'));
    await waitFor(() => expect(screen.queryByText(/Press its number/)).toBeNull());
  });

  it('reads the program again when it comes from the history and when the window gets the focus, not while a mark is on its way', async () => {
    vi.spyOn(programs, 'markStep').mockReturnValue(new Promise(() => undefined));
    const { unmount } = show(followedOf(programOf(steps)));
    // The server gave this page now
    expect(router.reload).not.toHaveBeenCalled();
    unmount();

    vi.spyOn(history, 'cameFromHistory').mockReturnValue(true);
    show(followedOf(programOf(steps)));
    expect(router.reload).toHaveBeenCalledTimes(1);
    expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['program'] }));

    act(() => void window.dispatchEvent(new Event('focus')));
    expect(router.reload).toHaveBeenCalledTimes(2);
    await userEvent.click(markOf('Write one note'));
    act(() => void window.dispatchEvent(new Event('focus')));
    expect(router.reload).toHaveBeenCalledTimes(2);
  });

  it('never shows a read that is older than the mark: it reads again', async () => {
    vi.spyOn(programs, 'markStep').mockResolvedValue(good(followedOf(programOf(doneOf(steps, ['a'])))));
    const { rerender } = show(followedOf(programOf(steps)));
    await userEvent.click(markOf('Write one note'));
    expect(await screen.findByText('1 of 4 steps done')).toBeInTheDocument();

    // The shell asked for the program before the press, and its answer comes after the one of the mark
    rerender(pageOf(followedOf(programOf(steps, { title: 'Notes that stay' }))));
    expect(screen.getByText('1 of 4 steps done')).toBeInTheDocument();
    expect(undoOf('Write one note')).toBeInTheDocument();
    expect(router.reload).toHaveBeenCalledTimes(1);

    // The next one began after the mark: it is the program of now
    rerender(pageOf(followedOf(programOf(doneOf(steps, ['a', 'b']), { title: 'Notes that stay' }))));
    expect(screen.getByText('2 of 4 steps done')).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 1, name: 'Notes that stay' })).toBeInTheDocument();
    expect(router.reload).toHaveBeenCalledTimes(1);
  });

  it('stops a read that is on its way when a mark begins, and reads after its answer', async () => {
    const cancel = vi.fn();
    vi.mocked(router.reload).mockImplementation((options) => options?.onCancelToken?.({ cancel }));
    let answer: (result: ApiResult<Program>) => void = () => undefined;
    vi.spyOn(programs, 'markStep').mockReturnValue(new Promise((resolve) => (answer = resolve)));
    const { rerender } = show(followedOf(programOf(steps)));
    act(() => void window.dispatchEvent(new Event('focus')));

    await userEvent.click(markOf('Write one note'));
    expect(cancel).toHaveBeenCalledTimes(1);
    // One of the shell comes while the mark runs
    rerender(pageOf(followedOf(programOf(steps, { title: 'Notes that stay' }))));
    expect(undoOf('Write one note')).toBeInTheDocument();
    expect(router.reload).toHaveBeenCalledTimes(1);
    await act(async () => answer(good(followedOf(programOf(doneOf(steps, ['a']))))));
    await waitFor(() => expect(router.reload).toHaveBeenCalledTimes(2));
    expect(screen.getByText('1 of 4 steps done')).toBeInTheDocument();
  });

  it.each([
    [404, 'This step is not in the program any more.'],
    [403, 'This step is not open for you any more.'],
  ])('says why a mark is refused with a %i, reads the program again, and the focus stays in the list', async (status, words) => {
    vi.spyOn(programs, 'markStep').mockResolvedValue({ ok: false, status, message: 'Not found', errors: {} });
    const { rerender } = show(followedOf(programOf(steps)));

    await userEvent.click(markOf('Write one note'));
    expect(await screen.findByText(words)).toBeInTheDocument();
    expect(screen.queryByText('Not found')).toBeNull();
    await waitFor(() => expect(router.reload).toHaveBeenCalledTimes(1));

    rerender(pageOf(followedOf(programOf(steps.slice(1)))));
    expect(screen.queryByText('Write one note')).toBeNull();
    await waitFor(() => expect(screen.getByRole('heading', { level: 2, name: 'Steps' })).toHaveFocus());
  });

  it('shows the way back when the person left the program in another tab', async () => {
    vi.spyOn(programs, 'markStep').mockResolvedValue({ ok: false, status: 422, message: 'Start it first', errors: {} });
    vi.spyOn(programs, 'get').mockResolvedValue(good(programOf(steps, { can_start: true })));
    show(followedOf(programOf(steps)));
    await userEvent.click(markOf('Write one note'));

    expect(await screen.findByText('You left this program.')).toBeInTheDocument();
    // This is the page that the link would open
    expect(screen.queryByRole('link', { name: 'Open the program' })).toBeNull();
    expect(await screen.findByRole('button', { name: 'Start this program' })).toBeInTheDocument();
    expect(screen.queryByText('Start it first')).toBeNull();
  });

  it('keeps the undo of a closed step that is done', async () => {
    const unmark = vi.spyOn(programs, 'unmarkStep').mockResolvedValue(good(followedOf(programOf(steps))));
    show(followedOf(programOf(doneOf(steps, ['d']))));

    await userEvent.click(undoOf('Read the guide'));
    expect(unmark).toHaveBeenCalledWith('c1', 'p1', 'd');
    await waitFor(() => expect(within(rowOf('Read the guide')).queryByRole('button')).toBeNull());
  });

  it('changes nothing when the answer comes after the page', async () => {
    let answer: (result: ApiResult<Program>) => void = () => undefined;
    vi.spyOn(programs, 'markStep').mockReturnValue(new Promise((resolve) => (answer = resolve)));
    const { unmount } = show(followedOf(programOf(steps)));
    await userEvent.click(markOf('Write one note'));
    unmount();

    await act(async () => answer(good(followedOf(programOf(doneOf(steps, ['a']))))));
    // The props are the ones of another page now
    expect(router.replaceProp).not.toHaveBeenCalled();
    expect(router.reload).not.toHaveBeenCalled();
  });

  it('does not read again for a mark that is answered after the page', async () => {
    vi.mocked(router.reload).mockImplementation((options) => options?.onCancelToken?.({ cancel: vi.fn() }));
    let answer: (result: ApiResult<Program>) => void = () => undefined;
    vi.spyOn(programs, 'markStep').mockReturnValue(new Promise((resolve) => (answer = resolve)));
    const { unmount } = show(followedOf(programOf(steps)));
    act(() => void window.dispatchEvent(new Event('focus')));
    // The mark stops this read, and owes a new one
    await userEvent.click(markOf('Write one note'));
    unmount();

    await act(async () => answer(good(followedOf(programOf(doneOf(steps, ['a']))))));
    expect(router.reload).toHaveBeenCalledTimes(1);
  });

  it('is another page for another program', async () => {
    vi.spyOn(programs, 'markStep').mockReturnValue(new Promise(() => undefined));
    const { rerender } = show(followedOf(programOf(steps)));
    await userEvent.click(markOf('Write one note'));

    rerender(pageOf(followedOf(programOf(steps, { cuid: 'p2', title: 'Another program' }))));
    expect(screen.getByRole('heading', { level: 1, name: 'Another program' })).toBeInTheDocument();
    expect(markOf('Write one note')).toBeInTheDocument();
  });

  describe('"Continue" while a mark is on its way', () => {
    const press = async (done: string[], link = false) => {
      let answer: (result: ApiResult<Program>) => void = () => undefined;
      vi.spyOn(programs, 'markStep').mockReturnValue(new Promise((resolve) => (answer = resolve)));
      show(followedOf(programOf(steps)));
      await userEvent.click(markOf(link ? 'Link two notes' : 'Write one note'));
      const button = screen.getByRole('link', { name: 'Continue' });
      const isOpened = vi.fn((event: Event) => {
        const wasOpened = !event.defaultPrevented;
        event.preventDefault();
        return wasOpened;
      });
      window.addEventListener('click', isOpened, { once: true });
      await userEvent.click(button);
      expect(isOpened).toHaveReturnedWith(false);
      expect(screen.getByRole('link', { name: /Continue/ })).toHaveAttribute('aria-busy', 'true');
      expect(router.visit).not.toHaveBeenCalled();
      return (result: ApiResult<Program> = good(followedOf(programOf(doneOf(steps, done))))) => act(async () => answer(result));
    };

    it('waits for it, then opens the step after it', async () => {
      const answer = await press(['a']);
      await answer();
      await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/programs.continue/tests/notes-that-work', expect.anything()));
    });

    it('waits, and becomes the way to a web address, which opens after a press only', async () => {
      const answer = await press(['a', 'b'], true);
      await answer();
      const next = await screen.findByRole('link', { name: 'Continue (opens in a new tab)' });
      expect(next).toHaveAttribute('target', '_blank');
      await waitFor(() => expect(next).not.toHaveAttribute('aria-busy'));
      expect(router.visit).not.toHaveBeenCalled();
    });

    it('stays here when the mark did not work', async () => {
      const answer = await press([]);
      await answer(bad);
      expect(await screen.findByText(bad.message)).toBeInTheDocument();
      await waitFor(() => expect(screen.getByRole('link', { name: 'Continue' })).not.toHaveAttribute('aria-busy'));
      expect(router.visit).not.toHaveBeenCalled();
    });

    it('waits for the last of several marks, also for one that the person presses after it', async () => {
      const pages = ['a', 'b', 'c', 'd'].map((cuid) => programStepOf(cuid, { title: `Page ${cuid}` }));
      const answers: ((result: ApiResult<Program>) => void)[] = [];
      vi.spyOn(programs, 'markStep').mockImplementation(() => new Promise((resolve) => answers.push(resolve)));
      show(followedOf(programOf(pages)));
      const answer = async (at: number, done: string[]) => {
        await waitFor(() => expect(answers).toHaveLength(at + 1));
        await act(async () => {
          answers[at]?.(good(followedOf(programOf(doneOf(pages, done)))));
          await new Promise((resolve) => setTimeout(resolve, 0));
        });
      };

      await userEvent.click(markOf('Page a'));
      await userEvent.click(markOf('Page b'));
      await userEvent.click(screen.getByRole('link', { name: 'Continue' }));
      await userEvent.click(markOf('Page c'));
      await answer(0, ['a']);
      await answer(1, ['a', 'b']);
      expect(router.visit).not.toHaveBeenCalled();
      await answer(2, ['a', 'b', 'c']);
      expect(router.visit).toHaveBeenCalledTimes(1);
    });

    it('opens nothing after the person left the page', async () => {
      const answer = await press(['a']);
      cleanup();
      await answer();
      expect(router.visit).not.toHaveBeenCalled();
    });

    it('opens the step once when it is pressed twice', async () => {
      const answer = await press(['a']);
      await userEvent.click(screen.getByRole('link', { name: /Continue/ }));
      await answer();
      expect(router.visit).toHaveBeenCalledTimes(1);
    });
  });

  it('shows what the person did elsewhere when the program loads again', () => {
    const { rerender } = show(followedOf(programOf(steps)));

    rerender(pageOf(followedOf(programOf(doneOf(steps, ['a', 'b'])))));

    expect(screen.getByText('2 of 4 steps done')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Continue (opens in a new tab)' })).toHaveAttribute('href', LINK.url);
  });

  it('says that everything open is done, and how to get the rest', () => {
    const locked = closedStepOf('d', {
      locked_space: { cuid: 'x', name: 'Advanced', slug: 'advanced', emoji: '', type: 'course', space_group_cuid: 'g', locked: true },
    });
    show(followedOf(programOf(doneOf([steps[0] as ProgramStep, locked], ['a']))));

    expect(screen.getByText('You did everything that is open for you.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'How to get access' })).toHaveAttribute('href', '/spaces.show/tests/advanced');
    expect(screen.queryByRole('link', { name: 'Continue' })).toBeNull();
  });
});

describe('"I know this already" (#1864)', () => {
  it('asks with the number of steps, marks them in one call, and "Undo" takes back these only', async () => {
    const markStage = vi
      .spyOn(programs, 'markStage')
      .mockResolvedValue(
        good({ data: followedOf(programOf(doneOf(steps, ['a', 'b', 'c']))), metadata: { marked: ['b', 'c'], marked_lessons: ['l1'] } }),
      );
    const unmarkStage = vi.spyOn(programs, 'unmarkStage').mockResolvedValue(good(followedOf(programOf(doneOf(steps, ['a'])))));
    show(followedOf(programOf(doneOf(steps, ['a']))));

    await userEvent.click(screen.getByRole('button', { name: 'I know this already' }));
    const dialog = await screen.findByRole('dialog', { name: 'Mark 2 steps as done?' });
    await userEvent.click(within(dialog).getByRole('button', { name: 'Mark 2 steps as done' }));

    expect(markStage).toHaveBeenCalledWith('c1', 'p1', 's1');
    expect(await screen.findByText('2 steps marked as done.')).toBeInTheDocument();
    const undo = await screen.findByRole('button', { name: 'Undo' });
    await waitFor(() => expect(undo).toHaveFocus());
    await userEvent.click(undo);
    expect(unmarkStage).toHaveBeenCalledWith('c1', 'p1', 's1', { steps: ['b', 'c'], lessons: ['l1'] });
    expect(await screen.findByRole('button', { name: 'I know this already' })).toHaveFocus();
  });

  it('has no automated violation in the question', async () => {
    show(followedOf(programOf(doneOf(steps, ['a']))));
    await userEvent.click(screen.getByRole('button', { name: 'I know this already' }));
    await screen.findByRole('dialog', { name: 'Mark 2 steps as done?' });

    expect(await violations()).toEqual([]);
  });

  it('keeps the question with the reason when it did not work', async () => {
    vi.spyOn(programs, 'markStage').mockResolvedValue(bad);
    show(followedOf(programOf(steps)));

    await userEvent.click(screen.getByRole('button', { name: 'I know this already' }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Mark 3 steps as done' }));

    expect(await within(dialog).findByRole('alert')).toHaveTextContent(bad.message);
  });

  it.each([404, 403])('says that the program changed after a %i, and reads it again', async (status) => {
    vi.spyOn(programs, 'markStage').mockResolvedValue({ ok: false, status, message: 'Not found', errors: {} });
    show(followedOf(programOf(steps)));

    await userEvent.click(screen.getByRole('button', { name: 'I know this already' }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Mark 3 steps as done' }));

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('The program changed. Try again.');
    expect(router.reload).toHaveBeenCalledTimes(1);
  });

  it.each([404, 403])('says that the program changed when "Undo" gets a %i, and reads it again', async (status) => {
    vi.spyOn(programs, 'markStage').mockResolvedValue(
      good({ data: followedOf(programOf(doneOf(steps, ['a', 'b', 'c']))), metadata: { marked: ['a', 'b', 'c'], marked_lessons: [] } }),
    );
    vi.spyOn(programs, 'unmarkStage').mockResolvedValue({ ok: false, status, message: 'Not found', errors: {} });
    show(followedOf(programOf(steps)));
    await userEvent.click(screen.getByRole('button', { name: 'I know this already' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Mark 3 steps as done' }));
    expect(router.reload).not.toHaveBeenCalled();

    await userEvent.click(await screen.findByRole('button', { name: 'Undo' }));
    expect(await screen.findByText('The program changed. Try again.')).toBeInTheDocument();
    expect(screen.queryByText('Not found')).toBeNull();
    expect(router.reload).toHaveBeenCalledTimes(1);
  });

  it.each([
    [0, LOST],
    [401, 'You are signed out. Sign in, then try again.'],
  ])('says why it did not work in the words of the application: %i', async (status, words) => {
    vi.spyOn(programs, 'markStage').mockResolvedValue(refusal(status));
    show(followedOf(programOf(steps)));
    await userEvent.click(screen.getByRole('button', { name: 'I know this already' }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Mark 3 steps as done' }));
    expect(await within(dialog).findByRole('alert')).toHaveTextContent(words);
  });

  it('shows the way back when the person left the program in another tab', async () => {
    vi.spyOn(programs, 'markStage').mockResolvedValue(refusal(422));
    vi.spyOn(programs, 'get').mockResolvedValue(good(programOf(steps, { can_start: true })));
    show(followedOf(programOf(steps)));
    await userEvent.click(screen.getByRole('button', { name: 'I know this already' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Mark 3 steps as done' }));
    expect((await screen.findAllByText('You left this program.')).length).toBeGreaterThan(0);
    expect(await screen.findByRole('button', { name: 'Start this program' })).toBeInTheDocument();
    expect(screen.queryByText('The text of the server')).toBeNull();
  });

  it('says that the steps are still marked when "Undo" finds the person signed out', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('')));
    vi.spyOn(programs, 'markStage').mockResolvedValue(
      good({ data: followedOf(programOf(doneOf(steps, ['a', 'b', 'c']))), metadata: { marked: ['a', 'b', 'c'], marked_lessons: [] } }),
    );
    vi.spyOn(programs, 'unmarkStage').mockResolvedValue(refusal(401));
    show(followedOf(programOf(steps)));
    await userEvent.click(screen.getByRole('button', { name: 'I know this already' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Mark 3 steps as done' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Undo' }));
    expect(await screen.findByText('These steps are still marked as done: you are signed out.')).toBeInTheDocument();
  });

  it('is not there for one step: its number is enough', () => {
    show(followedOf(programOf(doneOf(steps, ['a', 'b']))));

    expect(screen.queryByRole('button', { name: 'I know this already' })).toBeNull();
  });
});

describe('the end of a program (#1864)', () => {
  const two = [programStepOf('a', { title: 'Write one note' }), programStepOf('b', { title: 'Link two notes' })];
  const day = new Date(new Date().getFullYear(), 2, 3, 12);
  const complete = (changes = {}) =>
    followedOf(programOf(doneOf(two, ['a', 'b']), { description: 'For a calm start.' }), { completed_at: day, ...changes });

  /**
   * Where the browser shows the action at the top, and the line under the list. jsdom has no layout
   */
  const placeOf = (places: { top: number; line: number }) =>
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
      const top = this.matches('[data-program-action]') ? places.top : places.line;
      return { top, bottom: top + 40 } as DOMRect;
    });

  it('says it under the list when the top is out of the window, keeps the focus on the number, and "Undo" takes it back', async () => {
    placeOf({ top: -900, line: 300 });
    vi.spyOn(programs, 'markStep').mockResolvedValue(good(complete()));
    vi.spyOn(programs, 'unmarkStep').mockResolvedValue(good(followedOf(programOf(doneOf(two, ['a'])))));
    const scroll = vi.spyOn(window, 'scrollTo').mockImplementation(() => undefined);
    show(followedOf(programOf(doneOf(two, ['a']))));

    await userEvent.click(markOf('Link two notes'));

    const line = (await screen.findByText('You completed this program.')).closest('p') as HTMLElement;
    expect(line).toHaveAttribute('role', 'status');
    expect(line).toHaveTextContent('You completed this program. You now have: a small set of notes that you use each day');
    expect(line).not.toHaveClass('sr-only');
    expect(screen.getAllByRole('link', { name: 'See the other programs' })).toHaveLength(2);
    expect(rowOf('Link two notes').compareDocumentPosition(line) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(screen.getByText('You completed this program on 3 March.')).toBeInTheDocument();
    expect(screen.getAllByText(/You now have:/)).toHaveLength(2);
    expect(screen.queryByText('For a calm start.')).toBeNull();
    expect(undoOf('Link two notes')).toHaveFocus();
    expect(scroll).not.toHaveBeenCalled();
    expect(await violations()).toEqual([]);

    await userEvent.click(undoOf('Link two notes'));
    await waitFor(() => expect(screen.queryByText(/You completed this program/)).toBeNull());
    expect(markOf('Link two notes')).toHaveFocus();
  });

  it('says it one time when the top is in the window: under the list for a screen reader only, without a second link', async () => {
    placeOf({ top: 200, line: 600 });
    vi.spyOn(programs, 'markStep').mockResolvedValue(good(complete()));
    show(followedOf(programOf(doneOf(two, ['a']))));

    await userEvent.click(markOf('Link two notes'));

    const line = (await screen.findByText('You completed this program.')).closest('p') as HTMLElement;
    expect(line).toHaveAttribute('role', 'status');
    expect(line).toHaveClass('sr-only');
    expect(screen.getAllByRole('link', { name: 'See the other programs' })).toHaveLength(1);
    expect(screen.getAllByText('You completed this program.')).toHaveLength(1);
  });

  it.each([
    ['neither the top nor the line is in the window', { top: -900, line: 5000 }, 2],
    ['the line is in the window', { top: -900, line: 300 }, 1],
    ['the top is in the window', { top: 200, line: 5000 }, 1],
  ])('says it in a message too only when it must: %s', async (_when, places, times) => {
    placeOf(places);
    vi.spyOn(programs, 'markStep').mockResolvedValue(good(complete()));
    show(followedOf(programOf(doneOf(two, ['a']))));

    await userEvent.click(markOf('Link two notes'));

    // The message comes one turn after the line
    await screen.findAllByText('You completed this program.');
    await act(async () => new Promise((resolve) => setTimeout(resolve, 50)));
    expect(screen.getAllByText('You completed this program.')).toHaveLength(times);
  });

  it('says under the list that everything open is done, with the way to the rest, for the last mark only', async () => {
    const locked = closedStepOf('d', {
      locked_space: { cuid: 'x', name: 'Advanced', slug: 'advanced', emoji: '', type: 'course', space_group_cuid: 'g', locked: true },
    });
    const all = [steps[0] as ProgramStep, locked];
    placeOf({ top: -900, line: 300 });
    vi.spyOn(programs, 'markStep').mockResolvedValue(good(followedOf(programOf(doneOf(all, ['a'])))));
    vi.spyOn(programs, 'unmarkStep').mockResolvedValue(good(followedOf(programOf(all))));
    show(followedOf(programOf(all)));
    const says = () => screen.queryAllByText('You did everything that is open for you.');
    expect(says()).toHaveLength(0);

    await userEvent.click(markOf('Write one note'));
    await waitFor(() => expect(says()).toHaveLength(2));
    const line = says().find((one) => one.closest('[role=status]')) as HTMLElement;
    expect(rowOf('Write one note').compareDocumentPosition(line) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(screen.getAllByRole('link', { name: 'How to get access' }).at(-1)).toHaveAttribute('href', '/spaces.show/tests/advanced');
    expect(undoOf('Write one note')).toHaveFocus();
    expect(await violations()).toEqual([]);

    await userEvent.click(undoOf('Write one note'));
    await waitFor(() => expect(says()).toHaveLength(0));
  });

  it('does not say again that everything open is done, for an optional step after it', async () => {
    const all = [steps[0] as ProgramStep, closedStepOf('d', { title: 'Read the guide' }), steps[4] as ProgramStep];
    vi.spyOn(programs, 'markStep').mockResolvedValue(good(followedOf(programOf(doneOf(all, ['a', 'e'])))));
    show(followedOf(programOf(doneOf(all, ['a']))));
    // The top says it
    expect(screen.getAllByText('You did everything that is open for you.')).toHaveLength(1);

    await userEvent.click(screen.getByText('Optional (1)'));
    await userEvent.click(markOf('On a tablet'));
    await waitFor(() => expect(router.replaceProp).toHaveBeenCalled());
    expect(undoOf('On a tablet')).toBeInTheDocument();
    expect(screen.getAllByText('You did everything that is open for you.')).toHaveLength(1);
  });

  it('does not say any more that everything open is done when a step opened', async () => {
    const all = [steps[0] as ProgramStep, closedStepOf('b', { title: 'Link two notes' })];
    vi.spyOn(programs, 'markStep').mockResolvedValue(good(followedOf(programOf(doneOf(all, ['a'])))));
    const { rerender } = show(followedOf(programOf(all)));
    await userEvent.click(markOf('Write one note'));
    await waitFor(() => expect(screen.getAllByText('You did everything that is open for you.')).toHaveLength(2));

    act(() => void window.dispatchEvent(new Event('focus')));
    rerender(pageOf(followedOf(programOf(doneOf(steps.slice(0, 2), ['a'])))));
    expect(markOf('Link two notes')).toBeInTheDocument();
    expect(screen.queryByText('You did everything that is open for you.')).toBeNull();
  });

  it('says nothing for a mark after the end: the program was complete before', async () => {
    const later = programStepOf('c', { title: 'Ask a question', is_new: true });
    vi.spyOn(programs, 'markStep').mockResolvedValue(
      good(followedOf(programOf([...doneOf(two, ['a', 'b']), { ...later, done: true }]), { completed_at: day, new_steps: 0 })),
    );
    show(followedOf(programOf([...doneOf(two, ['a', 'b']), later]), { completed_at: day, new_steps: 1 }));

    await userEvent.click(markOf('Ask a question'));
    await waitFor(() => expect(screen.queryByText('1 step is new since then.')).toBeNull());
    expect(screen.queryByText('You completed this program.')).toBeNull();
  });

  it('does not say it again on a later visit: the top says the day, then the other programs', () => {
    show(complete());

    expect(screen.queryByText('You completed this program.')).toBeNull();
    expect(screen.getByRole('link', { name: 'See the other programs' })).toHaveAttribute('href', '/programs.index/tests');
    expect(screen.queryByText(/steps done$/)).toBeNull();
  });

  it.each([
    [['a'], 0, '1 step is left.'],
    [[], 0, '2 steps are left.'],
    [['a'], 1, '2 steps are left. 1 step is new since then.'],
    [['a', 'b'], 1, '1 step is new since then.'],
  ])('says how many steps are left after the completion, and how many are new: %j, %i', (done, new_steps, words) => {
    const later = programStepOf('c', { title: 'Ask a question', is_new: true });
    show(followedOf(programOf([...doneOf(two, done), ...(new_steps > 0 ? [later] : [])]), { completed_at: day, new_steps }));

    expect(screen.getByText('You completed this program on 3 March.').nextElementSibling?.textContent).toBe(words);
    expect(screen.queryByText(/new since then/) === null).toBe(new_steps === 0);
    expect(screen.getByRole('link', { name: 'Continue' })).toBeInTheDocument();
  });

  it('keeps the day when steps are new, says how many, and goes on', () => {
    const later = programStepOf('c', { title: 'Ask a question', is_new: true });
    show(followedOf(programOf([...doneOf(two, ['a', 'b']), later]), { completed_at: day, new_steps: 1 }));

    expect(screen.getByText('You completed this program on 3 March.')).toBeInTheDocument();
    expect(screen.getByText('1 step is new since then.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Continue' })).toBeInTheDocument();
    expect(screen.getByText('Next:').parentElement).toHaveTextContent('Next: Ask a question');
  });
});

describe('to leave a program (#1864)', () => {
  it('says what stays, asks what to forget, and the title takes the focus', async () => {
    const leave = vi.spyOn(programs, 'leave').mockResolvedValue(good(undefined));
    vi.spyOn(programs, 'get').mockResolvedValue(good(followedOf(programOf(steps), { started_at: null })));
    show(followedOf(programOf(steps)));

    await userEvent.click(screen.getByRole('button', { name: 'Leave this program' }));
    const dialog = await screen.findByRole('dialog', { name: /Leave .*Notes that work.*\?/ });
    expect(dialog).toHaveTextContent('What you marked as done stays. When you start again, you go on from there.');
    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'Also forget what I marked in this program' }));
    expect(await violations()).toEqual([]);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Leave the program' }));

    expect(leave).toHaveBeenCalledWith('c1', 'p1', true);
    expect(await screen.findByRole('button', { name: 'Start this program' })).toBeInTheDocument();
    expect(await screen.findByText(/^You left/)).toHaveTextContent('Notes that work');
    await waitFor(() => expect(screen.getByRole('heading', { level: 1 })).toHaveFocus(), { timeout: 2000 });
  });

  it.each([
    ['shows what is left, as the server says it', true],
    ['says it also when the server does not answer after it', false],
  ])('%s', async (_what, answers) => {
    vi.spyOn(programs, 'leave').mockResolvedValue(good(undefined));
    vi.spyOn(programs, 'get').mockResolvedValue(
      answers
        ? good(followedOf(programOf(doneOf(steps, ['a', 'b'])), { started_at: null }))
        : { ok: false, status: 0, message: 'Could not load the program', errors: {} },
    );
    show(followedOf(programOf(doneOf(steps, ['a']))));

    await userEvent.click(screen.getByRole('button', { name: 'Leave this program' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Leave the program' }));

    expect(await screen.findByText(`You did ${answers ? 2 : 1} of these 4 steps already.`)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Start this program' })).toBeInTheDocument();
    expect(await screen.findByText(/^You left/)).toBeInTheDocument();
  });

  it.each([
    [0, LOST],
    [401, 'You are signed out. Sign in, then try again.'],
    [403, REFUSAL_WORDS.notAllowed],
    [404, REFUSAL_WORDS.gone],
  ])('says why it did not work in the words of the application: %i', async (status, words) => {
    vi.spyOn(programs, 'leave').mockResolvedValue(refusal(status));
    show(followedOf(programOf(steps)));
    await userEvent.click(screen.getByRole('button', { name: 'Leave this program' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Leave the program' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(words);
  });

  it('forgets nothing without the choice, and the choice is new each time', async () => {
    const leave = vi.spyOn(programs, 'leave').mockResolvedValue(bad);
    show(followedOf(programOf(steps)));

    await userEvent.click(screen.getByRole('button', { name: 'Leave this program' }));
    await userEvent.click(await screen.findByRole('checkbox'));
    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await userEvent.click(screen.getByRole('button', { name: 'Leave this program' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Leave the program' }));

    expect(leave).toHaveBeenCalledWith('c1', 'p1', false);
    expect(await screen.findByRole('alert')).toHaveTextContent(bad.message);
  });
});

describe('every kind of step on the page of the program (#1865)', () => {
  const HOUR = 60 * 60 * 1000;
  const eventAt = (from: number, to: number, changes: Partial<NonNullable<ProgramStep['event']>> = {}) =>
    ({
      type: 'event',
      target: { type: 'event', cuid: 'e', slug: 'call', space: { cuid: 'live', slug: 'live' } },
      event: {
        starts_at: new Date(Date.now() + from * HOUR),
        ends_at: new Date(Date.now() + to * HOUR),
        state: 'published',
        has_replay: false,
        replay: 'absent',
        ...changes,
      },
    }) as const;
  const toCome = programStepOf('call', { title: 'The first call', ...eventAt(24, 25) });
  const over = programStepOf('old', { title: 'The old call', ...eventAt(-3, -2), counts: false });
  const cancelled = programStepOf('off', { title: 'The lost call', ...eventAt(5, 6, { state: 'cancelled' }), counts: false });
  const course = programStepOf('basics', {
    title: 'The basics',
    type: 'course',
    target: { type: 'course', cuid: 'c', slug: 'basics', lesson: { slug: 'tags', title: 'Tags' } },
    course: { lessons: 8, done: 3, new_lessons: 0 },
  });
  const noMark = (title: string) => expect(screen.queryByRole('button', { name: `Mark as done: ${title}` })).toBeNull();

  it('gives a mark to an event from its start on, and none to an event to come, to a cancelled one and to a course', async () => {
    show(followedOf(programOf([programStepOf('a', { title: 'Write one note', done: true }), over, toCome, cancelled, course])));

    expect(markOf('The old call')).toBeInTheDocument();
    expect(within(rowOf('The old call')).getByText('Were you there? Press the circle.')).toBeInTheDocument();
    for (const title of ['The first call', 'The lost call', 'The basics']) {
      noMark(title);
    }
    expect(rowOf('The basics')).toHaveTextContent('Course, 3 of 8 lessons done');
    // Only what somebody can do has a number: 1, then the call, then the course
    expect(rowOf('The first call')).toHaveAttribute('value', '2');
    expect(rowOf('The basics')).toHaveAttribute('value', '3');
    expect(rowOf('The lost call')).not.toHaveAttribute('value');
    expect(await violations()).toEqual([]);
  });

  it('leaves an event that is over without a replay out of "I know this already"', async () => {
    show(followedOf(programOf([programStepOf('a'), programStepOf('b'), over])));
    await userEvent.click(screen.getByRole('button', { name: 'I know this already' }));
    expect(await screen.findByRole('dialog', { name: 'Mark 2 steps as done?' })).toBeInTheDocument();
  });

  it('has no control for a course that is done: its lessons did it', () => {
    show(followedOf(programOf([programStepOf('a', { title: 'Write one note', done: true }), { ...course, done: true }])));
    expect(within(rowOf('Write one note')).getAllByRole('button').length).toBeGreaterThan(0);
    expect(within(rowOf('The basics')).queryByRole('button')).toBeNull();
  });

  it('continues in the course at the lesson that is next, and says the day of the next event beside it', () => {
    show(followedOf(programOf([toCome, course]), { next_step: 'basics' }));

    expect(screen.getByText('Next:').parentElement).toHaveTextContent('Next: Tags, The basics, 3 of 8 lessons done');
    expect(screen.getByText(/^On .*:$/, { selector: 'span' })).toHaveTextContent('The first call');
    expect(screen.getAllByRole('link', { name: 'The first call' })[0]).toHaveAttribute(
      'href',
      expect.stringContaining('/live/call/notes-that-work'),
    );
  });

  it('says that everything is done that can be done now, when only an event to come is left', () => {
    show(followedOf(programOf([programStepOf('a', { done: true }), toCome]), { next_step: null }));

    expect(screen.getByText('You did everything that you can do now.')).toBeInTheDocument();
    expect(screen.queryByText('You did everything that is open for you.')).toBeNull();
    expect(screen.getByText(/^On .*:$/, { selector: 'span' })).toHaveTextContent('The first call');
  });

  it('says the same at the top and under the list when the last mark leaves an event to come only', async () => {
    const before = [programStepOf('a', { title: 'Write one note' }), toCome];
    const after = [programStepOf('a', { title: 'Write one note', done: true }), toCome];
    vi.spyOn(knowiiApiClient.communities.programs, 'markStep').mockResolvedValue({
      ok: true,
      message: 'Done',
      data: followedOf(programOf(after), { next_step: null }),
    });
    show(followedOf(programOf(before)));
    await userEvent.click(markOf('Write one note'));

    expect((await screen.findAllByText('You did everything that you can do now.')).length).toBe(2);
    expect(screen.queryByText('You did everything that is open for you.')).toBeNull();
  });

  it('counts a whole course among "I know this already", and not an event to come', () => {
    show(followedOf(programOf([programStepOf('a', { title: 'Write one note' }), toCome, cancelled, course])));
    return userEvent
      .click(screen.getByRole('button', { name: 'I know this already' }))
      .then(async () => expect(await screen.findByRole('dialog', { name: 'Mark 2 steps as done?' })).toBeInTheDocument());
  });

  it('says that a course has new lessons', () => {
    show(followedOf(programOf([programStepOf('a'), { ...course, course: { lessons: 9, done: 8, new_lessons: 1 } }])));
    expect(within(rowOf('The basics')).getAllByText('1 new lesson').length).toBeGreaterThan(0);
  });
});
