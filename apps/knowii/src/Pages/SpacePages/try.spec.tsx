import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import type { ApiResult, Community, Page, Program, ProgramStep, Space } from '@knowii/common';
import { AppDataProvider, freePreviewSchema, knowiiApiClient } from '@knowii/common';
import { startAtTitle } from '@/Components/Programs/use-program-beside';
import { Toaster } from '@/Components/ui';
import { closedStepOf, followedOf, programOf, programStepOf, triedOf } from '@/test-utils/programs';
import FreePreviewPage from './Preview';
import SpacePage from './Show';

/*
 * A free lesson with the program beside it, for a person who tries the program (#1881, design free-preview.md, 9.4 to 9.8)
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
      pages={null}
      program={program}
      inProgram={null}
      permissions={{ canManagePages: false, canManageFreePreview: false }}
    />,
  );

const good = (data: Program): ApiResult<Program> => ({ ok: true, message: 'Done', data });
const refused = (status: number) => ({ ok: false as const, status, message: 'The text of the server', errors: {} });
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
    ['the page of its space', pageOf],
    ['the same page', previewOf],
  ])('says that the person can start when the access comes, on %s', async (_, after) => {
    const get = vi.spyOn(programs, 'get').mockResolvedValue(good({ ...programOf([A, B]), can_start: true, way_in: null }));
    const { rerender } = render(previewOf(triedOf(programOf([A, B]))));
    rerender(after(null));

    await waitFor(() => expect(document.body).toHaveTextContent('You can start Notes that work now.'));
    expect(screen.getByRole('link', { name: 'Open the program' })).toHaveAttribute('href', '/programs.show/notes-that-work');
    expect(screen.queryByText('You left this program.')).toBeNull();
    expect(get).toHaveBeenCalledOnce();
  });

  it('says that the page is not a step any more when the managers took it out', async () => {
    vi.spyOn(programs, 'get').mockResolvedValue(good(triedOf(programOf([B]))));
    const { rerender } = render(previewOf(triedOf(programOf([A, B]))));
    rerender(previewOf(null));

    expect(await screen.findByText('This page is not a step of the program any more.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Open the program' })).toBeInTheDocument();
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
  });

  it('starts at its title after a press that leads to it, one time', () => {
    startAtTitle(HERE);
    const { unmount } = render(previewOf(triedOf(programOf([A, B]))));
    expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
    unmount();

    render(previewOf(triedOf(programOf([A, B]))));
    expect(document.body).toHaveFocus();
  });

  it('does not take the focus on another page', () => {
    startAtTitle('/pages.show/course/page-b?program=notes-that-work');
    render(previewOf(triedOf(programOf([A, B]))));
    expect(document.body).toHaveFocus();
  });
});
