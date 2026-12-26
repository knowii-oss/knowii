import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { LockedSpace, Program } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { closedStepOf, programOf, PROGRAM_COMMUNITY, programStepOf } from '@/test-utils/programs';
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
    expect(locked).toHaveTextContent('Not open for you yet: it is in Advanced');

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
    expect(screen.getByText('Published')).toBeInTheDocument();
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
    expect(screen.getByText('Draft')).toBeInTheDocument();
    expect(screen.getByText('Only the team sees it.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Edit' })).toHaveAttribute('href', '/programs.edit/tests/notes-that-work');
    expect(screen.getByText('No steps yet')).toBeInTheDocument();
    expect(screen.queryByRole('heading', { level: 2 })).toBeNull();
    expect(screen.queryByText('At the end:')).toBeNull();

    rerender(pageOf(programOf([programStepOf('a')], { state: 'archived', version: 3 })));
    expect(screen.getByText('Archived')).toBeInTheDocument();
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
