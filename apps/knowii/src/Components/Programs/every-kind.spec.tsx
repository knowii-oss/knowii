import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import type {
  ApiResult,
  Community,
  CommunityResource,
  CourseProgress,
  NavigationSpaceGroup,
  Page,
  Pagination,
  Program,
  ProgramStep,
  Space,
} from '@knowii/common';
import { AppDataProvider, isolate, knowiiApiClient, couldNot, refusalWords } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import EventPage from '@/Pages/Events/Show';
import ResourcePage from '@/Pages/Resources/Show';
import LessonPage from '@/Pages/SpacePages/Show';
import SpacePage from '@/Pages/Spaces/Show';
import { eventFixture } from '@/test-utils/events';
import { closedStepOf, followedOf, programOf, programStageOf, programStepOf, stagedOf } from '@/test-utils/programs';

/*
 * The pages of an event, of a resource, of a whole space and of a course, with the program beside them (#1865, design 6.3).
 * The page of a lesson and its marks: `Pages/SpacePages/program.spec.tsx`
 */
vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router: { reload: vi.fn(), visit: vi.fn(), replaceProp: vi.fn(), on: vi.fn() },
  usePage: () => ({ props: { features: ['programs'], auth: { user: { cuid: 'u1' } }, jetstream: { flash: {} } }, url: '/' }),
}));
vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children, breadcrumbItems }: { children: React.ReactNode; breadcrumbItems: { label: string }[] }) => (
    <main data-crumbs={breadcrumbItems.map((item) => item.label).join(' > ')}>{children}</main>
  ),
}));
vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({ children, contentWidth }: { children: React.ReactNode; contentWidth: string }) => (
    <div data-testid="shell" data-width={contentWidth}>
      {children}
    </div>
  ),
}));
vi.mock('@/Components/Spaces/SpaceHeader', () => ({
  SpaceHeader: ({ space, folds }: { space: Space; folds?: boolean | 'low' }) => <h1 data-folds={String(folds)}>{space.name}</h1>,
}));
vi.mock('@/Components/Comments/CommentSection', () => ({ CommentSection: () => <p>The comments</p> }));
vi.mock('@/Components/Chat/ChatSpace', () => ({
  ChatSpace: () => (
    <>
      <p>The chat</p>
      <input aria-label="Message" />
    </>
  ),
}));
vi.mock('@/Components/SpacePages/LessonQuiz', () => ({
  LessonQuiz: ({ onAnswered, afterResult }: { onAnswered: (attempt: unknown) => void; afterResult?: React.ReactNode }) => (
    <>
      <button
        type="button"
        onClick={() =>
          onAnswered({ result: { passed: true }, progress: { completed_lessons: ['l1'], completed: 1, total: 3, next_lesson: 'l2' } })
        }
      >
        Pass the quiz
      </button>
      <div data-testid="after-result">{afterResult}</div>
    </>
  ),
}));
vi.mock('@/Components/SpacePages/CourseMaterials', () => ({ CourseMaterials: () => null }));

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

const { programs, pages: pagesApi } = knowiiApiClient.communities;
const HOUR = 60 * 60 * 1000;
const community = { cuid: 'c1', slug: 'tests', name: 'Tests', visibility: 'private', is_member: true } as Community;
const spaceOf = (cuid: string, type: Space['type'], name: string) => ({ cuid, slug: cuid, name, type, emoji: '' }) as unknown as Space;
const LIVE = spaceOf('live', 'events', 'Live');
const LIBRARY = spaceOf('library', 'resources', 'Library');
const HELLO = spaceOf('hello', 'chat', 'Welcome chat');
const COURSE = spaceOf('basics', 'course', 'The basics');
const spaceGroups = [{ cuid: 'g', name: 'All', spaces: [LIVE, LIBRARY, HELLO, COURSE] }] as unknown as NavigationSpaceGroup[];

const FIRST = programStepOf('first', { title: 'Write one note', done: true });
const LAST = programStepOf('last', { title: 'Use a template', type: 'page' });
const eventAt = (from: number, to: number, changes: Partial<NonNullable<ProgramStep['event']>> = {}, step: Partial<ProgramStep> = {}) =>
  programStepOf('it', {
    title: 'The first call',
    type: 'event',
    target: { type: 'event', cuid: 'call', slug: 'call', space: { cuid: 'live', slug: 'live' } },
    event: {
      starts_at: new Date(Date.now() + from * HOUR),
      ends_at: new Date(Date.now() + to * HOUR),
      state: 'published',
      has_replay: false,
      replay: changes.has_replay === true ? 'published' : 'absent',
      ...changes,
    },
    ...step,
  });
const RESOURCE = programStepOf('it', {
  title: 'A talk',
  type: 'resource',
  resource_type: 'video',
  target: { type: 'resource', cuid: 'talk', slug: 'talk', space: { cuid: 'library', slug: 'library' } },
});
const SPACE = programStepOf('it', {
  title: 'Say hello, and one thing that you want to learn',
  type: 'space',
  target: { type: 'space', cuid: 'hello', slug: 'hello', space_type: 'chat' },
});
const courseStep = (done: number, changes: Partial<ProgramStep> = {}) =>
  programStepOf('it', {
    title: 'The basics',
    type: 'course',
    target: { type: 'course', cuid: 'basics', slug: 'basics', lesson: { slug: 'l1', title: 'Lesson one' } },
    course: { lessons: 3, done, new_lessons: 0 },
    ...changes,
  });

/** The program of a person who follows it: complete when nothing required is left */
const follow = (steps: ProgramStep[]): Program =>
  followedOf(programOf(steps), {
    completed_at: steps.every((step) => step.done || !step.required || step.counts === false) ? new Date() : null,
  });
/** The small server: what is done after a mark */
let steps: ProgramStep[] = [];
const answer = (cuid: string, done: boolean): ApiResult<Program> => {
  steps = steps.map((step) => (step.cuid === cuid ? { ...step, done } : step));
  return { ok: true, message: 'Done', data: follow(steps) };
};
const markStep = vi.spyOn(programs, 'markStep');
const unmarkStep = vi.spyOn(programs, 'unmarkStep');
const complete = vi.spyOn(pagesApi, 'complete');
const reopen = vi.spyOn(pagesApi, 'reopen');

beforeEach(() => {
  vi.clearAllMocks();
  markStep.mockImplementation(async (_community, _program, cuid) => answer(cuid, true));
  unmarkStep.mockImplementation(async (_community, _program, cuid) => answer(cuid, false));
});
afterEach(() => vi.unstubAllGlobals());

const appOf = (page: React.ReactNode) => (
  <AppDataProvider>
    {page}
    <Toaster />
  </AppDataProvider>
);
const inApp = (page: React.ReactNode) => render(appOf(page));
const noComments = { comments: [], commentsPagination: { totalCount: 0 } as Pagination };
const program = (all: ProgramStep[]) => {
  steps = all;
  return follow(all);
};
const LINE = { title: 'Notes that work', slug: 'notes-that-work', step: 2 };

const eventPage = (all: ProgramStep[] | null) => (
  <EventPage
    community={community}
    space={LIVE}
    spaceGroups={spaceGroups}
    event={eventFixture('call', 'The first call')}
    {...noComments}
    permissions={
      { canComment: false, canModerate: false, canUpdate: false, canDelete: false } as React.ComponentProps<typeof EventPage>['permissions']
    }
    deleteReaderName={null}
    program={all && program(all)}
    inProgram={all ? null : LINE}
  />
);
const showEvent = (...args: Parameters<typeof eventPage>) => inApp(eventPage(...args));
const resourcePage = (all: ProgramStep[] | null) => (
  <ResourcePage
    community={community}
    space={LIBRARY}
    spaceGroups={spaceGroups}
    resource={
      {
        cuid: 'talk',
        slug: 'talk',
        name: 'A talk',
        curator: null,
        resource: { name: 'A talk', excerpt: null, url: 'https://example.com/talk', keywords: [], description: null, published_at: null },
      } as unknown as CommunityResource
    }
    {...noComments}
    article={null}
    permissions={{ canComment: false, canModerate: false, canCapture: false, canUpdate: false, canDelete: false }}
    program={all && program(all)}
    inProgram={all ? null : LINE}
  />
);
const showResource = (...args: Parameters<typeof resourcePage>) => inApp(resourcePage(...args));
const spacePage = (all: ProgramStep[] | null, space = HELLO, lessonsDone: string[] | null = null) => (
  <SpacePage
    community={community}
    space={space}
    spaceGroups={spaceGroups}
    permissions={{ canManageSpaces: false } as React.ComponentProps<typeof SpacePage>['permissions']}
    posts={null}
    resources={null}
    events={null}
    eventsScope={null}
    pages={lessonsDone && PAGES}
    progress={lessonsDone && progressOf(lessonsDone)}
    chat={space === HELLO ? { messages: [], has_more: false, first_unread_cuid: null } : null}
    program={all && program(all)}
    inProgram={all ? null : LINE}
  />
);
const showSpace = (...args: Parameters<typeof spacePage>) => inApp(spacePage(...args));
const LESSONS = [1, 2, 3].map((at) => ({ cuid: `l${at}`, slug: `l${at}`, title: `Lesson ${at}`, kind: 'page' })) as unknown as Page[];
/** The pages of the course: its lessons under one heading */
const PAGES = [{ cuid: 's', slug: 's', title: 'Part one', kind: 'section' } as unknown as Page, ...LESSONS];
const progressOf = (done: string[]): CourseProgress =>
  ({
    completed_lessons: done,
    completed: done.length,
    total: LESSONS.length,
    next_lesson: LESSONS.find((lesson) => !done.includes(lesson.cuid))?.cuid ?? null,
  }) as unknown as CourseProgress;
const lessonPage = (all: ProgramStep[], at: number, done: string[], more: Partial<React.ComponentProps<typeof LessonPage>> = {}) => (
  <LessonPage
    community={community}
    space={COURSE}
    spaceGroups={spaceGroups}
    page={{ ...(LESSONS[at - 1] as Page), body_html: '<p>Text</p>', created_at: new Date(), updated_at: new Date() } as Page}
    previous={null}
    next={null}
    position={{ current: at, total: 3 }}
    section={null}
    progress={{ done: done.includes(`l${at}`), course: progressOf(done) }}
    quiz={null}
    comments={null}
    pages={PAGES}
    program={program(all)}
    inProgram={null}
    permissions={{ canManagePages: false, canManageFreePreview: false, canComment: false, canModerateComments: false }}
    {...more}
  />
);
const QUIZ = { quiz: { cuid: 'q', updated_at: new Date(0), questions: [] }, result: null } as unknown as React.ComponentProps<
  typeof LessonPage
>['quiz'];
const showLesson = (...args: Parameters<typeof lessonPage>) => inApp(lessonPage(...args));

const end = () => screen.getByRole('region', { name: 'Go on' });
const nextLink = () => screen.getByRole('link', { name: /^(Done, n|N)ext:|^(Done, g|G)o back to:/ });
const LINK = programStepOf('web', {
  title: 'Read this',
  type: 'link',
  target: { type: 'link', url: 'https://example.com/read' },
});
/** The strong look of the one thing to do. The others have the quiet one */
const isStrong = (control: HTMLElement) => control.classList.contains('bg-secondary');
const COMPLETED = 'You completed this program.';
const NOTHING_NOW = 'You did everything that you can do now.';
const button = (name: string) => screen.getByRole('button', { name });
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;
/** A mark whose answer comes when the test says it */
const later = () => {
  let give: () => void = () => undefined;
  markStep.mockImplementationOnce(
    (_community, _program, cuid) =>
      new Promise((resolve) => {
        give = () => resolve(answer(cuid, true));
      }),
  );
  return () => act(async () => give());
};

describe('the page of an event (#1865)', () => {
  it('has the program beside it: the breadcrumb, the closed bar after the title, and the end before the comments', async () => {
    showEvent([FIRST, eventAt(24, 25), LAST]);
    expect(screen.getByRole('main')).toHaveAttribute('data-crumbs', 'Tests > Notes that work > The first call');
    const outline = screen.getByRole('navigation', { name: 'Steps of the program' });
    const [title, comments] = [screen.getByRole('heading', { level: 1 }), screen.getByText('The comments')];
    expect(title.compareDocumentPosition(outline)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect(outline.compareDocumentPosition(end())).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect(end().compareDocumentPosition(comments)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect(await violations()).toEqual([]);
  });

  it('cannot be marked before its start: it says from when, and "Next" goes on without a word about it', async () => {
    showEvent([FIRST, eventAt(24, 25), LAST]);
    expect(within(end()).getByText(/^It starts on .* You can mark it from then on\.$/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Mark as done' })).toBeNull();
    expect(nextLink()).toHaveAccessibleName(/^Next: Use a template/);
    await userEvent.click(nextLink());
    expect(markStep).not.toHaveBeenCalled();
  });

  it.each([
    ['now', eventAt(-0.5, 1), 'Mark it when you were there.'],
    ['over, with a replay', eventAt(-3, -2, { has_replay: true }), 'Mark it when you were there, or when you watched the replay.'],
    [
      'over, without a replay',
      eventAt(-3, -2, {}, { counts: false }),
      'It is over and has no replay. Were you there? Then mark it. If not, your program does not wait for it.',
    ],
    [
      'over, with a replay that is planned',
      eventAt(-3, -2, { replay: 'planned' }, { counts: false }),
      'It is over and has no replay yet. Were you there? Then mark it. If not, your program does not wait for it.',
    ],
    [
      'over, with a replay that is made again',
      eventAt(-3, -2, { replay: 'again' }),
      'We are making its replay again. Mark it when you were there, or when you watched the replay.',
    ],
  ])('is marked by the person alone when it is %s', async (_when, step, words) => {
    showEvent([FIRST, step, LAST]);
    expect(within(end()).getByText(words)).toBeInTheDocument();
    // The link never marks it
    expect(nextLink()).toHaveAccessibleName(/^Next: Use a template/);
    await userEvent.click(nextLink());
    expect(markStep).not.toHaveBeenCalled();
    await userEvent.click(button('Mark as done'));
    expect(markStep).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'it');
    expect(await screen.findByRole('button', { name: 'Undo' })).toBeInTheDocument();
    expect(screen.queryByText(words)).toBeNull();
  });

  it.each([
    ['now, the mark', eventAt(-0.5, 1), true],
    ['over without a replay, the way on', eventAt(-3, -2, {}, { counts: false }), false],
  ])('has one strong button: when it is %s', async (_when, step, isTheMark) => {
    showEvent([FIRST, step, LAST]);
    expect([isStrong(button('Mark as done')), isStrong(nextLink())]).toEqual([isTheMark, !isTheMark]);
    await userEvent.click(button('Mark as done'));
    expect(isStrong(nextLink())).toBe(true);
  });

  it('has no mark of the event at the end of a web address opened from it', async () => {
    showEvent([FIRST, eventAt(-0.5, 1), LINK, LAST]);
    expect(end()).toHaveTextContent('Mark it when you were there.');
    await userEvent.click(nextLink());
    expect(end()).toHaveTextContent('Step 3 of 4, open in another tab');
    expect(end()).not.toHaveTextContent('Mark it when you were there.');
    expect(isStrong(nextLink())).toBe(true);
  });

  it('has one mark as the last step, and one way to try again after a refusal', async () => {
    markStep.mockResolvedValue({ ok: false, status: 500, message: 'This did not work', errors: {} });
    showEvent([FIRST, eventAt(-0.5, 1)]);
    expect(screen.getByText('This is the last step.')).toBeInTheDocument();
    await userEvent.click(button('Mark as done'));
    expect(await screen.findByRole('button', { name: 'Try again' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Mark as done' })).toBeNull();
  });

  it('gives each other step one short word in the outline', async () => {
    const as = (cuid: string, step: ProgramStep) => ({ ...step, cuid, title: cuid, target: { ...step.target, cuid } }) as ProgramStep;
    const starts = new Date(Date.now() + 24 * HOUR);
    showEvent([
      as('soon', eventAt(0, 0, { starts_at: starts, ends_at: new Date(starts.getTime() + HOUR) })),
      as('running', eventAt(-1, 1)),
      as('past', eventAt(-3, -2, {}, { counts: false })),
      as('lost', eventAt(5, 6, { state: 'cancelled' }, { counts: false })),
      as('secret', eventAt(5, 6, { state: 'draft' }, { counts: false })),
      as('course', courseStep(1)),
      as('all of it', courseStep(3, { done: true })),
      eventAt(-3, -2, { has_replay: true }),
    ]);
    const outline = within(screen.getByRole('navigation', { name: 'Steps of the program' }));
    await userEvent.click(screen.getByText('Step 5 of 5'));
    const row = (name: string) => outline.getByRole('link', { name: new RegExp(`^${name}`) }).closest('li');
    expect(row('soon')).toHaveTextContent(
      new RegExp(`${new Intl.DateTimeFormat('en-GB', { day: 'numeric' }).format(starts)}\\s\\p{L}+`, 'u'),
    );
    expect(row('running')).toHaveTextContent('Now');
    expect(row('past')).toHaveTextContent('Over');
    expect(row('lost')).toHaveTextContent('Cancelled');
    expect(row('secret')).toHaveTextContent('Draft');
    expect(row('course')).toHaveTextContent('1 of 3');
    expect(row('all of it')).toHaveTextContent(/10\smin/);
  });

  it('says that nobody waits for a cancelled one, and offers no mark', () => {
    showEvent([FIRST, eventAt(5, 6, { state: 'cancelled' }, { counts: false }), LAST]);
    expect(within(end()).getByText('This event is cancelled. Your program does not wait for it.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Mark as done' })).toBeNull();
  });

  it('waits for the mark that runs before it goes on, and sends one mark at a time', async () => {
    const give = later();
    showEvent([FIRST, eventAt(-0.5, 1), LAST]);
    await userEvent.click(button('Mark as done'));
    await userEvent.click(button('Undo'));
    expect(unmarkStep).not.toHaveBeenCalled();
    await give();
    await waitFor(() => expect(unmarkStep).toHaveBeenCalledOnce());

    const again = later();
    await userEvent.click(await screen.findByRole('button', { name: 'Mark as done' }));
    await userEvent.click(nextLink());
    expect(router.visit).not.toHaveBeenCalled();
    await again();
    await waitFor(() => expect(router.visit).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('page-last'), expect.anything()));
  });

  it('is the end when only events to come are left: it says the day of the next one', () => {
    const other = {
      ...eventAt(48, 49),
      cuid: 'other',
      title: 'The second call',
      target: { ...eventAt(0, 0).target, cuid: 'x' },
    } as ProgramStep;
    showEvent([FIRST, other, eventAt(-3, -2, { has_replay: true }, { done: true })]);
    expect(within(end()).getByText('You did everything that you can do now.')).toBeInTheDocument();
    expect(within(end()).getByRole('link', { name: 'The second call' })).toBeInTheDocument();
  });

  it('has one quiet line without the program in the address, with the way to it', () => {
    showEvent(null);
    expect(screen.getByRole('main')).toHaveAttribute('data-crumbs', 'Tests > Live > The first call');
    expect(screen.queryByRole('region', { name: 'Go on' })).toBeNull();
    expect(screen.getByRole('link', { name: 'Go on there.' })).toHaveAttribute(
      'href',
      expect.stringMatching(/live\/the-first-call\?program=notes-that-work$/),
    );
  });

  it('leaves the strong look to the way on before its start', () => {
    showEvent([FIRST, eventAt(24, 25), LAST]);
    expect(isStrong(nextLink())).toBe(true);
  });

  it('has room for the outline only with a program', () => {
    const { unmount } = showEvent([FIRST, NOW, LAST]);
    expect(screen.getByTestId('shell')).toHaveAttribute('data-width', 'wide');
    unmount();
    showEvent(null);
    expect(screen.getByTestId('shell')).toHaveAttribute('data-width', 'readable');
  });
});

describe('the page of a resource (#1865)', () => {
  it('has the program under its title, and "Done, next" at the end, as a page', async () => {
    showResource([FIRST, RESOURCE, LAST]);
    const outline = screen.getByRole('navigation', { name: 'Steps of the program' });
    expect(screen.getByRole('heading', { level: 1 }).compareDocumentPosition(outline)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    // On a phone, the title and the program come before a picture
    const [header, bar] = [screen.getByRole('heading', { level: 1 }).closest('header'), outline.closest('article > *')];
    expect(header).toHaveClass('max-md:order-first');
    expect(bar).toHaveClass('max-md:order-first');
    expect(end().compareDocumentPosition(screen.getByText('The comments'))).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect(await violations()).toEqual([]);
    expect(nextLink()).toHaveAccessibleName(/^Done, next: Use a template/);
    await userEvent.click(nextLink());
    expect(markStep).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'it');
    await waitFor(() => expect(router.visit).toHaveBeenCalledOnce());
  });

  it('has one quiet line without the program in the address', () => {
    showResource(null);
    expect(screen.getByRole('link', { name: 'Go on there.' })).toHaveAttribute(
      'href',
      expect.stringMatching(/library\/talk\?program=notes-that-work$/),
    );
    expect(screen.queryByRole('navigation', { name: 'Steps of the program' })).toBeNull();
  });

  it('can be left again when the next page did not load', async () => {
    showResource([FIRST, RESOURCE, LAST]);
    await userEvent.click(nextLink());
    await waitFor(() => expect(router.visit).toHaveBeenCalledOnce());
    expect(nextLink()).toHaveAttribute('aria-busy', 'true');
    const options = vi.mocked(router.visit).mock.calls[0]?.[1];
    await act(async () => options?.onFinish?.({} as never));
    expect(nextLink()).not.toHaveAttribute('aria-busy');
  });

  it('sends the mark of a web address that leaves the program while the mark waits: the server says it', async () => {
    const give = later();
    showResource([FIRST, RESOURCE, LINK, LAST]);
    await userEvent.click(nextLink());
    // The mark of the resource runs. The web address is marked, and waits
    await userEvent.click(nextLink());
    steps = steps.filter((step) => step.cuid !== LINK.cuid);
    await give();
    await waitFor(() => expect(markStep.mock.calls.map((call) => call[2])).toEqual(['it', 'web']));
  });
});

describe('a step that is a whole space (#1865)', () => {
  const bar = () => within(screen.getByRole('navigation', { name: 'Steps of the program' }));

  it('has everything in one bar above the space: the place, what to do, the mark and the way on', async () => {
    showSpace([FIRST, SPACE, LAST]);
    expect(screen.getByRole('navigation').compareDocumentPosition(screen.getByText('The chat'))).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect(bar().getAllByText(SPACE.title as string).length).toBeGreaterThan(0);
    expect(screen.queryByRole('region', { name: 'Go on' })).toBeNull();
    // The whole name at each width, and the same words as a tooltip. It never says "Done": it marks nothing
    expect(nextLink()).toHaveAccessibleName('Next: Use a template, Page, 10\u00A0min');
    expect(nextLink()).toHaveAttribute('title', `Next: ${isolate('Use a template')}, Page, 10\u00A0min`);
    expect(await violations()).toEqual([]);
    await userEvent.click(nextLink());
    expect(markStep).not.toHaveBeenCalled();
  });

  it('names the space of the next step too, when it is another one', () => {
    showSpace([FIRST, SPACE, { ...RESOURCE, cuid: 'next', title: 'Watch this' }]);
    const about = `Video, 10\u00A0min, in ${isolate('Library')}`;
    expect(nextLink()).toHaveAccessibleName(`Next: Watch this, ${about}`);
    expect(nextLink()).toHaveAttribute('title', `Next: ${isolate('Watch this')}, ${about}`);
  });

  it('opens the steps under the bar, and names the place of this one', async () => {
    showSpace([FIRST, SPACE, LAST]);
    const places = button(`Step 2 of 3 ${SPACE.title}`);
    expect(places).toHaveAttribute('aria-expanded', 'false');
    await userEvent.click(places);
    expect(places).toHaveAttribute('aria-expanded', 'true');
    expect(bar().getByRole('link', { name: /Use a template/, description: '' })).toBeInTheDocument();
    expect(bar().getByRole('link', { name: 'Notes that work' })).toBeInTheDocument();
    expect(await violations()).toEqual([]);
  });

  it('uses the marks of every other step: a press waits for the mark that runs, and the way on too', async () => {
    const give = later();
    showSpace([FIRST, SPACE, LAST]);
    await userEvent.click(button('Mark as done'));
    await userEvent.click(button('Undo'));
    expect(unmarkStep).not.toHaveBeenCalled();
    await give();
    await waitFor(() => expect(unmarkStep).toHaveBeenCalledOnce());

    const again = later();
    await userEvent.click(await screen.findByRole('button', { name: 'Mark as done' }));
    await userEvent.click(nextLink());
    expect(router.visit).not.toHaveBeenCalled();
    await again();
    await waitFor(() => expect(router.visit).toHaveBeenCalledOnce());
  });

  it('stops the way on with an "Undo" while the next page loads', async () => {
    const cancel = vi.fn();
    vi.mocked(router.visit).mockImplementationOnce((_href, options) => options?.onCancelToken?.({ cancel }));
    const give = later();
    showSpace([FIRST, SPACE, LAST]);
    await userEvent.click(button('Mark as done'));
    await userEvent.click(nextLink());
    await give();
    await waitFor(() => expect(router.visit).toHaveBeenCalledOnce());

    await userEvent.click(button('Undo'));
    expect(cancel).toHaveBeenCalledOnce();
    expect(unmarkStep).toHaveBeenCalledOnce();
    expect(nextLink()).not.toHaveAttribute('aria-busy');
  });

  it('stays, and says it, when the mark is refused', async () => {
    markStep.mockResolvedValue({ ok: false, status: 500, message: 'We could not mark the step as done. Try again.', errors: {} });
    showSpace([FIRST, SPACE, LAST]);
    await userEvent.click(button('Mark as done'));
    expect(await screen.findByText('We could not mark the step as done. Try again.')).toBeInTheDocument();
    expect(button('Mark as done')).toBeInTheDocument();
  });

  it('has the same end as every other step when it is the last one: the words, then the way to the other programs', async () => {
    showSpace([FIRST, SPACE]);
    expect(bar().getByText('This is the last step.')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /^Next:/ })).toBeNull();
    expect(screen.queryByText(COMPLETED)).toBeNull();
    // The region is there before its words, so a screen reader says them
    const [, region] = bar().getAllByRole('status');
    expect(region).toBeEmptyDOMElement();
    await userEvent.click(button('Mark as done'));

    // On the page, and in no message beside it
    expect(await screen.findByText(COMPLETED)).toBe(within(region as HTMLElement).getByText(COMPLETED));
    expect(bar().getByRole('link', { name: 'See the other programs' })).toBeInTheDocument();
    expect(screen.queryByText('This is the last step.')).toBeNull();
    expect(await violations()).toEqual([]);

    await userEvent.click(button('Undo'));
    expect(await screen.findByText('This is the last step.')).toBeInTheDocument();
    expect(screen.queryByText(COMPLETED)).toBeNull();
  });

  it('leads back to the first step that is left, and marks nothing on the way', async () => {
    showSpace([{ ...FIRST, done: false }, { ...LAST, cuid: 'second' }, SPACE]);
    expect(bar().getByText('This is the last step.').parentElement).toHaveTextContent('2 steps before it are not done yet.');
    expect(nextLink()).toHaveAccessibleName(/^Go back to: Write one note/);
    expect(nextLink()).toHaveAttribute('title', expect.stringMatching(/^Go back to: /));
    expect(nextLink()).not.toHaveAttribute('rel');
    await userEvent.click(nextLink());
    expect(markStep).not.toHaveBeenCalled();
  });

  it('names the closed steps that the way goes past, and says what is open at the end', () => {
    const closed = closedStepOf('shut', { locked_space: { cuid: 'x', slug: 'x', name: 'Advanced' } as ProgramStep['locked_space'] });
    const { unmount } = showSpace([FIRST, SPACE, closed, LAST]);
    expect(bar().getByText('Step 3 is not open for you yet.')).toBeInTheDocument();
    expect(bar().getByRole('link', { name: /^How to get access/ })).toBeInTheDocument();
    unmount();
    const { unmount: again } = showSpace([FIRST, SPACE, closed]);
    expect(bar().getByText('This is the last step that is open for you.')).toBeInTheDocument();
    again();
    showSpace([FIRST, { ...SPACE, done: true }, closed]);
    expect(bar().getByText('You did everything that is open for you.')).toBeInTheDocument();
    expect(bar().getAllByText(/Step 3 is not open for you yet\./)).toHaveLength(1);
    expect(bar().getByRole('link', { name: /^How to get access/ })).toBeInTheDocument();
  });

  it('shows the end of the program after the last mark, wherever the step is in the path', async () => {
    showSpace([FIRST, SPACE, { ...LAST, done: true }]);
    expect(bar().getByText('Only this step is left.').parentElement).toHaveTextContent(/^Only this step is left\.$/);
    await userEvent.click(button('Mark as done'));
    // In the bar, and in no message beside it. The way on stays, and it is not the main thing any more
    expect(await screen.findByText(COMPLETED)).toBe(bar().getByText(COMPLETED));
    expect(bar().getByRole('link', { name: 'See the other programs' })).toBeInTheDocument();
    expect(isStrong(nextLink())).toBe(false);
    expect(screen.queryByText('Only this step is left.')).toBeNull();
    expect(await violations()).toEqual([]);

    await userEvent.click(button('Undo'));
    expect(await screen.findByText('Only this step is left.')).toBeInTheDocument();
    expect(screen.queryByText(COMPLETED)).toBeNull();
  });

  it('stays for the end when the press on the way on came during the last mark', async () => {
    const give = later();
    showSpace([FIRST, SPACE, { ...LAST, done: true }]);
    await userEvent.click(button('Mark as done'));
    await userEvent.click(nextLink());
    await give();
    expect(await screen.findByText(COMPLETED)).toBeInTheDocument();
    expect(router.visit).not.toHaveBeenCalled();
    expect(nextLink()).not.toHaveAttribute('aria-busy');
  });

  describe('with a web address after it', () => {
    const region = () => bar().getAllByRole('status')[0] as HTMLElement;

    it('opens it in a new tab, marks nothing, and goes on from there as the end of every other step does', async () => {
      showSpace([FIRST, SPACE, LINK, LAST]);
      expect(region()).toBeEmptyDOMElement();
      expect(nextLink()).toHaveAttribute('href', 'https://example.com/read');
      expect(nextLink()).toHaveAttribute('target', '_blank');
      expect(nextLink()).toHaveAccessibleName(/\(opens in a new tab\)$/);
      await userEvent.click(nextLink());
      expect(markStep).not.toHaveBeenCalled();

      expect(region()).toHaveTextContent('Step 3 of 4, open in another tabRead thisDid it? Then go on from here.');
      expect(bar().getByRole('link', { name: 'Open it again (opens in a new tab)' })).toHaveAttribute('href', 'https://example.com/read');
      // One way on, one thing to do, and the focus is on it
      expect(nextLink()).toHaveAccessibleName(/^Done, next: Use a template/);
      expect(nextLink()).toHaveFocus();
      expect([isStrong(button('Mark as done')), isStrong(nextLink())]).toEqual([false, true]);
      expect(await violations()).toEqual([]);

      await userEvent.click(nextLink());
      // The web address, and not the chat
      expect(markStep).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'web');
      await waitFor(() => expect(router.visit).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('page-last'), expect.anything()));
    });

    it('takes a press of the middle button as an opened address, and no other one', () => {
      showSpace([FIRST, SPACE, LINK, LAST]);
      fireEvent(nextLink(), new MouseEvent('auxclick', { bubbles: true, button: 2 }));
      expect(region()).toBeEmptyDOMElement();
      fireEvent(nextLink(), new MouseEvent('auxclick', { bubbles: true, button: 1 }));
      expect(region()).toHaveTextContent('Did it? Then go on from here.');
    });

    it('stays when the mark of the address is refused, says it, and lets the person go on without it', async () => {
      markStep.mockResolvedValue({ ok: false, status: 500, message: 'This did not work', errors: {} });
      showSpace([FIRST, SPACE, LINK, LAST]);
      await userEvent.click(nextLink());
      await userEvent.click(nextLink());
      expect(await bar().findByText('Step 3 is not marked as done.')).toBeInTheDocument();
      expect(button('Try again')).toBeInTheDocument();
      expect(router.visit).not.toHaveBeenCalled();
      expect(nextLink()).toHaveAccessibleName(/^Next: Use a template/);
    });

    it('comes back to an optional step too, when nothing is left after the address', async () => {
      showSpace([FIRST, { ...SPACE, required: false }, LINK]);
      await userEvent.click(nextLink());
      await userEvent.click(screen.getAllByRole('button', { name: 'Mark as done' })[1] as HTMLElement);
      expect(await bar().findByText(COMPLETED)).toBeInTheDocument();
      expect(region()).toBeEmptyDOMElement();
    });

    it('asks nothing about an address that is done already', async () => {
      showSpace([FIRST, SPACE, { ...LINK, done: true }, LAST]);
      await userEvent.click(nextLink());
      expect(region()).toHaveTextContent(/^Step 3 of 4, open in another tabRead this$/);
      expect(nextLink()).toHaveAccessibleName(/^Next: Use a template/);
    });

    it('keeps its words when the keyboard of a chat is open: they are nowhere else', async () => {
      showSpace([FIRST, SPACE, LINK, LAST]);
      await userEvent.click(nextLink());
      expect(region().closest('[class*="max-height:28rem"]')).toBeNull();
      expect(nextLink().closest('[class*="max-height:28rem"]')).toBeNull();
    });

    it('goes from one address to the next one, and marks each of them once', async () => {
      const other = programStepOf('web2', { title: 'Watch that', type: 'link', target: { type: 'link', url: 'https://example.org/b' } });
      showSpace([FIRST, SPACE, LINK, other, LAST]);
      nextLink().focus();
      await userEvent.keyboard('{Enter}');
      expect(nextLink()).toHaveAccessibleName(/^Done, next: Watch that/);
      expect(nextLink()).toHaveAttribute('target', '_blank');
      await userEvent.keyboard('{Enter}');
      expect(markStep).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'web');
      expect(region()).toHaveTextContent('Step 4 of 5, open in another tab');
      expect(nextLink()).toHaveFocus();
      await userEvent.keyboard('{Enter}');
      expect(markStep.mock.calls.map(([, , cuid]) => cuid)).toEqual(['web', 'web2']);
      await waitFor(() => expect(router.visit).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('page-last'), expect.anything()));
    });

    it('never leads back to this same page after an address that is before it', async () => {
      showSpace([FIRST, LINK, SPACE]);
      expect(nextLink()).toHaveAccessibleName(/^Go back to: Read this/);
      await userEvent.click(nextLink());
      expect(region()).toHaveTextContent('Step 2 of 3, open in another tabRead thisDid it? Then go on from here.');
      expect(screen.queryByRole('link', { name: /^(Done, n|N)ext: Say hello/ })).toBeNull();
      expect(screen.queryByText('This is the last step.')).toBeNull();
      const [, markOfTheAddress] = screen.getAllByRole('button', { name: 'Mark as done' });
      await userEvent.click(markOfTheAddress as HTMLElement);
      expect(markStep).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'web');
      await waitFor(() => expect(region()).toBeEmptyDOMElement());
      expect(isStrong(button('Mark as done'))).toBe(true);
      expect(router.visit).not.toHaveBeenCalled();
    });

    it('shows the end of the program after it, in the bar and one time', async () => {
      showSpace([FIRST, { ...SPACE, done: true }, LINK]);
      await userEvent.click(nextLink());
      expect(bar().getByText('This is the last step.')).toBeInTheDocument();
      await userEvent.click(button('Mark as done'));
      expect(await screen.findAllByText(COMPLETED)).toHaveLength(1);
      expect(screen.getByText(COMPLETED).closest('[role="status"]')).not.toBeNull();
      expect(bar().getByRole('link', { name: 'See the other programs' })).toBeInTheDocument();
      expect(button('Undo')).toHaveFocus();
      expect(await violations()).toEqual([]);
    });

    it('comes back to this step when it is the only one that is left', async () => {
      showSpace([FIRST, SPACE, LINK]);
      await userEvent.click(nextLink());
      const [, markOfTheAddress] = screen.getAllByRole('button', { name: 'Mark as done' });
      expect(markOfTheAddress).toHaveFocus();
      await userEvent.click(markOfTheAddress as HTMLElement);
      expect(markStep).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'web');
      expect(await screen.findByText('Only this step is left.')).toBeInTheDocument();
      expect(region()).toBeEmptyDOMElement();
      expect(isStrong(button('Mark as done'))).toBe(true);
      expect(nextLink()).toHaveAccessibleName(/^Next: Read this/);
    });
  });

  it('keeps the focus in the bar of a whole course after a web address that ends the program', async () => {
    showSpace([FIRST, courseStep(3, { done: true }), LINK], COURSE, ['l1', 'l2', 'l3']);
    await userEvent.click(nextLink());
    await userEvent.click(button('Mark as done'));
    expect(await bar().findByText(COMPLETED)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /^Step 2 of 3/ })).toHaveFocus();
  });

  it('cuts the words for a screen reader with the box of the bar, so the page does not scroll to the side', () => {
    showSpace([FIRST, SPACE, LAST]);
    // jsdom has no layout: such words are placed from the next box with `relative`, and only a box around them cuts them
    const hidden = [...nextLink().querySelectorAll('.sr-only')].at(-1);
    expect(hidden).toHaveTextContent(/^, Page/);
    expect(hidden?.closest('.relative')).toHaveClass('overflow-hidden');
    expect(screen.getByRole('navigation')).toContainElement(hidden?.closest('.relative') as HTMLElement);
  });

  it('folds the header of a chat in a low window too, so the message field stays in it (#1598)', () => {
    const { unmount } = showSpace([FIRST, SPACE, LAST]);
    expect(screen.getByRole('heading', { level: 1 })).toHaveAttribute('data-folds', 'low');
    unmount();
    const { unmount: again } = showSpace(null);
    expect(screen.getByRole('heading', { level: 1 })).toHaveAttribute('data-folds', 'true');
    again();
    showSpace([FIRST, courseStep(1), LAST], COURSE);
    expect(screen.getByRole('heading', { level: 1 })).toHaveAttribute('data-folds', 'false');
  });

  it('takes a double click as one press, and gives the strong look to the one thing to do', async () => {
    showSpace([FIRST, SPACE, LAST]);
    expect([isStrong(button('Mark as done')), isStrong(nextLink())]).toEqual([true, false]);
    await userEvent.dblClick(button('Mark as done'));
    expect(await screen.findByRole('button', { name: 'Undo' })).toBeInTheDocument();
    expect(markStep).toHaveBeenCalledOnce();
    expect(unmarkStep).not.toHaveBeenCalled();
    expect(isStrong(nextLink())).toBe(true);
  });

  it('does not say its own name again, as the step or as the space of the next one', () => {
    const { unmount } = showSpace([FIRST, { ...SPACE, title: HELLO.name }, LAST]);
    // The title of the page, and the words that a wide bar shows
    expect(screen.getAllByText(HELLO.name)).toHaveLength(2);
    unmount();
    showEvent([FIRST, eventAt(-0.5, 1), { ...SPACE, cuid: 'chat', title: HELLO.name }]);
    expect(nextLink()).toHaveAccessibleName(/Welcome chat Chat, 10\smin$/);
  });

  it('is the page of a whole course as the last step: the words of the end, and no button to mark', () => {
    const { unmount } = showSpace([FIRST, courseStep(1)], COURSE, ['l1']);
    expect(bar().getByText('This is the last step.')).toBeInTheDocument();
    expect(bar().queryByRole('button', { name: /Mark as done|Undo/ })).toBeNull();
    unmount();
    showSpace([FIRST, courseStep(3, { done: true })], COURSE, ['l1', 'l2', 'l3']);
    expect(bar().getByText(COMPLETED)).toBeInTheDocument();
    expect(bar().queryByRole('button', { name: /Mark as done|Undo/ })).toBeNull();
  });

  it('keeps the program in the address of each lesson of the course, and in "Continue"', () => {
    const lessons = () => screen.getAllByRole('link', { name: /Lesson \d|^Continue/ }).map((link) => link.getAttribute('href'));
    const { unmount } = showSpace([FIRST, courseStep(1), LAST], COURSE, ['l1']);
    expect(screen.getByRole('link', { name: /^Continue/ })).toHaveAttribute('href', expect.stringMatching(/l2\?program=notes-that-work$/));
    expect(lessons().length).toBeGreaterThanOrEqual(4);
    expect(lessons().every((href) => href?.endsWith('?program=notes-that-work'))).toBe(true);
    unmount();
    showSpace(null, COURSE, ['l1']);
    expect(lessons().some((href) => href?.includes('program='))).toBe(false);
  });

  it('is the page of a whole course too, without a mark of its own', () => {
    showSpace([FIRST, courseStep(1), LAST], COURSE);
    expect(bar().queryByRole('button', { name: /Mark as done|Undo/ })).toBeNull();
    expect(nextLink()).toHaveAccessibleName(/^Next: Use a template/);
  });

  it('has one quiet line without the program in the address', () => {
    showSpace(null);
    expect(screen.getByRole('link', { name: 'Go on there.' })).toHaveAttribute(
      'href',
      expect.stringMatching(/hello\?program=notes-that-work$/),
    );
  });

  it('shows the end of a complete program on an optional last step', () => {
    showSpace([FIRST, { ...SPACE, required: false }]);
    expect(bar().getByText(COMPLETED)).toBeInTheDocument();
  });

  it('has the lessons of a course in its steps, without the sections', async () => {
    showSpace([FIRST, courseStep(0), LAST], COURSE, []);
    await userEvent.click(screen.getByRole('button', { name: /^Step 2 of 3/ }));
    expect(bar().getByText('Lesson 1')).toBeInTheDocument();
    expect(bar().queryByText('Part one')).toBeNull();
  });

  it('gives the program to the lessons of a course only, not to the pages of another space', () => {
    const NOTES = spaceOf('notes', 'pages', 'Notes');
    const step = programStepOf('it', {
      title: 'Read the notes',
      type: 'space',
      target: { type: 'space', cuid: 'notes', slug: 'notes', space_type: 'pages' },
    });
    showSpace([FIRST, step, LAST], NOTES, []);
    expect(screen.getByRole('link', { name: /Lesson 2/ })).toHaveAttribute('href', '/pages.show/notes/l2');
  });

  it.each([
    ['a course that is a step: the lessons and the program', [FIRST, courseStep(1), LAST], ['pages', 'progress', 'program']],
    ['a course without a program: its lessons', null, ['pages', 'progress']],
  ])('reads again, after a live change of the lessons of %s', (_what, all, only) => {
    const handlers = new Map<string, (payload: unknown) => void>();
    const channel = {
      listen: (event: string, handler: (payload: unknown) => void) => handlers.set(event, handler),
      stopListening: (event: string) => handlers.delete(event),
      error: () => undefined,
      subscribed: () => undefined,
    };
    vi.stubGlobal('Echo', { private: () => channel, leaveChannel: () => undefined });
    showSpace(all, COURSE, ['l1']);
    act(() => handlers.get('.space.page.created')?.({ community_cuid: 'c1', space_cuid: 'basics' }));
    expect(router.reload).toHaveBeenCalledExactlyOnceWith({ only });
  });
});

describe('a lesson of a whole course (#1865)', () => {
  beforeEach(() => {
    complete.mockResolvedValue({ ok: true, message: 'Done', data: progressOf(['l1']) });
    reopen.mockResolvedValue({ ok: true, message: 'Done', data: progressOf([]) });
  });

  it('says the place in both, and has the lessons under the step of the course', async () => {
    showLesson([FIRST, courseStep(1), LAST], 2, ['l1']);
    expect(screen.getByText('Step 2 of 3, lesson 2 of 3')).toBeInTheDocument();
    const outline = within(screen.getByRole('navigation', { name: 'Steps of the program' }));
    await userEvent.click(screen.getByText('Step 2 of 3, lesson 2 of 3'));
    expect(outline.getByRole('link', { name: 'Lesson 2' })).toHaveAttribute('aria-current', 'page');
    expect(outline.getByRole('link', { name: 'Lesson 1 (done)' })).toHaveAttribute(
      'href',
      expect.stringMatching(/basics\/l1\?program=notes-that-work$/),
    );
    // A section is no lesson
    expect(outline.queryByText('Part one')).toBeNull();
    expect(await violations()).toEqual([]);
  });

  it('marks the lesson, not the step, and goes to the next lesson', async () => {
    showLesson([FIRST, courseStep(0), LAST], 1, []);
    expect(nextLink()).toHaveAccessibleName(/^Done, next: Lesson 2 Lesson 2 of 3/);
    await userEvent.click(nextLink());
    expect(complete).toHaveBeenCalledExactlyOnceWith('c1', 'basics', 'l1');
    expect(markStep).not.toHaveBeenCalled();
    await waitFor(() =>
      expect(router.visit).toHaveBeenCalledExactlyOnceWith(expect.stringMatching(/basics\/l2\?program/), expect.anything()),
    );
    // The course can be done now: the steps are read again, with the lessons
    expect(router.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['program', 'progress'] }));
  });

  it('is marked in the row of the other changes: the page that opens meanwhile reads the lessons at the answer', async () => {
    let give: (result: ApiResult<CourseProgress>) => void = () => undefined;
    complete.mockReturnValue(new Promise((resolve) => (give = resolve)));
    const { unmount } = showLesson([FIRST, courseStep(0), LAST], 2, []);
    await userEvent.click(button('Mark as done'));
    // "Previous" opens at once, and the server read that page before the mark
    unmount();
    showLesson([FIRST, courseStep(0), LAST], 1, []);
    expect(router.reload).not.toHaveBeenCalled();

    await act(async () => give({ ok: true, message: 'Done', data: progressOf(['l2']) }));
    expect(router.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['program', 'progress'] }));
  });

  it.each([
    [401, 'Lesson 1 is not marked as done: you are signed out.'],
    [403, 'You cannot open this lesson any more.'],
    [404, 'You cannot open this lesson any more.'],
    [500, 'We could not mark the lesson as done. Try again.'],
  ])('stays when the mark is refused with a %i, and says why', async (status, words) => {
    const ask = vi.fn().mockResolvedValue(new Response(''));
    vi.stubGlobal('fetch', ask);
    complete.mockResolvedValue({ ok: false, status, message: refusalWords(status, couldNot('mark the lesson as done')), errors: {} });
    showLesson([FIRST, courseStep(0), LAST], 1, []);
    await userEvent.click(nextLink());
    expect(await screen.findByText(words)).toBeInTheDocument();
    expect(router.visit).not.toHaveBeenCalled();
    expect(button('Mark as done')).toBeInTheDocument();
    // The page is asked for once, so the sign-in comes back to it
    expect(ask).toHaveBeenCalledTimes(status === 401 ? 1 : 0);
    expect(screen.queryAllByRole('link', { name: 'Sign in' })).toHaveLength(status === 401 ? 1 : 0);
    // The lesson went away or closed: the program is read again
    expect(router.reload).toHaveBeenCalledTimes([403, 404].includes(status) ? 1 : 0);
  });

  it('says for an undo that the lesson is still marked', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('')));
    reopen.mockResolvedValue({ ok: false, status: 401, message: 'Unauthenticated.', errors: {} });
    showLesson([FIRST, courseStep(1), LAST], 1, ['l1']);
    await userEvent.click(button('Undo'));
    expect(await screen.findByText('Lesson 1 is still marked as done: you are signed out.')).toBeInTheDocument();
  });

  it('has a quiet "Next" that marks nothing until the quiz is passed, also after a mark by hand', async () => {
    complete.mockResolvedValue({ ok: true, message: 'Done', data: progressOf(['l1']) });
    showLesson([FIRST, courseStep(0), LAST], 1, [], { quiz: QUIZ });
    const next = () => screen.getByRole('link', { name: /^You did not do the quiz\. Next: Lesson 2/ });
    expect(isStrong(next())).toBe(false);
    await userEvent.click(next());
    expect(complete).not.toHaveBeenCalled();
    await userEvent.click(button('Mark as done'));
    expect(await screen.findByText('Lesson 1 is done')).toBeInTheDocument();
    expect(isStrong(next())).toBe(false);
  });

  it('says it for the quiz of the only lesson that is left too', () => {
    showLesson([FIRST, courseStep(2)], 3, ['l1', 'l2'], { quiz: QUIZ });
    expect(end()).toHaveTextContent('This is the last step. You did not do the quiz.');
    expect(isStrong(button('Mark as done'))).toBe(false);
  });

  it('leads from the last lesson back to one that is left, and to the next step when none is', async () => {
    const { unmount } = showLesson([FIRST, courseStep(1), LAST], 3, ['l1']);
    expect(screen.getByText('This is the last lesson of the course.').parentElement).toHaveTextContent(
      '1 lesson before it is not done yet.',
    );
    expect(nextLink()).toHaveAccessibleName(/^Done, go back to: Lesson 2/);
    unmount();
    showLesson([FIRST, courseStep(2), LAST], 3, ['l1', 'l2']);
    expect(nextLink()).toHaveAccessibleName(/^Done, next: Use a template/);
  });

  it('marks the last lesson with the same press, and goes to the next step', async () => {
    showLesson([FIRST, courseStep(2), LAST], 3, ['l1', 'l2']);
    await userEvent.click(nextLink());
    expect(complete).toHaveBeenCalledExactlyOnceWith('c1', 'basics', 'l3');
    await waitFor(() => expect(router.visit).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('page-last'), expect.anything()));
  });

  it('marks the last lesson when the next step opens in another tab, and goes on from there', async () => {
    complete.mockResolvedValue({ ok: true, message: 'Done', data: progressOf(['l1', 'l2', 'l3']) });
    showLesson([FIRST, courseStep(2), LINK, LAST], 3, ['l1', 'l2']);
    expect(nextLink()).toHaveAttribute('target', '_blank');
    await userEvent.click(nextLink());
    expect(complete).toHaveBeenCalledExactlyOnceWith('c1', 'basics', 'l3');
    expect(end()).toHaveTextContent('Step 3 of 4, open in another tabRead thisDid it? Then go on from here.');
    expect(nextLink()).toHaveFocus();
    expect(await screen.findByText('Lesson 3 is done')).toBeInTheDocument();
    expect(markStep).not.toHaveBeenCalled();
    expect(await violations()).toEqual([]);

    expect(nextLink()).toHaveAccessibleName(/^Done, next: Use a template/);
    await userEvent.click(nextLink());
    expect(markStep).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'web');
    expect(complete).toHaveBeenCalledOnce();
    await waitFor(() => expect(router.visit).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('page-last'), expect.anything()));
  });

  it('marks nothing when the quiz is not passed, or when the lesson is done, and the next step opens in another tab', async () => {
    const { unmount } = showLesson([FIRST, courseStep(2), LINK, LAST], 3, ['l1', 'l2'], { quiz: QUIZ });
    await userEvent.click(within(end()).getByRole('link', { name: /^You did not do the quiz\. Next:/ }));
    expect(end()).toHaveTextContent('open in another tab');
    expect(complete).not.toHaveBeenCalled();
    unmount();
    showLesson([FIRST, courseStep(3, { done: true }), LINK, LAST], 3, ['l1', 'l2', 'l3']);
    await userEvent.click(nextLink());
    expect(complete).not.toHaveBeenCalled();
  });

  it('has the words of the end when the address opens again in a program that was complete before', async () => {
    showLesson([FIRST, courseStep(3, { done: true }), { ...LINK, done: true }], 3, ['l1', 'l2', 'l3']);
    await userEvent.click(nextLink());
    expect(within(end()).getByText(COMPLETED)).toBeInTheDocument();
    expect(within(end()).getByRole('link', { name: 'See the other programs' })).toBeInTheDocument();
  });

  it('has the line of the end in the result of its quiz too', async () => {
    const { rerender } = showLesson([FIRST, courseStep(2)], 3, ['l1', 'l2'], { quiz: QUIZ });
    await userEvent.click(button('Pass the quiz'));
    expect(screen.getByTestId('after-result')).toBeEmptyDOMElement();
    rerender(appOf(lessonPage([FIRST, courseStep(3, { done: true })], 3, ['l1', 'l2', 'l3'], { quiz: QUIZ })));
    expect(screen.getByTestId('after-result')).toHaveTextContent('You completed this program. Go to the end of this page');
    await userEvent.click(button('Go to the end of this page'));
    expect(end()).toContainElement(document.activeElement as HTMLElement);
  });

  it('comes back to the lesson, with the focus on its mark, when only its mark is left after the web address', async () => {
    complete.mockResolvedValue({ ok: false, status: 500, message: 'This did not work', errors: {} });
    showLesson([FIRST, courseStep(2), LINK], 3, ['l1', 'l2']);
    await userEvent.click(nextLink());
    await waitFor(() => expect(complete).toHaveBeenCalledOnce());
    const [markOfTheAddress] = within(end()).getAllByRole('button', { name: 'Mark as done' });
    await userEvent.click(markOfTheAddress as HTMLElement);
    expect(markStep).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'web');
    expect(await within(end()).findByText('Only this step is left.')).toBeInTheDocument();
    expect(button('Mark as done')).toHaveFocus();
  });

  it('shows the end after a web address as the last thing to do, one time', async () => {
    showLesson([FIRST, courseStep(3, { done: true }), LINK], 3, ['l1', 'l2', 'l3']);
    await userEvent.click(nextLink());
    await userEvent.click(button('Mark as done'));
    expect(await within(end()).findByText(COMPLETED)).toBeInTheDocument();
    expect(screen.getAllByText(COMPLETED)).toHaveLength(1);
    expect(within(end()).getByRole('link', { name: 'See the other programs' })).toBeInTheDocument();
  });

  it('leads from the last lesson back to a step that is left', () => {
    showLesson([{ ...FIRST, done: false }, courseStep(2)], 3, ['l1', 'l2']);
    expect(screen.getByText('This is the last step.').parentElement).toHaveTextContent('1 step before it is not done yet.');
    expect(nextLink()).toHaveAccessibleName(/^Done, go back to: Write one note/);
  });

  it('names the closed steps after the last lesson, and not before it', () => {
    const closed = closedStepOf('shut');
    const { unmount } = showLesson([FIRST, courseStep(0), closed, LAST], 1, []);
    expect(screen.queryByText('Step 3 is not open for you yet.')).toBeNull();
    unmount();
    const { unmount: again } = showLesson([FIRST, courseStep(2), closed, LAST], 3, ['l1', 'l2']);
    expect(screen.getByText('Step 3 is not open for you yet.')).toBeInTheDocument();
    again();
    showLesson([FIRST, courseStep(2), closed], 3, ['l1', 'l2']);
    expect(screen.getByText('Step 3 is not open for you yet.')).toBeInTheDocument();
  });

  it('shows the end after the last lesson that is left, when the page has read the program again', async () => {
    const done = { ...LAST, done: true };
    complete.mockResolvedValue({ ok: true, message: 'Done', data: progressOf(['l1', 'l2', 'l3']) });
    const { rerender } = showLesson([FIRST, courseStep(2), done], 2, ['l1', 'l3']);
    expect(screen.getByText('Only this step is left.')).toBeInTheDocument();
    // The way on is there, quiet, and it marks nothing
    expect(screen.getByRole('link', { name: 'Next: Lesson 3' })).toBeInTheDocument();
    await userEvent.click(button('Mark as done'));
    expect(await screen.findByText('Lesson 2 is done')).toBeInTheDocument();
    expect(router.reload).toHaveBeenCalledOnce();
    expect(router.visit).not.toHaveBeenCalled();
    expect(screen.queryByText(COMPLETED)).toBeNull();

    rerender(appOf(lessonPage([FIRST, courseStep(3, { done: true }), done], 2, ['l1', 'l2', 'l3'])));
    expect(await within(end()).findByText(COMPLETED)).toBeInTheDocument();
    expect(screen.getAllByText(COMPLETED)).toHaveLength(1);
    expect(button('Undo')).toHaveFocus();
    expect(await violations()).toEqual([]);
  });

  it.each([
    ['a message about the end after the last lesson', ['l1', 'l3'], 1],
    ['no message for a lesson that leaves another one', ['l1'], 0],
  ])('gives %s, when the person is on another page', async (_what, done, messages) => {
    let give: () => void = () => undefined;
    complete.mockImplementationOnce(
      () => new Promise((resolve) => (give = () => resolve({ ok: true, message: 'Done', data: progressOf([...done, 'l2']) }))),
    );
    const { rerender } = showLesson([FIRST, courseStep(done.length), { ...LAST, done: true }], 2, done);
    await userEvent.click(button('Mark as done'));
    rerender(appOf(<p>Another page</p>));
    await act(async () => give());
    expect(complete).toHaveBeenCalledOnce();
    expect(screen.queryAllByText(COMPLETED)).toHaveLength(messages);
  });

  it('names the closed steps when the only lesson that is left is not the last one', () => {
    showLesson([FIRST, courseStep(2), closedStepOf('shut'), { ...LAST, done: true }], 2, ['l1', 'l3']);
    expect(screen.getByText('Only this step is left of the ones that are open for you.')).toBeInTheDocument();
    expect(end()).toHaveTextContent('Step 3 is not open for you yet.');
  });

  it('does not say that only this step is left while another lesson of the course is', () => {
    showLesson([FIRST, courseStep(1), { ...LAST, done: true }], 2, ['l1']);
    expect(screen.queryByText('Only this step is left.')).toBeNull();
    expect(nextLink()).toHaveAccessibleName(/^Done, next: Lesson 3/);
  });

  it('says nothing about the program after a lesson that leaves another one', async () => {
    showLesson([FIRST, courseStep(1), { ...LAST, done: true }], 3, ['l1']);
    await userEvent.click(button('Mark as done'));
    expect(await screen.findByText('Lesson 3 is done')).toBeInTheDocument();
    expect(screen.queryByText(COMPLETED)).toBeNull();
  });

  it('takes a double click as one press', async () => {
    showLesson([FIRST, courseStep(0), LAST], 1, []);
    await userEvent.dblClick(button('Mark as done'));
    expect(await screen.findByText('Lesson 1 is done')).toBeInTheDocument();
    expect(complete).toHaveBeenCalledOnce();
    expect(reopen).not.toHaveBeenCalled();
  });

  it('says the place of the step only, when the step is one lesson of the course', () => {
    const one = programStepOf('it', {
      title: 'Lesson 2',
      target: { type: 'page', cuid: 'l2', slug: 'l2', space: { cuid: 'basics', slug: 'basics' } },
    });
    showLesson([FIRST, one, LAST], 2, ['l1']);
    expect(screen.getByText('Step 2 of 3')).toBeInTheDocument();
    expect(screen.queryByText(/lesson 2 of 3/)).toBeNull();
  });

  it('says no word of the end before the server says that the course is done', () => {
    showLesson([FIRST, courseStep(2)], 3, ['l1', 'l2']);
    // As every other kind of step says it, and not that only the course ends
    expect(screen.getByText('This is the last step.')).toBeInTheDocument();
    expect(screen.queryByText('This is the last lesson of the course.')).toBeNull();
    expect(screen.queryByText(/^You did everything/)).toBeNull();
  });

  it('ends the program with the last lesson, when the server says that the course is done', () => {
    const { unmount } = showLesson([FIRST, courseStep(2)], 3, ['l1', 'l2']);
    expect(screen.queryByText('You completed this program.')).toBeNull();
    expect(button('Mark as done')).toBeInTheDocument();
    unmount();
    showLesson([FIRST, courseStep(3, { done: true })], 3, ['l1', 'l2', 'l3']);
    expect(screen.getByText('You completed this program.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'See the other programs' })).toBeInTheDocument();
  });

  it('takes a lesson back', async () => {
    showLesson([FIRST, courseStep(1), LAST], 1, ['l1']);
    expect(screen.getByText('Lesson 1 is done')).toBeInTheDocument();
    await userEvent.click(button('Undo'));
    expect(reopen).toHaveBeenCalledExactlyOnceWith('c1', 'basics', 'l1');
    await waitFor(() => expect(button('Mark as done')).toBeInTheDocument());
  });

  it('says of which course it is', () => {
    showLesson([FIRST, courseStep(0), LAST], 1, []);
    expect(screen.getByText(/^Lesson of/)).toHaveTextContent('Lesson of The basics');
  });

  it('is done at once after a passed quiz', async () => {
    showLesson([FIRST, courseStep(0), LAST], 1, [], { quiz: QUIZ });
    await userEvent.click(button('Pass the quiz'));
    expect(await screen.findByText('Lesson 1 is done')).toBeInTheDocument();
  });

  it('gives no message about the end after an undo, when the person is on another page', async () => {
    let give: () => void = () => undefined;
    reopen.mockImplementationOnce(
      () => new Promise((resolve) => (give = () => resolve({ ok: true, message: '', data: progressOf(['l2', 'l3']) }))),
    );
    const { rerender } = showLesson([FIRST, courseStep(2), { ...LAST, done: true }], 1, ['l1', 'l2', 'l3']);
    await userEvent.click(button('Undo'));
    rerender(appOf(<p>Another page</p>));
    await act(async () => give());
    expect(reopen).toHaveBeenCalledOnce();
    expect(screen.queryByText(COMPLETED)).toBeNull();
  });

  it('has a busy button until the answer', async () => {
    complete.mockImplementationOnce(() => new Promise(() => undefined));
    showLesson([FIRST, courseStep(0), LAST], 1, []);
    await userEvent.click(button('Mark as done'));
    expect(button('Undo')).toHaveAttribute('aria-busy', 'true');
  });
});

const DONE = { ...LAST, done: true };
const LATER = { ...eventAt(24, 25), cuid: 'later', title: 'The second call' };
const NOW = eventAt(-0.5, 1);

describe.each([
  ['an event', NOW, eventPage],
  ['a resource', RESOURCE, resourcePage],
  ['a space', SPACE, spacePage],
])('the end of the program on the page of %s (#1865)', (kind, step, page) => {
  it('shows where the last mark was made, wherever the step is in the path', async () => {
    inApp(page([FIRST, step, DONE]));
    expect(screen.getByText('Only this step is left.')).toBeInTheDocument();
    // One button for the mark, and a quiet way on
    expect(screen.getAllByRole('button', { name: 'Mark as done' })).toHaveLength(1);
    expect(isStrong(button('Mark as done'))).toBe(true);
    expect(nextLink()).toHaveAccessibleName(/^Next: Use a template/);
    expect(isStrong(nextLink())).toBe(false);

    await userEvent.click(button('Mark as done'));
    expect(await screen.findAllByText(COMPLETED)).toHaveLength(1);
    // A screen reader speaks it: the region was there before
    expect(screen.getByText(COMPLETED).closest('[role="status"]')).not.toBeNull();
    expect(screen.getByRole('link', { name: 'See the other programs' })).toBeInTheDocument();
    expect(screen.queryByText('Only this step is left.')).toBeNull();
    expect(nextLink()).toHaveAccessibleName(/^Next: Use a template/);
    expect(isStrong(nextLink())).toBe(false);
    expect(button('Undo')).toHaveFocus();
    expect(router.visit).not.toHaveBeenCalled();
    expect(await violations()).toEqual([]);

    await userEvent.click(button('Undo'));
    expect(await screen.findByText('Only this step is left.')).toBeInTheDocument();
    expect(screen.queryByText(COMPLETED)).toBeNull();
  });

  it('says that nothing is left now, and not that the program is complete, when an event to come is left', async () => {
    inApp(page([FIRST, step, LATER, DONE]));
    expect(screen.getByText('Only this step is left.')).toBeInTheDocument();
    await userEvent.click(button('Mark as done'));
    expect(await screen.findByText(NOTHING_NOW)).toBeInTheDocument();
    expect(screen.queryByText(COMPLETED)).toBeNull();
    // The event is open, so nobody has to give access to it
    expect(screen.queryByText(/You now have:/)).toBeNull();
    expect(screen.queryByText(/not open for you yet/)).toBeNull();
    expect(screen.getByRole('link', { name: 'See the other programs' })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Ask the team' })).toBeNull();
  });

  it('is a message when the person opened a page without the program before the answer', async () => {
    const give = later();
    const { rerender } = inApp(page([FIRST, step, DONE]));
    await userEvent.click(button('Mark as done'));
    rerender(appOf(<p>Another page</p>));
    await give();
    expect(await screen.findByText(COMPLETED)).toBeInTheDocument();
  });

  it('is not there again on a page that the person reads later', () => {
    inApp(page([FIRST, { ...step, done: true }, DONE]));
    expect(screen.queryByText(COMPLETED)).toBeNull();
    expect(nextLink()).toHaveAccessibleName(/^Next: Use a template/);
  });

  it('gives the way to sign in when a mark is refused for it, with this page in its address', async () => {
    const ask = vi.fn().mockResolvedValue(new Response(''));
    vi.stubGlobal('fetch', ask);
    window.history.replaceState(null, '', '/here?program=notes-that-work');
    markStep.mockResolvedValue({ ok: false, status: 401, message: 'Unauthenticated.', errors: {} });
    inApp(page([FIRST, step, LAST]));
    await userEvent.click(button('Mark as done'));
    expect(await screen.findByText('Step 2 is not marked as done: you are signed out.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login');
    expect(ask).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('?program=notes-that-work'), { headers: { Accept: 'text/html' } });
  });

  it.each([
    ['signed out', 'You are signed out.', 'Sign in', '/login'],
    ['left the program', 'You left this program.', 'Open the program', '/programs.show/notes-that-work'],
  ])('says that the person %s in another tab, before any press', async (what, words, link, href) => {
    const ask = vi.fn().mockResolvedValue(new Response(''));
    vi.stubGlobal('fetch', ask);
    window.history.replaceState(null, '', '/here?program=notes-that-work');
    const get = vi
      .spyOn(programs, 'get')
      .mockResolvedValue(
        what === 'signed out'
          ? { ok: false, status: 401, message: 'Unauthenticated.', errors: {} }
          : { ok: true, message: '', data: programOf([FIRST, step, LAST], { can_start: true }) },
      );
    const { rerender } = inApp(page([FIRST, step, LAST]));
    const field = screen.queryByRole('textbox', { name: 'Message' });
    if (field) {
      await userEvent.type(field, 'Hello ev');
    }
    rerender(appOf(page(null)));

    expect(await screen.findByText(words)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: link })).toHaveAttribute('href', href);
    expect(get).toHaveBeenCalledOnce();
    expect(ask).toHaveBeenCalledTimes(what === 'signed out' ? 1 : 0);
    expect(screen.queryByRole('navigation', { name: 'Steps of the program' })).toBeNull();
    // What the person wrote in a chat stays
    expect(screen.queryByRole('textbox', { name: 'Message' })).toBe(field);
    expect(field === null).toBe(kind !== 'a space');
    if (field) {
      expect(field).toHaveValue('Hello ev');
    }
  });
});

it('keeps the one button of the mark busy until the answer, when an event is the only step that is left', async () => {
  const give = later();
  inApp(eventPage([FIRST, NOW, DONE]));
  await userEvent.click(button('Mark as done'));
  const busy = screen.getByRole('button', { name: /Mark as done$/ });
  expect(busy).toHaveAttribute('aria-busy', 'true');
  expect(busy).toHaveFocus();
  expect(screen.queryByText(COMPLETED)).toBeNull();
  await give();
  expect(await screen.findByText(COMPLETED)).toBeInTheDocument();
});

it.each([
  ['an event', eventPage, NOW],
  ['a resource', resourcePage, RESOURCE],
])('has the outline as one column after the page of %s on a wide screen (#1865)', (_kind, page, step) => {
  vi.stubGlobal('matchMedia', () => ({ matches: true, addEventListener: () => undefined, removeEventListener: () => undefined }));
  inApp(page([FIRST, step, LAST]));
  const outline = screen.getByRole('navigation', { name: 'Steps of the program' });
  expect(end().compareDocumentPosition(outline)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
});

describe('an event that starts while its page is open (#1865)', () => {
  afterEach(() => vi.useRealTimers());

  it('is then the only step that is left, and its mark ends the program', async () => {
    const event = eventAt(1, 2);
    const { rerender } = inApp(eventPage([FIRST, event, DONE]));
    expect(screen.queryByText('Only this step is left.')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Mark as done' })).toBeNull();

    vi.useFakeTimers({ toFake: ['Date'], now: Date.now() + 1.5 * HOUR });
    rerender(appOf(eventPage([FIRST, event, DONE])));
    expect(screen.getByText('Only this step is left.')).toBeInTheDocument();
    await userEvent.click(button('Mark as done'));
    expect(await screen.findByText(COMPLETED)).toBeInTheDocument();
  });
});

describe('the folds of the optional steps (#1865)', () => {
  const scroll = vi.fn();
  const open = (fold: Element | null) => {
    (fold as HTMLDetailsElement).open = true;
    fold?.dispatchEvent(new Event('toggle'));
  };
  beforeEach(() => {
    Element.prototype.scrollIntoView = scroll;
  });
  afterEach(() => {
    Element.prototype.scrollIntoView = () => undefined;
  });

  it('come into view in the bar of a space too', async () => {
    showSpace([FIRST, SPACE, { ...LAST, required: false }]);
    await userEvent.click(screen.getByRole('button', { name: /^Step 2 of 2/ }));
    open(screen.getByRole('navigation', { name: 'Steps of the program' }).querySelector('details'));
    expect(scroll).toHaveBeenCalledOnce();
  });

  it('stay where they are when the open lesson is in one', () => {
    showLesson([FIRST, courseStep(0, { required: false }), LAST], 1, []);
    const current = screen.getByText('Lesson 1', { selector: '[aria-current="page"] *, [aria-current="page"]' });
    open(current.closest('details details'));
    expect(scroll).not.toHaveBeenCalled();
  });
});

describe('the end of a stage (#1865)', () => {
  /** The first two steps are the first stage, and the third one is the second */
  const inTwo = (page: React.ReactElement<{ program: Program | null }>) => {
    const { program: made, ...props } = page.props as { program: Program };
    const all = made.stages?.[0]?.steps ?? [];
    const stages = [
      programStageOf('s1', all.slice(0, 2), { title: 'Begin', result: 'your first words here' }),
      programStageOf('s2', all.slice(2), { title: 'Go on', result: 'ten notes' }),
    ];
    return inApp(<page.type {...props} program={{ ...made, counts: { ...made.counts, stages: 2 }, stages }} />);
  };
  /** The steps of the page, in their order, in stages of these sizes */
  const cut = (page: React.ReactElement<{ program: Program | null }>, ...sizes: number[]) => {
    const all = (page.props.program as Program).stages?.[0]?.steps ?? [];
    const stages = sizes.map((size, at) => {
      const from = sizes.slice(0, at).reduce((sum, one) => sum + one, 0);
      return programStageOf(`s${at + 1}`, all.slice(from, from + size), { title: `Part ${at + 1}`, result: `result ${at + 1}` });
    });
    return <page.type {...page.props} program={followedOf(stagedOf(stages))} />;
  };
  const result = 'I have the result: your first words here. Only you see this.';
  const markResult = vi.spyOn(programs, 'markResult');

  it('is in the bar of a space after the mark only', async () => {
    const { unmount } = inTwo(spacePage([FIRST, SPACE, LAST]));
    expect(screen.queryByRole('checkbox', { name: result })).toBeNull();
    unmount();
    inTwo(spacePage([FIRST, { ...SPACE, done: true }, LAST]));
    expect(screen.getByText('The end of stage 1:').closest('p')).toHaveTextContent('The end of stage 1: your first words here');
    markResult.mockResolvedValue({ ok: false, status: 500, message: 'No', errors: {} });
    await userEvent.click(screen.getByRole('checkbox', { name: result }));
    expect(markResult).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 's1');
    expect(await violations()).toEqual([]);
  });

  it('makes the bar say that it has an end, so the chat under it gives its room, and the step that is done keeps one line', async () => {
    const says = () => screen.getByRole('navigation', { name: 'Steps of the program' }).hasAttribute('data-says-an-end');
    const words = () => screen.getAllByText(SPACE.title as string);
    const { unmount } = inTwo(spacePage([FIRST, SPACE, LAST]));
    expect(says()).toBe(false);
    expect(words().map((one) => one.className.includes('line-clamp-1'))).toEqual([false, false]);
    unmount();
    inTwo(spacePage([FIRST, { ...SPACE, done: true }, LAST]));
    expect(says()).toBe(true);
    // The one of a narrow bar goes: the place in the program is above it
    expect(words()).toHaveLength(1);
    expect(words()[0]).toHaveClass('@3xl:line-clamp-1');
    // The list of the steps is open: there is no hurry, and the whole title shows
    await userEvent.click(screen.getByRole('button', { name: /^Step 2 of 3/ }));
    expect(words()[0]).toHaveClass('@3xl:block');
  });

  it('makes the bar say the end of a web address and the one of the program too, without a stage', async () => {
    const says = () => screen.getByRole('navigation', { name: 'Steps of the program' }).hasAttribute('data-says-an-end');
    const { unmount } = showSpace([FIRST, SPACE, LINK, LAST]);
    expect(says()).toBe(false);
    await userEvent.click(nextLink());
    expect(says()).toBe(true);
    unmount();
    showSpace([FIRST, SPACE, { ...LAST, done: true }]);
    expect(says()).toBe(false);
    await userEvent.click(button('Mark as done'));
    expect(await screen.findByText(COMPLETED)).toBeInTheDocument();
    expect(says()).toBe(true);
  });

  it('is under an event, and at the last lesson of a course only', () => {
    const event = inTwo(eventPage([FIRST, eventAt(-2, -1, { has_replay: true }), LAST]));
    expect(screen.getByRole('checkbox', { name: result })).toBeInTheDocument();
    event.unmount();
    const middle = inTwo(lessonPage([FIRST, courseStep(0), LAST], 1, []));
    expect(screen.queryByRole('checkbox', { name: result })).toBeNull();
    middle.unmount();
    inTwo(lessonPage([FIRST, courseStep(2), LAST], 3, ['l1', 'l2']));
    expect(screen.getByRole('checkbox', { name: result })).toBeInTheDocument();
  });

  describe('after a web address opened from here', () => {
    const ends = () => screen.queryAllByRole('region', { name: /^The end of stage/ }).map((one) => one.getAttribute('aria-label'));

    it('is the one of the address, in the bar of a space, and leaves with the keyboard of a chat', async () => {
      inApp(cut(spacePage([FIRST, { ...SPACE, done: true }, LINK, LAST]), 2, 1, 1));
      expect(screen.getByText('The end of stage 1:')).toBeInTheDocument();
      await userEvent.click(nextLink());
      expect(screen.queryByText('The end of stage 1:')).toBeNull();
      // Before the mark of the address: its page is in another tab, and this is its end
      expect(ends()).toEqual(['The end of stage 2']);
      const box = screen.getByRole('region', { name: 'The end of stage 2' });
      expect(box).toHaveTextContent('The end of stage 2: Part 2result 2');
      expect(box).toHaveClass('[@media(max-height:28rem)]:hidden');
      expect(nextLink()).toHaveAccessibleName(/^Done, next: Use a template/);
      expect(nextLink()).toHaveFocus();
      expect(await violations()).toEqual([]);
      markResult.mockResolvedValue({ ok: false, status: 500, message: 'No', errors: {} });
      await userEvent.click(within(box).getByRole('checkbox'));
      expect(markResult).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 's2');
    });

    it('is not there when this page is still to do in the same stage', async () => {
      inApp(cut(spacePage([{ ...FIRST, done: true }, LINK, SPACE]), 1, 2));
      expect(nextLink()).toHaveAccessibleName(/^Go back to: Read this/);
      await userEvent.click(nextLink());
      expect(screen.getByText('Did it? Then go on from here.')).toBeInTheDocument();
      expect(ends()).toEqual([]);
    });

    it('is not there for an address after this page either, while this page is still to do in the same stage', async () => {
      inApp(cut(spacePage([{ ...FIRST, done: true }, SPACE, LINK]), 1, 2));
      await userEvent.click(nextLink());
      expect(ends()).toEqual([]);
    });

    it('is there when this page is in the next stage', async () => {
      inApp(cut(spacePage([{ ...FIRST, done: true }, LINK, SPACE]), 2, 1));
      await userEvent.click(nextLink());
      expect(ends()).toEqual(['The end of stage 1']);
    });

    it('is there when the address is the only step that is left', async () => {
      inApp(cut(spacePage([{ ...FIRST, done: true }, LINK, { ...SPACE, done: true }]), 1, 2));
      await userEvent.click(nextLink());
      expect(ends()).toEqual(['The end of stage 2']);
    });

    it('is the one of the address on the last lesson of a course', async () => {
      const { unmount } = inApp(cut(lessonPage([FIRST, courseStep(3, { done: true }), LINK, LAST], 3, ['l1', 'l2', 'l3']), 2, 1, 1));
      expect(ends()).toEqual(['The end of stage 1']);
      await userEvent.click(nextLink());
      expect(ends()).toEqual(['The end of stage 2']);
      unmount();
      inApp(cut(lessonPage([FIRST, courseStep(3, { done: true }), LINK, LAST], 3, ['l1', 'l2', 'l3']), 3, 1));
      expect(ends()).toEqual([]);
      await userEvent.click(nextLink());
      expect(ends()).toEqual(['The end of stage 1']);
      expect(within(end()).getAllByRole('checkbox')).toHaveLength(1);
    });
  });

  it('is at the last lesson that is left in the program, also with a done step after the course in its stage', () => {
    inApp(cut(lessonPage([courseStep(2), FIRST, { ...LAST, done: true }], 3, ['l1', 'l2']), 2, 1));
    expect(screen.getByRole('region', { name: 'The end of stage 1' })).toHaveTextContent('result 1');
  });

  it('is there before and after the quiz of the last lesson of a course', async () => {
    const page = (done: string[]) =>
      cut(lessonPage([FIRST, courseStep(done.length, { done: done.length === 3 }), LAST], 3, done, { quiz: QUIZ }), 2, 1);
    const { rerender } = inApp(page(['l1', 'l2']));
    const box = () => screen.getByRole('region', { name: 'The end of stage 1' });
    expect(within(end()).getByRole('link', { name: /^You did not do the quiz\. Next: Use a template/ })).toBeInTheDocument();
    expect(box()).toHaveTextContent('result 1');
    await userEvent.click(button('Pass the quiz'));
    rerender(appOf(page(['l1', 'l2', 'l3'])));
    expect(box()).toHaveTextContent('result 1');
    expect(box()).not.toHaveClass('[@media(max-height:28rem)]:hidden');
    expect(nextLink()).toHaveAccessibleName(/^Next: Use a template/);
    // The line in the result of the quiz is about the end of the program
    expect(screen.getByTestId('after-result')).toBeEmptyDOMElement();
  });

  it('is on a resource as on a page', () => {
    inTwo(resourcePage([FIRST, RESOURCE, LAST]));
    expect(screen.getByRole('region', { name: 'The end of stage 1' })).toHaveTextContent('your first words here');
  });

  it('is in the bar of a space whose mark ends the program, also with done steps of the stage after it', async () => {
    const stages = (done: boolean) => [
      programStageOf('s1', [{ ...SPACE, done }, FIRST], { title: 'Begin', result: 'your first words here' }),
      programStageOf('s2', [{ ...LAST, done: true }], { title: 'Go on', result: 'ten notes' }),
    ];
    markStep.mockResolvedValueOnce({
      ok: true,
      message: 'Done',
      data: followedOf(stagedOf(stages(true)), { completed_at: new Date(), next_step: null }),
    });
    const page = spacePage([SPACE, FIRST]) as React.ReactElement<{ program: Program | null }>;
    inApp(<page.type {...page.props} program={followedOf(stagedOf(stages(false)))} />);
    await userEvent.click(screen.getByRole('button', { name: /^Mark as done/ }));
    expect(await screen.findByText('The end of stage 1:')).toBeInTheDocument();
  });
});

it.each([
  ['writes the programs', { canManageSpaces: true, canManagePages: true }, 'private', true],
  ['writes the lessons only', { canManageSpaces: false, canManagePages: true }, 'private', false],
  ['is in their personal community, which has no programs', { canManageSpaces: true, canManagePages: true }, 'personal', false],
])('offers a program from the course to a person who %s: %#', (_who, permissions, visibility, isThere) => {
  const page = spacePage(null, COURSE, []) as React.ReactElement<object>;
  inApp(<page.type {...page.props} permissions={permissions} community={{ ...community, visibility }} />);
  expect(screen.queryAllByRole('button', { name: 'Make a program from this course' })).toHaveLength(isThere ? 1 : 0);
});
