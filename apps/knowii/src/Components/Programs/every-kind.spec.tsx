import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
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
import { AppDataProvider, isolate, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import EventPage from '@/Pages/Events/Show';
import ResourcePage from '@/Pages/Resources/Show';
import LessonPage from '@/Pages/SpacePages/Show';
import SpacePage from '@/Pages/Spaces/Show';
import { eventFixture } from '@/test-utils/events';
import { followedOf, programOf, programStepOf } from '@/test-utils/programs';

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
  usePage: () => ({ props: { auth: { user: { cuid: 'u1' } }, jetstream: { flash: {} } }, url: '/' }),
}));
vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children, breadcrumbItems }: { children: React.ReactNode; breadcrumbItems: { label: string }[] }) => (
    <main data-crumbs={breadcrumbItems.map((item) => item.label).join(' > ')}>{children}</main>
  ),
}));
vi.mock('@/Components/Spaces/CommunityShell', () => ({ CommunityShell: ({ children }: { children: React.ReactNode }) => <>{children}</> }));
vi.mock('@/Components/Spaces/SpaceHeader', () => ({ SpaceHeader: ({ space }: { space: Space }) => <h1>{space.name}</h1> }));
vi.mock('@/Components/Comments/CommentSection', () => ({ CommentSection: () => <p>The comments</p> }));
vi.mock('@/Components/Chat/ChatSpace', () => ({ ChatSpace: () => <p>The chat</p> }));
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

const inApp = (page: React.ReactNode) =>
  render(
    <AppDataProvider>
      {page}
      <Toaster />
    </AppDataProvider>,
  );
const noComments = { comments: [], commentsPagination: { totalCount: 0 } as Pagination };
const program = (all: ProgramStep[]) => {
  steps = all;
  return follow(all);
};
const LINE = { title: 'Notes that work', slug: 'notes-that-work', step: 2 };

const showEvent = (all: ProgramStep[] | null) =>
  inApp(
    <EventPage
      community={community}
      space={LIVE}
      spaceGroups={spaceGroups}
      event={eventFixture('call', 'The first call')}
      {...noComments}
      permissions={
        { canComment: false, canModerate: false, canUpdate: false, canDelete: false } as React.ComponentProps<
          typeof EventPage
        >['permissions']
      }
      deleteReaderName={null}
      program={all && program(all)}
      inProgram={all ? null : LINE}
    />,
  );
const showResource = (all: ProgramStep[] | null) =>
  inApp(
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
    />,
  );
const showSpace = (all: ProgramStep[] | null, space = HELLO) =>
  inApp(
    <SpacePage
      community={community}
      space={space}
      spaceGroups={spaceGroups}
      permissions={{ canManageSpaces: false } as React.ComponentProps<typeof SpacePage>['permissions']}
      posts={null}
      resources={null}
      events={null}
      eventsScope={null}
      pages={null}
      progress={null}
      chat={space === HELLO ? { messages: [], has_more: false, first_unread_cuid: null } : null}
      program={all && program(all)}
      inProgram={all ? null : LINE}
    />,
  );
const LESSONS = [1, 2, 3].map((at) => ({ cuid: `l${at}`, slug: `l${at}`, title: `Lesson ${at}`, kind: 'page' })) as unknown as Page[];
const progressOf = (done: string[]): CourseProgress =>
  ({ completed_lessons: done, completed: done.length, total: LESSONS.length }) as unknown as CourseProgress;
const showLesson = (all: ProgramStep[], at: number, done: string[]) =>
  inApp(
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
      pages={[{ cuid: 's', slug: 's', title: 'Part one', kind: 'section' } as unknown as Page, ...LESSONS]}
      program={program(all)}
      inProgram={null}
      permissions={{ canManagePages: false }}
    />,
  );

const end = () => screen.getByRole('region', { name: 'Go on' });
const nextLink = () => screen.getByRole('link', { name: /^(Done, n|N)ext:|^(Done, g|G)o back to:/ });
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
      'It is over and has no replay yet. Were you there? Then mark it. If not, your program does not wait for it.',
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
    markStep.mockResolvedValue({ ok: false, status: 500, message: 'This did not work', errors: {} });
    showSpace([FIRST, SPACE, LAST]);
    await userEvent.click(button('Mark as done'));
    expect(await screen.findByText('This did not work')).toBeInTheDocument();
    expect(button('Mark as done')).toBeInTheDocument();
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

  it('stays when the mark is refused', async () => {
    complete.mockResolvedValue({ ok: false, status: 500, message: 'This did not work', errors: {} });
    showLesson([FIRST, courseStep(0), LAST], 1, []);
    await userEvent.click(nextLink());
    expect(await screen.findByText('This did not work')).toBeInTheDocument();
    expect(router.visit).not.toHaveBeenCalled();
    expect(button('Mark as done')).toBeInTheDocument();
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
});
