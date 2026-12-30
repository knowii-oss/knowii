import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import type { ClosedGates, CourseForProgram, Program } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { programOf, PROGRAM_COMMUNITY, programStepOf } from '@/test-utils/programs';
import { badgeWith } from '@/test-utils/badges';
import ProgramsPage from './Index';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { reload: vi.fn() },
}));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));
vi.mock('@/Components/Spaces/CommunityShell', () => ({ CommunityShell: ({ children }: { children: React.ReactNode }) => <>{children}</> }));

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

// A list has no steps
const listed = (cuid: string, title: string, changes: Partial<Program> = {}): Program => {
  const { stages: _stages, ...program } = programOf([programStepOf('a'), programStepOf('b')], { cuid, title, slug: cuid });
  return { ...program, ...changes };
};
const viewOf = (
  programs: Program[],
  canManage: boolean,
  { course = null, closed }: { course?: CourseForProgram | null; closed?: ClosedGates } = {},
) => (
  <AppDataProvider>
    <ProgramsPage
      community={PROGRAM_COMMUNITY}
      spaceGroups={[]}
      programs={programs}
      canManage={canManage}
      course={course}
      {...(closed === undefined ? {} : { closed_gates: closed })}
    />
    <Toaster />
  </AppDataProvider>
);
const show = (programs: Program[], canManage = false) => render(viewOf(programs, canManage));
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;

describe('the programs when the plan of the community has none (#1910)', () => {
  const words = 'Programs are in the plan Oak. The programs that you have stay as they are.';
  const forManagers = { programs: { message: words, plan_url: '/tests/plan' } };
  const drafts = [listed('one', 'Notes that work', { state: 'published' }), listed('two', 'Letters', { state: 'draft' })];
  const newProgram = () => screen.queryByRole('link', { name: 'New program' });

  it('has the notice in the place of "New program", and everything else stays', async () => {
    const { rerender } = render(viewOf(drafts, true, { closed: forManagers }));

    expect(newProgram()).toBeNull();
    expect(screen.getByText(words)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'See the plans' })).toHaveAttribute('href', '/tests/plan');
    expect(screen.getByRole('link', { name: 'Notes that work' })).toBeVisible();
    expect(screen.getByText('Drafts (1)')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Change the order' })).toBeInTheDocument();
    expect(await violations()).toEqual([]);

    // The community got a larger plan, and the page loaded its props again
    rerender(viewOf(drafts, true, { closed: null }));
    expect(newProgram()).toBeInTheDocument();
    expect(screen.queryByText(words)).toBeNull();
  });

  it('says it in the empty catalog, without the way that starts at a course', async () => {
    render(viewOf([], true, { closed: forManagers, course: { count: 1, name: 'Guitar basics', slug: 'guitar' } }));

    expect(screen.getByText('No programs yet')).toBeInTheDocument();
    expect(screen.getAllByText(words)).toHaveLength(1);
    expect(newProgram()).toBeNull();
    expect(screen.queryByRole('link', { name: 'Guitar basics' })).toBeNull();
    expect(await violations()).toEqual([]);
  });

  it('has no notice any more for a person who lost the right to write the programs', () => {
    const { rerender } = render(viewOf(drafts, true, { closed: forManagers }));
    // The answer of the server then has no word about it, and the page keeps the one of before
    rerender(viewOf(drafts, false, { closed: forManagers }));
    expect(screen.queryByText(words)).toBeNull();
  });

  it('has no notice without plans', () => {
    show(drafts, true);
    expect(newProgram()).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'See the plans' })).toBeNull();
  });
});

describe('the order of the programs, and the archived ones (#1868)', () => {
  const reorder = vi.spyOn(knowiiApiClient.communities.programs, 'reorder');
  const good = { ok: true as const, message: '', data: undefined };
  const all = [
    listed('one', 'Notes that work', { state: 'published', start_here_for: 'You are new' }),
    listed('two', 'Letters', { state: 'published' }),
    listed('three', 'One page', { state: 'draft' }),
    listed('old', 'Old choir', { state: 'archived' }),
    listed('four', 'Read music', { state: 'published' }),
  ];
  const titlesIn = (name: string) =>
    within(screen.getByRole('list', { name }))
      .getAllByRole('listitem')
      .map((row) => row.textContent);
  const press = (name: string) => userEvent.click(screen.getByRole('button', { name: new RegExp(name) }));
  beforeEach(() => {
    vi.mocked(router.reload).mockClear();
    reorder.mockReset().mockResolvedValue(good);
    Element.prototype.scrollIntoView = () => undefined;
  });

  it('folds the archived programs under the drafts, for the people who write the programs', async () => {
    show(all, true);
    expect(within(screen.getByRole('list', { name: 'More programs' })).queryByText('Old choir')).toBeNull();
    expect(screen.getByText('Old choir')).not.toBeVisible();
    await userEvent.click(screen.getByText('Archived (1)'));
    expect(screen.getByRole('link', { name: 'Old choir' })).toBeVisible();
    expect(screen.queryByText('Not open for you yet')).toBeNull();
  });

  it('moves a program with one press: each move is saved, said, and keeps the focus. The archived ones have no place', async () => {
    show(all, true);
    await press('Change the order');
    expect(titlesIn('Start here')).toEqual(['🌱Notes that work']);
    expect(titlesIn('More programs')).toEqual(['🌱Letters', '🌱One pageDraft', '🌱Read music']);
    expect(badgeWith('Draft')).toHaveClass('border-warning');
    expect(screen.queryByText('Old choir')).toBeNull();
    expect(await violations()).toEqual([]);

    const down = screen.getByRole('button', { name: /^Move down: .*Letters/ });
    down.focus();
    await userEvent.keyboard('{Enter}');
    expect(reorder).toHaveBeenLastCalledWith('c1', ['one', 'three', 'two', 'four']);
    expect(titlesIn('More programs')).toEqual(['🌱One pageDraft', '🌱Letters', '🌱Read music']);
    expect(down).toHaveFocus();
    expect(screen.getByRole('status').textContent).toMatch(/Letters.* is now 2 of 3/);

    await userEvent.keyboard('{Enter}');
    // The last place: the button says so, and does nothing
    expect(down).toHaveAttribute('aria-disabled', 'true');
    await userEvent.keyboard('{Enter}');
    expect(reorder).toHaveBeenCalledTimes(2);

    await press('Done');
    expect(
      within(screen.getByRole('list', { name: 'More programs' }))
        .getAllByRole('link')
        .map((link) => link.textContent),
    ).toEqual(['Read music', 'Letters']);
  });

  it('sends one order at a time, and the last one wins', async () => {
    const answers: ((value: typeof good) => void)[] = [];
    reorder.mockImplementation(() => new Promise((resolve) => answers.push(resolve)));
    show(all, true);
    await press('Change the order');
    await press('^Move up: .*Read music');
    await press('^Move up: .*Read music');
    expect(reorder).toHaveBeenCalledTimes(1);
    await act(async () => answers[0]?.(good));
    expect(reorder.mock.calls.map(([, cuids]) => cuids)).toEqual([
      ['one', 'two', 'four', 'three'],
      ['one', 'four', 'two', 'three'],
    ]);
    await act(async () => answers[1]?.(good));
    expect(reorder).toHaveBeenCalledTimes(2);
    expect(titlesIn('More programs')[0]).toBe('🌱Read music');
  });

  it('goes back to the saved order and says so when a move does not work', async () => {
    reorder.mockResolvedValueOnce(good).mockResolvedValueOnce({ ok: false, status: 0, message: 'x', errors: {} });
    show(all, true);
    await press('Change the order');
    await press('^Move up: .*Read music');
    await press('^Move up: .*Read music');
    expect(await screen.findByText('The order did not change: no connection. Try again.')).toBeInTheDocument();
    // The connection is gone: a new list would not come
    expect(router.reload).not.toHaveBeenCalled();
    await waitFor(() => expect(titlesIn('More programs')).toEqual(['🌱Letters', '🌱Read music', '🌱One pageDraft']));
  });

  it('asks for the list of now when the server refuses the order: another manager made or archived a program', async () => {
    reorder.mockResolvedValueOnce({ ok: false, status: 422, message: 'Send every program once.', errors: {} });
    show(all, true);
    await press('Change the order');
    await press('^Move up: .*Read music');
    await waitFor(() => expect(router.reload).toHaveBeenCalledExactlyOnceWith({ only: ['programs', 'canManage'] }));
    expect(screen.getByText('Send every program once.')).toBeInTheDocument();
  });

  it('is not there for a member or for one program, and closes when the second program goes', async () => {
    const { rerender } = show(all.slice(0, 2));
    expect(screen.queryByRole('button', { name: 'Change the order' })).toBeNull();
    rerender(viewOf([all[0] as Program, all[3] as Program], true));
    expect(screen.queryByRole('button', { name: 'Change the order' })).toBeNull();

    rerender(viewOf(all.slice(0, 2), true));
    await press('Change the order');
    rerender(viewOf(all.slice(0, 1), true));
    expect(screen.queryByRole('button', { name: /Done|Move/ })).toBeNull();
    expect(screen.getByRole('link', { name: 'Notes that work' })).toBeVisible();
  });
});

describe('the programs of a community (#1862)', () => {
  it('has a card for each program: its title is the one link, then what it gives and how long it takes', async () => {
    show([
      listed('one', 'Notes that work'),
      listed('two', 'Read with a pen', { emoji: '', counts: { stages: 1, steps: 4, minutes: null } }),
    ]);

    expect(screen.getByRole('heading', { level: 1, name: 'Programs' })).toBeInTheDocument();
    expect(screen.getByText('Guided paths through this community. Each one ends with something that you can use.')).toBeInTheDocument();
    const cards = within(screen.getByRole('list', { name: 'Programs' })).getAllByRole('listitem');
    expect(cards).toHaveLength(2);
    const [first, second] = cards as [HTMLElement, HTMLElement];
    expect(within(first).getAllByRole('link')).toHaveLength(1);
    expect(within(first).getByRole('link', { name: 'Notes that work' })).toHaveAttribute('href', '/programs.show/tests/one');
    expect(first).toHaveTextContent('a small set of notes that you use each day');
    expect(first).toHaveTextContent('2 steps, about 20 min');
    // The time is the second question of a new member: before the outcome, at one height in a row
    expect(first).toHaveTextContent(/^🌱Notes that work2 steps, about 20 mina small set of notes/);
    expect(within(first).getByText('a small set of notes that you use each day').parentElement).toHaveClass('first-letter:uppercase');
    expect(within(first).getByText('a small set of notes that you use each day').parentElement).not.toHaveAttribute('dir');
    expect(second).toHaveTextContent(/^Read with a pen4 steps/);
    expect(screen.queryByText(/^Drafts/)).toBeNull();
    expect(await violations()).toEqual([]);
  });

  it('says to a member what will be here', async () => {
    show([]);

    expect(screen.getByText('No programs yet')).toBeInTheDocument();
    expect(screen.getByText('Programs are guided paths through this community. You will find them here.')).toBeInTheDocument();
    expect(within(screen.getByRole('main')).queryByRole('list')).toBeNull();
    expect(screen.queryByRole('link', { name: 'New program' })).toBeNull();
    expect(await violations()).toEqual([]);
  });

  it('says to the people who write the programs what a program is, with the way to make one', async () => {
    show([], true);

    expect(screen.getByText(/A program is a guided path: a few steps, in order/)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'New program' })).toHaveAttribute('href', '/programs.create/tests');
    // The community has no course to start from
    expect(screen.queryByText(/You have a course/)).toBeNull();
    expect(await violations()).toEqual([]);
  });

  it.each([
    [1, 'You have a course? Make a program from it: Guitar basics'],
    [3, 'You have courses? Make a program from one of them, for example: Guitar basics'],
  ])('says in the empty catalog that a course can become a program, with the way to it: %i', async (count, line) => {
    const course = { count, name: 'Guitar basics', slug: 'guitar' };
    const { rerender } = render(viewOf([], true, { course }));

    const link = screen.getByRole('link', { name: 'Guitar basics' });
    expect(link).toHaveAttribute('href', '/spaces.show/tests/guitar');
    expect(link.closest('p')).toHaveTextContent(line);
    expect(await violations()).toEqual([]);

    // Not for a member, and not beside a program
    rerender(viewOf([], false, { course }));
    expect(screen.queryByRole('link', { name: 'Guitar basics' })).toBeNull();
    rerender(viewOf([listed('one', 'Notes that work')], true, { course }));
    expect(screen.queryByRole('link', { name: 'Guitar basics' })).toBeNull();
  });

  it.each([true, false])('has "New program" above the list for the people who write the programs only (%s)', (canManage) => {
    show([listed('one', 'Notes that work')], canManage);

    expect(screen.queryAllByRole('link', { name: 'New program' })).toHaveLength(canManage ? 1 : 0);
  });

  it('folds the drafts under the published programs', async () => {
    show(
      [
        listed('draft', 'Still a draft', { state: 'draft', outcome: null, counts: { stages: 0, steps: 0, minutes: null } }),
        listed('one', 'Notes that work', { state: 'published' }),
      ],
      true,
    );

    expect(screen.getByRole('link', { name: 'Notes that work' })).toBeVisible();
    expect(screen.getByText('Still a draft')).not.toBeVisible();
    await userEvent.click(screen.getByText('Drafts (1)'));
    expect(screen.getByRole('link', { name: 'Still a draft' })).toBeVisible();
    expect(screen.getByText('No steps yet')).toBeVisible();
    expect(within(screen.getByRole('list', { name: 'Drafts (1)' })).getAllByRole('listitem')).toHaveLength(1);
    expect(within(screen.getByRole('list', { name: 'Programs' })).getAllByRole('listitem')).toHaveLength(1);
    expect(await violations()).toEqual([]);
  });

  it('puts the programs of "Start here" first, with the words of the managers, and says what the person did (#1864)', async () => {
    const day = new Date(new Date().getFullYear(), 2, 3, 12);
    show([
      listed('one', 'A tour', { progress: { started_at: day, completed_at: day } }),
      listed('two', 'Notes that work', { start_here_for: 'You are new to notes', progress: { started_at: day, completed_at: null } }),
      listed('three', 'Read with a pen', { progress: { started_at: null, completed_at: null } }),
    ]);

    const first = within(screen.getByRole('list', { name: 'Start here' })).getAllByRole('listitem');
    expect(first).toHaveLength(1);
    expect(first[0]).toHaveTextContent(/^🌱You are new to notesNotes that work.*Started$/);
    const others = within(screen.getByRole('list', { name: 'More programs' })).getAllByRole('listitem');
    expect(others.map((card) => within(card).getByRole('heading', { level: 3 }).textContent)).toEqual(['A tour', 'Read with a pen']);
    expect(others[0]).toHaveTextContent(/Completed on 3.March$/);
    expect(others[1]).not.toHaveTextContent(/Started|Completed/);
    expect(await violations()).toEqual([]);
  });

  it('takes a program that the person completed out of "Start here", with the words that advise it for a start', async () => {
    const day = new Date(new Date().getFullYear(), 2, 3, 12);
    const completed = listed('one', 'Notes that work', {
      start_here_for: 'You are new to notes',
      progress: { started_at: day, completed_at: day },
    });
    const { rerender } = render(viewOf([completed, listed('two', 'Letters', { start_here_for: 'You want to write' })], false));

    const names = (list: string) =>
      within(screen.getByRole('list', { name: list }))
        .getAllByRole('heading')
        .map((title) => title.textContent);
    expect(names('Start here')).toEqual(['Letters']);
    expect(names('More programs')).toEqual(['Notes that work']);
    expect(screen.queryByText('You are new to notes')).toBeNull();
    expect(screen.getByText('You want to write')).toBeInTheDocument();

    // The only one: the list has no groups then
    rerender(viewOf([completed, listed('two', 'Letters')], false));
    expect(screen.queryByRole('list', { name: 'Start here' })).toBeNull();
    expect(names('Programs')).toEqual(['Notes that work', 'Letters']);

    // The order of the team does not change with what one of them did
    rerender(viewOf([{ ...completed, state: 'published' }, listed('two', 'Letters', { state: 'published' })], true));
    await userEvent.click(screen.getByRole('button', { name: 'Change the order' }));
    expect(within(screen.getByRole('list', { name: 'Start here' })).getByText('Notes that work')).toBeInTheDocument();
  });

  it('puts a program that the person cannot start under "Start here" only with a link or a start, and says that it is not open (#1867)', async () => {
    const closed = { can_start: false, way_in: null, start_here_for: 'You are new', progress: { started_at: null, completed_at: null } };
    show([
      listed('one', 'For Gold only', closed),
      listed('two', 'With a link', { ...closed, way_in: { type: 'link', name: 'See Gold', url: 'https://example.com' } }),
      listed('three', 'Started before', { ...closed, progress: { started_at: new Date(), completed_at: null } }),
      listed('four', 'For everybody', { can_start: true, way_in: null }),
    ]);

    const titlesOf = (name: string) =>
      within(screen.getByRole('list', { name }))
        .getAllByRole('listitem')
        .map((card) => [within(card).getByRole('heading').textContent, card.textContent.endsWith('Not open for you yet')]);
    expect(titlesOf('Start here')).toEqual([
      ['With a link', true],
      ['Started before', false],
    ]);
    expect(titlesOf('More programs')).toEqual([
      ['For Gold only', true],
      ['For everybody', false],
    ]);
    expect(await violations()).toEqual([]);
  });

  it('does not say "Not open for you yet" to the people who write the programs, on a draft', () => {
    show([listed('draft', 'Still a draft', { state: 'draft', can_start: false, way_in: null })], true);

    expect(screen.queryByText('Not open for you yet')).toBeNull();
  });

  it('says to the people who write the programs that no group can start a program (#1867)', () => {
    const forGroups = { state: 'published', door: 'groups' } as const;
    show(
      [
        listed('one', 'Without a group', { ...forGroups, access_groups: [] }),
        listed('two', 'With a group', { ...forGroups, access_groups: [{ cuid: 'g1', name: 'Gold' }] }),
        listed('three', 'For a reader of the API', { ...forGroups, access_groups: null }),
        listed('four', 'For everybody', { state: 'published', door: 'members', access_groups: [] }),
      ],
      true,
    );
    expect(
      screen.getAllByText('No group can start this program.').map((line) => line.closest('li')?.querySelector('h2, h3')?.textContent),
    ).toEqual(['Without a group']);
  });

  it('opens the drafts when nothing is published', () => {
    show([listed('draft', 'Still a draft', { state: 'draft' })], true);

    expect(screen.getByRole('link', { name: 'Still a draft' })).toBeVisible();
    expect(screen.queryByText('No programs yet')).toBeNull();
  });
});
