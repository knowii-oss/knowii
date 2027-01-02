import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import type { ApiResult, Comment, Community, LessonQuestion } from '@knowii/common';
import { AppDataProvider, isolate, knowiiApiClient } from '@knowii/common';
import { emitConnectionState, emitSocketEvent, fakeEcho, resetFakeEcho } from '@/test-utils/fake-echo';
import { Toaster } from '@/Components/ui';
import { forgetTextsOfClosedSpaces, textsOf } from '@/typed-texts';
import LessonCommentsPage from './Index';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router: { reload: vi.fn(), visit: vi.fn(), on: () => () => undefined },
  usePage: () => ({ props: { auth: { user: { cuid: 'u1' } } }, url: '/community/atlas/lesson-comments' }),
}));

vi.mock('@knowii/common', async () => ({
  ...(await vi.importActual<Record<string, unknown>>('@knowii/common')),
  useTypedPage: () => ({ props: { auth: { user: { cuid: 'u1', show_online_status: true } } } }),
  usePresence: () => ({ members: [] }),
}));

vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };
const community = {
  cuid: 'c1',
  name: 'Atlas',
  slug: 'atlas',
  visibility: 'private',
  is_member: true,
  lesson_comments_waiting: 2,
} as Community;
const spaces = [
  { cuid: 's1', name: 'Writing course', emoji: '', type: 'course' as const },
  { cuid: 's2', name: 'Reading course', emoji: '', type: 'course' as const },
];
const api = knowiiApiClient.communities.lessonComments;
const ok = <T,>(data: T): ApiResult<T> => ({ ok: true, message: '', data }) as ApiResult<T>;
const pageOf = (items: LessonQuestion[], nextOffset: number | null = null) =>
  ok({
    items,
    pagination: { limit: 20, offset: 0, previousOffset: null, nextOffset, currentPage: 1, pageCount: 1, totalCount: items.length },
  });

function words(cuid: string, name: string, text: string): Comment {
  return {
    cuid,
    body: null,
    body_html: `<p>${text}</p>`,
    edited_at: null,
    deleted_at: null,
    author: { cuid: `u-${name}`, name, username: name.toLowerCase(), avatar_url: null },
    parent_cuid: null,
    created_at: new Date('2026-12-20T09:00:00Z'),
    updated_at: new Date('2026-12-20T09:00:00Z'),
  };
}

function question(cuid: string, name: string, changes: Partial<LessonQuestion> = {}): LessonQuestion {
  return {
    comment: words(cuid, name, `The question of ${name}`),
    page: { cuid: `p-${cuid}`, slug: `lesson-${cuid}`, title: `Lesson ${cuid}` },
    space: { cuid: 's1', slug: 'writing', name: 'Writing course', emoji: '' },
    replies_count: 0,
    last_words: null,
    answered_by_team: false,
    settled: false,
    waiting: true,
    can_reply: true,
    ...changes,
  };
}
const askedAgain = (cuid: string, name: string) =>
  question(cuid, name, { answered_by_team: true, replies_count: 2, last_words: words(`r-${cuid}`, name, 'And then?') });

function page(questions: LessonQuestion[], props: Partial<React.ComponentProps<typeof LessonCommentsPage>> = {}) {
  return (
    <AppDataProvider>
      <LessonCommentsPage
        community={community}
        spaceGroups={[]}
        view="waiting"
        space={null}
        spaces={spaces}
        questions={questions}
        nextOffset={null}
        {...props}
      />
      <Toaster />
    </AppDataProvider>
  );
}

const card = (name: string) => screen.getByText(`The question of ${name}`).closest('article') as HTMLElement;
const row = (cuid: string) => screen.getByRole('link', { name: `Lesson ${cuid}` }).closest('article') as HTMLElement;
const lessons = () =>
  within(screen.getByRole('list', { name: 'No answer yet' }))
    .getAllByRole('heading')
    .map((title) => title.textContent);
const reloads = () => vi.mocked(router.reload).mock.calls.map(([options]) => options?.only);

describe('the list of the lesson comments for the team (#1440)', () => {
  beforeAll(() => {
    Object.defineProperty(globalThis, 'route', {
      value: (name: string, params?: Record<string, string>) =>
        `/${name}${
          params
            ? `/${Object.entries(params)
                .map(([key, value]) => (key === 'view' || key === 'space' ? `${key}=${value}` : value))
                .join('/')}`
            : ''
        }`,
      writable: true,
    });
    Object.defineProperty(window, 'Echo', { value: fakeEcho, writable: true });
    // jsdom has no layout
    Element.prototype.scrollIntoView = vi.fn();
  });
  beforeEach(() => {
    vi.spyOn(knowiiApiClient.communities, 'onlineMembers').mockResolvedValue(ok([]));
  });
  afterEach(() => {
    vi.restoreAllMocks();
    vi.mocked(router.reload).mockClear();
    vi.mocked(router.visit).mockClear();
    resetFakeEcho();
  });

  it('shows the threads without an answer first, then the ones whose author wrote again under their own title', async () => {
    const { container } = render(page([question('q1', 'Ada'), question('q2', 'Ben'), askedAgain('q3', 'Cleo')]));

    const waiting = screen.getByRole('list', { name: 'No answer yet' });
    expect(
      within(waiting)
        .getAllByRole('heading', { level: 2 })
        .map((title) => title.textContent),
    ).toEqual(['Lesson q1', 'Lesson q2']);
    expect(within(waiting).getByRole('link', { name: 'Lesson q1' })).toHaveAttribute(
      'href',
      '/pages.show/atlas/writing/lesson-q1#comment-q1',
    );
    const again = screen.getByRole('region', { name: 'They wrote again' });
    expect(
      within(again)
        .getAllByRole('heading')
        .map((title) => [title.tagName, title.textContent]),
    ).toEqual([
      ['H2', 'They wrote again'],
      ['H3', 'Lesson q3'],
    ]);
    expect(within(again).getByText('And then?')).toBeInTheDocument();
    expect(again).toHaveTextContent('Cleo wrote again:');
    expect(card('Ada')).not.toHaveTextContent('wrote again');
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('has no title "They wrote again" without such a thread, and says when nothing waits', () => {
    const { unmount } = render(page([question('q1', 'Ada')]));
    expect(screen.queryByText('They wrote again')).not.toBeInTheDocument();
    unmount();

    render(page([]));
    expect(screen.getByText('No comment waits for an answer')).toBeInTheDocument();
    cleanup();

    // Comments of the team can exist: the list does not say "yet" (#1589)
    render(page([], { view: 'all' }));
    expect(screen.getByText('No comments from members to show')).toBeInTheDocument();
  });

  it('answers in its place: the line becomes one row, the focus goes there, and the number loads again', async () => {
    const create = vi.spyOn(knowiiApiClient.communities.comments, 'create').mockResolvedValue(ok(words('r1', 'Me', 'Yes')));
    render(page([question('q1', 'Ada'), question('q2', 'Ben')]));

    await userEvent.click(within(card('Ada')).getByRole('button', { name: 'Reply to Ada' }));
    const field = within(card('Ada')).getByRole('textbox');
    await waitFor(() => expect(field).toHaveFocus());
    await userEvent.type(field, 'Yes');
    await userEvent.click(within(card('Ada')).getByRole('button', { name: 'Reply' }));

    await waitFor(() => expect(row('q1')).toHaveTextContent('You answered. Comment by Ada.'));
    expect(create).toHaveBeenCalledWith(
      { communityCuid: 'c1', spaceCuid: 's1', pageCuid: 'p-q1' },
      { body: 'Yes', parent_cuid: 'q1' },
      expect.anything(),
    );
    expect(row('q1').querySelector('[data-end]')).toHaveFocus();
    // In its place
    expect(lessons()).toEqual(['Lesson q1', 'Lesson q2']);
    expect(reloads()).toEqual([['community']]);
  });

  it('says nothing about the readers at a reply: the list does not know the pass mark that decides it (#1581)', async () => {
    render(page([question('q1', 'Ada')]));
    await userEvent.click(screen.getByRole('button', { name: 'Reply to Ada' }));
    expect(screen.getByRole('textbox', { name: 'Reply to Ada' })).toBeInTheDocument();
    expect(document.body).not.toHaveTextContent(/can read this/);
  });

  it('gives the focus back to "Reply" after "Cancel"', async () => {
    render(page([question('q1', 'Ada')]));
    await userEvent.click(screen.getByRole('button', { name: 'Reply to Ada' }));
    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));

    await waitFor(() => expect(screen.getByRole('button', { name: 'Reply to Ada' })).toHaveFocus());
  });

  it('takes a thread out with "No answer needed" and back with "Undo", with the last comment that shows', async () => {
    const asked = askedAgain('q3', 'Cleo');
    const settle = vi.spyOn(api, 'settle').mockResolvedValue(ok({ ...asked, waiting: false, settled: true }));
    const unsettle = vi.spyOn(api, 'unsettle').mockResolvedValue(ok(asked));
    render(page([asked]));

    await userEvent.click(screen.getByRole('button', { name: 'No answer needed: Cleo' }));
    expect(settle).toHaveBeenCalledWith('c1', 'q3', 'r-q3');
    const undo = await screen.findByRole('button', { name: `Undo “No answer needed”: ${isolate('Cleo')}` });
    await waitFor(() => expect(undo).toHaveFocus());
    expect(row('q3')).toHaveTextContent('No answer needed. Comment by Cleo.');

    await userEvent.click(undo);
    expect(unsettle).toHaveBeenCalledWith('c1', 'q3');
    await waitFor(() => expect(screen.getByRole('button', { name: 'No answer needed: Cleo' })).toHaveFocus());
    expect(reloads()).toEqual([['community'], ['community']]);
  });

  it('shows the newer words of the author when they came before "No answer needed"', async () => {
    vi.spyOn(api, 'settle').mockResolvedValue(
      ok(question('q1', 'Ada', { last_words: words('r1', 'Ada', 'How do I print it?'), replies_count: 1 })),
    );
    render(page([question('q1', 'Ada')]));

    await userEvent.click(screen.getByRole('button', { name: 'No answer needed: Ada' }));

    expect(await screen.findByText('How do I print it?')).toBeInTheDocument();
    expect(screen.getByText(/Read it first/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'No answer needed: Ada' })).toBeInTheDocument();
  });

  it('says when "No answer needed" did not work, and keeps the line', async () => {
    vi.spyOn(api, 'settle').mockResolvedValue({
      ok: false,
      message: 'The comment still waits. Try again.',
      errors: {},
    } as unknown as ApiResult<LessonQuestion>);
    render(page([question('q1', 'Ada')]));

    await userEvent.click(screen.getByRole('button', { name: 'No answer needed: Ada' }));

    expect(await screen.findByText('The comment still waits. Try again.')).toBeInTheDocument();
    expect(card('Ada')).toBeInTheDocument();
  });

  it('loads the next lines after the ones that still wait, and gives the focus to the first new one', async () => {
    vi.spyOn(api, 'settle').mockResolvedValue(ok(question('q1', 'Ada', { waiting: false, settled: true })));
    const list = vi.spyOn(api, 'list').mockResolvedValue(pageOf([question('q2', 'Ben'), question('q3', 'Cleo')]));
    render(page([question('q1', 'Ada'), question('q2', 'Ben')], { nextOffset: 20, space: 's1' }));
    await userEvent.click(screen.getByRole('button', { name: 'No answer needed: Ada' }));
    await screen.findByRole('button', { name: /^Undo/ });

    await userEvent.click(screen.getByRole('button', { name: 'Load more' }));

    expect(list).toHaveBeenCalledWith('c1', { view: 'waiting', space: 's1', limit: 21, offset: 0 });
    await waitFor(() => expect(screen.getByRole('link', { name: 'Lesson q3' })).toHaveFocus());
    expect(screen.getByText('1 more loaded')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Load more' })).not.toBeInTheDocument();
  });

  it('follows the comments of its spaces: a line that got its answer becomes one row, and a new question comes last', async () => {
    const list = vi.spyOn(api, 'list').mockResolvedValue(pageOf([question('q2', 'Ben'), question('q4', 'Dan')]));
    render(page([question('q1', 'Ada'), question('q2', 'Ben')]));

    act(() => emitSocketEvent('community.c1.space.s2', 'space.comment.created', { space_cuid: 's2', page_cuid: 'p9', comment_cuid: 'x' }));

    expect(await screen.findByText('The question of Dan')).toBeInTheDocument();
    expect(list).toHaveBeenCalledWith('c1', { view: 'waiting', space: null, limit: 22, offset: 0 });
    expect(lessons()).toEqual(['Lesson q1', 'Lesson q2', 'Lesson q4']);
    expect(row('q1')).toHaveTextContent('Not in this list any more.');
    expect(reloads()).toContainEqual(['community']);
  });

  it('keeps the words of a person who writes an answer when the thread leaves the list', async () => {
    vi.spyOn(api, 'list').mockResolvedValue(pageOf([]));
    render(page([question('q1', 'Ada')]));
    await userEvent.click(screen.getByRole('button', { name: 'Reply to Ada' }));
    await userEvent.type(screen.getByRole('textbox'), 'You can');

    act(() => emitSocketEvent('user.u1', 'notifications.changed', { notification_cuid: 'n1', community_cuid: 'c1' }));

    expect(await screen.findByText('Not in this list any more.')).toBeInTheDocument();
    expect(screen.getByRole('textbox')).toHaveValue('You can');
    // A colleague can have answered it: the comment is there, and the words go to it
    expect(screen.queryByText(/^The comment that you answer is gone/)).toBeNull();
    expect(screen.getByRole('button', { name: 'Reply' })).toBeInTheDocument();
  });

  it.each(['a press', 'Ctrl+Enter'])(
    'sends the words as a new comment of the lesson when the comment that they answer is gone: %s',
    async (way) => {
      const refusal = {
        ok: false as const,
        status: 422,
        message: 'It does not exist here',
        errors: { parent_cuid: ['It does not exist here'] },
      };
      const create = vi
        .spyOn(knowiiApiClient.communities.comments, 'create')
        .mockResolvedValueOnce(refusal)
        .mockResolvedValue(ok(words('n1', 'Me', 'You can')));
      render(page([question('q1', 'Ada')]));
      await userEvent.click(screen.getByRole('button', { name: 'Reply to Ada' }));
      await userEvent.type(screen.getByRole('textbox'), 'You can');
      await userEvent.click(screen.getByRole('button', { name: 'Reply' }));

      expect(
        await screen.findByText('The comment that you answer is gone. You can send your words as a new comment, or copy them.'),
      ).toBeInTheDocument();
      expect(screen.getByRole('textbox')).toHaveValue('You can');
      expect(screen.getByRole('button', { name: 'Copy the words' })).toBeInTheDocument();
      if (way === 'a press') {
        await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
      } else {
        await userEvent.type(screen.getByRole('textbox'), '{Control>}{Enter}{/Control}');
      }

      expect(create).toHaveBeenLastCalledWith(
        expect.objectContaining({ pageCuid: 'p-q1' }),
        { body: 'You can', parent_cuid: null },
        expect.anything(),
      );
      expect(create).toHaveBeenCalledTimes(2);
      // The same words, so the same key (#1981)
      expect(create.mock.calls[1]?.[2]).toBe(create.mock.calls[0]?.[2]);
      await screen.findByText('Comment posted');
      await waitFor(() => expect(within(row('q1')).getByText('Not in this list any more.').closest('[data-end]')).toHaveFocus());
    },
  );

  it('knows in "All" that a line goes only with its comment', async () => {
    vi.spyOn(api, 'list').mockResolvedValue(pageOf([]));
    render(page([question('q1', 'Ada')], { view: 'all' }));
    await userEvent.click(screen.getByRole('button', { name: 'Reply to Ada' }));
    await userEvent.type(screen.getByRole('textbox'), 'You can');

    act(() => emitSocketEvent('user.u1', 'notifications.changed', { notification_cuid: 'n1', community_cuid: 'c1' }));

    expect(await screen.findByText(/^The comment that you answer is gone\./)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
  });

  it('has the words that were not sent when the person comes back, until "Cancel" (#1589)', async () => {
    const lines = () => page([question('q1', 'Ada'), question('q2', 'Ben')]);
    let view = render(lines());
    await userEvent.click(screen.getByRole('button', { name: 'Reply to Ada' }));
    await userEvent.type(screen.getByRole('textbox'), 'You can');
    view.unmount();

    view = render(lines());
    expect(screen.getAllByRole('textbox')).toHaveLength(1);
    expect(within(card('Ada')).getByRole('textbox')).toHaveValue('You can');
    // A field takes the focus in a timer, after the render
    await act(() => new Promise<void>((done) => setTimeout(done, 0)));
    expect(document.body).toHaveFocus();
    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));
    await waitFor(() => expect(screen.queryByRole('textbox')).toBeNull());
    view.unmount();

    render(lines());
    expect(screen.queryByRole('textbox')).toBeNull();
  });

  it.each([
    ['has the words', true],
    ['shows no field for the words, without the right to answer,', false],
  ])('%s of an answer that is refused when the page is open again (#1589)', async (_what, canReply) => {
    let answer: (value: never) => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockReturnValue(new Promise((resolve) => (answer = resolve)));
    const view = render(page([question('q1', 'Ada')]));
    await userEvent.click(screen.getByRole('button', { name: 'Reply to Ada' }));
    await userEvent.type(screen.getByRole('textbox'), 'You can');
    await userEvent.click(screen.getByRole('button', { name: 'Reply' }));
    view.unmount();

    render(page([question('q1', 'Ada', { can_reply: canReply })]));
    expect(screen.queryByRole('textbox')).toBeNull();
    await act(async () => answer({ ok: false, status: 500, message: 'We could not publish the comment. Try again.', errors: {} } as never));
    if (canReply) {
      expect(screen.getByRole('textbox')).toHaveValue('You can');
    } else {
      expect(screen.queryByRole('textbox')).toBeNull();
    }
  });

  it('shares the words with the comments of the lesson, for one account, while the person can answer (#1589)', async () => {
    const { unmount } = render(page([question('q1', 'Ada')]));
    await userEvent.click(screen.getByRole('button', { name: 'Reply to Ada' }));
    await userEvent.type(screen.getByRole('textbox'), 'You can');
    unmount();
    const under = (account: string) =>
      textsOf(account, { communityCuid: 'c1', communitySlug: 'atlas', cuid: 'p-q1', spaceCuid: 's1' }).reply('q1')?.get();
    expect(under('u1')).toBe('You can');
    expect(under('u2')).toBeUndefined();

    // The answers of the lesson were turned off meanwhile
    const closed = render(page([question('q1', 'Ada', { can_reply: false })]));
    expect(screen.queryByRole('textbox')).toBeNull();
    closed.unmount();

    // The person can open the course no more
    render(page([question('q1', 'Ada')])).unmount();
    forgetTextsOfClosedSpaces('c1', new Set(['s2']));
    render(page([question('q1', 'Ada')]));
    expect(screen.queryByRole('textbox')).toBeNull();
  });

  it('drops an update that the server gave before an act of the person', async () => {
    let give: (value: Awaited<ReturnType<typeof api.list>>) => void = () => undefined;
    vi.spyOn(api, 'list').mockReturnValue(new Promise((resolve) => (give = resolve)));
    vi.spyOn(api, 'settle').mockResolvedValue(ok(question('q1', 'Ada', { waiting: false, settled: true })));
    render(page([question('q1', 'Ada')]));
    act(() => emitSocketEvent('community.c1.space.s1', 'space.comment.created', { space_cuid: 's1', page_cuid: 'p9', comment_cuid: 'x' }));

    await userEvent.click(screen.getByRole('button', { name: 'No answer needed: Ada' }));
    await screen.findByRole('button', { name: /^Undo/ });
    await act(async () => give(pageOf([question('q1', 'Ada')])));

    expect(row('q1')).toHaveTextContent('No answer needed. Comment by Ada.');
  });

  it('says in "All" who answered, and offers the new lines instead of moving the others', async () => {
    vi.spyOn(api, 'list').mockResolvedValue(pageOf([question('q9', 'Eve'), question('q1', 'Ada'), question('q0', 'Old')]));
    render(
      page(
        [
          question('q1', 'Ada'),
          question('q2', 'Ben', { waiting: false, replies_count: 1, answered_by_team: true }),
          question('q3', 'Cleo', { waiting: false, replies_count: 1 }),
          question('q4', 'Dan', { waiting: false, settled: true }),
          question('q5', 'Finn', { waiting: false, can_reply: false }),
        ],
        { view: 'all', nextOffset: 20 },
      ),
    );

    expect(card('Ada')).toHaveTextContent('No answer yet');
    expect(card('Ben')).toHaveTextContent('The team answered');
    expect(card('Cleo')).toHaveTextContent('A member answered');
    expect(card('Dan')).toHaveTextContent('No answer needed');
    expect(within(card('Dan')).getByRole('button', { name: /^Undo/ })).toBeInTheDocument();
    expect(within(card('Ben')).queryByRole('button', { name: /^No answer needed/ })).not.toBeInTheDocument();
    // The comments of its lesson are off
    expect(within(card('Finn')).queryByRole('button')).not.toBeInTheDocument();

    act(() => emitSocketEvent('community.c1.space.s1', 'space.comment.created', { space_cuid: 's1', page_cuid: 'p9', comment_cuid: 'x' }));
    const show = await screen.findByRole('button', { name: 'Show 1 new comment' });
    expect(screen.queryByText('The question of Eve')).not.toBeInTheDocument();
    await userEvent.click(within(card('Ada')).getByRole('button', { name: 'Reply to Ada' }));
    await userEvent.type(screen.getByRole('textbox'), 'You can');

    await userEvent.click(show);

    await waitFor(() => expect(screen.getByRole('link', { name: 'Lesson q9' })).toHaveFocus());
    expect(card('Eve').closest('li')).toBe(card('Ada').closest('ul')?.firstElementChild);
    // The words of an answer stay
    expect(screen.getByRole('textbox')).toHaveValue('You can');
  });

  it('starts again with another filter, and gives "Reply" only while the comments are on', () => {
    const { rerender } = render(page([question('q1', 'Ada')]));
    rerender(page([question('q2', 'Ben', { waiting: false, settled: true, can_reply: false })], { view: 'all', space: 's2' }));

    expect(screen.queryByText('The question of Ada')).not.toBeInTheDocument();
    expect(within(card('Ben')).getByRole('button', { name: /^Undo/ })).toBeInTheDocument();
    expect(within(card('Ben')).queryByRole('button', { name: /^Reply/ })).not.toBeInTheDocument();
  });

  it('gives the focus to the last line when "Load more" finds nothing new', async () => {
    vi.spyOn(api, 'list').mockResolvedValue(pageOf([question('q1', 'Ada'), question('q2', 'Ben')]));
    render(page([question('q1', 'Ada'), question('q2', 'Ben')], { nextOffset: 20 }));

    await userEvent.click(screen.getByRole('button', { name: 'Load more' }));

    await waitFor(() => expect(screen.getByRole('link', { name: 'Lesson q2' })).toHaveFocus());
  });

  it('loads the list again after a lost connection', async () => {
    const list = vi.spyOn(api, 'list').mockResolvedValue(pageOf([question('q1', 'Ada')]));
    render(page([question('q1', 'Ada')]));
    act(() => emitConnectionState('connected', 'unavailable'));
    expect(list).not.toHaveBeenCalled();

    act(() => emitConnectionState('unavailable', 'connected'));
    await waitFor(() => expect(list).toHaveBeenCalledOnce());
  });

  it('hears nothing of another community, and loads the number once for many comments', async () => {
    const list = vi.spyOn(api, 'list').mockResolvedValue(pageOf([question('q1', 'Ada')]));
    render(page([question('q1', 'Ada')]));
    act(() => emitSocketEvent('user.u1', 'notifications.changed', { notification_cuid: 'n1', community_cuid: 'other' }));
    expect(list).not.toHaveBeenCalled();

    act(() => {
      for (const comment of ['x', 'y', 'z']) {
        emitSocketEvent('community.c1.space.s1', 'space.comment.created', { space_cuid: 's1', page_cuid: 'p9', comment_cuid: comment });
      }
    });
    await waitFor(() => expect(list).toHaveBeenCalledOnce());
    expect(reloads()).toEqual([['community']]);
  });

  it('chooses one course, keeps the view, and names spaces when one is not a course', async () => {
    const { rerender } = render(page([question('q1', 'Ada')], { view: 'all' }));
    const tabs = screen.getByRole('navigation', { name: 'Lesson comments by state' });
    expect(within(tabs).getByRole('link', { name: 'All' })).toHaveAttribute('aria-current', 'page');
    expect(within(tabs).getByRole('link', { name: 'No answer yet' })).toHaveAttribute('href', '/lesson-comments.index/atlas');

    await userEvent.click(screen.getByLabelText('Course'));
    await userEvent.click(await screen.findByRole('option', { name: 'Reading course' }));
    expect(vi.mocked(router.visit).mock.calls[0]?.[0]).toBe('/lesson-comments.index/atlas/view=all/space=s2');

    rerender(page([], { spaces: [spaces[0]!, { cuid: 's3', name: 'Handbook', emoji: '', type: 'pages' }] }));
    expect(screen.getByLabelText('Space')).toBeInTheDocument();
    rerender(page([], { spaces: [spaces[0]!] }));
    expect(screen.queryByLabelText(/^(Course|Space)$/)).not.toBeInTheDocument();
  });
});
