import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import type { ApiResult, Community, Page, Program, ProgramStep, Space } from '@knowii/common';
import { AppDataProvider, freePreviewSchema, knowiiApiClient, couldNot, refusalWords } from '@knowii/common';
import { StepEnd } from '@/Components/Programs/StepEnd';
import { reloadWorked } from '@/Components/Spaces/refused-reload';
import { Toaster } from '@/Components/ui';
import { closedStepOf, followedOf, programOf, programStepOf, triedOf } from '@/test-utils/programs';
import FreePreviewPage from './Preview';
import SpacePage from './Show';

/*
 * A free lesson with the program beside it, for a person who tries the program (#1881, design free-preview.md, 9.4 to 9.8)
 */
type OnRefused = (response: { status: number }) => unknown;
/** What each link does with an answer that refuses its page, by its address */
const refusals = vi.hoisted(() => new Map<string, (response: { status: number }) => unknown>());
vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, onHttpException, ...props }: { children: React.ReactNode; href: string; onHttpException?: OnRefused }) => {
    if (onHttpException) {
      refusals.set(href, onHttpException);
    }
    return (
      <a href={href} {...props}>
        {children}
      </a>
    );
  },
  router: { reload: vi.fn(), visit: vi.fn(), replaceProp: vi.fn(), on: vi.fn(), clearHistory: vi.fn() },
  usePage: () => ({ props: { auth: { user: { cuid: 'u1' } } }, url: '/' }),
}));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));
vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({ children }: { children: React.ReactNode }) => <div>{children}</div>,
}));
vi.mock('@/Components/SpacePages/CourseMaterials', () => ({ CourseMaterials: () => null }));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, { communitySlug: _community, program, ...params }: Record<string, string> = {}) =>
      `/${[name, ...Object.values(params)].join('/')}${program ? `?program=${program}` : ''}`,
    writable: true,
  });
});

const { programs } = knowiiApiClient.communities;
const HERE = '/pages.show/course/page-a?program=notes-that-work';
const stay = (event: Event) => event.preventDefault();
beforeEach(() => {
  vi.restoreAllMocks();
  reloadWorked();
  refusals.clear();
  [router.reload, router.visit, router.replaceProp, router.on].forEach((call) => vi.mocked(call).mockReset());
  window.history.replaceState(null, '', HERE);
  document.addEventListener('click', stay);
});
afterEach(() => document.removeEventListener('click', stay));

const community = { cuid: 'c1', name: 'Writers Club', slug: 'writers', visibility: 'private' } as Community;
/** A lesson that only its free preview opens */
const free = (cuid: string, changes: Partial<ProgramStep> = {}) => programStepOf(cuid, { free_preview: true, ...changes });
const [A, B, C] = [free('a', { title: 'Write one note' }), free('b', { title: 'Link two notes', minutes: 12 }), closedStepOf('c')];
const {
  materials,
  has_quiz: hasQuiz,
  done,
  space,
  ...lesson
} = freePreviewSchema.parse({
  cuid: 'page-a',
  slug: 'page-a',
  title: 'The lesson',
  type: 'lesson',
  body_html: '<p>Text</p>',
  video: null,
  author: null,
  created_at: '2026-12-01T10:00:00Z',
  updated_at: '2026-12-02T10:00:00Z',
  materials: [],
  has_quiz: false,
  done: false,
  space: { name: 'Course', slug: 'course', type: 'course', locked: false },
});
const withToaster = (page: React.ReactNode) => (
  <AppDataProvider>
    {page}
    <Toaster />
  </AppDataProvider>
);
/** The page of a lesson of a space that the person does not read */
const previewOf = (program: Program | null, cuid = 'a') =>
  withToaster(
    <FreePreviewPage
      key="preview"
      community={community}
      spaceGroups={[]}
      page={{ ...lesson, cuid: `page-${cuid}`, slug: `page-${cuid}` }}
      {...{ materials, hasQuiz, done, space, program }}
      inProgram={null}
    />,
  );
/** The page of the same lesson for a person who reads the space */
const pageOf = (program: Program | null, cuid = 'a') =>
  withToaster(
    <SpacePage
      key="page"
      community={community}
      space={{ cuid: 'course', slug: 'course', name: 'Course', type: 'course', emoji: '🎓' } as Space}
      spaceGroups={[]}
      page={
        {
          cuid: `page-${cuid}`,
          slug: `page-${cuid}`,
          title: 'The lesson',
          body_html: '<p>Text</p>',
          created_at: new Date(0),
          updated_at: new Date(0),
        } as Page
      }
      previous={null}
      next={null}
      position={{ current: 1, total: 1 }}
      section={null}
      progress={null}
      quiz={null}
      comments={null}
      pages={null}
      program={program}
      inProgram={null}
      permissions={{ canManagePages: false, canManageFreePreview: false, canComment: false, canModerateComments: false }}
    />,
  );

const good = (data: Program): ApiResult<Program> => ({ ok: true, message: 'Done', data });
// What the client gives for each refusal: its own words, never the text of the server (#1595)
const refused = (status: number) => ({
  ok: false as const,
  status,
  message: refusalWords(status, couldNot('load the program')),
  errors: {},
});
const outline = () => screen.getByRole('navigation', { name: 'Steps of the program' });

describe('the program beside a free lesson, for a person who tries it (#1881)', () => {
  it.each([
    ['of a space that they do not read', previewOf],
    ['of a space that they read', pageOf],
  ])('has the path beside a lesson %s, and the program stays in its links', (_, show) => {
    render(
      show(
        triedOf(
          programOf([
            A,
            B,
            C,
            programStepOf('v', {
              type: 'event',
              target: { type: 'event', cuid: 'v', slug: 'v', space: { cuid: 'live', slug: 'live' } } as never,
            }),
          ]),
        ),
      ),
    );

    expect(outline().querySelector('summary')).toHaveTextContent(/Step 1 of 4: Notes that work$/);
    const links = within(outline())
      .getAllByRole('link', { hidden: true })
      .map((link) => link.getAttribute('href'));
    // Beside an event there is no program for a person who tries: no address asks for it
    expect(links).toEqual([
      '/programs.show/notes-that-work',
      HERE,
      '/pages.show/course/page-b?program=notes-that-work',
      '/events.show/live/v',
    ]);
    // Nothing went away
    expect(screen.queryByText('You left this program.')).toBeNull();
    expect(router.reload).not.toHaveBeenCalled();
  });

  it('reads the program again when the window gets the focus', () => {
    render(previewOf(triedOf(programOf([A, B]))));
    act(() => void window.dispatchEvent(new Event('focus')));
    expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['program'] }));
  });

  it.each([
    ['this page', (program: Program) => triedOf(program)],
    ['the page of a person who started', (program: Program) => followedOf(program)],
  ])('leaves %s when the server refuses it, as the shell does, with one message', async (_, by) => {
    render(previewOf(by(programOf([A, B]))));
    act(() => void window.dispatchEvent(new Event('focus')));
    const { onHttpException } = vi.mocked(router.reload).mock.calls.at(-1)?.[0] as unknown as {
      onHttpException: (response: { status: number; data: unknown }) => unknown;
    };
    // The lock page is an answer of its own
    expect(onHttpException({ status: 403, data: { component: 'Spaces/Locked' } })).toBeUndefined();
    expect(router.visit).not.toHaveBeenCalled();

    act(() => {
      expect(onHttpException({ status: 404, data: { component: 'Error' } })).toBe(false);
      expect(onHttpException({ status: 404, data: { component: 'Error' } })).toBe(false);
    });
    expect(router.visit).toHaveBeenCalledExactlyOnceWith('/communities.show', expect.objectContaining({ replace: true }));
    expect(router.clearHistory).toHaveBeenCalled();
    expect(await screen.findAllByText('You no longer have access to this page.')).toHaveLength(1);
  });

  it('leaves the page with one message when the server refuses it after the program is gone', async () => {
    vi.spyOn(programs, 'get').mockResolvedValue(refused(404));
    const { rerender } = render(previewOf(triedOf(programOf([A, B]))));
    rerender(previewOf(null));
    const reload = vi.mocked(router.reload).mock.calls.at(-1)?.[0] as unknown as {
      only: string[];
      onHttpException: (response: { status: number; data: unknown }) => unknown;
    };
    expect(reload.only).toEqual(['progress', 'done', 'inProgram']);
    act(() => void expect(reload.onHttpException({ status: 404, data: { component: 'Error' } })).toBe(false));
    expect(router.visit).toHaveBeenCalledExactlyOnceWith('/communities.show', expect.objectContaining({ replace: true }));
    expect(await screen.findAllByText('You no longer have access to this page.')).toHaveLength(1);
  });

  it.each([
    ['the page of its space', pageOf],
    ['the same page', previewOf],
  ])('says that the person can start when the access comes, on %s', async (_, after) => {
    const get = vi.spyOn(programs, 'get').mockResolvedValue(good({ ...programOf([A, B]), can_start: true, way_in: null }));
    const { rerender, unmount } = render(previewOf(triedOf(programOf([A, B]))));
    rerender(after(null));

    await waitFor(() => expect(document.body).toHaveTextContent('You can start Notes that work now.'));
    expect(screen.getByRole('link', { name: 'Open the program' })).toHaveAttribute('href', '/programs.show/notes-that-work');
    expect(screen.queryByText('You left this program.')).toBeNull();
    // One time, also when the person comes back to this address
    unmount();
    render(after(null));
    await act(async () => undefined);
    expect(get).toHaveBeenCalledOnce();
  });

  it('says that the page is not a step any more when the managers took it out', async () => {
    vi.spyOn(programs, 'get').mockResolvedValue(good(triedOf(programOf([B]))));
    const { rerender } = render(previewOf(triedOf(programOf([A, B]))));
    rerender(previewOf(null));

    expect(await screen.findByText('This page is not a step of the program any more.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Open the program' })).toBeInTheDocument();
  });

  it('says that the page is not a step to a person who started meanwhile and cannot start any more', async () => {
    const started = followedOf(programOf([B]));
    vi.spyOn(programs, 'get').mockResolvedValue(good({ ...started, can_start: false, way_in: null }));
    const { rerender } = render(previewOf(triedOf(programOf([A, B]))));
    rerender(previewOf(null));
    expect(await screen.findByText('This page is not a step of the program any more.')).toBeInTheDocument();
  });

  it('says one time that the page could not refresh, and again after a read that worked', () => {
    render(previewOf(triedOf(programOf([A, B]))));
    act(() => void window.dispatchEvent(new Event('focus')));
    const { onHttpException, onSuccess } = vi.mocked(router.reload).mock.calls.at(-1)?.[0] as unknown as {
      onHttpException: (response: { status: number; data: unknown }) => unknown;
      onSuccess: () => void;
    };
    const fail = () => act(() => void expect(onHttpException({ status: 503, data: '' })).toBe(false));
    const messages = () => screen.getAllByText('This page could not refresh. It stays as it is.');
    fail();
    fail();
    expect(messages()).toHaveLength(1);
    onSuccess();
    fail();
    expect(messages()).toHaveLength(2);
  });

  it.each([
    ['is archived', good(programOf([A, B], { can_start: false, way_in: null }))],
    ['is a draft again, or gone', refused(404)],
  ])('says that the program is not open now when it %s, with the way to the other programs', async (_, answer) => {
    vi.spyOn(programs, 'get').mockResolvedValue(answer);
    const { rerender } = render(previewOf(triedOf(programOf([A, B]))));
    rerender(previewOf(null));
    expect(await screen.findByText('This program is not open now.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Open the programs' })).toHaveAttribute('href', '/programs.index');
    expect(document.body).not.toHaveTextContent('not a step');
  });

  it('gives no reason when the server gives none', async () => {
    vi.spyOn(programs, 'get').mockResolvedValue(refused(0));
    const { rerender } = render(previewOf(triedOf(programOf([A, B]))));
    rerender(previewOf(null));
    expect(await screen.findByText('Could not reach the server. Check your connection, then try again.')).toBeInTheDocument();
  });

  it('does not say that the step went when a mark finds no program: the page reads it again and says why', async () => {
    vi.spyOn(programs, 'markStep').mockResolvedValue(refused(404));
    const get = vi.spyOn(programs, 'get').mockResolvedValue(refused(404));
    render(previewOf(triedOf(programOf([A, B]))));
    await userEvent.click(screen.getByRole('button', { name: 'Mark as done' }));
    await waitFor(() => expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['program'] })));
    expect(screen.queryByText('This step is not in the program any more.')).toBeNull();
    get.mockResolvedValue(good(triedOf(programOf([B]))));
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }));
    expect(await screen.findByText('This step is not in the program any more.')).toBeInTheDocument();
  });

  it('says nothing on another address, and nothing for a lesson that never had the program', async () => {
    const get = vi.spyOn(programs, 'get');
    const { rerender } = render(previewOf(triedOf(programOf([A, B]))));
    window.history.replaceState(null, '', '/pages.show/course/page-a');
    rerender(previewOf(null));
    await act(async () => undefined);
    expect(get).not.toHaveBeenCalled();
  });

  it('gives the way to start when the server says that the person can', async () => {
    vi.spyOn(programs, 'markStep').mockResolvedValue(refused(422));
    vi.spyOn(programs, 'get').mockResolvedValue(good({ ...programOf([A, B]), can_start: true, way_in: null }));
    render(previewOf(triedOf(programOf([A, B]))));
    await userEvent.click(screen.getByRole('button', { name: 'Mark as done' }));

    await waitFor(() => expect(document.body).toHaveTextContent('You can start Notes that work now.'));
    expect(screen.queryByText('You left this program.')).toBeNull();
  });

  it.each([
    ['a lesson that only its free preview opened', free('a'), 'This lesson is not free any more.'],
    ['a page that only its free preview opened', free('a', { type: 'page' }), 'This page is not free any more.'],
    ['a lesson of a space', programStepOf('a', { free_preview: false }), 'This step is not open for you any more.'],
  ])('says why the mark of %s is refused, in the same words to each reader', async (_, step, words) => {
    vi.spyOn(programs, 'markStep').mockResolvedValue(refused(403));
    const { unmount } = render(previewOf(triedOf(programOf([step, B]))));
    await userEvent.click(screen.getByRole('button', { name: 'Mark as done' }));
    expect(await screen.findByText(words)).toBeInTheDocument();
    // The page of the program has the way to get access
    expect(screen.getByRole('link', { name: 'Open the program' })).toHaveAttribute('href', '/programs.show/notes-that-work');
    unmount();

    render(previewOf(followedOf(programOf([step, B]))));
    await userEvent.click(screen.getByRole('button', { name: 'Mark as done' }));
    await waitFor(() => expect(screen.getAllByText(words).length).toBeGreaterThan(0));
    // A person who started has the program beside the page already
    expect(screen.queryByRole('link', { name: 'Open the program' })).toBeNull();
  });
});

describe('the end of a free lesson, for a person who tries the program (#1881, design 9.5)', () => {
  const D = free('d', { title: 'Send it to one person' });
  const E = free('e', { title: 'Ask one question' });
  const live = (changes: Partial<ProgramStep> = {}) =>
    programStepOf('v', {
      type: 'event',
      title: 'The first call',
      target: { type: 'event', cuid: 'v', slug: 'v', space: { cuid: 'live', slug: 'live' } },
      ...changes,
    } as never);
  const wayIn = { type: 'link', name: 'Gold', url: 'https://example.com/gold' } as Program['way_in'];
  const doneOf = (steps: ProgramStep[], cuids: string[]) =>
    steps.map((step) => (cuids.includes(step.cuid) ? { ...step, done: true } : step));
  const open = (steps: ProgramStep[], cuid = 'a', changes: Partial<Program> = {}) => {
    window.history.replaceState(null, '', HERE.replace('page-a', `page-${cuid}`));
    return render(previewOf({ ...triedOf(programOf(steps)), way_in: wayIn, ...changes }, cuid));
  };
  /** The server keeps the mark and answers with these steps */
  const answersWith = (steps: ProgramStep[]) =>
    vi.spyOn(programs, 'markStep').mockResolvedValue(good({ ...triedOf(programOf(steps)), way_in: wayIn }));
  const goesOn = () => screen.getByRole('region', { name: 'Go on' });
  const next = () => document.querySelector<HTMLElement>('[data-next-step]');
  const textOf = (element: Element | null) => (element?.textContent ?? '').replace(/\s+/g, ' ').trim();

  it('leads to the next free step, and marks this one with the same press', async () => {
    const steps = [A, B, C];
    const mark = answersWith(doneOf(steps, ['a']));
    open(steps);
    expect(textOf(next())).toBe('Done, next: Link two notes Lesson, 12 min');

    await userEvent.click(next() as HTMLElement);
    expect(mark).toHaveBeenCalledWith('c1', 'p1', 'a');
    const href = '/pages.show/course/page-b?program=notes-that-work';
    await waitFor(() => expect(router.visit).toHaveBeenCalledWith(href, expect.anything()));
  });

  it('marks nothing twice, and has the way back', () => {
    open(doneOf([A, B, D], ['b']), 'b');
    expect(textOf(next())).toBe('Next: Send it to one person Lesson, 10 min');
    expect(within(goesOn()).getByRole('link', { name: 'Previous: Write one note' })).toHaveAttribute('href', HERE);
    expect(within(goesOn()).getByRole('button', { name: 'Undo' })).toBeInTheDocument();
  });

  it('opens the page of the program when the next step is closed in the answer', async () => {
    answersWith([{ ...A, done: true }, closedStepOf('b')]);
    open([A, B]);
    await userEvent.click(next() as HTMLElement);
    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/programs.show/notes-that-work'));
    expect(router.visit).toHaveBeenCalledOnce();
  });

  it('stays on the page after the mark alone, also when the next step is closed in the answer', async () => {
    answersWith([{ ...A, done: true }, closedStepOf('b')]);
    open([A, B]);
    await userEvent.click(within(goesOn()).getByRole('button', { name: 'Mark as done' }));
    expect(await screen.findByText('That was the last free step')).toBeInTheDocument();
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('stays on the page when the next step opens in another tab', async () => {
    const mark = answersWith([{ ...A, done: true }, closedStepOf('b')]);
    open([A, B]);
    fireEvent.click(next() as HTMLElement, { ctrlKey: true });
    // The answer came: the next step is closed now
    expect(await screen.findByText('That was the last free step')).toBeInTheDocument();
    expect(mark).toHaveBeenCalledOnce();
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('does what the person asked last: an undo before the answer is sent after the mark', async () => {
    let answer: (result: ApiResult<Program>) => void = () => undefined;
    const mark = vi.spyOn(programs, 'markStep').mockReturnValue(
      new Promise((resolve) => {
        answer = resolve;
      }),
    );
    const unmark = vi.spyOn(programs, 'unmarkStep').mockResolvedValue(good(triedOf(programOf([A, B]))));
    open([A, B]);
    await userEvent.click(screen.getByRole('button', { name: 'Mark as done' }));
    await userEvent.click(screen.getByRole('button', { name: 'Undo' }));
    // Not in an act(): the undo is sent before the page renders the answer, as in a browser
    answer(good(triedOf(programOf(doneOf([A, B], ['a'])))));

    await waitFor(() => expect(unmark).toHaveBeenCalledOnce());
    expect(mark).toHaveBeenCalledOnce();
    expect(await screen.findByRole('button', { name: 'Mark as done' })).toBeInTheDocument();
  });

  it('marks the step again after the person took the mark back in another tab', async () => {
    const steps = [A, B];
    const mark = answersWith(doneOf(steps, ['a']));
    const { rerender } = open(steps);
    await userEvent.click(screen.getByRole('button', { name: 'Mark as done' }));
    await screen.findByRole('button', { name: 'Undo' });
    // The page reads the program again: the first read asks for the one after the mark
    for (const read of [triedOf(programOf(steps)), triedOf(programOf(steps))]) {
      act(() => void window.dispatchEvent(new Event('focus')));
      rerender(previewOf({ ...read, way_in: wayIn }));
    }
    await userEvent.click(await screen.findByRole('button', { name: 'Mark as done' }));
    await waitFor(() => expect(mark).toHaveBeenCalledTimes(2));
  });

  it('takes a double click as one press', async () => {
    const steps = [A, B];
    const mark = answersWith(doneOf(steps, ['a']));
    const unmark = vi.spyOn(programs, 'unmarkStep');
    open(steps);
    const button = screen.getByRole('button', { name: 'Mark as done' });
    // The second click comes when the button says "Undo" already
    fireEvent.click(button, { detail: 1 });
    fireEvent.click(await screen.findByRole('button', { name: 'Undo' }), { detail: 2 });
    await waitFor(() => expect(router.replaceProp).toHaveBeenCalled());
    await act(async () => undefined);
    expect(screen.getByRole('button', { name: 'Undo' })).toBeInTheDocument();
    expect(mark).toHaveBeenCalledOnce();
    expect(unmark).not.toHaveBeenCalled();
  });

  it('names the space of the way to get access, and has one main button', () => {
    const way = { type: 'locked_space', space: { name: 'Course', slug: 'course', unlock_url: 'https://example.com/course' } };
    const mainButtons = () => [...document.querySelectorAll('section .bg-secondary')].map(textOf);
    const { unmount } = open([A, B, C], 'b', { way_in: way as Program['way_in'] });
    expect(document.body).toHaveTextContent('For the space Course');
    expect(mainButtons()).toEqual(['How to get access']);
    unmount();

    open([A, B, C], 'a', { way_in: way as Program['way_in'] });
    expect(mainButtons()).toEqual(['Done, next: Link two notes Lesson, 12 min']);
  });

  it('marks nothing on the way on while the quiz of the lesson is to do, and the quiz is the main action', () => {
    const show = (steps: ProgramStep[]) => {
      const program = triedOf(programOf(steps));
      const beside = { program, step: steps[0] as ProgramStep, follow: { mark: vi.fn() } as never };
      return render(withToaster(<StepEnd community={community} spaceGroups={[]} beside={beside} quiz="not done" />));
    };
    const { unmount } = show([A, B]);
    expect(textOf(next())).toBe('You did not do the quiz. Next: Link two notes Lesson, 12 min');
    expect(document.querySelector('section .bg-secondary')).toBeNull();
    unmount();

    show([A, C]);
    expect(screen.getByRole('link', { name: 'Ask the team' })).toBeInTheDocument();
    expect(document.querySelector('section .bg-secondary')).toBeNull();
  });

  it('stays on the page when the mark did not work, and tries it again', async () => {
    const mark = vi.spyOn(programs, 'markStep').mockResolvedValueOnce({ ...refused(0) });
    open([A, B]);
    await userEvent.click(next() as HTMLElement);

    expect(await within(goesOn()).findByText('Step 1 is not marked as done.')).toBeInTheDocument();
    expect(router.visit).not.toHaveBeenCalled();
    // The way on is open without the mark
    expect(textOf(next())).toMatch(/^Next: /);
    mark.mockResolvedValue(good(triedOf(programOf(doneOf([A, B], ['a'])))));
    await userEvent.click(within(goesOn()).getByRole('button', { name: 'Try again' }));
    expect(await within(goesOn()).findByText('Step 1 is done')).toBeInTheDocument();
    expect(document.querySelector('[data-step-control]')).toHaveFocus();
  });

  it('goes past an open step of another kind, and says so', () => {
    const { unmount } = open([A, live(), B]);
    expect(textOf(next())).toContain('Link two notes');
    expect(goesOn()).toHaveTextContent('Step 2 is an event that you can open too. Open the program');
    unmount();

    // It is the last thing that they can open
    open([A, live(), C]);
    const end = screen.getByRole('region', { name: 'That was the last free step' });
    expect(end).toHaveTextContent('Step 2 is an event that you can open too. Open the program');
    expect(within(end).getByRole('link', { name: 'Open the program' })).toHaveAttribute('href', '/programs.show/notes-that-work');
  });

  it('is the end of the way when nothing free comes after', () => {
    open([A, B, C], 'b');
    const end = screen.getByRole('region', { name: 'That was the last free step' });
    expect(end).toHaveTextContent('This program has 3 steps.');
    expect(end).toHaveTextContent('You did not do step 1 yet.');
    expect(within(end).getByRole('link', { name: 'step 1' })).toHaveAttribute('href', HERE);
    expect(within(end).getByRole('link', { name: 'Back to the program' })).toHaveAttribute('href', '/programs.show/notes-that-work');
    expect(next()).toBeNull();
    expect(within(end).getByRole('button', { name: 'Mark as done' })).toBeInTheDocument();
  });

  it('has the optional free lessons in the list when no required one is left', () => {
    const optional = free('o', { title: 'Write a letter', required: false });
    const { unmount } = open([A, optional, C]);
    const end = screen.getByRole('region', { name: 'That was the last required free step' });
    expect(within(end).getByRole('list', { name: 'One later step is free too:' })).toHaveTextContent('Optional step: Write a letter');
    unmount();

    // With a required one after a closed step, that step is what stops the way
    const { unmount: unmountBoth } = open([A, optional, C, D]);
    const links = within(screen.getByRole('region', { name: 'Step 2 is not open for you yet' })).getAllByRole('listitem');
    expect(links.map(textOf)).toEqual(['Optional step: Write a letter', 'Step 3: Send it to one person']);
    unmountBoth();

    // From an optional lesson
    open([A, optional, C, free('p', { required: false })], 'o');
    expect(screen.getByRole('region', { name: 'Step 2 is not open for you yet' })).toBeInTheDocument();
  });

  it.each([403, 404])('opens the page of the program when "Next" is refused (%i) and nothing was left to mark', (status) => {
    open(doneOf([A, B], ['a']));
    const answer = refusals.get('/pages.show/course/page-b?program=notes-that-work');
    expect(answer?.({ status: 500 })).toBeUndefined();
    expect(router.visit).not.toHaveBeenCalled();
    expect(router.clearHistory).not.toHaveBeenCalled();
    expect(answer?.({ status })).toBe(false);
    expect(router.clearHistory).toHaveBeenCalledOnce();
    expect(router.visit).toHaveBeenCalledExactlyOnceWith('/programs.show/notes-that-work');
  });

  it('names three earlier steps at most', () => {
    const steps = ['a', 'b', 'd', 'e', 'f'].map((cuid) => free(cuid));
    const { unmount } = open(doneOf(steps, ['a']), 'f');
    expect(document.body).toHaveTextContent('You did not do step 2, step 3 and step 4 yet.');
    unmount();
    open(steps, 'f');
    expect(document.body).toHaveTextContent('You did not do step 1, step 2, step 3 and other steps yet.');
  });

  it('stops at a closed step, and lists the later free steps with their titles', () => {
    const { unmount } = open([A, C, D]);
    const end = screen.getByRole('region', { name: 'Step 2 is not open for you yet' });
    const list = within(end).getByRole('list', { name: 'One later step is free too:' });
    expect(within(list).getByRole('link', { name: 'Step 3: Send it to one person' })).toHaveAttribute(
      'href',
      '/pages.show/course/page-d?program=notes-that-work',
    );
    unmount();

    open([A, C, D, E, free('f'), free('g')]);
    expect(within(screen.getByRole('list', { name: 'Four later steps are free too:' })).getAllByRole('listitem')).toHaveLength(3);
  });

  it.each([
    ['a link', { type: 'link', name: 'Gold', url: 'https://example.com/gold' }],
    ['a locked space', { type: 'locked_space', space: { name: 'Course', slug: 'course', unlock_url: 'https://example.com/course' } }],
    ['the team', { type: 'team' }],
  ])('has the way to get access one time, with %s, and no word on what it opens', (_, way) => {
    const changes = { way_in: way as Program['way_in'] };
    for (const [steps, cuid] of [
      [[A, B, C], 'a'],
      [[A, B, C], 'b'],
      [[A, C, D], 'a'],
    ] as const) {
      const { unmount } = open([...steps], cuid, changes);
      const part = document.querySelector<HTMLElement>('[data-step-control]')?.closest('section') as HTMLElement;
      const all = within(document.body)
        .getAllByRole('link')
        .filter((link) => /access|team|Gold/i.test(link.textContent ?? ''));
      expect(all).toHaveLength(1);
      expect(part).toContainElement(all[0] as HTMLElement);
      expect(part.textContent).not.toMatch(/unlock|opens (all|every|the)|all the steps|whole program/i);
      unmount();
    }
  });

  it('takes the mark back, and keeps the focus', async () => {
    const steps = [A, C];
    vi.spyOn(programs, 'unmarkStep').mockResolvedValue(good(triedOf(programOf(steps))));
    open(doneOf(steps, ['a']));
    expect(screen.getByRole('region', { name: 'That was the last free step' })).toHaveTextContent('What you did stays done.');
    const undo = screen.getByRole('button', { name: 'Undo' });
    await userEvent.click(undo);
    await waitFor(() => expect(undo).toHaveTextContent('Mark as done'));
    expect(undo).toHaveFocus();
    expect(document.body).not.toHaveTextContent('What you did stays done.');
  });

  it('shows none of this to a person who follows the program', () => {
    render(previewOf(followedOf(programOf([A, C]))));
    expect(screen.queryByText('That was the last free step')).toBeNull();
  });

  it.each([
    ['goes on', [A, live(), B], 'a'],
    ['stops', [A, C, D], 'a'],
    ['is the last one', [A, B, C], 'b'],
  ])('has no accessibility problem when it %s', async (_, steps, cuid) => {
    const { container } = open(steps, cuid);
    const { violations } = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
    expect(violations.map(({ id, nodes }) => [id, nodes.map((node) => node.html)])).toEqual([]);
  });
});
