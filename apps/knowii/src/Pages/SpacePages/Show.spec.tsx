import { readFileSync } from 'node:fs';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import type { Community, LessonQuiz, Page, Space } from '@knowii/common';
import { AppDataProvider, isolate, knowiiApiClient } from '@knowii/common';
import { OUTLINE_COLUMN_QUERY } from '@/Components/SpacePages/CourseOutline';
import type { Readers } from '@/Components/Spaces/readers';
import { handleRefusedReload, reloadWorked } from '@/Components/Spaces/refused-reload';
import { Toaster } from '@/Components/ui';
import { emitSocketEvent } from '@/test-utils/fake-echo';
import { badgeWith } from '@/test-utils/badges';
import SpacePage from './Show';

// The reader of the page: nobody is signed in, unless a test says so
const reader = vi.hoisted(() => ({ user: null as { cuid: string } | null }));
// What the server answers to a save of the editor: the open page, unless a test says so
const answerOfSave = vi.hoisted(() => ({ page: null as Page | null }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router: { reload: vi.fn(), visit: vi.fn(), clearHistory: vi.fn() },
  usePage: () => ({
    props: { auth: { user: reader.user }, jetstream: { flash: {} }, newsletter: { enabled: false, turnstileSiteKey: null } },
    url: '/',
  }),
}));
// The editors have their own tests: here, what the page does after a save
vi.mock('@/Components/SpacePages/PageEditor', async () => {
  const { readersSentence } = await import('@/Components/Spaces/readers-words');
  return {
    PageEditor: (props: { open: boolean; page: Page; readers: Readers | null; onSaved: (page: Page) => void; onClose: () => void }) =>
      props.open ? (
        <>
          <p>The form has: {props.page.title}</p>
          <p data-testid="readers-of-the-page">{props.readers && readersSentence(props.readers)}</p>
          <button onClick={() => props.onSaved(answerOfSave.page ?? props.page)}>Save the lesson</button>
          <button onClick={props.onClose}>Close the editor</button>
        </>
      ) : null,
  };
});
vi.mock('@/Components/SpacePages/QuizEditor', () => ({
  QuizEditor: ({ open, onChanged }: { open: boolean; onChanged: () => void }) =>
    open ? <button onClick={onChanged}>Save the quiz</button> : null,
}));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <div>{children}</div> }));
vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({ children, treeProps }: { children: React.ReactNode; treeProps?: string[] }) => (
    <div data-testid="shell" data-tree-props={treeProps?.join(' ')}>
      {children}
    </div>
  ),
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
  comments: null,
  program: null,
  inProgram: null,
};

// "Delete" is in the menu "More" (#1881)
const askToDelete = async () => {
  await userEvent.click(screen.getByRole('button', { name: `More for: ${isolate('House rules')}` }));
  await userEvent.click(await screen.findByRole('menuitem', { name: 'Delete' }));
};

describe('SpacePage', () => {
  it.each([
    ['the live message first', '/page/start-here', 'This page was deleted'],
    ['the refusal first', '/page/', 'This page is not here any more.'],
  ])('leaves a deleted page once, with one message: %s', async (_order, href, words) => {
    vi.mocked(router.visit).mockClear();
    reader.user = { cuid: 'me' };
    const before = window.location.pathname;
    window.history.replaceState(null, '', '/community/tests/space/start-here/page/rules');
    try {
      reloadWorked();
      render(
        <AppDataProvider>
          <SpacePage
            {...props}
            permissions={{ canManagePages: false, canManageFreePreview: false, canComment: false, canModerateComments: false }}
          />
          <Toaster />
        </AppDataProvider>,
      );
      const signal = (name: string) => act(() => emitSocketEvent('community.c1.space.s1', name, { space_cuid: 's1', page_cuid: 'p2' }));
      // The page changed, and it is gone when its reload arrives: the server refuses. The shell reads the page again too
      signal('space.page.updated');
      const [ownReload] = vi.mocked(router.reload).mock.lastCall ?? [];
      const shellSays = vi.fn();
      const isRefused = () =>
        act(() => {
          expect(ownReload?.onHttpException?.({ status: 404, data: null } as never)).toBe(false);
          handleRefusedReload(
            { status: 404, data: null },
            { homeHref: '/communities.show', path: window.location.pathname, showToast: shellSays },
          );
        });

      if (words === 'This page was deleted') {
        signal('space.page.deleted');
        isRefused();
      } else {
        isRefused();
        signal('space.page.deleted');
      }

      expect(router.visit).toHaveBeenCalledExactlyOnceWith(href, expect.objectContaining({ replace: true }));
      expect(await screen.findAllByText(words)).toHaveLength(1);
      expect(screen.getAllByRole('button', { name: 'Dismiss notification' })).toHaveLength(1);
      expect(shellSays).not.toHaveBeenCalled();
    } finally {
      reader.user = null;
      window.history.replaceState(null, '', before);
    }
  });

  it('shows the text and links the previous and the next page (#1179)', () => {
    render(
      <AppDataProvider>
        <SpacePage
          {...props}
          permissions={{ canManagePages: false, canManageFreePreview: false, canComment: false, canModerateComments: false }}
        />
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

  it('follows the comments, and the mark "Free preview" for the people who manage the pages, also under the open editor, whose words stay (#1581)', async () => {
    vi.mocked(router.reload).mockClear();
    reader.user = { cuid: 'me' };
    const pageOf = (canManagePages: boolean, title = props.page.title) => (
      <AppDataProvider>
        <SpacePage
          {...props}
          page={{ ...props.page, title }}
          permissions={{ canManagePages, canManageFreePreview: false, canComment: false, canModerateComments: false }}
        />
      </AppDataProvider>
    );
    const { rerender } = render(pageOf(false));
    const treeProps = () => screen.getByTestId('shell').dataset['treeProps'];
    expect(treeProps()).toBe('comments permissions');
    rerender(pageOf(true));
    expect(treeProps()).toBe('page pages comments permissions');

    await userEvent.click(screen.getByRole('button', { name: 'Edit' }));
    expect(treeProps()).toBe('page pages comments permissions');
    act(() => emitSocketEvent('community.c1.space.s1', 'space.page.updated', { space_cuid: 's1', page_cuid: 'p2' }));
    expect(router.reload).toHaveBeenCalledOnce();
    // Another manager gave the page a new title
    rerender(pageOf(true, 'New rules'));
    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('New rules');
    expect(screen.getByText(/^The form has/)).toHaveTextContent(`The form has: ${props.page.title}`);
    // The next press on "Edit" takes the page as it is then
    await userEvent.click(screen.getByRole('button', { name: 'Close the editor' }));
    await userEvent.click(screen.getByRole('button', { name: 'Edit' }));
    expect(screen.getByText(/^The form has/)).toHaveTextContent('The form has: New rules');
    reader.user = null;
  });

  it('keeps the open editor with its words when the right to manage the pages goes, until the person closes it (#1581)', async () => {
    const pageOf = (canManagePages: boolean) => (
      <AppDataProvider>
        <SpacePage
          {...props}
          community={{ ...props.community, join_policy: 'invitation' } as Community}
          space={{ ...props.space, visibility: 'groups' } as Space}
          // The server gives the mark to the people who manage the pages only
          page={canManagePages ? { ...props.page, free_preview: true } : props.page}
          permissions={{ canManagePages, canManageFreePreview: false, canComment: false, canModerateComments: false }}
        />
      </AppDataProvider>
    );
    const { rerender } = render(pageOf(true));
    await userEvent.click(screen.getByRole('button', { name: 'Edit' }));
    expect(screen.getByTestId('readers-of-the-page')).toHaveTextContent('Every member of Tests can read this page.');

    rerender(pageOf(false));
    expect(screen.queryByRole('button', { name: 'Edit' })).toBeNull();
    expect(screen.getByText(/^The form has/)).toHaveTextContent(`The form has: ${props.page.title}`);
    // Whether the page is free is not known any more: no sentence is better than a wrong one
    expect(screen.getByTestId('readers-of-the-page')).toBeEmptyDOMElement();

    await userEvent.click(screen.getByRole('button', { name: 'Close the editor' }));
    expect(screen.queryByText(/^The form has/)).toBeNull();
  });

  it('follows the quiz of a lesson, but not under its open editor', async () => {
    render(
      <AppDataProvider>
        <SpacePage
          {...props}
          space={{ ...props.space, type: 'course' } as Space}
          permissions={{ canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false }}
        />
      </AppDataProvider>,
    );
    expect(screen.getByTestId('shell').dataset['treeProps']).toBe('page pages comments permissions quiz');
    await userEvent.click(screen.getByRole('button', { name: /quiz/i }));

    expect(screen.getByTestId('shell').dataset['treeProps']).toBe('');
  });

  // jsdom has no layout: the class is what a test can see
  it('breaks a long word of the title', () => {
    render(
      <AppDataProvider>
        <SpacePage
          {...props}
          permissions={{ canManagePages: false, canManageFreePreview: false, canComment: false, canModerateComments: false }}
        />
      </AppDataProvider>,
    );

    expect(screen.getByRole('heading', { level: 1 })).toHaveClass('wrap-anywhere');
  });

  // jsdom has no layout: the class is what a test can see
  it('breaks a long name of an author', () => {
    render(
      <AppDataProvider>
        <SpacePage
          {...props}
          permissions={{ canManagePages: false, canManageFreePreview: false, canComment: false, canModerateComments: false }}
        />
      </AppDataProvider>,
    );

    expect(screen.getByText(/^Updated/)).toHaveClass('wrap-anywhere');
  });

  it('gives the managers Edit, and Delete in the menu', async () => {
    render(
      <AppDataProvider>
        <SpacePage
          {...props}
          previous={null}
          next={null}
          permissions={{ canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false }}
        />
      </AppDataProvider>,
    );

    expect(screen.getByRole('button', { name: 'Edit' })).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: `More for: ${isolate('House rules')}` }));
    expect(await screen.findByRole('menuitem', { name: 'Delete' })).toBeInTheDocument();
  });

  it('names the page in the question before the delete, and shows a refusal in the dialog (#1577)', async () => {
    const remove = vi
      .spyOn(knowiiApiClient.communities.pages, 'delete')
      .mockResolvedValue({ ok: false, status: 403, message: 'Not allowed', errors: {} });
    render(
      <AppDataProvider>
        <SpacePage
          {...props}
          permissions={{ canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false }}
        />
      </AppDataProvider>,
    );

    await askToDelete();
    const dialog = await screen.findByRole('dialog', { name: 'Delete "House rules"?' });
    expect(dialog).toHaveAccessibleDescription('The page and its comments are deleted. This cannot be undone.');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenCalledOnce();
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Not allowed');
    remove.mockRestore();

    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.getByRole('button', { name: `More for: ${isolate('House rules')}` })).toHaveFocus());
  });

  it('shows the managers that the page is a free preview, and loads it again after a change (#1881)', async () => {
    const write = vi
      .spyOn(knowiiApiClient.communities.pages, 'setFreePreview')
      .mockResolvedValue({ ok: true, message: '', data: props.page });
    const space = { ...props.space, visibility: 'groups' } as Space;
    render(
      <AppDataProvider>
        <SpacePage
          {...props}
          space={space}
          page={{ ...props.page, free_preview: true }}
          permissions={{ canManagePages: true, canManageFreePreview: true, canComment: false, canModerateComments: false }}
        />
      </AppDataProvider>,
    );
    expect(badgeWith('Free preview').closest('p')).toHaveTextContent(/^Free previewPage 2 of 3$/);

    await userEvent.click(screen.getByRole('button', { name: `More for: ${isolate('House rules')}` }));
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Take the free preview away' }));

    expect(write).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'p2', false);
    await waitFor(() => expect(router.reload).toHaveBeenCalledWith({ only: ['page', 'pages', 'comments', 'permissions'] }));
    write.mockRestore();
  });

  it('says who reads the text in its editor, also of a free page, and at a comment after a quiz with a grade (#1581)', async () => {
    const page = (space: Partial<Space>, free: boolean, passMark: number | null) => (
      <AppDataProvider>
        <SpacePage
          {...props}
          community={{ ...props.community, join_policy: 'invitation' }}
          space={{ ...props.space, ...space } as Space}
          page={{ ...props.page, free_preview: free }}
          quiz={
            passMark === null ? null : ({ quiz: { cuid: 'z1', pass_mark: passMark, questions: [] }, result: null } as unknown as LessonQuiz)
          }
          comments={{ state: 'open', off_by: null, count: 0, items: [], pagination: null }}
          permissions={{ canManagePages: true, canManageFreePreview: true, canComment: true, canModerateComments: true }}
        />
      </AppDataProvider>
    );
    const { rerender } = render(page({ visibility: 'groups' }, true, null));
    await userEvent.click(screen.getByRole('button', { name: 'Edit' }));
    const text = () => screen.getByTestId('readers-of-the-page');
    expect(text()).toHaveTextContent(/^Every member of Tests can read this page\.$/);
    const comment = () => screen.getByRole('textbox', { name: 'Write a comment' });
    expect(comment()).toHaveAccessibleDescription('Only members with access to this space can read this.');

    rerender(page({ visibility: 'groups' }, false, null));
    expect(text()).toHaveTextContent(/^Only members with access to this space can read this\.$/);
    rerender(page({ visibility: 'public' }, true, null));
    expect(text()).toHaveTextContent(/^Anyone on the internet can read this, with your name\.$/);
    rerender(page({ visibility: 'groups', type: 'course' }, true, 80));
    expect(text()).toHaveTextContent(/^Every member of Tests can read this lesson\.$/);
    expect(comment()).toHaveAccessibleDescription('Only the team and members who answered the quiz can read this.');
    rerender(page({ visibility: 'groups', type: 'course' }, true, 0));
    expect(comment()).toHaveAccessibleDescription('Only members with access to this space can read this.');
  });

  it('starts a second "Edit" from the saved text, also before the page came with it, and then from the newest page (#1581)', async () => {
    const at = (title: string, day: number) => ({ ...props.page, title, updated_at: new Date(Date.UTC(2026, 11, day)) }) as Page;
    const page = (now: Page) => (
      <AppDataProvider>
        <SpacePage
          {...props}
          page={now}
          permissions={{ canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false }}
        />
      </AppDataProvider>
    );
    const { rerender } = render(page(at('First words', 1)));
    const press = (name: string) => userEvent.click(screen.getByRole('button', { name }));
    const form = () => screen.getByText(/^The form has:/).textContent;
    await press('Edit');
    expect(form()).toBe('The form has: First words');
    answerOfSave.page = at('Saved words', 2);
    await press('Save the lesson');
    await press('Close the editor');
    answerOfSave.page = null;
    await press('Edit');
    expect(form()).toBe('The form has: Saved words');
    // The open form keeps its words, whatever comes
    rerender(page(at('Words of another manager', 3)));
    expect(form()).toBe('The form has: Saved words');
    await press('Close the editor');
    await press('Edit');
    expect(form()).toBe('The form has: Words of another manager');
    await press('Close the editor');
    // The saved words are the ones of their own page
    rerender(page({ ...at('The next page', 1), cuid: 'p3' }));
    await press('Edit');
    expect(form()).toBe('The form has: The next page');
  });

  it('gives the change of the free preview to the people who may, not to each person who writes the pages (#1881)', async () => {
    render(
      <AppDataProvider>
        <SpacePage
          {...props}
          space={{ ...props.space, visibility: 'groups' } as Space}
          permissions={{ canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false }}
        />
      </AppDataProvider>,
    );
    await userEvent.click(screen.getByRole('button', { name: `More for: ${isolate('House rules')}` }));
    expect((await screen.findAllByRole('menuitem')).map((item) => item.textContent)).toEqual(['Delete']);
  });

  it('stays busy after the delete, until the space is there (#1577)', async () => {
    vi.mocked(router.visit).mockClear();
    const remove = vi.spyOn(knowiiApiClient.communities.pages, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    render(
      <AppDataProvider>
        <SpacePage
          {...props}
          permissions={{ canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false }}
        />
      </AppDataProvider>,
    );
    await askToDelete();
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
        <SpacePage
          {...lesson}
          permissions={{ canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false }}
        />
      </AppDataProvider>,
    );

    await askToDelete();
    expect(await screen.findByRole('dialog', { name: 'Delete "House rules"?' })).toHaveAccessibleDescription(
      'The lesson, its materials, its quiz, its comments and the progress of the members in it are deleted. This cannot be undone.',
    );
  });

  const lesson = {
    ...props,
    space: { ...props.space, type: 'course' } as Space,
    section: null,
    permissions: { canManagePages: false, canManageFreePreview: false, canComment: false, canModerateComments: false },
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
    // 44 px on a touch screen, in the two states
    expect(screen.getByRole('button', { name: 'Mark as done' })).toHaveClass('touch-target');
    await userEvent.click(screen.getByRole('button', { name: 'Mark as done' }));

    expect(complete).toHaveBeenCalledWith('c1', 's1', 'p2');
    expect(await screen.findByRole('status')).toHaveTextContent('Lesson done');
    expect(screen.getByRole('button', { name: 'Mark as not done' })).toHaveClass('touch-target');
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
        <SpacePage
          {...lesson}
          quiz={null}
          progress={null}
          permissions={{ canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false }}
        />
      </AppDataProvider>,
    );
    expect(screen.getByRole('button', { name: 'Add a quiz' })).toBeInTheDocument();
    unmount();

    render(
      <AppDataProvider>
        <SpacePage
          {...lesson}
          quiz={lessonQuiz}
          progress={null}
          permissions={{ canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false }}
        />
      </AppDataProvider>,
    );
    expect(screen.queryByRole('button', { name: 'Add a quiz' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Edit the quiz' })).toBeInTheDocument();
  });

  describe('a quiz that changes while the lesson is open', () => {
    const show = (extra: Partial<React.ComponentProps<typeof SpacePage>> = {}) => (
      <AppDataProvider>
        <SpacePage {...lesson} quiz={lessonQuiz} progress={{ done: false, course: course([], 'p1') }} {...extra} />
      </AppDataProvider>
    );
    const later = new Date(now.getTime() + 60_000);
    const newQuestions: LessonQuiz = {
      quiz: {
        ...lessonQuiz.quiz,
        updated_at: later,
        questions: [
          {
            cuid: 'q9',
            position: 0,
            kind: 'single',
            prompt_html: '<p>What is 3 + 3?</p>',
            choices: [
              { cuid: 'q9a', position: 0, label: 'Six' },
              { cuid: 'q9b', position: 1, label: 'Seven' },
            ],
          },
        ],
      },
      result: null,
    };
    const newPassMark: LessonQuiz = { ...lessonQuiz, quiz: { ...lessonQuiz.quiz, pass_mark: 50, updated_at: later } };
    const changedNote = 'The quiz changed. Your answers are for the old questions.';

    it('shows the new questions to a person who did not start to answer', () => {
      const { rerender } = render(show());
      rerender(show({ quiz: newQuestions }));

      expect(screen.getByRole('radio', { name: 'Six' })).toBeInTheDocument();
      expect(screen.queryByRole('radio', { name: 'Four' })).toBeNull();
      expect(screen.queryByText(changedNote)).toBeNull();
    });

    it('shows a new quiz, and takes a removed one away', () => {
      const { rerender } = render(show({ quiz: null }));
      rerender(show());
      expect(screen.getByRole('radio', { name: 'Four' })).toBeInTheDocument();
      rerender(show({ quiz: null }));
      expect(screen.queryByRole('heading', { name: 'Quiz' })).toBeNull();
    });

    it('keeps the answers that a person started and says it, until the person asks for the new questions', async () => {
      const { rerender } = render(show());
      await userEvent.click(screen.getByRole('radio', { name: 'Four' }));
      rerender(show({ quiz: newQuestions }));

      expect(screen.getByRole('radio', { name: 'Four' })).toBeChecked();
      expect(screen.getByRole('radio', { name: 'Four' })).toHaveFocus();
      expect(screen.getByText(changedNote)).toBeInTheDocument();
      expect(screen.queryByRole('radio', { name: 'Six' })).toBeNull();

      await userEvent.click(screen.getByRole('button', { name: 'Show the new questions' }));
      expect(screen.getByRole('radio', { name: 'Six' })).not.toBeChecked();
      expect(screen.queryByText(changedNote)).toBeNull();
      expect(document.activeElement).toContainElement(screen.getByRole('radio', { name: 'Six' }));
      expect(document.body).not.toHaveFocus();
    });

    it('says who reads a comment by the quiz of now, also beside the old questions (#1581)', async () => {
      const writes = {
        community: { ...lesson.community, join_policy: 'invitation' } as Community,
        space: { ...lesson.space, visibility: 'members' } as Space,
        comments: { state: 'open' as const, off_by: null, count: 0, items: [], pagination: null },
        permissions: { ...lesson.permissions, canComment: true },
      };
      const noGrade: LessonQuiz = { ...lessonQuiz, quiz: { ...lessonQuiz.quiz, pass_mark: 0 } };
      const { rerender } = render(show({ ...writes, quiz: noGrade }));
      const comment = () => screen.getByRole('textbox', { name: 'Write a comment' });
      expect(comment()).toHaveAccessibleDescription('Every member of Tests can read this.');
      await userEvent.click(screen.getByRole('radio', { name: 'Four' }));
      rerender(show({ ...writes, quiz: newQuestions }));
      expect(screen.getByRole('radio', { name: 'Four' })).toBeChecked();
      expect(comment()).toHaveAccessibleDescription('Only the team and members who answered the quiz can read this.');
    });

    it('follows the new questions when the person takes the only answer away', async () => {
      const many = {
        ...lessonQuiz,
        quiz: { ...lessonQuiz.quiz, questions: lessonQuiz.quiz.questions.map((question) => ({ ...question, kind: 'multiple' as const })) },
      };
      const { rerender } = render(show({ quiz: many }));
      await userEvent.click(screen.getByRole('checkbox', { name: 'Four' }));
      rerender(show({ quiz: newQuestions }));
      await userEvent.click(screen.getByRole('checkbox', { name: 'Four' }));

      expect(await screen.findByRole('radio', { name: 'Six' })).toBeInTheDocument();
      expect(document.activeElement).toContainElement(screen.getByRole('radio', { name: 'Six' }));
    });

    it('keeps the answers of a removed quiz until the person closes it', async () => {
      const { rerender } = render(show());
      await userEvent.click(screen.getByRole('radio', { name: 'Four' }));
      rerender(show({ quiz: null }));

      expect(screen.getByRole('radio', { name: 'Four' })).toBeChecked();
      await userEvent.click(screen.getByRole('button', { name: 'Close the quiz' }));
      expect(screen.queryByRole('heading', { name: 'Quiz' })).toBeNull();
      expect(screen.getByRole('heading', { level: 1, name: 'House rules' })).toHaveFocus();
    });

    it('keeps the answers and shows the new pass mark when only the pass mark changed', async () => {
      const { rerender } = render(show());
      await userEvent.click(screen.getByRole('radio', { name: 'Four' }));
      rerender(show({ quiz: newPassMark }));

      expect(screen.getByRole('radio', { name: 'Four' })).toBeChecked();
      expect(screen.getByText(/You need 50% to pass/)).toBeInTheDocument();
      expect(screen.queryByText(changedNote)).toBeNull();
    });

    it('keeps the focus in the quiz when new questions take the place of a result', async () => {
      const answered: LessonQuiz = {
        ...lessonQuiz,
        result: { attempts: 1, best_score: 0, last_score: 0, passed: false, passed_at: null, review: [] },
      };
      const { rerender } = render(show({ quiz: answered }));
      act(() => screen.getByRole('button', { name: 'Try again' }).focus());
      rerender(show({ quiz: newQuestions }));

      await waitFor(() => expect(document.activeElement).toContainElement(screen.getByRole('radio', { name: 'Six' })));
      expect(document.body).not.toHaveFocus();
    });

    it('says it beside the last result too, while answers wait under it', async () => {
      const answered: LessonQuiz = {
        ...lessonQuiz,
        result: { attempts: 1, best_score: 0, last_score: 0, passed: false, passed_at: null, review: [] },
      };
      const { rerender } = render(show({ quiz: answered }));
      await userEvent.click(screen.getByRole('button', { name: 'Try again' }));
      await userEvent.click(screen.getByRole('radio', { name: 'Four' }));
      await userEvent.click(screen.getByRole('button', { name: 'Back to my last result' }));
      rerender(show({ quiz: newQuestions }));

      expect(screen.getByText(changedNote)).toHaveAttribute('role', 'status');
      await userEvent.click(screen.getByRole('button', { name: 'Show the new questions' }));
      expect(screen.getByRole('radio', { name: 'Six' })).not.toBeChecked();
    });

    it('reads the quiz again when the server refuses the answers', async () => {
      vi.mocked(router.reload).mockClear();
      vi.spyOn(knowiiApiClient.communities.quizzes, 'attempt').mockResolvedValue({
        ok: false,
        status: 400,
        message: 'Not taken.',
        errors: {},
      });
      render(show());
      await userEvent.click(screen.getByRole('radio', { name: 'Four' }));
      await userEvent.click(screen.getByRole('button', { name: 'Check my answers' }));

      await waitFor(() =>
        expect(router.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['quiz', 'comments', 'permissions'] })),
      );
    });

    it('keeps the focus in the quiz while the window is behind another one, and leaves it alone when the person went elsewhere', () => {
      const { rerender } = render(show());
      act(() => screen.getByRole('radio', { name: 'Four' }).focus());
      // The window loses the focus: the element stays the active one of the page
      fireEvent.blur(screen.getByRole('radio', { name: 'Four' }));
      rerender(show({ quiz: newQuestions }));
      expect(document.activeElement).toContainElement(screen.getByRole('radio', { name: 'Six' }));
      expect(document.body).not.toHaveFocus();

      act(() => screen.getByRole('radio', { name: 'Six' }).focus());
      act(() => screen.getByRole('radio', { name: 'Six' }).blur());
      rerender(show());
      expect(document.body).toHaveFocus();
    });

    it('has no "Edit the quiz" on a removed quiz that keeps its answers', async () => {
      const permissions = { canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false };
      const { rerender } = render(show({ permissions }));
      await userEvent.click(screen.getByRole('radio', { name: 'Four' }));
      rerender(show({ permissions, quiz: null }));

      expect(screen.getByRole('button', { name: 'Close the quiz' })).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Edit the quiz' })).toBeNull();
      expect(screen.getByRole('button', { name: 'Add a quiz' })).toBeInTheDocument();
    });

    it('follows the quiz for a member too, after the live connection was lost', () => {
      render(show());
      expect(screen.getByTestId('shell').dataset['treeProps']).toBe('comments permissions quiz');
    });

    it('does not take the answers to the next lesson', async () => {
      const { rerender } = render(show());
      await userEvent.click(screen.getByRole('radio', { name: 'Four' }));
      const next = { page: { ...lesson.page, cuid: 'p9' } };
      rerender(show({ ...next, quiz: null }));
      expect(screen.queryByRole('heading', { name: 'Quiz' })).toBeNull();

      rerender(show({ ...next, quiz: newQuestions }));
      expect(screen.getByRole('radio', { name: 'Six' })).toBeInTheDocument();
      expect(screen.queryByText(changedNote)).toBeNull();
    });

    it('keeps the started answers of the manager who saves only the pass mark, also at the next change of another manager', async () => {
      const manager = { canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false };
      const { rerender } = render(show({ permissions: manager }));
      await userEvent.click(screen.getByRole('radio', { name: 'Four' }));
      await userEvent.click(screen.getByRole('button', { name: 'Edit the quiz' }));
      await userEvent.click(screen.getByRole('button', { name: 'Save the quiz' }));
      rerender(show({ permissions: manager, quiz: newPassMark }));
      expect(screen.getByRole('radio', { name: 'Four' })).toBeChecked();

      rerender(show({ permissions: manager, quiz: newQuestions }));
      expect(screen.getByRole('radio', { name: 'Four' })).toBeChecked();
      expect(screen.getByText(changedNote)).toBeInTheDocument();
    });

    it('shows the own new quiz to the manager who saved it, also after a started answer', async () => {
      const manager = { canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false };
      const { rerender } = render(show({ permissions: manager }));
      await userEvent.click(screen.getByRole('radio', { name: 'Four' }));
      await userEvent.click(screen.getByRole('button', { name: 'Edit the quiz' }));
      await userEvent.click(screen.getByRole('button', { name: 'Save the quiz' }));
      rerender(show({ permissions: manager, quiz: newQuestions }));

      expect(screen.getByRole('radio', { name: 'Six' })).toBeInTheDocument();
      expect(screen.queryByText(changedNote)).toBeNull();
    });
  });

  describe('the comments (#1440)', () => {
    const answerOf = (passed: boolean) => ({
      ok: true as const,
      message: '',
      data: {
        ...lessonQuiz,
        result: {
          attempts: 1,
          best_score: 0,
          last_score: 0,
          passed,
          passed_at: null,
          review: [{ question: 'q1', selected: ['q1a'], correct: false, correct_choices: [], explanation_html: null }],
        },
        progress: course([], 'p1'),
      },
    });
    const waiting = { state: 'after_quiz' as const, off_by: null, count: 3, items: [], pagination: null };
    const pageWith = (extra: Partial<React.ComponentProps<typeof SpacePage>>) => (
      <AppDataProvider>
        <SpacePage {...lesson} quiz={lessonQuiz} progress={{ done: false, course: course([], 'p1') }} {...extra} />
      </AppDataProvider>
    );

    it('come after the lesson and its links, and are not there when the reader has nothing to see', () => {
      const { rerender } = render(pageWith({ comments: null }));
      expect(screen.queryByRole('heading', { name: '3 comments' })).toBeNull();

      rerender(pageWith({ comments: waiting }));
      const title = screen.getByRole('heading', { level: 2, name: '3 comments' });
      expect(screen.getByRole('article')).not.toContainElement(title);
      expect(screen.getByRole('article').compareDocumentPosition(title)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    });

    it('go to the quiz, and the first answer brings them with the right to write, also without a pass', async () => {
      const scrollIntoView = vi.fn();
      HTMLElement.prototype.scrollIntoView = scrollIntoView;
      vi.mocked(router.reload).mockClear();
      vi.spyOn(knowiiApiClient.communities.quizzes, 'attempt').mockResolvedValue(answerOf(false));
      const { rerender } = render(pageWith({ comments: waiting }));

      await userEvent.click(screen.getByRole('button', { name: 'Go to the quiz' }));
      expect(scrollIntoView).toHaveBeenCalledOnce();
      expect(document.activeElement).toContainElement(screen.getByRole('radio', { name: 'Three' }));

      await userEvent.click(screen.getByRole('radio', { name: 'Three' }));
      await userEvent.click(screen.getByRole('button', { name: 'Check my answers' }));
      await waitFor(() => expect(router.reload).toHaveBeenCalledWith({ only: ['comments', 'permissions'] }));

      // The focus stays on the result, and a screen reader hears that the comments are open
      const said = 'The comments of this lesson are open now.';
      expect(screen.queryByText(said)).toBeNull();
      const focused = document.activeElement;
      const status = screen.getAllByRole('status');
      rerender(pageWith({ comments: { ...waiting, state: 'open' } }));
      expect(screen.getByText(said)).toHaveAttribute('role', 'status');
      // It was in the page before its words
      expect(status).toContain(screen.getByText(said));
      expect(document.activeElement).toBe(focused);
      // Not on the next lesson
      rerender(pageWith({ comments: { ...waiting, state: 'open' }, page: { ...lesson.page, cuid: 'p9' } }));
      expect(screen.queryByText(said)).toBeNull();
      Reflect.deleteProperty(HTMLElement.prototype, 'scrollIntoView');
    });

    it('go off while a member writes the first one: the words stay until the member takes them away', async () => {
      const writes = { canManagePages: false, canManageFreePreview: false, canComment: true, canModerateComments: false };
      const { rerender } = render(pageWith({ comments: { ...waiting, state: 'open', count: 0 }, permissions: writes }));
      await userEvent.type(screen.getByRole('textbox', { name: 'Write a comment' }), 'My words');

      const off = pageWith({ comments: null, permissions: { ...writes, canComment: false } });
      rerender(off);
      expect(screen.getByRole('textbox', { name: 'Write a comment' })).toHaveValue('My words');
      expect(screen.getByText('New comments are off for this lesson.')).toBeInTheDocument();

      await userEvent.clear(screen.getByRole('textbox', { name: 'Write a comment' }));
      expect(screen.queryByRole('textbox', { name: 'Write a comment' })).toBeNull();
      expect(screen.queryByRole('heading', { name: 'Comments' })).toBeNull();
    });

    it('wait for the quiz again after new questions: the words of the member stay, and go out after the next answer', async () => {
      const writes = { canManagePages: false, canManageFreePreview: false, canComment: true, canModerateComments: false };
      const open = { comments: { ...waiting, state: 'open' as const, count: 0 }, permissions: writes };
      const { rerender } = render(pageWith(open));
      const field = () => screen.getByRole('textbox', { name: 'Write a comment' });
      await userEvent.type(field(), 'My words');

      rerender(pageWith({ comments: waiting, permissions: { ...writes, canComment: false } }));
      expect(field()).toHaveValue('My words');
      expect(screen.getByText('The comments open after you answer the quiz, because they can give its answers away.')).toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'Go to the quiz' })).toBeInTheDocument();
      expect(screen.queryByText('New comments are off for this lesson.')).toBeNull();

      rerender(pageWith(open));
      expect(field()).toHaveValue('My words');
      expect(screen.queryByRole('button', { name: 'Go to the quiz' })).toBeNull();

      // Without words, the part is the one of the quiz
      await userEvent.clear(field());
      rerender(pageWith({ comments: waiting, permissions: { ...writes, canComment: false } }));
      expect(screen.queryByRole('textbox', { name: 'Write a comment' })).toBeNull();
      expect(screen.getByRole('heading', { name: '3 comments' })).toBeInTheDocument();
    });

    it('keep the words of a reply after new questions too', async () => {
      const now = new Date('2026-12-20T09:00:00Z');
      const author = { cuid: 'u2', name: 'Ada', username: 'ada', avatar_url: null };
      const item = {
        cuid: 'k1',
        body: 'A',
        body_html: '<p>A</p>',
        edited_at: null,
        deleted_at: null,
        author,
        parent_cuid: null,
        created_at: now,
        updated_at: now,
        replies: [],
      };
      const writes = { canManagePages: false, canManageFreePreview: false, canComment: true, canModerateComments: false };
      const open = { ...waiting, state: 'open' as const, count: 1, items: [item] };
      const { rerender } = render(pageWith({ comments: open, permissions: writes }));
      await userEvent.click(screen.getByRole('button', { name: /^Reply to Ada/ }));
      const field = () => screen.getByRole('textbox', { name: /^Reply to/ });
      await userEvent.type(field(), 'My answer');

      rerender(pageWith({ comments: waiting, permissions: { ...writes, canComment: false } }));

      expect((field() as HTMLTextAreaElement).value).toContain('My answer');
      expect(screen.getByRole('button', { name: 'Go to the quiz' })).toBeInTheDocument();
    });

    it('load the number of the navigation again after an answer of the team, and for nobody else', async () => {
      vi.mocked(router.reload).mockClear();
      const now = new Date('2026-12-20T09:00:00Z');
      const author = { cuid: 'u1', name: 'Me', username: 'me', avatar_url: null };
      vi.spyOn(knowiiApiClient.communities.comments, 'create').mockResolvedValue({
        ok: true,
        message: '',
        data: {
          cuid: 'r1',
          body: 'Yes',
          body_html: '<p>Yes</p>',
          edited_at: null,
          deleted_at: null,
          author,
          parent_cuid: null,
          created_at: now,
          updated_at: now,
        },
      });
      const write = async () => {
        await userEvent.type(screen.getByRole('textbox', { name: 'Write a comment' }), 'Yes');
        await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
        expect((await screen.findAllByText('Yes')).length).toBeGreaterThan(0);
      };
      const open = { comments: { ...waiting, state: 'open' as const, count: 0 }, permissions: { ...lesson.permissions, canComment: true } };
      const { unmount } = render(pageWith(open));
      await write();
      expect(router.reload).not.toHaveBeenCalled();
      unmount();

      render(pageWith({ ...open, community: { ...lesson.community, lesson_comments_waiting: 1 } }));
      await write();
      await waitFor(() => expect(router.reload).toHaveBeenCalledWith({ only: ['community'] }));
    });

    it('do not load again after an answer when they are open already', async () => {
      vi.mocked(router.reload).mockClear();
      const attempt = vi.spyOn(knowiiApiClient.communities.quizzes, 'attempt').mockResolvedValue(answerOf(false));
      render(pageWith({ comments: { ...waiting, state: 'open', count: 0 } }));
      await userEvent.click(screen.getByRole('radio', { name: 'Three' }));
      await userEvent.click(screen.getByRole('button', { name: 'Check my answers' }));

      await waitFor(() => expect(attempt).toHaveBeenCalledOnce());
      expect(router.reload).not.toHaveBeenCalled();
    });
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
    // A window with a width that a test can change
    const windowOf = (width: number) => {
      const listeners = new Set<() => void>();
      const state = { width };
      vi.stubGlobal('matchMedia', (query: string) => ({
        get matches() {
          const min = /^\(min-width: (\d+)px\)$/.exec(query)?.[1];
          return min !== undefined && state.width >= Number(min);
        },
        addEventListener: (_type: string, listener: () => void) => listeners.add(listener),
        removeEventListener: (_type: string, listener: () => void) => listeners.delete(listener),
      }));
      return (next: number) =>
        act(() => {
          state.width = next;
          listeners.forEach((listener) => listener());
        });
    };
    // The current lesson is 800 px under the top of a list of 400 px: in the middle, the list has scrolled 610 px
    const layOut = () =>
      vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
        const isCurrent = this.getAttribute('aria-current') === 'page';
        return { top: isCurrent ? 900 : 100, height: isCurrent ? 20 : 400 } as DOMRect;
      });
    const getOutline = () => screen.getByRole('navigation', { name: 'Course outline' });
    const lessonRow = (name: RegExp) => within(getOutline()).getByRole('link', { name, hidden: true }).closest('li') as HTMLElement;
    const scrollIntoView = vi.fn();

    beforeEach(() => {
      vi.mocked(router.reload).mockClear();
      scrollIntoView.mockClear();
      // jsdom has none
      HTMLElement.prototype.scrollIntoView = scrollIntoView;
    });
    afterEach(() => {
      reader.user = null;
      vi.restoreAllMocks();
      Reflect.deleteProperty(HTMLElement.prototype, 'scrollIntoView');
    });

    it('is a closed disclosure between the header and the text of the lesson on a small screen, and marks the current lesson', async () => {
      show({ progress: { done: false, course: course(['p1'], 'p2') } });

      const outline = screen.getByRole('navigation', { name: 'Course outline' });
      expect(outline.querySelector('details')).not.toHaveAttribute('open');
      // The title of the lesson comes first on a phone (#1873), and the keyboard follows what the eye sees
      const article = screen.getByRole('article');
      expect(article).toContainElement(outline);
      expect(article.querySelector('header')?.compareDocumentPosition(outline)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
      expect(outline.compareDocumentPosition(article.querySelector('.prose') as HTMLElement)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
      expect(within(article).getByRole('heading', { level: 1 })).toHaveClass('max-md:order-first');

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
      windowOf(1600);
      const spy = layOut();
      show({ progress: { done: false, course: course([], 'p1') } });
      spy.mockRestore();

      expect(getOutline().querySelector('details')).toBeNull();
      expect(getOutline().compareDocumentPosition(screen.getByRole('article'))).toBe(Node.DOCUMENT_POSITION_PRECEDING);
      expect(within(getOutline()).getByText('Lessons (0 of 3 done)')).toBeVisible();
      expect(within(getOutline()).getByRole('list').parentElement?.scrollTop).toBe(610);
      // The list scrolls, never the page
      expect(scrollIntoView).not.toHaveBeenCalled();
    });

    it('opens the disclosure on the current lesson, and leaves the page and the focus where they are', async () => {
      windowOf(1599);
      show({ progress: { done: false, course: course([], 'p1') } });
      const list = within(getOutline()).getByRole('list', { hidden: true }).parentElement as HTMLElement;
      const summary = getOutline().querySelector('summary') as HTMLElement;
      layOut();
      expect(list.scrollTop).toBe(0);

      summary.focus();
      await userEvent.click(summary);

      await waitFor(() => expect(list.scrollTop).toBe(610));
      expect(list).toHaveClass('max-h-[60dvh]', 'overflow-y-auto');
      expect(summary).toHaveFocus();
      expect(scrollIntoView).not.toHaveBeenCalled();
    });

    it('changes its place with the width of the window, and the lesson stays the same element', () => {
      const resize = windowOf(1599);
      show();
      const article = screen.getByRole('article');
      // The lesson and its comments are one column beside the outline
      expect(article.parentElement?.parentElement).toHaveClass('flex-col');

      resize(1600);
      expect(getOutline().querySelector('details')).toBeNull();
      expect(article.parentElement?.parentElement).toHaveClass('flex-row');
      expect(screen.getByRole('article')).toBe(article);

      resize(1599);
      expect(getOutline().querySelector('details')).not.toBeNull();
      expect(screen.getByRole('article')).toBe(article);
    });

    it('is a column from the "xg" breakpoint of the styles', () => {
      const styles = readFileSync(`${import.meta.dirname}/../../styles.css`, 'utf8');
      expect(OUTLINE_COLUMN_QUERY).toBe(`(min-width: ${/--breakpoint-xg: (\d+px);/.exec(styles)?.[1]})`);
    });

    it('marks a done lesson with a check, and a lesson with a quiz', () => {
      show({
        pages: pages.map((row) => ({ ...row, has_quiz: row.cuid === 'p3' })),
        progress: { done: false, course: course(['p1'], 'p2') },
      });

      expect(lessonRow(/^Welcome/).querySelector('svg.text-success')).not.toBeNull();
      expect(lessonRow(/^House rules/).querySelector('svg')).toHaveClass('text-muted');
      expect(lessonRow(/^House rules/).querySelector('svg.text-success')).toBeNull();
      expect(lessonRow(/^Intro/)).toHaveTextContent('Quiz');
      expect(lessonRow(/^Welcome/)).not.toHaveTextContent('Quiz');
    });

    it('follows "Mark as done" without a reload', async () => {
      vi.spyOn(knowiiApiClient.communities.pages, 'complete').mockResolvedValue({ ok: true, message: '', data: course(['p2'], 'p1') });
      show({ progress: { done: false, course: course([], 'p1') } });

      await userEvent.click(screen.getByRole('button', { name: 'Mark as done' }));

      const outline = screen.getByRole('navigation', { name: 'Course outline' });
      expect(await within(outline).findByText('Lessons (1 of 3 done)')).toBeInTheDocument();
      await userEvent.click(within(outline).getByText('Lessons (1 of 3 done)'));
      expect(within(outline).getByRole('link', { name: /^House rules\s*\(done\)$/ })).toBeInTheDocument();
      expect(router.reload).not.toHaveBeenCalled();
    });

    it('follows "Mark as not done"', async () => {
      vi.spyOn(knowiiApiClient.communities.pages, 'reopen').mockResolvedValue({ ok: true, message: '', data: course([], 'p1') });
      show({ progress: { done: true, course: course(['p2'], 'p1') } });
      expect(within(getOutline()).getByText('Lessons (1 of 3 done)')).toBeInTheDocument();

      await userEvent.click(screen.getByRole('button', { name: 'Mark as not done' }));

      expect(await within(getOutline()).findByText('Lessons (0 of 3 done)')).toBeInTheDocument();
      expect(lessonRow(/^House rules/)).toHaveTextContent('(not done)');
    });

    it.each([
      { button: 'Mark as done', call: 'complete' as const, done: [], count: 'Lessons (0 of 3 done)', mark: '(not done)' },
      { button: 'Mark as not done', call: 'reopen' as const, done: ['p2'], count: 'Lessons (1 of 3 done)', mark: '(done)' },
    ])('keeps the count and the mark when the server refuses "$button"', async ({ button, call, done, count, mark }) => {
      const save = vi
        .spyOn(knowiiApiClient.communities.pages, call)
        .mockResolvedValue({ ok: false, status: 403, message: 'Not allowed', errors: {} });
      show({ progress: { done: done.length > 0, course: course(done, 'p1') } });

      await userEvent.click(screen.getByRole('button', { name: button }));

      await waitFor(() => expect(save).toHaveBeenCalledOnce());
      await waitFor(() => expect(screen.getByRole('button', { name: button })).not.toHaveAttribute('aria-busy'));
      expect(within(getOutline()).getByText(count)).toBeInTheDocument();
      expect(lessonRow(/^House rules/)).toHaveTextContent(mark);
    });

    it('loads the outline again after a save of the lesson and of its quiz', async () => {
      show({
        quiz: null,
        permissions: { canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false },
      });

      await userEvent.click(screen.getByRole('button', { name: 'Edit' }));
      await userEvent.click(screen.getByRole('button', { name: 'Save the lesson' }));
      expect(router.reload).toHaveBeenLastCalledWith({ only: ['page', 'previous', 'next', 'position', 'section', 'pages'] });

      await userEvent.click(screen.getByRole('button', { name: 'Add a quiz' }));
      await userEvent.click(screen.getByRole('button', { name: 'Save the quiz' }));
      expect(router.reload).toHaveBeenLastCalledWith({ only: ['page', 'pages', 'quiz', 'comments', 'permissions'] });
    });

    it('loads the outline again when a manager changes the course', () => {
      const handlers = new Map<string, (payload: unknown) => void>();
      const channel = {
        listen: (event: string, handler: (payload: unknown) => void) => handlers.set(event, handler),
        stopListening: (event: string) => handlers.delete(event),
        error: () => undefined,
        subscribed: () => undefined,
      };
      vi.stubGlobal('Echo', { private: () => channel, leaveChannel: () => undefined });
      reader.user = { cuid: 'u1' };
      show();

      act(() => handlers.get('.space.pages.reordered')?.({ community_cuid: 'c1', space_cuid: 's1' }));

      expect(router.reload).toHaveBeenCalledWith(
        expect.objectContaining({
          only: ['page', 'previous', 'next', 'position', 'section', 'pages', 'progress', 'quiz', 'space', 'comments', 'permissions'],
        }),
      );
    });

    it('shows no "done" to a reader without a progress, and no editing controls to a manager', async () => {
      show({
        progress: null,
        permissions: { canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false },
      });

      const outline = screen.getByRole('navigation', { name: 'Course outline' });
      await userEvent.click(within(outline).getByText('Lessons (3)'));
      expect(outline).not.toHaveTextContent(/done/);
      expect(within(outline).queryAllByRole('button')).toHaveLength(0);
    });

    it('is not on a page of a page space', () => {
      render(
        <AppDataProvider>
          <SpacePage
            {...props}
            permissions={{ canManagePages: false, canManageFreePreview: false, canComment: false, canModerateComments: false }}
          />
        </AppDataProvider>,
      );
      expect(screen.queryByRole('navigation', { name: 'Course outline' })).toBeNull();
    });
  });
});
