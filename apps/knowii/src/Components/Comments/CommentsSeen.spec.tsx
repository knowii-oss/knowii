import type { MockInstance } from 'vitest';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Comment, Community } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { NotificationsProvider } from '@/Components/Notifications/NotificationsProvider';
import { emitSocketEvent } from '@/test-utils/fake-echo';
import { WithModerationRules } from '@/test-utils/moderation-rules';
import { makeNotification, page, spyOnNotificationApi } from '@/test-utils/notifications';
import { CommentSection } from './CommentSection';

const shared = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a>,
  usePage: () => ({ props: shared.props, url: '/' }),
}));
vi.mock('ziggy-js', () => ({
  useRoute: () => (name: string, params: Record<string, string>) => `/${name}/${Object.values(params).join('/')}`,
}));

const now = new Date();
const comment = (cuid: string): Comment => ({
  cuid,
  body: cuid,
  body_html: `<p>${cuid}</p>`,
  edited_at: null,
  deleted_at: null,
  author: { cuid: 'bob', name: 'Bob', username: 'bob' },
  parent_cuid: null,
  replies: [],
  created_at: now,
  updated_at: now,
});

const pagination = (nextOffset: number | null) => ({
  limit: 100,
  offset: 0,
  previousOffset: null,
  nextOffset,
  currentPage: 1,
  pageCount: 2,
  totalCount: 2,
});

const at = '2026-12-20T10:00:00Z';
const line = (cuid: string) => ({ cuid, updated_at: at });

function setVisibility(state: 'visible' | 'hidden') {
  Object.defineProperty(document, 'visibilityState', { value: state, configurable: true });
  document.dispatchEvent(new Event('visibilitychange'));
}

/**
 * The page of a post with two pages of one comment. The line of the first page is `first-<name>`, the one of the second page
 * is `second-<name>`: each test has its own names, because the client marks each state of a line once
 */
describe('the lines of the comments that the page shows are seen (#1853)', () => {
  let api: ReturnType<typeof spyOnNotificationApi>;
  let list: MockInstance<typeof knowiiApiClient.communities.comments.list>;
  let pageOf: MockInstance<typeof knowiiApiClient.communities.comments.pageOf>;

  // The member goes to another page: the provider stays
  let leave: () => void = () => undefined;

  const open = async (name: string, nextOffset: number | null = 1) => {
    shared.props = { communityCount: 1, auth: { user: { cuid: 'u1' } }, unseenNotifications: [line(`first-${name}`)] };
    list.mockImplementation((_subject, offset = 0) =>
      Promise.resolve({
        ok: true,
        message: '',
        data:
          offset === 0
            ? { items: [comment('c1')], pagination: pagination(1), unseenNotifications: [line(`first-${name}`), line(`new-${name}`)] }
            : { items: [comment('c2')], pagination: pagination(null), unseenNotifications: [line(`second-${name}`)] },
      }),
    );
    pageOf.mockResolvedValue({
      ok: true,
      message: '',
      data: { items: [comment('c2')], pagination: { ...pagination(null), offset: 1 }, unseenNotifications: [line(`second-${name}`)] },
    });
    const application = (content: React.ReactNode) => (
      <AppDataProvider>
        <NotificationsProvider userCuid="u1">{content}</NotificationsProvider>
      </AppDataProvider>
    );
    const { rerender } = render(
      application(
        <CommentSection
          readers={null}
          community={{ cuid: 'community', name: 'Tests', slug: 'tests', is_member: true } as Community}
          subject={{ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }}
          initialComments={[comment('c1')]}
          initialPagination={pagination(nextOffset)}
          currentUserCuid="u1"
          canComment={true}
          canModerate={false}
        />,
      ),
      { wrapper: WithModerationRules },
    );
    leave = () => rerender(application(null));
    await waitFor(() => expect(api.count).toHaveBeenCalled());
  };
  const arrive = async () => {
    const arrival = makeNotification('n1');
    api.list.mockResolvedValue(page([arrival]));
    act(() => emitSocketEvent('user.u1', 'notifications.changed', { notification_cuid: 'n1', community_cuid: 'c1' }));
    await waitFor(() => expect(api.list).toHaveBeenCalled());
    return arrival;
  };

  beforeEach(() => {
    Element.prototype.scrollIntoView = vi.fn();
    window.localStorage.clear();
    setVisibility('visible');
    window.history.replaceState(null, '', '/posts.show/knowii/open/post-n1');
    api = spyOnNotificationApi();
    list = vi.spyOn(knowiiApiClient.communities.comments, 'list');
    pageOf = vi.spyOn(knowiiApiClient.communities.comments, 'pageOf');
  });
  afterEach(() => {
    vi.restoreAllMocks();
    setVisibility('visible');
  });

  it('marks the lines of a later page once "Load more comments" shows it, and loads the number again', async () => {
    await open('more');
    await waitFor(() => expect(api.seen).toHaveBeenCalledExactlyOnceWith(['first-more'], { 'first-more': at }));
    const counts = api.count.mock.calls.length;

    await userEvent.click(screen.getByRole('button', { name: 'Load more comments' }));

    await waitFor(() => expect(api.seen).toHaveBeenLastCalledWith(['second-more'], { 'second-more': at }));
    expect(api.seen).toHaveBeenCalledTimes(2);
    await waitFor(() => expect(api.count.mock.calls.length).toBeGreaterThan(counts));
  });

  it('marks the line of a comment of a later page that the address names', async () => {
    window.history.replaceState(null, '', '/posts.show/knowii/open/post-n1?comment=c2');

    await open('link');

    await waitFor(() => expect(document.getElementById('comment-c2')).toHaveFocus());
    await waitFor(() => expect(api.seen).toHaveBeenLastCalledWith(['second-link'], { 'second-link': at }));
  });

  it('keeps the lines of a later page new in a hidden tab, until the member comes back', async () => {
    await open('hidden');
    await waitFor(() => expect(api.seen).toHaveBeenCalledTimes(1));
    act(() => setVisibility('hidden'));
    await userEvent.click(screen.getByRole('button', { name: 'Load more comments' }));
    await screen.findByText('c2');
    expect(api.seen).toHaveBeenCalledTimes(1);

    act(() => setVisibility('visible'));

    await waitFor(() => expect(api.seen).toHaveBeenLastCalledWith(['second-hidden'], { 'second-hidden': at }));
  });

  it('asks which lines it shows when a line comes and a later page is not loaded', async () => {
    await open('arrival');
    await waitFor(() => expect(api.seen).toHaveBeenCalledTimes(1));

    await arrive();

    // The new line can be about a comment of the later page: only the lines of the first page are seen
    await waitFor(() => expect(api.seen).toHaveBeenLastCalledWith(['new-arrival'], { 'new-arrival': at }));
    expect(list).toHaveBeenCalledExactlyOnceWith({ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }, 0, 1);
    expect(api.seen).toHaveBeenCalledTimes(2);
  });

  it('marks a line that comes at once when the page shows every comment', async () => {
    await open('whole', null);
    await waitFor(() => expect(api.seen).toHaveBeenCalledTimes(1));

    const arrival = await arrive();

    await waitFor(() => expect(api.seen).toHaveBeenLastCalledWith(['n1'], { n1: arrival.updated_at.toISOString() }));
    expect(list).not.toHaveBeenCalled();
  });

  it('marks a line that comes at once after "Load more comments" showed the last page', async () => {
    await open('last');
    await userEvent.click(screen.getByRole('button', { name: 'Load more comments' }));
    await waitFor(() => expect(api.seen).toHaveBeenLastCalledWith(['second-last'], { 'second-last': at }));
    list.mockClear();

    const arrival = await arrive();

    await waitFor(() => expect(api.seen).toHaveBeenLastCalledWith(['n1'], { n1: arrival.updated_at.toISOString() }));
    expect(list).not.toHaveBeenCalled();
  });

  it('loads no comments for a line that comes after the member left them', async () => {
    await open('left');
    await waitFor(() => expect(api.seen).toHaveBeenCalledTimes(1));
    leave();

    const arrival = await arrive();

    await waitFor(() => expect(api.seen).toHaveBeenLastCalledWith(['n1'], { n1: arrival.updated_at.toISOString() }));
    expect(list).not.toHaveBeenCalled();
  });

  it.each<[string, () => void | Promise<void>]>([
    ['"Load more comments"', () => userEvent.click(screen.getByRole('button', { name: 'Load more comments' }))],
    [
      'a link to a comment of a later page',
      () => {
        window.location.hash = '#comment-c2';
      },
    ],
    [
      'a live update',
      () => {
        emitSocketEvent('community.community.space.space', 'space.comment.created', { space_cuid: 'space', post_cuid: 'post' });
      },
    ],
  ])('keeps the lines new when the answer comes after the member left the page: %s', async (name, start) => {
    await open(`late-${name}`);
    await waitFor(() => expect(api.seen).toHaveBeenCalledTimes(1));
    let answer: () => void = () => undefined;
    const data = { items: [comment('c2')], pagination: pagination(null), unseenNotifications: [line(`late-line-${name}`)] };
    const late = new Promise<Awaited<ReturnType<typeof knowiiApiClient.communities.comments.list>>>((resolve) => {
      answer = () => resolve({ ok: true, message: '', data });
    });
    list.mockReturnValue(late);
    pageOf.mockReturnValue(late);
    await act(async () => start());
    await waitFor(() => expect(list.mock.calls.length + pageOf.mock.calls.length).toBe(1));

    leave();
    await act(async () => answer());

    expect(api.seen).toHaveBeenCalledTimes(1);
  });

  it('marks more lines than one request can hold in parts of 100', async () => {
    await open('many');
    await waitFor(() => expect(api.seen).toHaveBeenCalledTimes(1));
    const lines = Array.from({ length: 150 }, (_, number) => line(`many-${number}`));
    list.mockResolvedValue({
      ok: true,
      message: '',
      data: { items: [comment('c2')], pagination: pagination(null), unseenNotifications: lines },
    });

    await userEvent.click(screen.getByRole('button', { name: 'Load more comments' }));

    await waitFor(() => expect(api.seen).toHaveBeenCalledTimes(3));
    expect(api.seen.mock.calls.slice(1).map(([cuids]) => cuids)).toEqual([
      lines.slice(0, 100).map(({ cuid }) => cuid),
      lines.slice(100).map(({ cuid }) => cuid),
    ]);
  });

  it('sends the lines again at the next return to the tab when one of the parts failed', async () => {
    await open('parts');
    await waitFor(() => expect(api.seen).toHaveBeenCalledTimes(1));
    const lines = Array.from({ length: 150 }, (_, number) => line(`parts-${number}`));
    list.mockResolvedValue({
      ok: true,
      message: '',
      data: { items: [comment('c2')], pagination: pagination(null), unseenNotifications: lines },
    });
    api.seen.mockResolvedValueOnce({ ok: false, message: 'Failed', errors: {} } as never);
    await userEvent.click(screen.getByRole('button', { name: 'Load more comments' }));
    await waitFor(() => expect(api.seen).toHaveBeenCalledTimes(3));

    await act(async () => setVisibility('visible'));

    expect(api.seen).toHaveBeenCalledTimes(5);
  });
});
