import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { LockedSpace, Program } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { closedStepOf, followedOf, nextProgramOf, programOf, PROGRAM_COMMUNITY, programStepOf } from '@/test-utils/programs';
import { sentenceText } from '@/test-utils/sentence-text';
import { badgeWith } from '@/test-utils/badges';
import ProgramPage from './Show';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { reload: vi.fn(), visit: vi.fn(), replaceProp: vi.fn(), on: vi.fn(() => () => undefined) },
  usePage: () => ({ props: { auth: { user: { cuid: 'u1' } } }, url: '/' }),
}));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));
vi.mock('@/Components/Spaces/CommunityShell', () => ({ CommunityShell: ({ children }: { children: React.ReactNode }) => <>{children}</> }));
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
beforeEach(() => window.history.replaceState(null, '', '/programs.show/tests/notes-that-work'));

/*
 * What comes next, and an archived program, on the page of a program (#1868, design 6.2)
 */
const steps = [programStepOf('a', { title: 'Write one note' }), programStepOf('b', { title: 'Link two notes' })];
const done = steps.map((step) => ({ ...step, done: true }));
const COMPLETED = { completed_at: new Date('2026-12-24T10:00:00Z') };
const next_programs = [
  nextProgramOf('n', { title: 'Letters', emoji: '✉️', for_whom: 'You want to write to people' }),
  nextProgramOf('c', { title: 'For the choir', can_start: false }),
  nextProgramOf('s', { title: 'One good page', progress: { started_at: new Date('2026-12-25T10:00:00Z'), completed_at: null } }),
  nextProgramOf('d', {
    title: 'Read music',
    can_start: false,
    progress: { started_at: new Date('2026-12-01T10:00:00Z'), completed_at: new Date('2026-12-02T10:00:00Z') },
  }),
];
const show = (program: Program) =>
  render(
    <AppDataProvider>
      <ProgramPage community={PROGRAM_COMMUNITY} spaceGroups={[]} program={program} />
    </AppDataProvider>,
  );
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;

describe('what comes next (#1868)', () => {
  it('is under the end: for whom each program is, and whether it is open', async () => {
    show(followedOf(programOf(done, { next_programs }), COMPLETED));

    const next = screen.getByRole('region', { name: 'What comes next' });
    const rows = within(next).getAllByRole('listitem');
    expect(rows.map((row) => row.textContent)).toEqual([
      '✉️You want to write to peopleLetters',
      'For cFor the choirNot open for you yet',
      'For sOne good pageStarted',
      expect.stringMatching(/^For dRead musicCompleted on 2\sDecember/) as string,
    ]);
    expect(within(next).getByRole('link', { name: 'Letters' })).toHaveAttribute('href', '/programs.show/tests/program-n');
    // One time on the page, before the way to the catalog
    expect(screen.getAllByText('What comes next')).toHaveLength(1);
    expect(next.compareDocumentPosition(screen.getByRole('link', { name: 'See the other programs' }))).toBe(
      Node.DOCUMENT_POSITION_FOLLOWING,
    );
    expect(await violations()).toEqual([]);
  });

  it.each([
    [
      { count: 1, program: { title: 'Letters', slug: 'letters' } },
      'One more program is open for you: Letters.',
      'Open the program',
      '/programs.show/tests/letters',
    ],
    [{ count: 3, program: null }, '3 more programs are open for you.', 'See the other programs', '/programs.index/tests'],
  ])('says at the end how many others are open when the team chose nothing: %j', async (other_programs, line, link, href) => {
    const { unmount } = show(followedOf(programOf(done, { next_programs: [], other_programs }), COMPLETED));
    const end = screen.getByText(sentenceText(line)).closest('[data-other-programs]') as HTMLElement;
    expect(within(end).getByRole('link')).toHaveAccessibleName(link);
    expect(screen.getByRole('link', { name: link })).toHaveAttribute('href', href);
    expect(screen.queryByText('What comes next')).toBeNull();
    expect(await violations()).toEqual([]);
    unmount();

    // What the team chose is not open for this person: it shows, and the line comes after it
    const closed = nextProgramOf('c', { title: 'For the choir', can_start: false });
    show(followedOf(programOf(done, { next_programs: [closed], other_programs }), COMPLETED));
    expect(screen.getByRole('region', { name: 'What comes next' }).compareDocumentPosition(screen.getByText(sentenceText(line)))).toBe(
      Node.DOCUMENT_POSITION_FOLLOWING,
    );
  });

  it('is closed at the bottom of the page before the end, and is not there without a program', async () => {
    const { unmount } = show(followedOf(programOf(steps, { next_programs })));
    expect(screen.queryByRole('region', { name: 'What comes next' })).toBeNull();
    const fold = screen.getByText('What comes next');
    expect(fold.closest('details')).not.toHaveAttribute('open');
    await userEvent.click(fold);
    expect(screen.getByRole('link', { name: 'Letters' })).toBeVisible();
    expect(await violations()).toEqual([]);
    unmount();

    show(followedOf(programOf(done, { next_programs: [] }), COMPLETED));
    expect(screen.queryByText('What comes next')).toBeNull();
    expect(screen.getByRole('link', { name: 'See the other programs' })).toBeInTheDocument();
  });

  it('stays closed at the bottom for a person who did nothing yet and waits', () => {
    show(followedOf(programOf([closedStepOf('x')], { next_programs })));

    expect(screen.queryByRole('region', { name: 'What comes next' })).toBeNull();
    expect(screen.getByText('What comes next').closest('details')).not.toHaveAttribute('open');
  });

  it('says to the people who write the programs which ones the members do not see', () => {
    const hidden = (['draft', 'archived'] as const).map((state) => nextProgramOf(state, { can_start: false, state }));
    show(followedOf(programOf(done, { next_programs: hidden }), COMPLETED));

    const rows = within(screen.getByRole('region', { name: 'What comes next' })).getAllByRole('listitem');
    expect(rows[0]).toHaveTextContent(/Draft Members do not see it here\.$/);
    expect(rows[1]).toHaveTextContent(/Archived Members do not see it here\.$/);
    expect(badgeWith('Draft', rows[0])).toHaveClass('border-warning');
    expect(badgeWith('Archived', rows[1])).toHaveClass('border-border-strong');
    expect(screen.queryByText('Not open for you yet')).toBeNull();
  });

  it('shows also when nothing more is open for the person', () => {
    show(followedOf(programOf([{ ...(steps[0] as (typeof steps)[number]), done: true }, closedStepOf('x')], { next_programs })));

    expect(screen.getByRole('region', { name: 'What comes next' })).toBeInTheDocument();
    expect(screen.getAllByText('What comes next')).toHaveLength(1);
  });
});

describe('an archived program (#1868)', () => {
  const NOTE = 'This program is not kept up to date any more.';
  const space: LockedSpace = {
    cuid: 'x',
    name: 'Advanced',
    slug: 'advanced',
    emoji: '',
    type: 'course',
    space_group_cuid: 'g',
    locked: true,
  };
  const path = [
    programStepOf('a', { title: 'Write one note' }),
    closedStepOf('b'),
    closedStepOf('c', { title: 'Read the guide', type: 'page', locked_space: space }),
    closedStepOf('d', { title: 'Read it again', type: 'page', locked_space: space }),
  ];

  it('invites nobody: no start, no way in, and no closed step that opens "yet"', async () => {
    show(programOf(path, { archived: true, can_start: false, next_programs }));

    expect(screen.getByText(NOTE)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'See the other programs' })).toHaveAttribute('href', '/programs.index/tests');
    expect(screen.queryByRole('button', { name: 'Start this program' })).toBeNull();
    expect(screen.queryByRole('link', { name: /How to get access|Open the first step|Ask the team/ })).toBeNull();
    expect(screen.queryByText('What comes next')).toBeNull();
    const rows = within(screen.getByRole('list', { name: 'Steps' })).getAllByRole('listitem');
    expect(rows[1]).toHaveTextContent(/^Lesson, not open for you$/);
    expect(rows[2]).toHaveTextContent(/^Read the guide.*Not open for you$/);
    // The second line shows once, and a screen reader gets it on each row
    expect(within(rows[3] as HTMLElement).getByText('(not open for you)')).toHaveClass('sr-only');
    expect(document.body.textContent).not.toMatch(/for you yet/);
    expect(await violations()).toEqual([]);
  });

  it('goes on for a person who started it, and says that a new start is not possible before they leave', async () => {
    show(followedOf(programOf(path, { archived: true })));

    expect(screen.getByText(NOTE)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Continue' })).toBeInTheDocument();
    // Their way in stays: a step can open for them
    expect(screen.getByText('Lesson, not open for you yet')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Leave this program' }));
    expect(await screen.findByRole('dialog')).toHaveTextContent('What you marked as done stays. You cannot start this program again.');
    expect(await violations()).toEqual([]);
  });

  it('says to the people who write it that nobody new can start it', () => {
    show(programOf(path, { archived: true, state: 'archived', can_edit: true } as Partial<Program>));

    expect(screen.getByText('Nobody new can start it.')).toBeInTheDocument();
  });
});
