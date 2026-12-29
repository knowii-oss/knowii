import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, createEvent, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import type { ApiResult, Community, LessonQuiz, NavigationSpaceGroup, Page, Program, ProgramStep, Space } from '@knowii/common';
import { AppDataProvider, knowiiApiClient, REFUSAL_WORDS, couldNot, refusalWords } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { closedStepOf, followedOf, nextProgramOf, programOf, programStageOf, programStepOf, stagedOf } from '@/test-utils/programs';
import SpacePage from './Show';

/*
 * The page of a step with the program beside it (#1866, design 6.3). The server is a small one: it holds what is done
 */
vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { reload: vi.fn(), visit: vi.fn(), replaceProp: vi.fn(), on: vi.fn() },
  usePage: () => ({ props: { auth: { user: { cuid: 'u1' } } }, url: '/' }),
}));
vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children, breadcrumbItems }: { children: React.ReactNode; breadcrumbItems: { label: string; href?: string }[] }) => (
    <>
      <ul aria-label="Breadcrumb">
        {breadcrumbItems.map((item) => (
          <li key={item.label}>{item.href ? <a href={item.href}>{item.label}</a> : item.label}</li>
        ))}
      </ul>
      <main>{children}</main>
    </>
  ),
}));
vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({ children }: { children: React.ReactNode }) => <div>{children}</div>,
}));
vi.mock('@/Components/SpacePages/CourseMaterials', () => ({ CourseMaterials: () => null }));
vi.mock('@/Components/SpacePages/LessonQuiz', () => ({
  LessonQuiz: ({
    canAnswer,
    onAnswered,
    afterResult,
  }: {
    canAnswer: boolean;
    onAnswered: (attempt: unknown) => void;
    afterResult: React.ReactNode;
  }) => {
    const answer = (passed: boolean) => () => onAnswered({ result: { passed }, progress: { completed_lessons: ['page-b'] } });
    return canAnswer ? (
      <>
        <button onClick={answer(true)}>Pass the quiz</button>
        <button onClick={answer(false)}>Fail the quiz</button>
        <div data-testid="after-result">{afterResult}</div>
      </>
    ) : null;
  },
}));

vi.mock('@/Components/SpacePages/PageEditor', () => ({
  PageEditor: ({ open, onSaved }: { open: boolean; onSaved: () => void }) =>
    open ? <button onClick={onSaved}>Save the page</button> : null,
}));
vi.mock('@/Components/SpacePages/QuizEditor', () => ({ QuizEditor: () => null }));

Element.prototype.scrollIntoView = () => undefined;
let previousRoute: unknown;
beforeAll(() => {
  previousRoute = (globalThis as { route?: unknown }).route;
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, { communitySlug: _community, program, ...params }: Record<string, string> = {}) =>
      `/${[name, ...Object.values(params)].join('/')}${program ? `?program=${program}` : ''}`,
    writable: true,
  });
});
afterAll(() => {
  Object.defineProperty(globalThis, 'route', { value: previousRoute, writable: true });
});

const { programs } = knowiiApiClient.communities;
const now = new Date('2026-12-21T10:00:00Z');
const community = { cuid: 'c1', slug: 'tests', name: 'Tests', visibility: 'private' } as Community;
const spaceGroups = [
  { cuid: 'g', name: 'Learn', spaces: [{ cuid: 'guides', name: 'Writing guides' }] },
] as unknown as NavigationSpaceGroup[];
const VIDEO = { type: 'link', target: { type: 'link', url: 'https://example.com/video' } } as const;
const inGuides = (slug: string) => ({ type: 'page', cuid: `page-${slug}`, slug, space: { cuid: 'guides', slug: 'guides' } }) as const;
const WRITERS = {
  cuid: 'w',
  slug: 'writers',
  name: 'Writers circle',
  emoji: '✍️',
  type: 'pages',
  space_group_cuid: 'g',
  locked: true,
} as const;

const A = programStepOf('a', { title: 'Write one note' });
const B = programStepOf('b', { title: 'Link two notes' });
const C = closedStepOf('c', { type: 'page' });
const D = programStepOf('d', { title: 'Use a template', type: 'page', target: inGuides('d'), minutes: 5 });
const E = programStepOf('e', { title: 'The video', ...VIDEO, minutes: 15 });
const F = programStepOf('f', { title: 'Find a note' });

const doneOf = (steps: ProgramStep[], cuids: string[]) => steps.map((step) => ({ ...step, done: step.done || cuids.includes(step.cuid) }));
/** What a person sees after these marks. It is complete when nothing required is left */
const withDone = (steps: ProgramStep[], cuids: string[] = []): Program => {
  const all = doneOf(steps, cuids);
  const isComplete = all.every((step) => step.done || !step.required);
  return followedOf(programOf(all), { completed_at: isComplete ? now : null });
};
const good = (data: Program): ApiResult<Program> => ({ ok: true, message: 'Done', data });
const bad = { ok: false as const, status: 500, message: 'This did not work', errors: {} };

const pageOf = (program: Program | null, cuid: string, extra: Partial<React.ComponentProps<typeof SpacePage>> = {}) => (
  <AppDataProvider>
    <SpacePage
      community={community}
      space={{ cuid: 'course', slug: 'course', name: 'Course', type: 'course', emoji: '🎓' } as Space}
      spaceGroups={spaceGroups}
      page={
        {
          cuid: `page-${cuid}`,
          slug: `page-${cuid}`,
          title: 'The lesson',
          body_html: '<p>Text</p>',
          created_at: now,
          updated_at: now,
        } as Page
      }
      previous={{ title: 'Before in the space', slug: 'before' }}
      next={{ title: 'After in the space', slug: 'after' }}
      position={{ current: 2, total: 3 }}
      section={null}
      progress={null}
      quiz={null}
      comments={null}
      pages={null}
      program={program}
      inProgram={null}
      permissions={{ canManagePages: false, canManageFreePreview: false, canComment: false, canModerateComments: false }}
      {...extra}
    />
    <Toaster />
  </AppDataProvider>
);
const show = (steps: ProgramStep[], cuid: string, done: string[] = [], extra?: Parameters<typeof pageOf>[2]) =>
  render(pageOf(withDone(steps, done), cuid, extra));
/** A server that answers when the test says it */
const later = () => {
  let answer: (result: ApiResult<Program>) => void = () => undefined;
  const promise = new Promise<ApiResult<Program>>((resolve) => {
    answer = resolve;
  });
  return { promise, answer: (result: ApiResult<Program>) => act(async () => answer(result)) };
};
/** The server answers each mark with the program as it is then */
const server = (steps: ProgramStep[], done: string[] = []) => {
  const held = new Set(done);
  return {
    mark: vi.spyOn(programs, 'markStep').mockImplementation(async (_community, _program, cuid) => {
      held.add(cuid);
      return good(withDone(steps, [...held]));
    }),
    unmark: vi.spyOn(programs, 'unmarkStep').mockImplementation(async (_community, _program, cuid) => {
      held.delete(cuid);
      return good(withDone(steps, [...held]));
    }),
  };
};
const end = () => screen.getByRole('region', { name: 'Go on' });
const nextLink = () => end().querySelector<HTMLElement>('[data-next-step]') as HTMLElement;
const outline = () => screen.getByRole('navigation', { name: 'Steps of the program' });
const violations = async () =>
  (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations;

beforeEach(() => {
  vi.restoreAllMocks();
  [router.reload, router.visit, router.replaceProp, router.on].forEach((call) => vi.mocked(call).mockReset());
  window.history.replaceState(null, '', '/page?program=notes-that-work');
  // The browser does not leave the page of the test
  document.addEventListener('click', stay);
});
const stay = (event: Event) => event.preventDefault();
afterEach(() => {
  document.removeEventListener('click', stay);
  vi.unstubAllGlobals();
});

describe('the header and the outline of the program (#1866)', () => {
  it('puts the program in the place of the course and of the space, and leaves the page one title', async () => {
    show([A, B, C, F], 'b', ['a'], { pages: [] });

    expect(screen.getByRole('heading', { level: 1 }).closest('header')).toHaveTextContent(/^Lesson, 10 minThe lesson/);
    expect(screen.queryByText(/Lesson 2 of 3/)).toBeNull();
    expect(screen.queryByRole('navigation', { name: 'Course outline' })).toBeNull();
    expect(screen.queryByRole('navigation', { name: 'Lessons of the course' })).toBeNull();
    const crumbs = within(screen.getByRole('list', { name: 'Breadcrumb' }));
    expect(crumbs.getByRole('link', { name: 'Notes that work' })).toHaveAttribute('href', '/programs.show/notes-that-work');
    expect(crumbs.queryByText('Course')).toBeNull();
    expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    expect(await violations()).toEqual([]);
  });

  it('is a closed bar after the header and before the text, in the code too', async () => {
    show([A, B, C, F], 'b', ['a']);

    const bar = outline();
    expect(bar.querySelector('details')).not.toHaveAttribute('open');
    expect(bar.querySelector('summary')).toHaveTextContent(/^🌱Step 2 of 4: Notes that work$/);
    const after = Node.DOCUMENT_POSITION_FOLLOWING;
    expect(screen.getByRole('heading', { level: 1 }).compareDocumentPosition(bar)).toBe(after);
    expect(bar.compareDocumentPosition(screen.getByText('Text'))).toBe(after);

    await userEvent.click(bar.querySelector('summary') as HTMLElement);
    expect(within(bar).getByRole('link', { name: 'Notes that work' })).toHaveAttribute('href', '/programs.show/notes-that-work');
    expect(within(bar).getByText('1 of 4 steps done')).toBeInTheDocument();
    expect(await violations()).toEqual([]);
  });

  it('is a column after the page from 1600 px, with the title of the program as its link', () => {
    vi.stubGlobal('matchMedia', () => ({ matches: true, addEventListener: () => undefined, removeEventListener: () => undefined }));
    show([A, B, C, F], 'b');

    expect(outline().querySelector('summary')).toBeNull();
    expect(screen.getByRole('article').compareDocumentPosition(outline())).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect(within(outline()).getByRole('link', { name: 'Notes that work' })).toHaveAttribute('href', '/programs.show/notes-that-work');
    expect(within(outline()).getByText('Step 2 of 4')).toBeInTheDocument();
  });

  it.each([
    ['the column', true],
    ['the bar, when it opens', false],
  ])('shows the current step in the middle of a long list: %s', async (_layout, isWide) => {
    vi.stubGlobal('matchMedia', () => ({ matches: isWide, addEventListener: () => undefined, removeEventListener: () => undefined }));
    // jsdom has no layout: the row is 800 px under the top of a list of 400 px
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
      const isCurrent = this.getAttribute('aria-current') === 'page';
      return { top: isCurrent ? 900 : 100, height: isCurrent ? 20 : 400 } as DOMRect;
    });
    show([A, B, C, F], 'b');
    const list = outline().querySelector<HTMLElement>('.overflow-y-auto') as HTMLElement;
    if (!isWide) {
      expect(list.scrollTop).toBe(0);
      document.removeEventListener('click', stay);
      await userEvent.click(outline().querySelector('summary') as HTMLElement);
    }
    await waitFor(() => expect(list.scrollTop).toBe(610));
  });

  it.each([
    ['the bar', false],
    ['the column', true],
  ])('shows the optional steps that the person opens in %s, and does not move for the fold of the current step', async (_layout, wide) => {
    vi.stubGlobal('matchMedia', () => ({ matches: wide, addEventListener: () => undefined, removeEventListener: () => undefined }));
    const shown = vi.spyOn(Element.prototype, 'scrollIntoView').mockImplementation(() => undefined);
    const { unmount } = show([A, B, { ...F, required: false }], 'b');
    const open = () => {
      const fold = within(outline()).getByText('Optional (1)').closest('details') as HTMLDetailsElement;
      const whole = fold.parentElement?.closest('details');
      if (whole) {
        whole.open = true;
      }
      const list = fold.closest('.overflow-y-auto') as HTMLElement;
      // The place of the current step, which the bar shows when it opens as a whole
      list.scrollTop = 50;
      vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
        return (this === list ? { top: 0, height: 400 } : { top: 0, height: 40 }) as DOMRect;
      });
      shown.mockClear();
      act(() => {
        fold.open = true;
        fold.dispatchEvent(new Event('toggle'));
      });
      return { fold, list };
    };
    const { fold, list } = open();
    expect(shown).toHaveBeenCalledExactlyOnceWith({ block: 'nearest' });
    expect(shown.mock.contexts).toEqual([fold]);
    expect(list.scrollTop).toBe(50);
    act(() => {
      fold.open = false;
      fold.dispatchEvent(new Event('toggle'));
    });
    expect(shown).toHaveBeenCalledTimes(1);
    unmount();

    show([A, B, { ...F, required: false }], 'f');
    open();
    expect(shown).not.toHaveBeenCalled();
  });

  it('leads to each open step with the program in the address, and a press there marks nothing', async () => {
    const { mark } = server([A, B, C, D, E]);
    show([A, B, C, D, E], 'b', ['a']);
    await userEvent.click(outline().querySelector('summary') as HTMLElement);

    const rows = within(outline());
    expect(rows.getByRole('link', { name: 'Write one note (done)' })).toHaveAttribute(
      'href',
      '/pages.show/course/page-a?program=notes-that-work',
    );
    expect(rows.getByRole('link', { name: 'Link two notes' })).toHaveAttribute('aria-current', 'page');
    expect(rows.getByRole('link', { name: 'The video (opens in a new tab)' })).toHaveAttribute('href', VIDEO.target.url);
    await userEvent.click(rows.getByRole('link', { name: 'Use a template' }));
    await userEvent.click(rows.getByRole('link', { name: 'The video (opens in a new tab)' }));

    expect(mark).not.toHaveBeenCalled();
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('shows of a closed step the title that the managers wrote for the program, else only its type', () => {
    show([A, C, closedStepOf('g', { title: 'Read the guide' })], 'a');

    const rows = within(outline()).getAllByRole('listitem', { hidden: true });
    expect(rows[1]).toHaveTextContent(/^Page, not open for you yet$/);
    expect(rows[2]).toHaveTextContent(/^Read the guide\s*Not open for you yet$/);
    expect(rows[1]?.querySelector('a, button')).toBeNull();
    expect(rows[2]?.querySelector('a, button')).toBeNull();
  });

  it('opens the fold of the optional steps when the page is one of them, and says its place', () => {
    show([A, { ...B, required: false }, F], 'b');

    expect(within(outline()).getByText('Optional step, after step 1')).toBeInTheDocument();
    expect(within(outline()).getByText('Optional (1)').closest('details')).toHaveAttribute('open');
  });
});

describe('"Done, next" (#1866)', () => {
  it('marks this step once and opens the next one, in another space too', async () => {
    const steps = [A, B, D];
    const { mark } = server(steps, ['a']);
    show(steps, 'b', ['a']);

    const next = within(end()).getByRole('link', { name: /^Done, next: Use a template Page, 5\smin, in Writing guides$/ });
    expect(next).toHaveAttribute('href', '/pages.show/guides/d?program=notes-that-work');
    await userEvent.dblClick(next);

    await waitFor(() => expect(router.visit).toHaveBeenCalledTimes(1));
    expect(router.visit).toHaveBeenCalledWith('/pages.show/guides/d?program=notes-that-work', expect.anything());
    expect(mark.mock.calls).toEqual([['c1', 'p1', 'b']]);
    // The words stay while the page goes
    expect(nextLink()).toHaveTextContent(/^Done, next:/);
    expect(nextLink()).toHaveAttribute('aria-busy', 'true');
  });

  it('is a plain link when the step is done', async () => {
    const { mark } = server([A, B]);
    show([A, B], 'a', ['a']);

    expect(nextLink()).toHaveTextContent(/^Next:/);
    await userEvent.click(nextLink());
    expect(mark).not.toHaveBeenCalled();
    expect(router.visit).not.toHaveBeenCalled();
  });

  it.each([['ctrlKey'], ['metaKey'], ['shiftKey']])('only marks at a press with %s: the next step opens in another tab', async (key) => {
    const { mark } = server([A, B]);
    show([A, B], 'a');
    document.removeEventListener('click', stay);

    const press = createEvent.click(nextLink(), { [key]: true });
    fireEvent(nextLink(), press);

    expect(press.defaultPrevented).toBe(false);
    await waitFor(() => expect(nextLink()).toHaveTextContent(/^Next:/));
    expect(mark).toHaveBeenCalledTimes(1);
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('stays when the mark did not work, says so, and the second press goes on without a mark', async () => {
    const mark = vi.spyOn(programs, 'markStep').mockResolvedValue(bad);
    show([A, B], 'a');

    await userEvent.click(nextLink());

    expect(await screen.findByText('Step 1 is not marked as done.')).toBeInTheDocument();
    expect(nextLink()).toHaveTextContent(/^Next:/);
    expect(nextLink()).toHaveFocus();
    expect(router.visit).not.toHaveBeenCalled();
    expect(await violations()).toEqual([]);

    await userEvent.click(nextLink());
    expect(mark).toHaveBeenCalledTimes(1);
  });

  it('marks it with "Try again", and the focus stays in the end of the step', async () => {
    vi.spyOn(programs, 'markStep')
      .mockResolvedValueOnce(bad)
      .mockResolvedValueOnce(good(withDone([A, B], ['a'])));
    show([A, B], 'a');
    await userEvent.click(within(end()).getByRole('button', { name: 'Mark as done' }));

    const again = await screen.findByRole('button', { name: 'Try again' });
    await waitFor(() => expect(again).toHaveFocus());
    await userEvent.click(again);

    expect(await screen.findByText('Step 1 is done')).toBeInTheDocument();
    expect(screen.queryByText('Step 1 is not marked as done.')).toBeNull();
    await waitFor(() => expect(nextLink()).toHaveFocus());
  });

  it('names the closed steps that it goes past, and how to get into their space', () => {
    const { unmount } = show([A, closedStepOf('x', { locked_space: WRITERS }), F], 'a');
    expect(end()).toHaveTextContent('Step 2 is not open for you yet.');
    expect(within(end()).getByRole('link', { name: 'How to get access: Writers circle' })).toBeInTheDocument();
    unmount();

    show([A, closedStepOf('x'), closedStepOf('y'), F], 'a');
    expect(end()).toHaveTextContent('Steps 2 and 3 are not open for you yet.');
    expect(within(end()).queryByRole('link', { name: /How to get access/ })).toBeNull();
  });

  it('marks and unmarks alone, on one button that keeps the focus, and leads to the page before', async () => {
    const { unmark } = server([A, B, F], ['a']);
    show([A, B, F], 'b', ['a']);
    expect(within(end()).getByRole('link', { name: /Previous/ })).toHaveAttribute(
      'href',
      '/pages.show/course/page-a?program=notes-that-work',
    );

    await userEvent.click(within(end()).getByRole('button', { name: 'Mark as done' }));
    const undo = await within(end()).findByRole('button', { name: 'Undo' });
    expect(end()).toHaveTextContent('Step 2 is done');
    expect(undo).toHaveFocus();
    expect(router.visit).not.toHaveBeenCalled();

    await userEvent.click(undo);
    expect(await within(end()).findByRole('button', { name: 'Mark as done' })).toHaveFocus();
    expect(unmark).toHaveBeenCalledWith('c1', 'p1', 'b');
  });
});

describe('one mark at a time (#1866)', () => {
  const press = (name: string) => userEvent.click(within(end()).getByRole('button', { name }));

  it('says nothing about the end before the answer: the button of the last step is busy and keeps the focus', async () => {
    const wait = later();
    vi.spyOn(programs, 'markStep').mockReturnValue(wait.promise);
    show([A, F], 'f', ['a']);

    await press('Mark as done');
    const button = within(end()).getByRole('button', { name: /Mark as done$/ });
    expect(button).toHaveAttribute('aria-busy', 'true');
    expect(button).toHaveFocus();
    expect(end()).not.toHaveTextContent(/You did everything|You completed|not open for you|is done/);

    await wait.answer(good(withDone([A, F], ['a', 'f'])));
    expect(end()).toHaveTextContent('You completed this program.');
    expect(within(end()).getByRole('button', { name: 'Undo' })).toHaveFocus();
  });

  it('says nothing about the end when the last mark is refused, and "Try again" gets the focus', async () => {
    const wait = later();
    vi.spyOn(programs, 'markStep').mockReturnValue(wait.promise);
    show([A, C, F], 'f', ['a']);

    await press('Mark as done');
    expect(end()).not.toHaveTextContent('You did everything');
    await wait.answer(bad);
    expect(end()).toHaveTextContent('Step 3 is not marked as done.');
    expect(end()).not.toHaveTextContent('You did everything');
    expect(within(end()).getByRole('button', { name: 'Try again' })).toHaveFocus();
  });

  it('marks the step again when "Done, next" comes while "Undo" runs, and then goes on', async () => {
    const wait = later();
    vi.spyOn(programs, 'unmarkStep').mockReturnValue(wait.promise);
    const mark = vi.spyOn(programs, 'markStep').mockResolvedValue(good(withDone([A, B], ['a'])));
    show([A, B], 'a', ['a']);

    await press('Undo');
    expect(nextLink()).toHaveTextContent(/^Done, next:/);
    await userEvent.click(nextLink());
    expect(mark).not.toHaveBeenCalled();
    expect(router.visit).not.toHaveBeenCalled();

    await wait.answer(good(withDone([A, B])));
    expect(mark).toHaveBeenCalledTimes(1);
    expect(router.visit).toHaveBeenCalledTimes(1);
  });

  it('waits for the mark that runs when "Next" comes, and stays when that mark is refused', async () => {
    document.removeEventListener('click', stay);
    for (const isRefused of [false, true]) {
      vi.mocked(router.visit).mockReset();
      const wait = later();
      const mark = vi.spyOn(programs, 'markStep').mockReset().mockReturnValue(wait.promise);
      const { unmount } = show([A, B], 'a');
      await press('Mark as done');
      expect(nextLink()).toHaveTextContent(/^Next:/);

      const click = createEvent.click(nextLink());
      fireEvent(nextLink(), click);
      expect(click.defaultPrevented).toBe(true);
      expect(nextLink()).toHaveAttribute('aria-busy', 'true');
      expect(nextLink()).toHaveTextContent(/^Next:/);
      expect(router.visit).not.toHaveBeenCalled();

      await wait.answer(isRefused ? bad : good(withDone([A, B], ['a'])));
      expect(router.visit).toHaveBeenCalledTimes(isRefused ? 0 : 1);
      expect(mark).toHaveBeenCalledTimes(1);
      expect(screen.queryAllByRole('button', { name: 'Try again' })).toHaveLength(isRefused ? 1 : 0);
      unmount();
    }
  });

  it('keeps "Try again" after a double click on a mark that is refused: its second click is not an undo', async () => {
    const wait = later();
    vi.spyOn(programs, 'markStep').mockReturnValue(wait.promise);
    const unmark = vi.spyOn(programs, 'unmarkStep');
    show([A, B], 'a');

    await userEvent.dblClick(within(end()).getByRole('button', { name: 'Mark as done' }));
    await wait.answer(bad);

    expect(end()).toHaveTextContent('Step 1 is not marked as done.');
    expect(within(end()).getByRole('button', { name: 'Try again' })).toBeInTheDocument();
    expect(unmark).not.toHaveBeenCalled();
  });

  it('does what the person asked last: an undo stops the way on, and sends one undo after the mark', async () => {
    const wait = later();
    const mark = vi.spyOn(programs, 'markStep').mockReturnValue(wait.promise);
    const unmark = vi.spyOn(programs, 'unmarkStep').mockResolvedValue(good(withDone([A, B])));
    show([A, B], 'a');

    await userEvent.click(nextLink());
    await press('Undo');
    expect(nextLink()).not.toHaveAttribute('aria-busy');
    // Two more wishes, and the last one is again an undo
    await press('Mark as done');
    await press('Undo');
    expect(unmark).not.toHaveBeenCalled();

    await wait.answer(good(withDone([A, B], ['a'])));
    expect(mark).toHaveBeenCalledTimes(1);
    expect(unmark).toHaveBeenCalledTimes(1);
    expect(router.visit).not.toHaveBeenCalled();
    expect(within(end()).getByRole('button', { name: 'Mark as done' })).toBeInTheDocument();
  });

  it('says it when an undo is refused, with "Try again"', async () => {
    const unmark = vi
      .spyOn(programs, 'unmarkStep')
      .mockResolvedValueOnce(bad)
      .mockResolvedValueOnce(good(withDone([A, B])));
    show([A, B], 'a', ['a']);

    await press('Undo');
    expect(end()).toHaveTextContent('Step 1 is still marked as done.');
    await press('Try again');
    expect(unmark).toHaveBeenCalledTimes(2);
    expect(end()).not.toHaveTextContent('still marked');
    expect(within(end()).getByRole('button', { name: 'Mark as done' })).toBeInTheDocument();
  });

  it('sends nothing for a wish that the server has already', async () => {
    const wait = later();
    const mark = vi.spyOn(programs, 'markStep').mockReturnValue(wait.promise);
    const unmark = vi.spyOn(programs, 'unmarkStep');
    show([A, B], 'a');

    await press('Mark as done');
    await press('Undo');
    await press('Mark as done');
    await wait.answer(good(withDone([A, B], ['a'])));

    expect(mark).toHaveBeenCalledTimes(1);
    expect(unmark).not.toHaveBeenCalled();
    expect(end()).toHaveTextContent('Step 1 is done');
  });

  it('goes on after a newer wish worked, also when the older one was refused', async () => {
    const [older, newer] = [later(), later()];
    const mark = vi.spyOn(programs, 'markStep').mockReturnValueOnce(older.promise).mockReturnValueOnce(newer.promise);
    show([A, B], 'a');

    await press('Mark as done');
    await press('Undo');
    await userEvent.click(nextLink());
    await older.answer(bad);
    expect(within(end()).queryByRole('button', { name: 'Try again' })).toBeNull();
    expect(router.visit).not.toHaveBeenCalled();

    await newer.answer(good(withDone([A, B], ['a'])));
    expect(mark).toHaveBeenCalledTimes(2);
    expect(router.visit).toHaveBeenCalledTimes(1);
  });

  it('sends an undo that waits, also after the person left the page', async () => {
    const wait = later();
    vi.spyOn(programs, 'markStep').mockReturnValue(wait.promise);
    const unmark = vi.spyOn(programs, 'unmarkStep').mockResolvedValue(good(withDone([A, B])));
    const { unmount } = show([A, B], 'a');

    await press('Mark as done');
    await press('Undo');
    unmount();
    await wait.answer(good(withDone([A, B], ['a'])));

    expect(unmark.mock.calls).toEqual([['c1', 'p1', 'a']]);
  });

  it('stops the way on with an "Undo" while the next page loads', async () => {
    const { unmark } = server([A, B]);
    const cancel = vi.fn();
    vi.mocked(router.visit).mockImplementation((_href, options) => options?.onCancelToken?.({ cancel }));
    show([A, B], 'a');
    await userEvent.click(nextLink());
    await waitFor(() => expect(router.visit).toHaveBeenCalledTimes(1));

    await press('Undo');

    expect(cancel).toHaveBeenCalledTimes(1);
    expect(unmark).toHaveBeenCalledTimes(1);
    expect(nextLink()).not.toHaveAttribute('aria-busy');
  });

  it.each([
    ['"Previous"', () => within(end()).getByRole('link', { name: /^Previous/ })],
    ['a step of the outline', () => within(outline()).getByRole('link', { name: 'Write one note (done)', hidden: true })],
  ])('opens %s at once during a mark, and the page that opens reads the program at the answer', async (_name, link) => {
    const wait = later();
    vi.spyOn(programs, 'markStep').mockReturnValue(wait.promise);
    const { unmount } = show([A, B, F], 'b', ['a']);
    await press('Mark as done');
    document.removeEventListener('click', stay);
    const click = createEvent.click(link());
    fireEvent(link(), click);
    expect(click.defaultPrevented).toBe(false);

    // The server read this page before the mark
    unmount();
    show([A, B, F], 'a', ['a']);
    expect(router.reload).not.toHaveBeenCalled();
    await wait.answer(good(withDone([A, B, F], ['a', 'b'])));

    expect(router.reload).toHaveBeenCalledTimes(1);
    expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['program'] }));
  });

  it('reads the program once in the page that opens when the answer came during its visit', async () => {
    let visits: (only: string[]) => void = () => undefined;
    vi.mocked(router.on).mockImplementation((name, listener) => {
      if (name === 'start') {
        visits = (only) => (listener as (event: unknown) => void)({ detail: { visit: { only } } });
      }
      return () => undefined;
    });
    for (const [only, reads] of [[['page'], 0] as const, [[], 1] as const]) {
      const wait = later();
      vi.spyOn(programs, 'markStep').mockReset().mockReturnValue(wait.promise);
      const old = show([A, B, F], 'b', ['a']);
      await press('Mark as done');
      act(() => visits([...only]));
      await wait.answer(good(withDone([A, B, F], ['a', 'b'])));
      old.unmount();
      vi.mocked(router.reload).mockReset();

      const opened = show([A, B, F], 'a', ['a']);
      expect(router.reload).toHaveBeenCalledTimes(reads);
      opened.unmount();
    }
    // The next page of a quiet visit reads nothing
    vi.mocked(router.reload).mockReset();
    show([A, B, F], 'a', ['a']);
    expect(router.reload).not.toHaveBeenCalled();
  });

  it('stops the second press while it goes on, and does not open the page when the person left meanwhile', async () => {
    document.removeEventListener('click', stay);
    const wait = later();
    vi.spyOn(programs, 'markStep').mockReturnValue(wait.promise);
    const { unmount } = show([A, B], 'a');
    fireEvent.click(nextLink());

    const second = createEvent.click(nextLink());
    fireEvent(nextLink(), second);
    expect(second.defaultPrevented).toBe(true);

    unmount();
    await wait.answer(good(withDone([A, B], ['a'])));
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('stops a press while the next page loads', async () => {
    document.removeEventListener('click', stay);
    server([A, B]);
    show([A, B], 'a');
    fireEvent.click(nextLink());
    await waitFor(() => expect(router.visit).toHaveBeenCalledTimes(1));

    const late = createEvent.click(nextLink());
    fireEvent(nextLink(), late);
    expect(late.defaultPrevented).toBe(true);
    expect(router.visit).toHaveBeenCalledTimes(1);
  });

  it.each([
    ['a page', [A, B]],
    ['a web address', [A, E, F]],
  ])('marks the step at a press of the middle button on %s, which the browser opens in another tab', async (_kind, steps) => {
    const { mark } = server(steps);
    show(steps, 'a');

    const middle = new MouseEvent('auxclick', { bubbles: true, cancelable: true, button: 1 });
    await act(async () => void nextLink().dispatchEvent(middle));

    expect(middle.defaultPrevented).toBe(false);
    expect(mark.mock.calls).toEqual([['c1', 'p1', 'a']]);
    expect(router.visit).not.toHaveBeenCalled();
    // The right button opens a menu only
    await act(async () => void nextLink().dispatchEvent(new MouseEvent('auxclick', { bubbles: true, button: 2 })));
    expect(mark).toHaveBeenCalledTimes(1);
  });

  it('forgets the refused mark when the step was done somewhere else', async () => {
    vi.spyOn(programs, 'markStep').mockResolvedValue(bad);
    const { rerender } = show([A, B], 'a');
    await userEvent.click(nextLink());
    expect(end()).toHaveTextContent('Step 1 is not marked as done.');

    // The person comes back to the window: the page reads the program again
    act(() => void window.dispatchEvent(new Event('focus')));
    rerender(pageOf(withDone([A, B], ['a']), 'a'));
    expect(end()).not.toHaveTextContent('not marked as done');
    expect(end()).toHaveTextContent('Step 1 is done');
  });

  it('has its live regions in the accessibility tree before their words', () => {
    show([A, B], 'a');
    const empty = [...end().querySelectorAll('[role="status"]')].filter((region) => region.textContent === '');
    expect(empty.length).toBeGreaterThan(1);
    empty.forEach((region) => expect(region).not.toHaveClass('empty:hidden'));
  });
});

describe('a next step that is a web address (#1866)', () => {
  const steps = [A, E, F];

  it('opens from a real link, beside the mark of this step, and this page becomes the end of the web step', async () => {
    const { mark } = server(steps);
    show(steps, 'a');
    document.removeEventListener('click', stay);
    const link = nextLink();
    expect(link).toHaveAttribute('href', VIDEO.target.url);
    expect(link).toHaveAttribute('target', '_blank');
    expect(link).toHaveAttribute('rel', 'noopener noreferrer');

    const press = createEvent.click(link);
    // jsdom opens no tab
    act(() => void link.dispatchEvent(press));

    // Nothing stops the browser, and nothing waits for the answer
    expect(press.defaultPrevented).toBe(false);
    expect(end()).toHaveTextContent('Step 2 of 3, open in another tab');
    expect(end()).toHaveTextContent('Did it? Then go on from here.');
    expect(within(end()).getByRole('link', { name: 'Open it again (opens in a new tab)' })).toHaveAttribute('href', VIDEO.target.url);
    expect(await within(end()).findByText('Step 1 is done')).toBeInTheDocument();
    // To open it marks this step only
    expect(mark.mock.calls).toEqual([['c1', 'p1', 'a']]);
    expect(await violations()).toEqual([]);

    await userEvent.click(within(end()).getByRole('link', { name: /^Done, next: Find a note/ }));
    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/pages.show/course/page-f?program=notes-that-work', expect.anything()));
    expect(mark.mock.calls).toEqual([
      ['c1', 'p1', 'a'],
      ['c1', 'p1', 'e'],
    ]);
  });

  it('says it when the mark of this step did not work, with "Try again"', async () => {
    const mark = vi
      .spyOn(programs, 'markStep')
      .mockResolvedValueOnce(bad)
      .mockResolvedValueOnce(good(withDone(steps, ['a'])));
    show(steps, 'a');

    await userEvent.click(nextLink());

    expect(await screen.findByText('Step 1 is not marked as done.')).toBeInTheDocument();
    expect(end()).toHaveTextContent('Step 2 of 3, open in another tab');
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }));
    expect(await screen.findByText('Step 1 is done')).toBeInTheDocument();
    expect(mark.mock.calls.map(([, , cuid]) => cuid)).toEqual(['a', 'a']);
  });

  it('says that it opens a new tab, and "Previous" stays the page before this one', async () => {
    show([F, A, E, B], 'a', ['a']);
    expect(nextLink()).toHaveTextContent('example.com, 15 min, in a new tab');

    await userEvent.click(nextLink());
    expect(within(end()).getByRole('link', { name: /^Previous/ })).toHaveAttribute(
      'href',
      '/pages.show/course/page-f?program=notes-that-work',
    );
  });

  it('is the end of this step again when the web address leaves the program', async () => {
    const { rerender } = show(steps, 'a', ['a']);
    await userEvent.click(nextLink());
    expect(end()).toHaveTextContent('open in another tab');

    rerender(pageOf(withDone([A, F], ['a']), 'a'));
    expect(end()).not.toHaveTextContent('open in another tab');
    expect(nextLink()).toHaveTextContent('Find a note');
  });

  it('is the end of this step again after an undo, and never leads back to this same page', async () => {
    server([A, E], ['a']);
    show([A, E], 'a', ['a']);
    await userEvent.click(nextLink());
    await userEvent.click(within(end()).getByRole('button', { name: 'Undo' }));

    expect(nextLink()).toHaveTextContent(/^Done, next:\s?The video/);
    expect(within(end()).getAllByRole('button', { name: 'Mark as done' })).toHaveLength(1);
  });

  it('never leads back to this same page when its mark was refused', async () => {
    vi.spyOn(programs, 'markStep')
      .mockResolvedValueOnce(bad)
      .mockResolvedValueOnce(good(withDone([A, E], ['e'])));
    show([A, E], 'a');
    await userEvent.click(nextLink());

    expect(end()).toHaveTextContent('This is the last step.');
    expect(nextLink()).toBeNull();
    await userEvent.click(within(end()).getByRole('button', { name: 'Mark as done' }));
    // What is left is this step
    expect(end()).not.toHaveTextContent('You did everything');
    expect(end()).toHaveTextContent('Step 1 is not marked as done.');
  });

  it('ends the program when it is the last step', async () => {
    server([A, E], ['a']);
    show([A, E], 'a', ['a']);

    await userEvent.click(nextLink());
    expect(end()).toHaveTextContent('This is the last step.');
    await waitFor(() => expect(end()).toContainElement(document.activeElement as HTMLElement));
    await userEvent.click(within(end()).getByRole('button', { name: 'Mark as done' }));

    expect(await within(end()).findByText('You completed this program.')).toBeInTheDocument();
  });
});

describe('the end of the program (#1866)', () => {
  it('leads back to the first step that is left', async () => {
    const { mark } = server([A, B, F]);
    show([A, B, F], 'f');

    expect(end()).toHaveTextContent('This is the last step. 2 steps before it are not done yet.');
    await userEvent.click(within(end()).getByRole('link', { name: /^Done, go back to: Write one note/ }));
    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/pages.show/course/page-a?program=notes-that-work', expect.anything()));
    expect(mark).toHaveBeenCalledWith('c1', 'p1', 'f');
  });

  it('is complete after the last mark, and offers the other programs', async () => {
    server([A, F], ['a']);
    show([A, F], 'f', ['a']);

    await userEvent.click(within(end()).getByRole('button', { name: 'Mark as done' }));

    expect(await within(end()).findByText('You completed this program.')).toBeInTheDocument();
    expect(end()).toHaveTextContent('You now have: a small set of notes that you use each day');
    expect(within(end()).getByRole('link', { name: 'See the other programs' })).toBeInTheDocument();
    expect(end()).toContainElement(document.activeElement as HTMLElement);
    expect(await violations()).toEqual([]);
  });

  it('says that the program is complete on an optional last step too, which can still be marked', () => {
    show([A, { ...F, required: false }], 'f', ['a']);

    expect(end()).toHaveTextContent('You completed this program.');
    expect(end()).not.toHaveTextContent('This is the last step.');
    expect(within(end()).getByRole('button', { name: 'Mark as done' })).toBeInTheDocument();
  });

  it('says that everything that is open is done, and who to ask for the rest', async () => {
    server([A, B, C], ['a']);
    const { unmount } = show([A, B, C], 'b', ['a']);
    expect(end()).toHaveTextContent('This is the last step that is open for you.');
    await userEvent.click(within(end()).getByRole('button', { name: 'Mark as done' }));

    expect(await within(end()).findByText('You did everything that is open for you.')).toBeInTheDocument();
    expect(end()).toHaveTextContent('2 of 3 steps done. Step 3 is not open for you yet.');
    expect(within(end()).getByRole('link', { name: 'Ask the team' })).toBeInTheDocument();
    unmount();

    show([A, closedStepOf('x', { locked_space: WRITERS })], 'a', ['a']);
    expect(within(end()).getAllByRole('link', { name: 'How to get access: Writers circle' })).toHaveLength(1);
  });
});

describe('what comes next, at the end (#1868)', () => {
  const after = { next_programs: [nextProgramOf('p2', { title: 'Letters', for_whom: 'You want to write' })] };

  it('comes with the answer of the last mark', async () => {
    vi.spyOn(programs, 'markStep').mockResolvedValue(good({ ...withDone([A, B], ['a', 'b']), ...after }));
    render(pageOf(withDone([A, B], ['a']), 'b'));
    await userEvent.click(within(end()).getByRole('button', { name: 'Mark as done' }));

    expect(await within(end()).findByRole('region', { name: 'What comes next' })).toHaveTextContent('Letters');
  });

  it('is under what the person reached, before the catalog, and not before the last mark', async () => {
    const { unmount } = render(pageOf({ ...withDone([A, B], ['a']), ...after }, 'b'));
    expect(screen.queryByText('What comes next')).toBeNull();
    unmount();

    render(pageOf({ ...withDone([A, B], ['a', 'b']), ...after }, 'b'));
    const next = within(end()).getByRole('region', { name: 'What comes next' });
    expect(next).toHaveTextContent('You want to write');
    expect(within(next).getByRole('link', { name: 'Letters' })).toHaveAttribute('href', '/programs.show/program-p2');
    expect(next.compareDocumentPosition(within(end()).getByRole('link', { name: 'See the other programs' }))).toBe(
      Node.DOCUMENT_POSITION_FOLLOWING,
    );
    expect(await violations()).toEqual([]);
  });
});

describe('the last mark, wherever its step is in the path', () => {
  const quietNext = () => within(end()).getByRole('link', { name: /^Next: / });
  const markIt = async () => userEvent.click(within(end()).getByRole('button', { name: 'Mark as done' }));

  it.each([
    ['the first', 'a', 'Link two notes', '/pages.show/course/page-b?program=notes-that-work'],
    ['a middle', 'b', 'Find a note', '/pages.show/course/page-f?program=notes-that-work'],
  ])('shows the end on %s step, with the outcome, and "Next" stays as a quiet link', async (_place, cuid, title, href) => {
    const steps = [A, B, F];
    const others = ['a', 'b', 'f'].filter((other) => other !== cuid);
    const { mark, unmark } = server(steps, others);
    show(steps, cuid, others);

    expect(end()).toHaveTextContent('Only this step is left.');
    expect(within(end()).getAllByRole('button', { name: 'Mark as done' })).toHaveLength(1);
    // The button does not say that it goes on: it does not
    expect(nextLink()).toBeNull();
    expect(quietNext()).toHaveTextContent(`Next: ${title}`);
    await markIt();

    expect(await within(end()).findByText('You completed this program.')).toBeInTheDocument();
    expect(end()).toHaveTextContent('You now have: a small set of notes that you use each day');
    expect(within(end()).getByRole('link', { name: 'See the other programs' })).toBeInTheDocument();
    expect(quietNext()).toHaveAttribute('href', href);
    expect(mark).toHaveBeenCalledTimes(1);
    expect(router.visit).not.toHaveBeenCalled();
    // Once on the page, and no message that says it again
    expect(screen.getAllByText('You completed this program.')).toHaveLength(1);
    expect(within(end()).getByRole('button', { name: 'Undo' })).toHaveFocus();
    expect(await violations()).toEqual([]);

    await userEvent.click(within(end()).getByRole('button', { name: 'Undo' }));
    expect(await within(end()).findByText('Only this step is left.')).toBeInTheDocument();
    expect(end()).not.toHaveTextContent('You completed');
    expect(unmark).toHaveBeenCalledTimes(1);
    await markIt();
    expect(await within(end()).findByText('You completed this program.')).toBeInTheDocument();
  });

  it.each([
    ['before', [C, A, F], 'Step 1 is not open for you yet.'],
    ['after', [A, C, F], 'Step 2 is not open for you yet.'],
  ])('says what is still closed when a closed step is %s it', async (_place, steps, closed) => {
    server(steps, ['f']);
    show(steps, 'a', ['f']);
    expect(end()).toHaveTextContent('Only this step is left of the ones that are open for you.');

    await markIt();
    expect(await within(end()).findByText('You did everything that is open for you.')).toBeInTheDocument();
    expect(end()).toHaveTextContent(`2 of 3 steps done. ${closed}`);
    expect(within(end()).getByRole('link', { name: 'Ask the team' })).toBeInTheDocument();
    expect(quietNext()).toHaveTextContent('Next: Find a note');
    expect(end()).not.toHaveTextContent('You now have');
  });

  it('is the end with an optional step left, and the way on goes past that step', async () => {
    const steps = [A, { ...B, required: false }, F];
    server(steps, ['f']);
    show(steps, 'a', ['f']);
    await markIt();

    expect(await within(end()).findByText('You completed this program.')).toBeInTheDocument();
    expect(quietNext()).toHaveTextContent('Next: Find a note');
  });

  it('is not said again on a page that the person reads later, nor after the mark of an optional step', async () => {
    const steps = [A, { ...B, required: false }, F];
    server(steps, ['a', 'f']);
    const { unmount } = show(steps, 'a', ['a', 'f']);
    expect(nextLink()).toHaveTextContent(/^Next:/);
    expect(end()).not.toHaveTextContent('You completed');
    unmount();

    show(steps, 'b', ['a', 'f']);
    await userEvent.click(nextLink());
    await waitFor(() => expect(router.visit).toHaveBeenCalledTimes(1));
    expect(end()).not.toHaveTextContent('You completed');
  });

  it('shows after a passed quiz too, when the page reads the program again', async () => {
    const steps = [A, B, F];
    const quiz = { quiz: { cuid: 'q', updated_at: now, questions: [] }, result: null } as unknown as LessonQuiz;
    const { rerender } = show(steps, 'b', ['a', 'f'], { quiz });
    await userEvent.click(screen.getByRole('button', { name: 'Pass the quiz' }));
    rerender(pageOf(withDone(steps, ['a', 'b', 'f']), 'b', { quiz }));

    expect(end()).toHaveTextContent('You completed this program.');
    expect(quietNext()).toHaveTextContent('Next: Find a note');
  });

  describe('in the result of the quiz that ended it', () => {
    const quiz = { quiz: { cuid: 'q', updated_at: now, questions: [] }, result: null } as unknown as LessonQuiz;
    const line = () => screen.getByTestId('after-result');
    const pass = () => userEvent.click(screen.getByRole('button', { name: 'Pass the quiz' }));

    it('has one line with the way to the end, which a screen reader says one time', async () => {
      const { rerender } = show([A, B, F], 'b', ['a', 'f'], { quiz });
      await pass();
      // Not before the server says it
      expect(line()).toBeEmptyDOMElement();
      rerender(pageOf(withDone([A, B, F], ['a', 'b', 'f']), 'b', { quiz }));

      expect(line()).toHaveTextContent('You completed this program. Go to the end of this page');
      const said = screen.getAllByText('You completed this program.').filter((words) => words.closest('[role="status"], [aria-live]'));
      expect(said).toHaveLength(1);
      expect(end()).toContainElement(said[0] as HTMLElement);
      await userEvent.click(within(line()).getByRole('button', { name: 'Go to the end of this page' }));
      expect(end().querySelector('[data-program-end]')).toHaveFocus();
      expect(await violations()).toEqual([]);
    });

    it('keeps the line after another pass, and loses it with an "Undo"', async () => {
      server([A, B, F], ['a', 'b', 'f']);
      const { rerender } = show([A, B, F], 'b', ['a', 'f'], { quiz });
      await pass();
      rerender(pageOf(withDone([A, B, F], ['a', 'b', 'f']), 'b', { quiz }));
      await pass();
      expect(line()).toHaveTextContent('You completed this program.');
      await userEvent.click(within(end()).getByRole('button', { name: 'Undo' }));
      expect(line()).toBeEmptyDOMElement();
    });

    it('says what is true when a closed step is left', async () => {
      const { rerender } = show([A, B, C], 'b', ['a'], { quiz });
      await pass();
      rerender(pageOf(withDone([A, B, C], ['a', 'b']), 'b', { quiz }));
      expect(line()).toHaveTextContent('You did everything that is open for you. Go to the end of this page');
    });

    it('has no line for a person who tries the program: they have no end (#1881)', async () => {
      const { rerender } = show([A, B], 'b', ['a'], { quiz });
      await pass();
      rerender(pageOf({ ...withDone([A, B], ['a', 'b']), way_in: { type: 'team' } }, 'b', { quiz }));
      expect(line()).toBeEmptyDOMElement();
    });

    it('has no line for a quiz that ends nothing, for one that is not passed, and in a program that was complete before', async () => {
      const { rerender, unmount } = show([A, B, F], 'b', ['a'], { quiz });
      await pass();
      rerender(pageOf(withDone([A, B, F], ['a', 'b']), 'b', { quiz }));
      expect(line()).toBeEmptyDOMElement();
      unmount();

      const { rerender: again, unmount: gone } = show([A, B, F], 'b', ['a', 'f'], { quiz });
      await userEvent.click(screen.getByRole('button', { name: 'Fail the quiz' }));
      again(pageOf(withDone([A, B, F], ['a', 'b', 'f']), 'b', { quiz }));
      expect(line()).toBeEmptyDOMElement();
      gone();

      show([A, B, F], 'b', ['a', 'b', 'f'], { quiz });
      await pass();
      expect(line()).toBeEmptyDOMElement();
    });
  });

  it('stays here when the answer of "Done, next" says that nothing is left any more', async () => {
    // The person did the other step in another tab
    vi.spyOn(programs, 'markStep').mockResolvedValue(good(withDone([A, B, F], ['a', 'b', 'f'])));
    show([A, B, F], 'a', ['f']);
    await userEvent.click(nextLink());

    expect(await within(end()).findByText('You completed this program.')).toBeInTheDocument();
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('has "Try again" when the last mark is refused, and says nothing about the end', async () => {
    vi.spyOn(programs, 'markStep').mockResolvedValue(bad);
    show([A, F], 'a', ['f']);
    await markIt();

    expect(await within(end()).findByRole('button', { name: 'Try again' })).toBeInTheDocument();
    expect(end()).toHaveTextContent('Step 1 is not marked as done.');
    expect(end()).not.toHaveTextContent('You completed');
    expect(quietNext()).toBeInTheDocument();
  });

  it('is on the end of a web address in the middle too', async () => {
    const steps = [A, E, F];
    server(steps, ['a', 'f']);
    show(steps, 'a', ['a', 'f']);
    await userEvent.click(nextLink());
    expect(end()).toHaveTextContent('Only this step is left.');
    await markIt();
    expect(await within(end()).findByText('You completed this program.')).toBeInTheDocument();
  });

  it('opens a web address that is done in a new tab, and the end stays', async () => {
    const steps = [A, E, F];
    server(steps, ['e', 'f']);
    show(steps, 'a', ['e', 'f']);
    await markIt();
    await within(end()).findByText('You completed this program.');

    const link = quietNext();
    expect(link).toHaveAttribute('href', VIDEO.target.url);
    expect(link).toHaveAttribute('target', '_blank');
    expect(link).toHaveAttribute('rel', 'noopener noreferrer');
    await userEvent.click(link);
    expect(end()).toHaveTextContent('You completed this program.');
    expect(end()).not.toHaveTextContent('open in another tab');
  });

  // The page is another one. Its messages stay
  const elsewhere = (
    <AppDataProvider>
      <Toaster />
    </AppDataProvider>
  );

  it.each([
    ['the program is complete', [A, F], ['a', 'f'], 'You completed this program.', 'You did everything that is open for you.'],
    ['a step is closed', [A, C, F], ['a', 'f'], 'You did everything that is open for you.', 'You completed this program.'],
  ])('is a message for a person who opened another page before the answer: %s', async (_case, steps, done, words, others) => {
    const wait = later();
    vi.spyOn(programs, 'markStep').mockReturnValue(wait.promise);
    const { rerender } = show(steps, 'a', ['f']);
    await markIt();
    rerender(elsewhere);
    await wait.answer(good(withDone(steps, done)));
    expect(await screen.findByText(words)).toBeInTheDocument();
    expect(screen.queryByText(others)).toBeNull();
  });

  it('is a message on a step of another program', async () => {
    const wait = later();
    vi.spyOn(programs, 'markStep').mockReturnValue(wait.promise);
    const { rerender } = show([A, F], 'a', ['f']);
    await markIt();
    rerender(elsewhere);
    rerender(pageOf({ ...withDone([B, D]), cuid: 'p2', title: 'A calm week' }, 'b'));
    await wait.answer(good(withDone([A, F], ['a', 'f'])));
    expect(await screen.findByText('You completed this program.')).toBeInTheDocument();
  });

  it('is there once when the page that the person opened shows it', async () => {
    const wait = later();
    vi.spyOn(programs, 'markStep').mockReturnValue(wait.promise);
    const steps = [A, F];
    const { rerender } = show(steps, 'a', ['f']);
    await markIt();
    rerender(elsewhere);
    // Its program is the one of before the answer
    rerender(pageOf(withDone(steps, ['f']), 'f'));
    await wait.answer(good(withDone(steps, ['a', 'f'])));
    rerender(pageOf(withDone(steps, ['a', 'f']), 'f'));
    expect(await screen.findAllByText('You completed this program.')).toHaveLength(1);
    expect(end()).toHaveTextContent('You completed this program.');
  });

  it('comes back after an "Undo" in a program that was complete before', async () => {
    const steps = [A, B, F];
    server(steps, ['a', 'b', 'f']);
    show(steps, 'a', ['a', 'b', 'f']);
    await userEvent.click(within(end()).getByRole('button', { name: 'Undo' }));
    await within(end()).findByText('Only this step is left.');
    await markIt();
    expect(await within(end()).findByText('You completed this program.')).toBeInTheDocument();
  });

  it('comes back to the step of the page after a web address, when that step is the only one left', async () => {
    const steps = [A, E, F];
    vi.spyOn(programs, 'markStep').mockImplementation(async (_community, _program, cuid) =>
      cuid === 'a' ? bad : good(withDone(steps, ['e', 'f'])),
    );
    show(steps, 'a', ['f']);
    await userEvent.click(nextLink());
    await within(end()).findByText(/open in another tab/);
    await within(end()).findByText('Step 1 is not marked as done.');
    await userEvent.click(nextLink());

    expect(await within(end()).findByText('Only this step is left.')).toBeInTheDocument();
    expect(end()).not.toHaveTextContent('open in another tab');
    expect(within(end()).getByRole('button', { name: 'Try again' })).toBeInTheDocument();
  });

  it('shows on an optional step when the person did the rest in another tab, with a step that is still closed', () => {
    const steps = [A, { ...B, required: false }, C];
    const { rerender } = show(steps, 'b');
    rerender(pageOf(withDone(steps, ['a']), 'b'));
    expect(end()).toHaveTextContent('You did everything that is open for you.');
  });

  it('is said by a screen reader: its words come into a region that was there before', async () => {
    server([A, F], ['f']);
    show([A, F], 'a', ['f']);
    const regions = within(end()).getAllByRole('status');
    await markIt();
    const words = await within(end()).findByText('You completed this program.');
    expect(regions).toContain(words.closest('[role="status"]'));
  });
});

describe('a lesson with a quiz', () => {
  const quizOf = (result: { passed: boolean } | null) =>
    ({ quiz: { quiz: { cuid: 'q', updated_at: now, questions: [] }, result } }) as unknown as { quiz: LessonQuiz };

  it('has a quiet "Next" that says it and marks nothing, until the quiz is passed', async () => {
    const { mark } = server([A, B, F]);
    show([A, B, F], 'a', [], quizOf(null));

    expect(nextLink()).toHaveTextContent(/^You did not do the quiz\. Next: Link two notes/);
    expect(nextLink()).not.toHaveClass('bg-secondary');
    await userEvent.click(nextLink());
    expect(mark).not.toHaveBeenCalled();

    await userEvent.click(screen.getByRole('button', { name: 'Fail the quiz' }));
    expect(nextLink()).toHaveTextContent(/^You did not pass the quiz yet\. Next: Link two notes/);
    await userEvent.click(screen.getByRole('button', { name: 'Pass the quiz' }));
    expect(nextLink()).toHaveTextContent(/^Done, next:/);
    expect(nextLink()).toHaveClass('bg-secondary');
  });

  it('can still be marked by hand. "Check my answers" stays the main button until the pass', async () => {
    server([A, B, F]);
    show([A, B, F], 'a', [], quizOf({ passed: false }));
    await userEvent.click(within(end()).getByRole('button', { name: 'Mark as done' }));

    expect(await within(end()).findByText('Step 1 is done')).toBeInTheDocument();
    expect(nextLink()).toHaveTextContent(/^You did not pass the quiz yet\. Next: Link two notes/);
    expect(nextLink()).not.toHaveClass('bg-secondary');
    await userEvent.click(screen.getByRole('button', { name: 'Pass the quiz' }));
    expect(nextLink()).toHaveTextContent(/^Next: Link two notes/);
    expect(nextLink()).toHaveClass('bg-secondary');
  });

  it('forgets the answer to a quiz that a manager changed', async () => {
    const changed = quizOf(null);
    changed.quiz.quiz.updated_at = new Date('2026-12-22T10:00:00Z');
    const { rerender } = show([A, B, F], 'a', [], quizOf(null));
    await userEvent.click(screen.getByRole('button', { name: 'Pass the quiz' }));
    expect(nextLink()).toHaveTextContent(/^Done, next:/);
    rerender(pageOf(withDone([A, B, F]), 'a', changed));
    expect(nextLink()).toHaveTextContent(/^You did not do the quiz\. Next:/);
  });

  it('says it on the last step too, where the mark is not the main button', () => {
    const { unmount } = show([A, F], 'f', ['a'], quizOf(null));
    expect(end()).toHaveTextContent('This is the last step.You did not do the quiz.');
    expect(within(end()).getByRole('button', { name: 'Mark as done' })).not.toHaveClass('bg-secondary');
    unmount();

    show([A, F], 'f', [], quizOf(null));
    expect(nextLink()).toHaveTextContent(/^You did not do the quiz\. Go back to: Write one note/);
  });

  it('says nothing about a quiz that the person passed before, nor on the end of a web address', async () => {
    const { unmount } = show([A, B], 'a', [], quizOf({ passed: true }));
    expect(nextLink()).toHaveTextContent(/^Done, next:/);
    unmount();

    show([A, E, F], 'a', [], quizOf(null));
    await userEvent.click(nextLink());
    expect(nextLink()).toHaveTextContent(/^Done, next:\s?Find a note/);
  });
});

describe('why a mark did not work, in the words of the application', () => {
  // What the client gives for each refusal: its own words, never the text of the server (#1595)
  const refusal = (status: number) => ({
    ok: false as const,
    status,
    message: refusalWords(status, couldNot('mark the step as done')),
    errors: {},
  });

  it.each([
    [401, 'Step 1 is not marked as done: you are signed out.'],
    [403, 'This step is not open for you any more.'],
    [404, 'This step is not in the program any more.'],
    [419, REFUSAL_WORDS.pageExpired],
    [429, REFUSAL_WORDS.tooManyTries],
    [500, 'We could not mark the step as done. Try again.'],
    [503, 'We could not mark the step as done. Try again.'],
  ])('for a %i', async (status, words) => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('')));
    vi.spyOn(programs, 'markStep').mockResolvedValue(refusal(status));
    // The program itself is there
    vi.spyOn(programs, 'get').mockResolvedValue(good(programOf([A, B])));
    show([A, B], 'a');
    await userEvent.click(nextLink());

    expect((await screen.findAllByText(words)).length).toBeGreaterThan(0);
    expect(fetch).toHaveBeenCalledTimes(status === 401 ? 1 : 0);
  });

  it('leads to the sign-in, which comes back to this step, and marks nothing by itself', async () => {
    let answer: (response: Response) => void = () => undefined;
    const ask = vi.fn(() => new Promise<Response>((resolve) => (answer = resolve)));
    vi.stubGlobal('fetch', ask);
    const mark = vi.spyOn(programs, 'markStep').mockResolvedValue(refusal(401));
    show([A, B], 'a');
    await userEvent.click(nextLink());

    // The server keeps the last page that was asked for without a session, so the link waits for this answer
    await waitFor(() => expect(ask).toHaveBeenCalledExactlyOnceWith(window.location.href, { headers: { Accept: 'text/html' } }));
    expect(screen.queryByRole('link', { name: 'Sign in' })).toBeNull();
    await act(async () => answer(new Response('')));
    expect(await screen.findByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login');
    expect(window.location.search).toBe('?program=notes-that-work');
    expect(end()).toHaveTextContent('Step 1 is not marked as done.');
    expect(mark).toHaveBeenCalledTimes(1);
    expect(await violations()).toEqual([]);
  });

  it('says for an undo that the step is still marked', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('offline')));
    vi.spyOn(programs, 'unmarkStep').mockResolvedValue(refusal(401));
    show([A, B], 'a', ['a']);
    await userEvent.click(within(end()).getByRole('button', { name: 'Undo' }));
    expect(await screen.findAllByText('Step 1 is still marked as done: you are signed out.')).not.toHaveLength(0);
  });

  it('has no number for an optional step', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('')));
    vi.spyOn(programs, 'markStep').mockResolvedValue(refusal(401));
    show([A, { ...B, required: false }], 'b');
    await userEvent.click(within(end()).getByRole('button', { name: 'Mark as done' }));
    expect(await screen.findByText('This step is not marked as done: you are signed out.')).toBeInTheDocument();
  });

  it('keeps the text of the server for a rule that the server alone knows', async () => {
    vi.spyOn(programs, 'get').mockResolvedValue(good(withDone([A, B])));
    vi.spyOn(programs, 'markStep').mockResolvedValue({ ...refusal(422), message: 'The text of the server', isRule: true });
    show([A, B], 'a');
    await userEvent.click(nextLink());
    expect(await screen.findAllByText('The text of the server')).not.toHaveLength(0);
    expect(screen.queryByRole('navigation', { name: 'Steps of the program' })).not.toBeNull();
  });

  it('takes the program away when the person left it in another tab, with the way to its page', async () => {
    const left = programOf([A, B], { can_start: true });
    vi.spyOn(programs, 'get').mockResolvedValue(good(left));
    vi.spyOn(programs, 'markStep').mockResolvedValue(refusal(422));
    show([A, B], 'a');
    await userEvent.click(nextLink());

    expect(await screen.findAllByText('You left this program.')).not.toHaveLength(0);
    expect(screen.getByRole('link', { name: 'Open the program' })).toHaveAttribute('href', '/programs.show/notes-that-work');
    expect(screen.queryByRole('navigation', { name: 'Steps of the program' })).toBeNull();
    expect(screen.queryByRole('region', { name: 'Go on' })).toBeNull();
    expect(screen.queryByText('This page is not a step of your program any more.')).toBeNull();
    expect(screen.getByText(/Lesson 2 of 3/)).toBeInTheDocument();
    expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['progress', 'done', 'inProgram'] }));
    expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
  });
});

describe('what stays on the page (#1866)', () => {
  it('reads the program again after a passed quiz, and stays at its address', async () => {
    show([A, B, F], 'b', ['a'], { quiz: { quiz: { cuid: 'q', updated_at: now, questions: [] } } as unknown as LessonQuiz });

    await userEvent.click(screen.getByRole('button', { name: 'Pass the quiz' }));

    expect(router.reload).toHaveBeenCalledTimes(1);
    expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['program'] }));
    expect(router.visit).not.toHaveBeenCalled();
    expect(window.location.search).toBe('?program=notes-that-work');
  });

  it('reads the program again with the page when a manager changes the space', () => {
    const handlers = new Map<string, (payload: unknown) => void>();
    const channel = {
      listen: (event: string, handler: (payload: unknown) => void) => handlers.set(event, handler),
      stopListening: (event: string) => handlers.delete(event),
      error: () => undefined,
      subscribed: () => undefined,
    };
    vi.stubGlobal('Echo', { private: () => channel, leaveChannel: () => undefined });
    show([A, B, F], 'b');

    act(() => handlers.get('.space.pages.reordered')?.({ community_cuid: 'c1', space_cuid: 'course' }));

    expect(router.reload).toHaveBeenCalledWith(
      expect.objectContaining({
        only: [
          'page',
          'previous',
          'next',
          'position',
          'section',
          'pages',
          'progress',
          'quiz',
          'space',
          'comments',
          'permissions',
          'program',
        ],
      }),
    );
    expect(window.location.search).toBe('?program=notes-that-work');
  });

  it('reads the program again after a manager saves the page', async () => {
    show([A, B], 'b', [], {
      permissions: { canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false },
    });
    await userEvent.click(screen.getByRole('button', { name: 'Edit' }));
    await userEvent.click(screen.getByRole('button', { name: 'Save the page' }));
    expect(router.reload).toHaveBeenLastCalledWith({ only: ['page', 'previous', 'next', 'position', 'section', 'pages', 'program'] });
  });

  it('takes the step that comes with the props of the next page', () => {
    const { rerender } = show([A, B, F], 'a');
    expect(nextLink()).toHaveTextContent('Link two notes');
    rerender(pageOf(withDone([A, B, F], ['a', 'b']), 'a'));
    expect(within(outline()).getByText('2 of 3 steps done')).toBeInTheDocument();
  });

  // The window gets the focus, the page reads the program again, and the server gives none
  const NOT_YOURS = 'This page is not a step of your program any more.';
  it('says that the person left the program in another tab, before any press', async () => {
    const get = vi.spyOn(programs, 'get').mockResolvedValue(good(programOf([A, B], { can_start: true })));
    const { rerender } = show([A, B], 'b');
    rerender(pageOf(null, 'b'));

    expect(await screen.findByText('You left this program.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Open the program' })).toHaveAttribute('href', '/programs.show/notes-that-work');
    expect(screen.queryByText(NOT_YOURS)).toBeNull();
    expect(get).toHaveBeenCalledExactlyOnceWith('c1', 'p1');
  });

  it('says that the person signed out in another tab, with the way back to this step', async () => {
    const ask = vi.fn().mockResolvedValue(new Response(''));
    vi.stubGlobal('fetch', ask);
    vi.spyOn(programs, 'get').mockResolvedValue({ ok: false, status: 401, message: 'Unauthenticated.', errors: {} });
    const { rerender } = show([A, B], 'b');
    rerender(pageOf(null, 'b'));

    expect(await screen.findByText('You are signed out.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login');
    expect(ask).toHaveBeenCalledExactlyOnceWith(window.location.href, { headers: { Accept: 'text/html' } });
    expect(screen.queryByText(NOT_YOURS)).toBeNull();
    expect(screen.queryByText('Unauthenticated.')).toBeNull();
  });

  it('becomes the page of its space when the step leaves the program, and says it', async () => {
    vi.spyOn(programs, 'get').mockResolvedValue(good(withDone([A])));
    const { rerender } = show([A, B], 'b');
    nextLink()?.focus();
    within(end())
      .getByRole('link', { name: /Previous/ })
      .focus();

    rerender(pageOf(null, 'b'));

    expect(await screen.findByText('This page is not a step of your program any more.')).toBeInTheDocument();
    expect(screen.getByText(/Lesson 2 of 3/)).toBeInTheDocument();
    expect(screen.queryByRole('region', { name: 'Go on' })).toBeNull();
    expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['progress', 'done', 'inProgram'] }));
    expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
  });

  it('does not move a person who reads when the program goes', async () => {
    vi.spyOn(programs, 'get').mockResolvedValue(good(withDone([A])));
    const { rerender } = show([A, B], 'b');
    // They pressed a link, and then the text
    const link = within(end()).getByRole('link', { name: /Previous/ });
    link.focus();
    link.blur();
    await Promise.resolve();
    const focus = vi.spyOn(HTMLElement.prototype, 'focus');
    rerender(pageOf(null, 'b'));
    expect(await screen.findByText(NOT_YOURS)).toBeInTheDocument();
    expect(document.body).toHaveFocus();
    expect(focus).not.toHaveBeenCalled();
  });

  it('keeps the page at its place when the title takes the focus of a control that went', async () => {
    vi.spyOn(programs, 'get').mockResolvedValue(good(withDone([A])));
    const { rerender } = show([A, B], 'b');
    within(end())
      .getByRole('link', { name: /Previous/ })
      .focus();
    const focus = vi.spyOn(HTMLElement.prototype, 'focus');
    rerender(pageOf(null, 'b'));
    expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
    expect(focus).toHaveBeenCalledExactlyOnceWith({ preventScroll: true });
    expect(await screen.findByText(NOT_YOURS)).toBeInTheDocument();
  });

  it('says nothing after "Back" to the address without the program', () => {
    const { rerender } = show([A, B], 'b');
    window.history.replaceState(null, '', '/page');
    rerender(pageOf(null, 'b'));
    expect(screen.queryByText('This page is not a step of your program any more.')).toBeNull();
    expect(router.reload).not.toHaveBeenCalled();
  });
});

it('is the page of its space without a program (#1866)', () => {
  render(
    pageOf(null, 'b', { progress: { done: false, course: { total: 3, completed: 0, completed_lessons: [], next_lesson: 'page-b' } } }),
  );

  expect(screen.queryByRole('navigation', { name: 'Steps of the program' })).toBeNull();
  expect(screen.queryByRole('region', { name: 'Go on' })).toBeNull();
  expect(screen.getByText('Lesson 2 of 3 · 0 of 3 done')).toBeInTheDocument();
  expect(screen.getByRole('navigation', { name: 'Lessons of the course' })).toBeInTheDocument();
  expect(router.reload).not.toHaveBeenCalled();
});

describe('the line on a page without the program in its address (#1866)', () => {
  it('says the step under the title, and leads to the same page with the program', async () => {
    render(pageOf(null, 'b', { inProgram: { title: 'Notes that work', slug: 'notes-that-work', step: 4 } }));

    const link = screen.getByRole('link', { name: 'Go on there.' });
    expect(link).toHaveAttribute('href', '/pages.show/course/page-b?program=notes-that-work');
    expect(link.closest('p')).toHaveTextContent(/^Step 4 of Notes that work\. Go on there\.$/);
    expect(link.closest('header')).toContainElement(screen.getByRole('heading', { level: 1 }));
    // The rest is the page of the space
    expect(screen.getByRole('navigation', { name: 'Lessons of the course' })).toBeInTheDocument();
    expect(await violations()).toEqual([]);
  });

  it('has no number for an optional step, and is not there with the program', () => {
    const inProgram = { title: 'Notes that work', slug: 'notes-that-work', step: null };
    const { unmount } = render(pageOf(null, 'b', { inProgram }));
    expect(screen.getByText(/^A step of/)).toBeInTheDocument();
    unmount();

    show([A, B], 'b', [], { inProgram });
    expect(screen.queryByText('Go on there.')).toBeNull();
  });
});

describe('the page of a step in a program with stages (#1865)', () => {
  const inStages = (done: string[], results: string[] = []) => {
    const stage = (cuid: string, title: string, result: string | null, all: ProgramStep[]) =>
      programStageOf(cuid, doneOf(all, done), { title, result, has_result: results.includes(cuid) });
    return followedOf(
      stagedOf([
        stage('s1', 'Collect', 'ten notes', [A, B, { ...E, required: false }]),
        stage('s2', 'Connect', 'ten links', [D, C]),
        stage('s3', 'Share', null, [F]),
      ]),
    );
  };
  const showStep = (cuid: string, done: string[] = [], results: string[] = []) => render(pageOf(inStages(done, results), cuid));
  const stageEnd = (number: number) => screen.queryByRole('region', { name: `The end of stage ${number}` });
  const folds = () =>
    [...outline().querySelectorAll('details details')].filter((fold) => fold.querySelector('summary')?.textContent.match(/^\d?Stage/));

  it('has the stages in the outline, each with what is done, and the one of this step is open', async () => {
    showStep('d', ['a', 'b']);
    await userEvent.click(outline().querySelector('summary') as HTMLElement);
    expect(folds().map((fold) => [fold.querySelector('summary')?.textContent.replace(/^\d/, ''), fold.hasAttribute('open')])).toEqual([
      ['Stage 1: Collect 2 of 2 done', false],
      ['Stage 2: Connect 0 of 2 done', true],
      ['Stage 3: Share 0 of 1 done', false],
    ]);
    expect(within(outline()).getByRole('link', { name: 'Use a template' })).toHaveAttribute('aria-current', 'page');
    expect(within(outline()).getByText('Step 3 of 5')).toBeInTheDocument();
    expect(await violations()).toEqual([]);
  });

  it('has no fold and no end of a stage when there is one stage only', () => {
    show([A, B], 'b', ['a']);
    expect(folds()).toHaveLength(0);
    expect(screen.queryByRole('region', { name: /^The end of stage/ })).toBeNull();
  });

  it('says the result at the last step of a stage only, and the way on waits for nothing there', async () => {
    const { unmount } = showStep('a');
    expect(stageEnd(1)).toBeNull();
    unmount();

    const markResult = vi.spyOn(programs, 'markResult').mockResolvedValue(good(inStages(['a'], ['s1'])));
    showStep('b', ['a']);
    const box = within(stageEnd(1) as HTMLElement).getByRole('checkbox', { name: 'I have the result: ten notes. Only you see this.' });
    expect(stageEnd(1)).toHaveTextContent('The end of stage 1: Collectten notes');
    expect(nextLink()).toHaveAccessibleName(/^Done, next: Use a template/);
    expect(await violations()).toEqual([]);
    await userEvent.click(box);
    expect(markResult).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 's1');
    await waitFor(() => expect(box).toBeChecked());
    expect(nextLink()).toHaveAccessibleName(/^Done, next: Use a template/);
  });

  it('says it past the closed steps of the stage, and not for an optional step or for a stage without a result', () => {
    // The step after this one is closed, so the way goes on in the third stage
    const { unmount } = showStep('d', ['a', 'b']);
    expect(stageEnd(2)).not.toBeNull();
    expect(nextLink()).toHaveAccessibleName(/^Done, next: Find a note/);
    unmount();
    const other = showStep('e', ['a', 'b']);
    expect(screen.queryByRole('region', { name: /^The end of stage/ })).toBeNull();
    other.unmount();
    showStep('f', ['a', 'b', 'd']);
    expect(screen.queryByRole('region', { name: /^The end of stage/ })).toBeNull();
  });

  it('says it when the way goes back to a step that is left in another stage', () => {
    const last = programStageOf('s2', [D], { title: 'Connect', result: 'ten links' });
    render(pageOf(followedOf(stagedOf([programStageOf('s1', [A, { ...B, done: true }], { title: 'Collect' }), last])), 'd'));
    expect(nextLink()).toHaveAccessibleName(/^Done, go back to: Write one note/);
    expect(stageEnd(2)).not.toBeNull();
  });

  it('says it when this step is the only one left, also with done steps of the stage after it, and after its mark', async () => {
    const stages = (done: boolean) =>
      followedOf(
        stagedOf([
          programStageOf(
            's1',
            [
              { ...A, done },
              { ...B, done: true },
            ],
            { title: 'Collect', result: 'ten notes' },
          ),
          programStageOf('s2', [{ ...D, done: true }], { title: 'Connect', result: 'ten links' }),
        ]),
      );
    vi.spyOn(programs, 'markStep').mockResolvedValue(good(stages(true)));
    render(pageOf(stages(false), 'a'));
    expect(stageEnd(1)).not.toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Mark as done' }));
    expect(await within(end()).findByText('You completed this program.')).toBeInTheDocument();
    expect(stageEnd(1)).not.toBeNull();
  });

  it('says it before and after the quiz that ends the stage, and the result of the quiz has a line for the program only', async () => {
    const quiz = { quiz: { cuid: 'q', updated_at: now, questions: [] }, result: null } as unknown as LessonQuiz;
    const { rerender, unmount } = render(pageOf(inStages(['a']), 'b', { quiz }));
    expect(stageEnd(1)).not.toBeNull();
    expect(screen.getByRole('link', { name: /^You did not do the quiz\. Next: Use a template/ })).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Pass the quiz' }));
    rerender(pageOf(inStages(['a', 'b']), 'b', { quiz }));
    expect(stageEnd(1)).toHaveTextContent('ten notes');
    expect(nextLink()).toHaveAccessibleName(/^Next: Use a template/);
    expect(screen.getByTestId('after-result')).toBeEmptyDOMElement();
    unmount();

    const stages = (done: string[]) =>
      followedOf(
        stagedOf([
          programStageOf('s1', doneOf([A], done), { title: 'Collect', result: 'ten notes' }),
          programStageOf('s2', doneOf([B], done), { title: 'Connect', result: 'ten links' }),
        ]),
      );
    const last = render(pageOf(stages(['a']), 'b', { quiz }));
    await userEvent.click(screen.getByRole('button', { name: 'Pass the quiz' }));
    last.rerender(pageOf(stages(['a', 'b']), 'b', { quiz }));
    expect(screen.getByTestId('after-result')).toHaveTextContent('You completed this program.');
    expect(stageEnd(2)).toHaveTextContent('ten links');
  });

  it('says it for the web address that the person opened from here', async () => {
    const stages = [
      programStageOf('s1', [A, B], { title: 'Collect', result: 'ten notes' }),
      programStageOf('s2', [E], { title: 'Connect', result: 'ten links' }),
      programStageOf('s3', [F], { title: 'Share', result: 'one talk' }),
    ];
    vi.spyOn(programs, 'markStep').mockResolvedValue(good(followedOf(stagedOf(stages))));
    render(pageOf(followedOf(stagedOf(stages)), 'b', {}));
    expect(stageEnd(1)).not.toBeNull();
    await userEvent.click(nextLink());
    await waitFor(() => expect(stageEnd(2)).not.toBeNull());
    expect(stageEnd(1)).toBeNull();
  });
});
