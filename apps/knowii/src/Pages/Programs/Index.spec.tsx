import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { Program } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { programOf, PROGRAM_COMMUNITY, programStepOf } from '@/test-utils/programs';
import ProgramsPage from './Index';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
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
const show = (programs: Program[], canManage = false) =>
  render(
    <AppDataProvider>
      <ProgramsPage community={PROGRAM_COMMUNITY} spaceGroups={[]} programs={programs} canManage={canManage} />
    </AppDataProvider>,
  );
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;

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
    expect(screen.queryByRole('list')).toBeNull();
    expect(screen.queryByRole('link', { name: 'New program' })).toBeNull();
    expect(await violations()).toEqual([]);
  });

  it('says to the people who write the programs what a program is, with the way to make one', async () => {
    show([], true);

    expect(screen.getByText(/A program is a guided path: a few steps, in order/)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'New program' })).toHaveAttribute('href', '/programs.create/tests');
    expect(await violations()).toEqual([]);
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

  it('puts a program that the person cannot start under "Start here" only with an offer or a start, and says that it is not open (#1867)', async () => {
    const closed = { can_start: false, way_in: null, start_here_for: 'You are new', progress: { started_at: null, completed_at: null } };
    show([
      listed('one', 'For Gold only', closed),
      listed('two', 'With an offer', { ...closed, way_in: { type: 'offer', name: 'See Gold', url: 'https://example.com' } }),
      listed('three', 'Started before', { ...closed, progress: { started_at: new Date(), completed_at: null } }),
      listed('four', 'For everybody', { can_start: true, way_in: null }),
    ]);

    const titlesOf = (name: string) =>
      within(screen.getByRole('list', { name }))
        .getAllByRole('listitem')
        .map((card) => [within(card).getByRole('heading').textContent, card.textContent.endsWith('Not open for you yet')]);
    expect(titlesOf('Start here')).toEqual([
      ['With an offer', true],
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
