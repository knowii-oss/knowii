import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { MockInstance } from 'vitest';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Comment, CommentPage, Community } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { startHistoryMoves } from '../../history-moves';
import { emitSocketEvent } from '@/test-utils/fake-echo';
import { WithModerationRules } from '@/test-utils/moderation-rules';
import { Toaster } from '@/Components/ui';
import { CommentSection } from './CommentSection';

const shared = vi.hoisted(() => ({ notifications: null as unknown }));
vi.mock('@/Components/Notifications/NotificationsProvider', async (original) => ({
  ...(await original<object>()),
  useNotificationsOptional: () => shared.notifications,
}));

const PAGE = 4;
const subject = { communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' };
const api = knowiiApiClient.communities.comments;

const row = (cuid: string, parent: string | null = null): Comment => ({
  cuid,
  body: cuid,
  body_html: `<p>Text of ${cuid}</p>`,
  edited_at: null,
  deleted_at: null,
  author: { cuid: 'ada', name: 'Ada', username: 'ada' },
  parent_cuid: parent,
  replies: [],
  created_at: new Date('2026-12-20T10:00:00Z'),
  updated_at: new Date('2026-12-20T10:00:00Z'),
});

// The comments of the server, in the order of the page. The thread b goes over the pages 2 and 3
const threadsOf = (count: number) => Array.from({ length: count }, (_, index) => row(`z${index + 1}`));
let rows: Comment[] = [];

/**
 * The page of the server: a page that starts inside a thread has its top-level comment again
 */
function pageAt(offset: number, limit = PAGE): CommentPage {
  const size = Math.min(limit, PAGE);
  const items: Comment[] = [];
  for (const one of rows.slice(offset, offset + size)) {
    const thread = one.parent_cuid ?? one.cuid;
    const known = items.find(({ cuid }) => cuid === thread);
    const top = known ?? { ...(rows.find(({ cuid }) => cuid === thread) as Comment), replies: [] };
    if (!known) {
      items.push(top);
    }
    if (one.parent_cuid !== null) {
      top.replies?.push(one);
    }
  }
  const next = offset + size;
  return {
    items,
    pagination: {
      limit: size,
      offset,
      previousOffset: null,
      nextOffset: next < rows.length ? next : null,
      currentPage: 1,
      pageCount: 1,
      totalCount: rows.length,
    },
    unseenNotifications: [],
  };
}

const shown = () => screen.getAllByRole('article').map(({ id }) => id.replace('comment-', ''));
const goTo = (cuid: string) => window.history.replaceState(null, '', `/community/c/space/s/post/p#comment-${cuid}`);
const between = () => screen.queryByRole('button', { name: 'Load the comments in between' });
const more = () => screen.queryByRole('button', { name: 'Load more comments' });

let list: MockInstance<typeof api.list>;
let pageOf: MockInstance<typeof api.pageOf>;
const scroll = vi.fn();

function open(onCommentsChange = vi.fn()) {
  const first = pageAt(0);
  render(
    <AppDataProvider>
      <CommentSection
        readers={null}
        community={{ cuid: 'community', name: 'Tests', slug: 'tests', is_member: true } as Community}
        subject={subject}
        initialComments={first.items}
        initialPagination={first.pagination}
        currentUserCuid="ada"
        canComment={true}
        canModerate={false}
        onCommentsChange={onCommentsChange}
      />
      <Toaster />
    </AppDataProvider>,
    { wrapper: WithModerationRules },
  );
}

/**
 * The answer about the page of a comment waits for the returned function
 */
function holdPageOf() {
  let answer: () => void = () => undefined;
  pageOf.mockImplementation(
    (_subject, cuid) =>
      new Promise((resolve) => {
        const index = rows.findIndex((one) => one.cuid === cuid);
        answer = () =>
          resolve(
            index === -1
              ? { ok: false, status: 404, message: 'Not found', errors: {} }
              : { ok: true, message: '', data: pageAt(Math.floor(index / PAGE) * PAGE) },
          );
      }),
  );
  return () => act(async () => answer());
}

beforeEach(() => {
  // The page of a test comes from the server, also after a test with "Back"
  startHistoryMoves();
  Element.prototype.scrollIntoView = scroll;
  window.localStorage.clear();
  window.history.replaceState(null, '', '/community/c/space/s/post/p');
  // Pages: a a1 a2 b | b1 b2 b3 b4 | b5 b6 c d | z1 z2 z3 z4 | z5
  rows = [
    row('a'),
    row('a1', 'a'),
    row('a2', 'a'),
    row('b'),
    ...[1, 2, 3, 4, 5, 6].map((number) => row(`b${number}`, 'b')),
    row('c'),
    row('d'),
    ...threadsOf(5),
  ];
  list = vi
    .spyOn(api, 'list')
    .mockImplementation((_subject, offset = 0, limit) => Promise.resolve({ ok: true, message: '', data: pageAt(offset, limit) }));
  pageOf = vi.spyOn(api, 'pageOf').mockImplementation((_subject, cuid) => {
    const index = rows.findIndex((one) => one.cuid === cuid);
    return Promise.resolve(
      index === -1
        ? { ok: false, status: 404, message: 'Not found', errors: {} }
        : { ok: true, message: '', data: pageAt(Math.floor(index / PAGE) * PAGE) },
    );
  });
});
afterEach(() => {
  vi.restoreAllMocks();
  scroll.mockClear();
  shared.notifications = null;
});

describe('a link to a comment of a later page (ADR 0073)', () => {
  it('loads its page with one request', async () => {
    goTo('d');
    open();

    await waitFor(() => expect(document.getElementById('comment-d')).toHaveFocus());
    expect(pageOf).toHaveBeenCalledExactlyOnceWith(subject, 'd');
    expect(list).not.toHaveBeenCalled();
    expect(shown()).toEqual(['a', 'a1', 'a2', 'b', 'b5', 'b6', 'c', 'd']);
    expect(screen.getByRole('heading', { name: '17 comments' })).toBeInTheDocument();
  });

  it('then gets each other comment once, in its place', async () => {
    goTo('d');
    open();
    await waitFor(() => expect(document.getElementById('comment-d')).toHaveFocus());

    // The hole of the page 2, then the pages after the comment
    await userEvent.click(between() as HTMLElement);
    await waitFor(() => expect(document.getElementById('comment-b1')).toHaveFocus());
    expect(between()).not.toBeInTheDocument();
    expect(list).toHaveBeenLastCalledWith(subject, 4);
    await userEvent.click(more() as HTMLElement);
    await waitFor(() => expect(document.getElementById('comment-z1')).toHaveFocus());
    await userEvent.click(more() as HTMLElement);
    await waitFor(() => expect(more()).not.toBeInTheDocument());
    const loaded = shown();
    expect([...loaded].sort()).toEqual(rows.map(({ cuid }) => cuid).sort());
    expect(loaded.filter((cuid) => !/^b\d/.test(cuid))).toEqual(rows.map(({ cuid }) => cuid).filter((cuid) => !/^b\d/.test(cuid)));
    expect(loaded.filter((cuid) => /^b\d/.test(cuid))).toEqual(['b1', 'b2', 'b3', 'b4', 'b5', 'b6']);
  });

  it('has one element with its anchor while pages are left', async () => {
    goTo('d');
    const answer = holdPageOf();
    open();
    expect(document.getElementById('comment-d')).toContainElement(more());

    await answer();

    expect(document.querySelectorAll('#comment-d')).toHaveLength(1);
    expect(document.getElementById('comment-d')).toHaveAccessibleName('Comment by Ada');
    expect(more()).toBeInTheDocument();
  });

  it('has one element with the anchor of a third page while two buttons can load comments', async () => {
    startHistoryMoves();
    goTo('d');
    open();
    await waitFor(() => expect(document.getElementById('comment-d')).toHaveFocus());
    const answer = holdPageOf();

    act(() => {
      goTo('z5');
      window.dispatchEvent(new PopStateEvent('popstate'));
      window.dispatchEvent(new HashChangeEvent('hashchange'));
    });

    expect(more()).toBeInTheDocument();
    expect(document.querySelectorAll('#comment-z5')).toHaveLength(1);
    expect(document.getElementById('comment-z5')).toContainElement(between());
    await answer();
    expect(document.getElementById('comment-z5')).toHaveAccessibleName('Comment by Ada');
  });

  it('says that comments are not loaded while there is a hole, also with the last comment on the screen', async () => {
    const registerCommentPages = vi.fn();
    shared.notifications = { registerCommentPages, seeLines: vi.fn() };
    const onCommentsChange = vi.fn();
    goTo('z5');
    open(onCommentsChange);

    await waitFor(() => expect(document.getElementById('comment-z5')).toHaveFocus());

    expect(more()).not.toBeInTheDocument();
    expect(onCommentsChange).toHaveBeenLastCalledWith(expect.anything(), false, 17);
    expect(registerCommentPages).toHaveBeenLastCalledWith(expect.any(Function));
  });

  it('does not move for the answer of an older "#"', async () => {
    goTo('d');
    const answer = holdPageOf();
    open();
    act(() => {
      goTo('a1');
      window.dispatchEvent(new HashChangeEvent('hashchange'));
    });
    expect(document.getElementById('comment-a1')).toHaveFocus();
    scroll.mockClear();

    await answer();

    expect(document.getElementById('comment-a1')).toHaveFocus();
    expect(scroll).not.toHaveBeenCalled();
  });

  it('loads the comments again one time after the events that come during a load, and shows the newest answer', async () => {
    open();
    const answers: (() => void)[] = [];
    list.mockImplementation((_subject, offset = 0, limit) => {
      const data = pageAt(offset, limit);
      return new Promise((resolve) => answers.push(() => resolve({ ok: true, message: '', data })));
    });
    const event = () =>
      act(() => emitSocketEvent('community.community.space.space', 'space.comment.created', { space_cuid: 'space', post_cuid: 'post' }));

    event();
    rows.splice(1, 0, row('a0', 'a'));
    event();
    event();
    expect(answers).toHaveLength(1);

    await act(async () => answers[0]?.());
    expect(shown()).not.toContain('a0');
    expect(answers).toHaveLength(2);
    await act(async () => answers[1]?.());
    expect(shown()).toContain('a0');
    expect(answers).toHaveLength(2);

    // The next event loads again
    event();
    expect(answers).toHaveLength(3);
  });

  it('keeps it on the screen when a live update adds comments before it, and loads only what the page shows', async () => {
    goTo('z4');
    open();
    await waitFor(() => expect(document.getElementById('comment-z4')).toHaveFocus());
    rows.splice(1, 0, row('a0', 'a'));

    act(() => emitSocketEvent('community.community.space.space', 'space.comment.created', { space_cuid: 'space', post_cuid: 'post' }));

    await waitFor(() => expect(shown()).toContain('a0'));
    expect(shown()).toEqual(['a', 'a0', 'a1', 'a2', 'd', 'z1', 'z2', 'z3', 'z4']);
    expect(document.getElementById('comment-z4')).toHaveFocus();
    expect(list.mock.calls.map(([, offset, limit]) => [offset, limit])).toEqual([
      [0, 4],
      [12, 5],
      [16, 1],
    ]);
  });

  it('keeps the first comment of its page when a live update takes a comment before it', async () => {
    goTo('z1');
    open();
    await waitFor(() => expect(document.getElementById('comment-z1')).toHaveFocus());
    rows.splice(1, 1);

    act(() => emitSocketEvent('community.community.space.space', 'space.comment.deleted', { space_cuid: 'space', post_cuid: 'post' }));

    await waitFor(() => expect(shown()).not.toContain('a1'));
    expect(shown()).toContain('z1');
  });

  it('adds an own reply once, at the end of a thread that goes over the hole', async () => {
    goTo('d');
    open();
    await waitFor(() => expect(document.getElementById('comment-d')).toHaveFocus());
    vi.spyOn(api, 'create').mockResolvedValue({ ok: true, message: '', data: row('own', 'b') });

    await userEvent.click(document.querySelector('#comment-b [data-opens="reply"]') as HTMLElement);
    await userEvent.type(screen.getByRole('textbox', { name: 'Reply to Ada' }), 'Hello');
    await userEvent.click(screen.getAllByRole('button', { name: 'Reply' }).at(-1) as HTMLElement);

    await waitFor(() => expect(document.getElementById('comment-own')).toHaveFocus());
    expect(shown()).toEqual(['a', 'a1', 'a2', 'b', 'b5', 'b6', 'own', 'c', 'd']);
  });

  it('opens the closed thread of a new "#" before Inertia hears of it', () => {
    window.localStorage.setItem('knowii:collapsed-comments:post', JSON.stringify(['a']));
    startHistoryMoves();
    open();
    let found: Element | null = null;
    const asInertia = () => {
      found = document.getElementById('comment-a1');
    };
    window.addEventListener('popstate', asInertia);
    expect(document.getElementById('comment-a1')).toBeNull();

    goTo('a1');
    window.dispatchEvent(new PopStateEvent('popstate'));
    window.removeEventListener('popstate', asInertia);

    expect(found).toHaveAccessibleName('Comment by Ada');
  });
});

describe('a link to a comment that is not there', () => {
  it('says it politely with the heading of the comments in view, and keeps the focus', async () => {
    goTo('gone');
    open();
    const status = document.querySelector('section[aria-labelledby="comments-title"] > [role="status"]');
    expect(status).toBeEmptyDOMElement();

    await waitFor(() => expect(status).toHaveTextContent('This comment is no longer here.'));
    // The move comes a moment after the words
    await waitFor(() => expect(scroll.mock.contexts).toEqual([screen.getByRole('heading', { name: '17 comments' })]));
    // The "#" of the address has its element next to the heading, and not at the end of the comments
    expect([...document.querySelectorAll('#comment-gone')]).toEqual([status]);
    expect(document.body).toHaveFocus();
    expect(pageOf).toHaveBeenCalledTimes(1);
    expect(list).not.toHaveBeenCalled();
  });

  it('says nothing of the kind when the request fails: the comment may be there', async () => {
    goTo('d');
    pageOf.mockResolvedValue({ ok: false, status: 0, message: 'Failed to load the comments.', errors: {} });
    open();

    expect(await screen.findByText('Failed to load the comments.')).toBeInTheDocument();
    expect(screen.queryByText('This comment is no longer here.')).not.toBeInTheDocument();
    expect(more()).toBeInTheDocument();
  });

  it('takes the words away with the next "#"', async () => {
    startHistoryMoves();
    goTo('gone');
    open();
    await screen.findByText('This comment is no longer here.');

    act(() => {
      goTo('a1');
      window.dispatchEvent(new PopStateEvent('popstate'));
    });

    expect(screen.queryByText('This comment is no longer here.')).not.toBeInTheDocument();
  });
});

describe('a person who does something while the page waits', () => {
  const field = () => screen.getByRole('textbox', { name: 'Write a comment' });

  it.each<[string, () => unknown]>([
    ['types', () => userEvent.keyboard('Hello')],
    ['presses', () => userEvent.click(field())],
    ['scrolls with the wheel', () => window.dispatchEvent(new Event('wheel'))],
    ['scrolls with a finger', () => window.dispatchEvent(new Event('touchmove'))],
  ])('%s: the comment of the link comes in its open thread, without a move', async (_name, move) => {
    window.localStorage.setItem('knowii:collapsed-comments:post', JSON.stringify(['d']));
    goTo('d');
    const answer = holdPageOf();
    open();
    act(() => field().focus());
    await act(async () => {
      await move();
    });

    await answer();

    expect(screen.getByText('Text of d')).toBeInTheDocument();
    expect(field()).toHaveFocus();
    expect(scroll).not.toHaveBeenCalled();
  });

  it('types: the words about a comment that is not there come without a move', async () => {
    goTo('gone');
    const answer = holdPageOf();
    open();
    await userEvent.type(field(), 'Hello');

    await answer();

    expect(screen.getByText('This comment is no longer here.')).toBeInTheDocument();
    expect(field()).toHaveFocus();
    expect(scroll).not.toHaveBeenCalled();
  });

  it('types: "Load more comments" does not take the focus', async () => {
    open();
    let answer: () => void = () => undefined;
    list.mockImplementation(
      (_subject, offset = 0) => new Promise((resolve) => (answer = () => resolve({ ok: true, message: '', data: pageAt(offset) }))),
    );
    await userEvent.click(more() as HTMLElement);
    await userEvent.type(field(), 'Hello');

    await act(async () => answer());

    expect(screen.getByText('Text of b1')).toBeInTheDocument();
    expect(field()).toHaveFocus();
  });
});
