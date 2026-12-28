import { beforeAll, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import type * as Common from '@knowii/common';
import type { Community, LessonQuiz as LessonQuizData, Page, QuizResult, Space } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { SaveBar } from '@/Components/Programs/SaveBar';
import { LessonQuiz } from '@/Components/SpacePages/LessonQuiz';
import { Button, PasswordInput } from '@/Components/ui';
import LoginPage from './Auth/Login';
import SpacePage from './SpacePages/Show';

/*
 * What only a class holds: the 44 px of a control on a touch screen (`touch-target`), the color of a small ring, and the rows
 * of the bar of an editor. jsdom has no layout, so the classes are what a test can see
 */
vi.mock('@inertiajs/react', () => ({
  Head: () => null,
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { reload: vi.fn(), visit: vi.fn() },
  usePage: () => ({ props: { auth: { user: null } }, url: '/' }),
  useForm: (data: object) => ({ data, setData: vi.fn(), post: vi.fn(), reset: vi.fn(), processing: false, errors: {} }),
}));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@knowii/common', async (importOriginal) => ({
  ...(await importOriginal<typeof Common>()),
  useTypedPage: () => ({ props: { auth: { user: null }, oidc: null } }),
}));
vi.mock('@/Components/Footer', () => ({ default: () => null }));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));
vi.mock('@/Components/Spaces/CommunityShell', () => ({ CommunityShell: ({ children }: { children: React.ReactNode }) => <>{children}</> }));
vi.mock('@/Components/SpacePages/PageEditor', () => ({ PageEditor: () => null }));
vi.mock('@/Components/SpacePages/QuizEditor', () => ({ QuizEditor: () => null }));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
});

const now = new Date('2026-12-21T10:00:00Z');
const quizOf = (result: QuizResult | null): LessonQuizData => ({
  quiz: { cuid: 'q', pass_mark: 50, created_at: now, updated_at: now, questions: [] },
  result,
});
const FAILED: QuizResult = { attempts: 1, best_score: 0, last_score: 0, passed: false, passed_at: null, review: [] };
const quiz = (result: QuizResult | null) => <LessonQuiz communityCuid="c1" spaceCuid="s1" pageCuid="p1" quiz={quizOf(result)} canAnswer />;
const lesson = (data: LessonQuizData | null) => (
  <SpacePage
    community={{ cuid: 'c1', slug: 'tests', name: 'Tests', visibility: 'private' } as Community}
    space={{ cuid: 's1', slug: 'course', name: 'Course', type: 'course', emoji: '🎓' } as Space}
    spaceGroups={[]}
    page={{ cuid: 'p1', slug: 'one', title: 'One', body_html: '', created_at: now, updated_at: now } as Page}
    previous={null}
    next={null}
    position={{ current: 1, total: 1 }}
    section={null}
    progress={null}
    quiz={data}
    comments={null}
    pages={null}
    program={null}
    inProgram={null}
    permissions={{ canManagePages: true, canManageFreePreview: false, canComment: false, canModerateComments: false }}
  />
);
const login = <LoginPage canResetPassword status="" />;
const bar = (
  <SaveBar
    isPublic
    isArchived={false}
    isNew={false}
    dirty
    hasSteps
    busy={null}
    note={{ kind: 'error', text: 'Not saved' }}
    message={{ text: '', turn: 0 }}
    missing={[]}
    undoText="moving a step"
    saveId="save"
    onUndo={vi.fn()}
    onRepair={vi.fn()}
    onSave={vi.fn()}
    onPublish={vi.fn()}
    onShowConflict={vi.fn()}
    onSaveAsNew={undefined}
    programHref={undefined}
    inert={false}
  />
);
const button = (name: string | RegExp) => () => screen.getByRole('button', { name });

it.each<[string, React.ReactElement, () => Element | null | undefined, string[]]>([
  ['"Check my answers" of a quiz', quiz(null), button('Check my answers'), ['touch-target']],
  ['"Try again" of a quiz', quiz(FAILED), button('Try again'), ['touch-target']],
  ['"Edit" of a manager', lesson(null), button('Edit'), ['touch-target']],
  ['"More" of a manager', lesson(null), button(/^More for/), ['touch-target']],
  ['"Add a quiz" of a manager', lesson(null), button('Add a quiz'), ['touch-target']],
  ['"Edit the quiz" of a manager', lesson(quizOf(null)), button('Edit the quiz'), ['touch-target']],
  ['"Add a material" of a manager', lesson(null), () => screen.getAllByRole('button', { name: /^Add a material/ })[0], ['touch-target']],
  ['the sign-in link', login, button('Email me a sign-in link instead'), ['touch-target']],
  ['the theme on the sign-in page', login, button(/^Switch to the/), ['max-md:size-11']],
  ['"Show" of a password', <PasswordInput />, button(/^Show/), ['max-md:size-11']],
  [
    'the ring in a button: the color of its words',
    <Button loading>Save</Button>,
    () => document.querySelector('.animate-spin'),
    ['border-current/30', 'border-t-current'],
  ],
  ['the sentence of the bar: its own line', bar, () => screen.getByText('Not saved').closest('p'), ['sm:basis-full']],
  [
    'what follows that sentence: one row with "Save"',
    bar,
    () => screen.getByText('Not saved').closest('p')?.parentElement,
    ['sm:contents'],
  ],
  ['"Save" at the end of that row', bar, () => button('Save')().parentElement, ['sm:ml-auto']],
])('%s', async (_what, element, find, classes) => {
  vi.spyOn(knowiiApiClient.communities.materials, 'list').mockResolvedValue({ ok: true, message: '', data: [] });
  render(<AppDataProvider>{element}</AppDataProvider>);
  await waitFor(() => expect(find()).toHaveClass(...classes));
});
