import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { LockedSpace, Program } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { closedStepOf, programOf, PROGRAM_COMMUNITY, programStepOf, triedOf } from '@/test-utils/programs';
import { badgeWith } from '@/test-utils/badges';
import ProgramPage from './Show';

vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children, breadcrumbItems }: { children: React.ReactNode; breadcrumbItems: { label: string; href?: string }[] }) => (
    <main data-testid="layout" data-path={breadcrumbItems.map((item) => `${item.label}${item.href ? ` (${item.href})` : ''}`).join(' > ')}>
      {children}
    </main>
  ),
}));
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

const pageOf = (program: Program) => (
  <AppDataProvider>
    <ProgramPage community={PROGRAM_COMMUNITY} spaceGroups={[]} program={program} />
  </AppDataProvider>
);
const show = (program: Program) => render(pageOf(program));

const LOCKED: LockedSpace = {
  cuid: 'x',
  name: 'Advanced',
  slug: 'advanced',
  emoji: '',
  type: 'course',
  space_group_cuid: 'g',
  locked: true,
};
const LINK = { type: 'link', url: 'https://example.com/video' } as const;

const steps = [
  programStepOf('a', { title: 'Write one note', minutes: 12 }),
  closedStepOf('b'),
  closedStepOf('c', { title: 'Read the guide', type: 'page', minutes: 5, locked_space: LOCKED }),
  programStepOf('d', { title: 'The video', type: 'link', target: LINK, minutes: 15 }),
  programStepOf('e', { title: 'On a tablet', required: false, only_if: 'Only if you use a tablet', minutes: null }),
];

describe('the page of a program (#1862)', () => {
  it('says what the person has at the end, how long it takes and what to open first, before the rest', async () => {
    show(
      programOf(
        [programStepOf('a', { title: 'Write one note' }), programStepOf('b')],
        {
          description: 'For a calm start.\nNo tool needed.',
        },
        'Bring two old notes.',
      ),
    );

    const title = screen.getByRole('heading', { level: 1, name: 'Notes that work' });
    // The direction is on the words: the title of another script stays beside the emoji
    expect(title).not.toHaveAttribute('dir');
    expect(screen.getByText('Notes that work', { selector: 'h1 span' })).toHaveAttribute('dir', 'auto');
    const order = [
      title,
      screen.getByText('a small set of notes that you use each day'),
      screen.getByText('2 steps, about 20 min'),
      screen.getByRole('link', { name: 'Open the first step' }),
      screen.getByText(/For a calm start/),
      screen.getByRole('heading', { level: 2, name: 'Steps' }),
      screen.getByText('Bring two old notes.'),
      screen.getByRole('list', { name: 'Steps' }),
    ];
    for (const [index, element] of order.slice(1).entries()) {
      expect((order[index] as HTMLElement).compareDocumentPosition(element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    }
    expect(order[1]?.closest('p')).toHaveTextContent('At the end: a small set of notes that you use each day');
    expect(order[3]).toHaveAttribute('href', '/pages.show/tests/course/page-a');
    expect(order[3]?.parentElement).toHaveTextContent('Write one note, 10 min');
    expect(screen.getByRole('article', { name: 'Notes that work' })).toBeInTheDocument();
    expect(screen.getByTestId('layout').dataset['path']).toBe(
      'Tests (/communities.show/tests) > Programs (/programs.index/tests) > Notes that work',
    );
    // The outcome says what the one stage gives
    expect(screen.queryByText('Ten notes')).toBeNull();
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it('shows each step for this person: open, closed, closed with a way in, a web address', async () => {
    show(programOf(steps));

    const rows = within(screen.getByRole('list', { name: 'Steps' })).getAllByRole('listitem');
    expect(rows).toHaveLength(4);
    const [open, silent, locked, link] = rows as [HTMLElement, HTMLElement, HTMLElement, HTMLElement];
    expect(within(open).getByRole('link', { name: 'Write one note' })).toHaveAttribute('href', '/pages.show/tests/course/page-a');
    // The time of one step is exact
    expect(open).toHaveTextContent('Lesson, 12 min');

    expect(within(silent).queryByRole('link')).toBeNull();
    expect(silent).toHaveTextContent(/^Lesson, not open for you yet$/);

    expect(within(locked).getAllByRole('link')).toHaveLength(1);
    expect(within(locked).getByRole('link', { name: 'How to get access: Advanced' })).toHaveAttribute(
      'href',
      '/spaces.show/tests/advanced',
    );
    expect(locked).toHaveTextContent('Page, 5 min');
    expect(locked).toHaveTextContent('It is in Advanced');
    // The lock says it to the eye, and these words to a screen reader
    expect(within(locked).getByText('(not open for you yet)')).toHaveClass('sr-only');

    expect(within(link).getByRole('link', { name: 'The video (opens in a new tab)' })).toHaveAttribute('href', 'https://example.com/video');
    expect(link).toHaveTextContent('example.com, 15 min');
    expect(screen.getByText('2 steps are not open for you yet')).toBeInTheDocument();

    await userEvent.click(screen.getByText('Optional (1)'));
    expect(screen.getByRole('link', { name: 'On a tablet' })).toBeVisible();
    expect(screen.getByText('Only if you use a tablet')).toBeVisible();
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it('goes to the first required step that is open, past a closed one and an optional one', () => {
    show(
      programOf([
        closedStepOf('a'),
        programStepOf('b', { required: false }),
        programStepOf('c', { type: 'link', target: LINK, title: 'The video' }),
      ]),
    );

    const action = screen.getByRole('link', { name: 'Open the first step (opens in a new tab)' });
    expect(action).toHaveAttribute('href', LINK.url);
    expect(action).toHaveAttribute('target', '_blank');
    expect(action.parentElement).toHaveTextContent('The video, example.com, 10 min');
  });

  it('leads to the first space with a way in when no step is open, and else to the people to ask', async () => {
    const { rerender } = show(
      programOf([
        closedStepOf('a'),
        closedStepOf('b', { locked_space: LOCKED }),
        closedStepOf('c', { locked_space: { ...LOCKED, slug: 'later' } }),
      ]),
    );
    expect(screen.queryByRole('link', { name: /Open the/ })).toBeNull();
    expect(screen.getByText('3 steps are not open for you yet')).toBeInTheDocument();
    const wayIn = screen.getByRole('link', { name: 'How to get access' });
    expect(wayIn).toHaveAttribute('href', '/spaces.show/tests/advanced');
    expect(wayIn.parentElement).toHaveTextContent('For the space Advanced');
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);

    rerender(pageOf(programOf([closedStepOf('a'), closedStepOf('b', { required: false, locked_space: LOCKED })])));
    expect(screen.queryByRole('link', { name: 'How to get access' })).toBeNull();
    expect(screen.getByRole('link', { name: 'Ask the team' })).toHaveAttribute('href', '/communities.about/tests');
  });

  it('says the type of a closed step without a title one time, with its space', () => {
    show(programOf([programStepOf('a'), closedStepOf('b', { locked_space: LOCKED })]));

    const row = screen.getByText('Lesson, not open for you yet').closest('li') as HTMLElement;
    expect(row).toHaveTextContent(/^Lesson, not open for you yetIt is in Advanced/);
  });

  it('shows why closed steps are closed once when they follow each other, and says it to a screen reader on each row (#1867)', async () => {
    const other = { ...LOCKED, name: 'Workshop', slug: 'workshop' };
    show(
      programOf([
        closedStepOf('a', { type: 'page', locked_space: LOCKED }),
        closedStepOf('b', { type: 'page', locked_space: LOCKED }),
        closedStepOf('c', { title: 'Read the guide', locked_space: LOCKED }),
        closedStepOf('d', { title: 'The first call', locked_space: other }),
        closedStepOf('e', { title: 'A video' }),
        closedStepOf('f', { title: 'A second video' }),
        closedStepOf('g', { type: 'event' }),
        closedStepOf('h', { type: 'event' }),
        programStepOf('i', { title: 'An open step' }),
        closedStepOf('j', { title: 'The last video' }),
      ]),
    );

    const rows = within(screen.getByRole('list', { name: 'Steps' }))
      .getAllByRole('listitem')
      .map((row) => {
        const shown = row.cloneNode(true) as HTMLElement;
        shown.querySelectorAll('.sr-only').forEach((words) => words.remove());
        return [shown.textContent.replace(/\s/g, ' '), /not open for you yet/i.exec(row.textContent) !== null];
      });
    expect(rows).toEqual([
      ['Page, not open for you yetIt is in AdvancedHow to get access', true],
      ['Page, not open for you yet', true],
      ['Read the guideLesson', true],
      ['The first callLessonIt is in WorkshopHow to get access', true],
      ['A videoLessonNot open for you yet', true],
      ['A second videoLesson', true],
      ['Event, not open for you yet', true],
      ['Event, not open for you yet', true],
      ['9An open stepLesson, 10 min', false],
      ['The last videoLessonNot open for you yet', true],
    ]);
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it('names the one step of a program once', () => {
    show(programOf([programStepOf('a', { title: 'Write one note' })]));

    expect(screen.getByRole('link', { name: 'Open the step' })).toBeInTheDocument();
    expect(screen.getAllByText('Write one note')).toHaveLength(1);
  });

  it.each(['javascript:alert(1)', 'data:text/html,hello', 'not an address'])(
    'makes no link of an address that is not http or https: %s',
    (url) => {
      show(programOf([programStepOf('a', { type: 'link', target: { type: 'link', url } })]));

      expect(within(screen.getByRole('article')).queryByRole('link')).toBeNull();
    },
  );

  it('tells the people who write the programs who sees it, and how many steps lost their page', () => {
    const gone = closedStepOf('g', { title: 'An older guide', own_title: 'An older guide', gone: true });
    const { rerender } = show(programOf([programStepOf('a', { gone: false }), gone], { state: 'published', version: 2 }));
    expect(badgeWith('Published')).toHaveClass('border-success');
    // On a phone, the title comes before the line of the team (#1873)
    const header = screen.getByRole('heading', { level: 1 }).closest('header');
    expect([...(header?.children ?? [])].filter((part) => part.classList.contains('max-md:order-first'))).toEqual([
      screen.getByRole('heading', { level: 1 }).closest('header > *'),
    ]);
    // The emoji shows once: beside the title, or in its first line in a narrow place
    const emojis = [...(header?.querySelectorAll('[aria-hidden="true"]') ?? [])].filter((part) => part.textContent?.trim() === '🌱');
    expect(emojis.map((part) => part.className.split(' ').filter((name) => /^(@xl:)?(hidden|block)$/.test(name)))).toEqual([
      ['hidden', '@xl:block'],
      ['@xl:hidden'],
    ]);
    expect(screen.getByText('1 step lost what it points at.')).toBeInTheDocument();
    expect(screen.queryByText('An older guide')).toBeNull();
    expect(screen.getByRole('link', { name: 'Repair it' })).toHaveAttribute('href', '/programs.edit/tests/notes-that-work');

    rerender(pageOf(programOf([], { state: 'draft', version: 1, outcome: null, stages: [] })));
    expect(badgeWith('Draft')).toHaveClass('border-warning');
    expect(screen.getByText('Only the team sees it.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Edit' })).toHaveAttribute('href', '/programs.edit/tests/notes-that-work');
    expect(screen.getByText('No steps yet')).toBeInTheDocument();
    expect(screen.queryByRole('heading', { level: 2 })).toBeNull();
    expect(screen.queryByText('At the end:')).toBeNull();

    rerender(pageOf(programOf([programStepOf('a')], { state: 'archived', version: 3 })));
    expect(badgeWith('Archived')).toHaveClass('border-border-strong');
    expect(screen.queryByText('Published')).toBeNull();
    expect(screen.queryByText('Only the team sees it.')).toBeNull();

    // A member reads nothing of this
    rerender(pageOf(programOf([programStepOf('a')])));
    expect(screen.queryByText(/^(Draft|Published|Archived)$/)).toBeNull();
    expect(screen.queryByRole('link', { name: /Edit|Repair it/ })).toBeNull();
  });

  it('keeps the open fold when the program loads again', async () => {
    const { rerender } = show(programOf(steps));
    await userEvent.click(screen.getByText('Optional (1)'));

    rerender(pageOf(programOf([...steps, programStepOf('f')], { title: 'Notes that last' })));

    expect(screen.getByRole('heading', { level: 1, name: 'Notes that last' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'On a tablet' })).toBeVisible();
  });
});

describe('the page of a person whom the door does not let in (#1867)', () => {
  const WAY_IN = { type: 'link', name: 'See what Gold gives you', url: 'https://example.com/gold' } as const;
  const outside = (steps: Parameters<typeof programOf>[0], changes: Partial<Program> = {}) =>
    show(programOf(steps, { can_start: false, way_in: WAY_IN, progress: { started_at: null, completed_at: null, done: 0 }, ...changes }));
  const page = (cuid: string, changes = {}) => programStepOf(cuid, { type: 'page', ...changes });
  const primary = () =>
    within(screen.getByRole('article'))
      .getAllByRole('link')
      .filter((link) => link.className.includes('bg-secondary'));

  it('leads to the first lesson that is open, with the link of the managers beside it', async () => {
    outside([programStepOf('a', { title: 'Write one note', minutes: 12 }), programStepOf('b'), closedStepOf('c')]);

    expect(screen.getByText('You can already open 2 of the 3 steps.')).toBeInTheDocument();
    expect(screen.queryByText(/not open for you yet$/, { selector: 'header *' })).toBeNull();
    const first = screen.getByRole('link', { name: 'Try the first lesson' });
    // The path is beside the lesson (#1881)
    expect(first).toHaveAttribute('href', '/pages.show/tests/course/page-a/notes-that-work');
    expect(first.parentElement).toHaveTextContent('Write one note, 12 min');
    const wayIn = screen.getByRole('link', { name: 'See what Gold gives you (opens in a new tab)' });
    expect(wayIn).toHaveAttribute('href', WAY_IN.url);
    expect(wayIn).toHaveAttribute('target', '_blank');
    expect(wayIn).toHaveAttribute('rel', 'noopener noreferrer');
    expect(screen.queryByRole('button', { name: /Start this program/ })).toBeNull();
    // The buttons are one row, whatever the length of the title: its line has the full width, after them
    const line = screen.getByText('Write one note', { selector: 'p > span' }).parentElement;
    expect(line).toHaveClass('@md:order-1', '@md:w-full');
    expect(line?.parentElement).toBe(first.parentElement);
    expect(first.parentElement).toContainElement(wayIn);
    // One primary button at any time
    expect(primary()).toEqual([first]);
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it.each([
    ['a page first', [page('a'), closedStepOf('b')], 'Try the first page'],
    ['a lesson after a closed step', [closedStepOf('a'), programStepOf('b')], 'Try a free lesson'],
    ['a page after a web address', [programStepOf('a', { type: 'link', target: LINK }), page('b')], 'Try a free page'],
    ['some that are done', [programStepOf('a', { done: true }), page('b')], 'Go on with a free page'],
    ['one that is done after the one to do', [programStepOf('a'), programStepOf('b', { done: true })], 'Go on with a free lesson'],
    [
      'another kind of step only',
      [closedStepOf('a'), programStepOf('b', { type: 'link', target: LINK })],
      'Open the first step (opens in a new tab)',
    ],
    ['an optional lesson only', [closedStepOf('a'), programStepOf('b', { required: false })], 'Open the first step'],
    [
      'an optional step that nobody can do now before one to open',
      [closedStepOf('a'), programStepOf('b', { required: false, counts: false }), programStepOf('c', { required: false })],
      'Open the first step',
    ],
    ['an optional lesson before a page', [programStepOf('a', { required: false }), page('b')], 'Try the first page'],
  ])('with %s, the button says "%s"', (_, path, name) => {
    outside(path);

    expect(primary()).toEqual([screen.getByRole('link', { name })]);
    expect(screen.getByRole('link', { name: /See what Gold gives you/ })).toBeInTheDocument();
  });

  it.each([
    ['lesson', [programStepOf('a', { done: true }), closedStepOf('b')]],
    ['page', [page('a', { done: true }), closedStepOf('b')]],
    ['lesson and page', [page('a', { done: true }), programStepOf('c', { done: true }), closedStepOf('b')]],
  ])('after every free %s, the way in is the one button', (kind, path) => {
    outside(path);

    expect(screen.getByText(`You did every free ${kind}. What you did stays done.`)).toBeInTheDocument();
    expect(primary()).toEqual([screen.getByRole('link', { name: /See what Gold gives you/ })]);
  });

  it('says so when nothing is open, and leads to the link, to the space or to the team', () => {
    const closed = [closedStepOf('a'), closedStepOf('b')];
    const { unmount } = outside(closed);
    expect(screen.getByText('This program is not open for you yet.')).toBeInTheDocument();
    expect(primary()).toEqual([screen.getByRole('link', { name: /See what Gold gives you/ })]);
    unmount();

    const { unmount: unmountSpace } = outside(closed, { way_in: { type: 'locked_space', space: LOCKED } });
    const space = screen.getByRole('link', { name: 'How to get access' });
    expect(space).toHaveAttribute('href', '/spaces.show/tests/advanced');
    expect(space.parentElement).toHaveTextContent('For the space Advanced');
    unmountSpace();

    // Beside an open lesson, its line is under the row too
    const { unmount: unmountBoth } = outside([programStepOf('c'), ...closed], { way_in: { type: 'locked_space', space: LOCKED } });
    expect(screen.getByText(/^For the space/).closest('p')).toHaveClass('@md:order-1', '@md:w-full');
    unmountBoth();

    outside(closed, { way_in: { type: 'team' } });
    expect(screen.getByRole('link', { name: 'Ask the team' })).toHaveAttribute('href', '/communities.about/tests');
  });

  it.each([
    [[programStepOf('a')], 'You can already open its step.'],
    [[programStepOf('a'), programStepOf('b')], 'You can already open all 2 steps.'],
    [[closedStepOf('a'), programStepOf('b', { required: false })], 'You can already open 1 optional step.'],
    [
      [closedStepOf('a'), programStepOf('b', { required: false }), programStepOf('c', { required: false })],
      'You can already open 2 optional steps.',
    ],
    // A required step that nobody can do now is no optional one
    [
      [closedStepOf('a'), programStepOf('b', { counts: false }), programStepOf('c', { required: false })],
      'You can already open 1 optional step.',
    ],
  ])('says what is open: %#', (path, words) => {
    outside(path);

    expect(screen.getByText(words)).toBeInTheDocument();
  });

  it('labels each lesson and page that is open, in the reading order of the row, and no other step (#1881)', () => {
    outside([
      programStepOf('a', { title: 'Write one note', free_preview: true }),
      page('b', { title: 'How it works', free_preview: false }),
      closedStepOf('c'),
      programStepOf('d', { title: 'The video', type: 'link', target: LINK }),
      programStepOf('e', { title: 'More', required: false }),
    ]);

    const rows = screen.getAllByRole('listitem', { hidden: true }).map((row) => (row.textContent ?? '').replace(/\s/g, ' '));
    expect(rows.slice(0, 2)).toEqual(['1Write one noteLesson, 10 min, Free preview', '2How it worksPage, 10 min, Free preview']);
    expect(rows.map((row) => row.includes('Free preview'))).toEqual([true, true, false, false, true]);
    // They mark a step on its page, not here
    expect(screen.queryByRole('button', { name: /^Mark as done/ })).toBeNull();
    expect(screen.queryByRole('button', { name: /I know this already/ })).toBeNull();
  });

  it.each([
    ['who can start', { can_start: true, way_in: null }],
    ['who started', { can_start: false, way_in: null, progress: { started_at: new Date(), completed_at: null, done: 0 } }],
    ['of an archived program', { can_start: false, way_in: null }],
  ])('shows no label to a person %s', (_, changes) => {
    outside([programStepOf('a', { free_preview: true })], changes as Partial<Program>);
    expect(screen.queryByText('Free preview')).toBeNull();
  });

  it('has no control on the check of a whole course: its lessons do it (#1881)', () => {
    outside([
      programStepOf('a', { title: 'Write one note', done: true }),
      programStepOf('b', { title: 'The course', type: 'course', done: true }),
    ]);
    expect(screen.getAllByRole('button', { name: /^Undo: / }).map((button) => button.textContent)).toEqual(['Undo: Write one note']);
  });

  it('takes a mark back at the check of the step, also of a closed one, and the focus stays in the row (#1881)', async () => {
    const path = [programStepOf('a', { title: 'Write one note', done: true }), closedStepOf('b', { title: 'Link two notes', done: true })];
    const unmark = vi.spyOn(knowiiApiClient.communities.programs, 'unmarkStep').mockImplementation(async (_community, _program, cuid) => ({
      ok: true,
      message: '',
      data: triedOf(programOf(path.map((step) => (step.cuid === cuid ? { ...step, done: false } : step)))),
    }));
    const { unmount } = outside(path);
    await userEvent.click(screen.getByRole('button', { name: 'Undo: Write one note' }));
    expect(unmark).toHaveBeenCalledWith('c1', 'p1', 'a');
    await waitFor(() => expect(screen.getByRole('link', { name: 'Write one note' })).toHaveFocus());
    expect(screen.queryByRole('button', { name: 'Undo: Write one note' })).toBeNull();
    unmount();

    outside(path);
    await userEvent.click(screen.getByRole('button', { name: 'Undo: Link two notes' }));
    await waitFor(() => expect(document.getElementById('step-b')).toHaveFocus());
  });

  it('makes no link of a way in that is not http or https', () => {
    outside([closedStepOf('a')], { way_in: { ...WAY_IN, url: 'javascript:alert(1)' } });

    expect(within(screen.getByRole('article')).queryByRole('link')).toBeNull();
  });
});
