import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import type { Community, LessonQuiz, Page, Space } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import SpacePage from './Show';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router: { reload: vi.fn(), visit: vi.fn() },
  usePage: () => ({
    props: { auth: { user: null }, jetstream: { flash: {} }, newsletter: { enabled: false, turnstileSiteKey: null } },
    url: '/',
  }),
}));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <div>{children}</div> }));
vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({ children }: { children: React.ReactNode }) => <div>{children}</div>,
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (_name: string, params?: Record<string, string>) => `/page/${params?.['pageSlug'] ?? params?.['spaceSlug'] ?? ''}`,
    writable: true,
  });
});

const now = new Date();
const props = {
  community: { cuid: 'c1', slug: 'tests', name: 'Tests', visibility: 'private' } as Community,
  space: { cuid: 's1', slug: 'start-here', name: 'Start here', type: 'pages', emoji: '📄' } as Space,
  spaceGroups: [],
  page: {
    cuid: 'p2',
    title: 'House rules',
    slug: 'rules',
    position: 1,
    body_html: '<p>Be kind.</p>',
    created_at: now,
    updated_at: now,
  } as Page,
  previous: { title: 'Welcome', slug: 'welcome' },
  next: { title: 'Introduce yourself', slug: 'intro' },
  position: { current: 2, total: 3 },
  section: null,
  progress: null,
  quiz: null,
  pages: null,
};

describe('SpacePage', () => {
  it('shows the text and links the previous and the next page (#1179)', () => {
    render(
      <AppDataProvider>
        <SpacePage {...props} permissions={{ canManagePages: false }} />
      </AppDataProvider>,
    );

    expect(screen.getByRole('heading', { level: 1, name: 'House rules' })).toBeInTheDocument();
    expect(screen.getByText('Page 2 of 3')).toBeInTheDocument();
    expect(screen.getByText('Be kind.')).toBeInTheDocument();
    const nav = screen.getByRole('navigation', { name: 'Pages of the space' });
    expect(nav.querySelector('a[rel="prev"]')).toHaveAttribute('href', '/page/welcome');
    expect(nav.querySelector('a[rel="next"]')).toHaveAttribute('href', '/page/intro');
    expect(screen.queryByRole('button', { name: 'Edit' })).toBeNull();
  });

  // jsdom has no layout: the class is what a test can see
  it('breaks a long name of an author', () => {
    render(
      <AppDataProvider>
        <SpacePage {...props} permissions={{ canManagePages: false }} />
      </AppDataProvider>,
    );

    expect(screen.getByText(/^Updated/)).toHaveClass('wrap-anywhere');
  });

  it('gives the managers Edit and Delete', () => {
    render(
      <AppDataProvider>
        <SpacePage {...props} previous={null} next={null} permissions={{ canManagePages: true }} />
      </AppDataProvider>,
    );

    expect(screen.getByRole('button', { name: 'Edit' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Delete' })).toBeInTheDocument();
  });

  it('names the page in the question before the delete, and shows a refusal in the dialog (#1577)', async () => {
    const remove = vi
      .spyOn(knowiiApiClient.communities.pages, 'delete')
      .mockResolvedValue({ ok: false, status: 403, message: 'Not allowed', errors: {} });
    render(
      <AppDataProvider>
        <SpacePage {...props} permissions={{ canManagePages: true }} />
      </AppDataProvider>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Delete' }));
    const dialog = await screen.findByRole('dialog', { name: 'Delete "House rules"?' });
    expect(dialog).toHaveAccessibleDescription('The page is deleted. This cannot be undone.');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenCalledOnce();
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Not allowed');
    remove.mockRestore();
  });

  it('stays busy after the delete, until the space is there (#1577)', async () => {
    vi.mocked(router.visit).mockClear();
    const remove = vi.spyOn(knowiiApiClient.communities.pages, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    render(
      <AppDataProvider>
        <SpacePage {...props} permissions={{ canManagePages: true }} />
      </AppDataProvider>,
    );
    await userEvent.click(screen.getByRole('button', { name: 'Delete' }));
    const button = within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete' });
    await userEvent.click(button);

    await waitFor(() => expect(router.visit).toHaveBeenCalledOnce());
    expect(button).toHaveAttribute('aria-busy', 'true');
    await userEvent.click(button);
    expect(remove).toHaveBeenCalledOnce();
    const onFinish = vi.mocked(router.visit).mock.calls[0]?.[1]?.onFinish as (() => void) | undefined;
    act(() => onFinish?.());
    expect(button).not.toHaveAttribute('aria-busy', 'true');
    remove.mockRestore();
  });

  it('says what goes with a lesson (#1577)', async () => {
    render(
      <AppDataProvider>
        <SpacePage {...lesson} permissions={{ canManagePages: true }} />
      </AppDataProvider>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Delete' }));
    expect(await screen.findByRole('dialog', { name: 'Delete "House rules"?' })).toHaveAccessibleDescription(
      'The lesson, its materials, its quiz and the progress of the members in it are deleted. This cannot be undone.',
    );
  });

  const lesson = {
    ...props,
    space: { ...props.space, type: 'course' } as Space,
    section: null,
    permissions: { canManagePages: false },
  };
  const course = (completed: string[], next: string | null) => ({
    total: 3,
    completed: completed.length,
    completed_lessons: completed,
    next_lesson: next,
  });

  it('lets a member mark a lesson as done and not done (#1304)', async () => {
    const complete = vi
      .spyOn(knowiiApiClient.communities.pages, 'complete')
      .mockResolvedValue({ ok: true, message: '', data: course(['p2'], 'p3') });
    const reopen = vi
      .spyOn(knowiiApiClient.communities.pages, 'reopen')
      .mockResolvedValue({ ok: true, message: '', data: course([], 'p1') });
    render(
      <AppDataProvider>
        <SpacePage {...lesson} progress={{ done: false, course: course([], 'p1') }} />
      </AppDataProvider>,
    );

    expect(screen.getByText('Lesson 2 of 3 · 0 of 3 done')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Mark as done' }));

    expect(complete).toHaveBeenCalledWith('c1', 's1', 'p2');
    expect(await screen.findByRole('status')).toHaveTextContent('Lesson done');
    expect(screen.getByText('Lesson 2 of 3 · 1 of 3 done')).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Mark as not done' }));
    expect(reopen).toHaveBeenCalledWith('c1', 's1', 'p2');
    expect(await screen.findByRole('button', { name: 'Mark as done' })).toBeInTheDocument();
  });

  it('marks the lesson as done when the member goes to the next one (#1304)', async () => {
    const complete = vi
      .spyOn(knowiiApiClient.communities.pages, 'complete')
      .mockResolvedValue({ ok: true, message: '', data: course(['p2'], 'p3') });
    render(
      <AppDataProvider>
        <SpacePage {...lesson} progress={{ done: false, course: course([], 'p1') }} />
      </AppDataProvider>,
    );

    await userEvent.click(screen.getByRole('link', { name: /Next/ }));

    expect(complete).toHaveBeenCalledTimes(1);
    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/page/intro'));
  });

  it('shows no progress controls to a reader who is not a member (#1304)', () => {
    render(
      <AppDataProvider>
        <SpacePage {...lesson} progress={null} />
      </AppDataProvider>,
    );

    expect(screen.queryByRole('button', { name: 'Mark as done' })).toBeNull();
    expect(screen.getByText('Lesson 2 of 3')).toBeInTheDocument();
  });

  const lessonQuiz: LessonQuiz = {
    quiz: {
      cuid: 'quiz1',
      pass_mark: 70,
      created_at: now,
      updated_at: now,
      questions: [
        {
          cuid: 'q1',
          position: 0,
          kind: 'single',
          prompt_html: '<p>What is 2 + 2?</p>',
          choices: [
            { cuid: 'q1a', position: 0, label: 'Three' },
            { cuid: 'q1b', position: 1, label: 'Four' },
          ],
        },
      ],
    },
    result: null,
  };

  it('marks the lesson as done when the member passes its quiz (#1335)', async () => {
    const attempt = vi.spyOn(knowiiApiClient.communities.quizzes, 'attempt').mockResolvedValue({
      ok: true,
      message: '',
      data: {
        ...lessonQuiz,
        result: {
          attempts: 1,
          best_score: 100,
          last_score: 100,
          passed: true,
          passed_at: now,
          review: [{ question: 'q1', selected: ['q1b'], correct: true, correct_choices: ['q1b'], explanation_html: null }],
        },
        progress: course(['p2'], 'p3'),
      },
    });
    render(
      <AppDataProvider>
        <SpacePage {...lesson} quiz={lessonQuiz} progress={{ done: false, course: course([], 'p1') }} />
      </AppDataProvider>,
    );

    expect(screen.queryByRole('button', { name: 'Edit the quiz' })).toBeNull();
    await userEvent.click(screen.getByRole('radio', { name: 'Four' }));
    await userEvent.click(screen.getByRole('button', { name: 'Check my answers' }));

    expect(attempt).toHaveBeenCalledWith('c1', 's1', 'p2', [{ question: 'q1', choices: ['q1b'] }]);
    expect(await screen.findByText('You passed with 100%.')).toBeInTheDocument();
    expect(screen.getByText('Lesson 2 of 3 · 1 of 3 done')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Mark as not done' })).toBeInTheDocument();
  });

  it('gives the managers of a course "Add a quiz", or "Edit the quiz" when the lesson has one (#1335)', () => {
    const { unmount } = render(
      <AppDataProvider>
        <SpacePage {...lesson} quiz={null} progress={null} permissions={{ canManagePages: true }} />
      </AppDataProvider>,
    );
    expect(screen.getByRole('button', { name: 'Add a quiz' })).toBeInTheDocument();
    unmount();

    render(
      <AppDataProvider>
        <SpacePage {...lesson} quiz={lessonQuiz} progress={null} permissions={{ canManagePages: true }} />
      </AppDataProvider>,
    );
    expect(screen.queryByRole('button', { name: 'Add a quiz' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Edit the quiz' })).toBeInTheDocument();
  });

  describe('the outline of the course (#1592)', () => {
    afterEach(() => vi.unstubAllGlobals());

    const outlineRow = (cuid: string, title: string, kind: 'page' | 'section' = 'page') =>
      ({ cuid, kind, title, slug: cuid, position: 0, video: null, has_quiz: false, created_at: now, updated_at: now }) as Page;
    const pages = [
      outlineRow('s-a', 'Basics', 'section'),
      outlineRow('p1', 'Welcome'),
      outlineRow('p2', 'House rules'),
      outlineRow('p3', 'Intro'),
    ];
    const show = (extra: Partial<React.ComponentProps<typeof SpacePage>> = {}) =>
      render(
        <AppDataProvider>
          <SpacePage {...lesson} pages={pages} {...extra} />
        </AppDataProvider>,
      );
    const wideScreen = () =>
      vi.stubGlobal('matchMedia', (query: string) => ({
        matches: query === '(min-width: 1920px)',
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
      }));

    it('is a closed disclosure before the lesson on a small screen, and marks the current lesson', async () => {
      show({ progress: { done: false, course: course(['p1'], 'p2') } });

      const outline = screen.getByRole('navigation', { name: 'Course outline' });
      expect(outline.querySelector('details')).not.toHaveAttribute('open');
      expect(outline.compareDocumentPosition(screen.getByRole('article'))).toBe(Node.DOCUMENT_POSITION_FOLLOWING);

      await userEvent.click(within(outline).getByText('Lessons (1 of 3 done)'));
      expect(outline.querySelector('details')).toHaveAttribute('open');
      expect(within(outline).getByText('Basics')).toBeVisible();
      expect(within(outline).getByRole('link', { name: /^Welcome\s*\(done\)$/ })).toHaveAttribute('href', '/page/p1');
      expect(outline.querySelectorAll('[aria-current]')).toHaveLength(1);
      expect(within(outline).getByRole('link', { name: /^House rules/ })).toHaveAttribute('aria-current', 'page');
      // The lesson keeps one outline of headings: the sections are not headings here
      expect(within(outline).queryAllByRole('heading')).toHaveLength(0);
    });

    it('is a column after the lesson on a wide screen, scrolled to the current lesson', () => {
      wideScreen();
      vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
        const top = this.getAttribute('aria-current') === 'page' ? 900 : 100;
        return { top, height: this.getAttribute('aria-current') === 'page' ? 20 : 400 } as DOMRect;
      });
      show({ progress: { done: false, course: course([], 'p1') } });
      vi.mocked(HTMLElement.prototype.getBoundingClientRect).mockRestore();

      const outline = screen.getByRole('navigation', { name: 'Course outline' });
      expect(outline.querySelector('details')).toBeNull();
      expect(outline.compareDocumentPosition(screen.getByRole('article'))).toBe(Node.DOCUMENT_POSITION_PRECEDING);
      expect(within(outline).getByText('Lessons (0 of 3 done)')).toBeVisible();
      // 800 px under the top of the list, less half of the free height
      expect(within(outline).getByRole('list').parentElement?.scrollTop).toBe(610);
    });

    it('follows "Mark as done" without a reload', async () => {
      vi.mocked(router.reload).mockClear();
      vi.spyOn(knowiiApiClient.communities.pages, 'complete').mockResolvedValue({ ok: true, message: '', data: course(['p2'], 'p1') });
      show({ progress: { done: false, course: course([], 'p1') } });

      await userEvent.click(screen.getByRole('button', { name: 'Mark as done' }));

      const outline = screen.getByRole('navigation', { name: 'Course outline' });
      expect(await within(outline).findByText('Lessons (1 of 3 done)')).toBeInTheDocument();
      await userEvent.click(within(outline).getByText('Lessons (1 of 3 done)'));
      expect(within(outline).getByRole('link', { name: /^House rules\s*\(done\)$/ })).toBeInTheDocument();
      expect(router.reload).not.toHaveBeenCalled();
    });

    it('shows no "done" to a reader without a progress, and no editing controls to a manager', async () => {
      show({ progress: null, permissions: { canManagePages: true } });

      const outline = screen.getByRole('navigation', { name: 'Course outline' });
      await userEvent.click(within(outline).getByText('Lessons (3)'));
      expect(outline).not.toHaveTextContent(/done/);
      expect(within(outline).queryAllByRole('button')).toHaveLength(0);
    });

    it('is not on a page of a page space', () => {
      render(
        <AppDataProvider>
          <SpacePage {...props} permissions={{ canManagePages: false }} />
        </AppDataProvider>,
      );
      expect(screen.queryByRole('navigation', { name: 'Course outline' })).toBeNull();
    });
  });
});
