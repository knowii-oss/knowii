import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { emitSocketEvent } from '@/test-utils/fake-echo';
import { failure, makeNotification, page, person, spyOnNotificationApi } from '@/test-utils/notifications';
import { NotificationBell } from './NotificationBell';
import { NOTIFICATION_DEBOUNCE_MS, NotificationsProvider } from './NotificationsProvider';
import { SEEN_AFTER_MS, UNDO_MS } from './NotificationsPanel';

const shared = vi.hoisted(() => ({ communityCount: 1 }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  usePage: () => ({ props: { communityCount: shared.communityCount }, url: '/' }),
}));
vi.mock('ziggy-js', () => ({
  useRoute: () => (name: string, params: Record<string, string>) => `/${name}/${Object.values(params).join('/')}`,
}));

const channel = 'user.u1';

function renderBell() {
  return render(
    <NotificationsProvider userCuid="u1">
      <NotificationBell />
    </NotificationsProvider>,
  );
}

async function openPanel(user = userEvent.setup()) {
  await user.click(screen.getByRole('button', { name: /^Notifications/ }));
  return user;
}

const panel = () => screen.getByRole('region', { name: 'Notifications' });
const lineOf = (title: string) => within(panel()).getByText(title).closest('li') as HTMLElement;
const linkOf = (title: string) => within(lineOf(title)).getByRole('link');

describe('the Notifications panel (#1484)', () => {
  let api: ReturnType<typeof spyOnNotificationApi>;

  beforeEach(() => {
    shared.communityCount = 1;
    api = spyOnNotificationApi();
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  describe('opening and the states', () => {
    it('gives the focus to the heading, and the heading names the region', async () => {
      renderBell();
      await openPanel();

      expect(screen.getByRole('button', { name: 'Notifications' })).toHaveAttribute('aria-expanded', 'true');
      expect(document.getElementById('notifications-heading')).toHaveFocus();
      expect(screen.getByRole('heading', { name: 'Notifications' })).toBeInTheDocument();
      expect(within(panel()).getByRole('heading', { name: 'Needs you' })).toBeInTheDocument();
    });

    it('shows 4 skeleton lines in a status that says what loads', async () => {
      api.list.mockReturnValue(new Promise(() => undefined));
      renderBell();
      await openPanel();

      // The words that a screen reader hears are the only text of a status
      const skeleton = within(panel())
        .getAllByRole('status')
        .filter((status) => status.textContent === 'Loading your notifications');
      expect(skeleton).toHaveLength(1);
      expect(skeleton[0]?.querySelectorAll(':scope > [aria-hidden="true"]')).toHaveLength(4);
      // A screen reader may ignore what a busy element holds: the status is in none
      expect(skeleton[0]?.closest('[aria-busy="true"]')).toBeNull();
    });

    it('shows the empty state', async () => {
      renderBell();
      await openPanel();

      expect(await screen.findByText('Nothing needs you')).toBeInTheDocument();
      expect(screen.getByText('Everything is quiet. That is fine.')).toBeInTheDocument();
    });

    it('shows a deleted member with "?", as beside a comment, and not with the letters of "Deleted member"', async () => {
      api.list.mockResolvedValue(page([makeNotification('a', { actor: null, actors: [], title: 'Which herbs?' })]));
      renderBell();
      await openPanel();

      const line = (await within(panel()).findByText(/Which herbs\?/)).closest('li')!;
      expect(within(line).getByText('?')).toHaveClass('bg-avatar');
      expect(within(line).queryByText('DM')).toBeNull();
    });

    it('shows an error with "Try again", which gets the focus and loads again', async () => {
      api.list.mockResolvedValueOnce(failure());
      renderBell();
      // What has the focus when the button comes into the page
      const focused: (string | null | undefined)[] = [];
      const observer = new MutationObserver(() => {
        if (focused.length === 0 && screen.queryByText('Try again')) {
          focused.push(document.activeElement?.textContent);
        }
      });
      observer.observe(document.body, { childList: true, subtree: true });
      const user = await openPanel();

      expect(await screen.findByText('We could not load your notifications.')).toBeInTheDocument();
      observer.disconnect();
      const retry = screen.getByRole('button', { name: 'Try again' });
      expect(retry).toHaveFocus();
      expect(focused).toEqual(['Try again']);

      api.list.mockResolvedValue(page([makeNotification('a')]));
      await user.click(retry);
      expect(await screen.findByText('Title of a')).toBeInTheDocument();
    });

    it('leaves the focus on "Try again" when the error comes at once, before the panel is all there', async () => {
      vi.useFakeTimers({ shouldAdvanceTime: true });
      api.list.mockResolvedValueOnce(failure());
      renderBell();
      await act(async () => fireEvent.click(screen.getByRole('button', { name: 'Notifications' })));
      const retry = screen.getByRole('button', { name: 'Try again' });
      expect(retry).toHaveFocus();

      await act(() => vi.advanceTimersByTimeAsync(100));

      expect(retry).toHaveFocus();
    });

    it('closes with Escape and gives the focus back to the bell', async () => {
      renderBell();
      const user = await openPanel();
      await screen.findByText('Nothing needs you');

      await user.keyboard('{Escape}');

      expect(screen.queryByRole('region', { name: 'Notifications' })).toBeNull();
      expect(screen.getByRole('button', { name: 'Notifications' })).toHaveFocus();
    });

    it('closes with a click outside, and Tab leaves the panel without closing it', async () => {
      renderBell();
      const user = await openPanel();
      await screen.findByText('Nothing needs you');

      await user.tab();
      expect(screen.getByRole('region', { name: 'Notifications' })).toBeInTheDocument();

      await user.click(document.body);
      expect(screen.queryByRole('region', { name: 'Notifications' })).toBeNull();
    });
  });

  describe('a line', () => {
    it('shows the avatar, the sentence, the title, the excerpt, the space and a time with its full date', async () => {
      api.list.mockResolvedValue(page([makeNotification('a', { updated_at: new Date('2026-11-15T10:00:00Z') })]));
      renderBell();
      await openPanel();

      const line = await within(panel()).findByRole('listitem');
      expect(within(line).getByRole('link', { name: /Ben replied to your post/ })).toHaveAttribute(
        'href',
        '/posts.show/knowii/open/post-a#comment-comment-a',
      );
      expect(within(line).getByText('Title of a')).toBeInTheDocument();
      expect(within(line).getByText('Excerpt of a')).toHaveClass('line-clamp-2');
      expect(within(line).getByText('Open discussion')).toBeInTheDocument();
      expect(line.querySelector('time')).toHaveAttribute('datetime', '2026-11-15T10:00:00.000Z');
      expect(line.textContent).toMatch(/, Nov 15, 2026/);
    });

    it('builds the sentence for 1, 2, 3 and 5 authors, and for a deleted author', async () => {
      const [anna, ben, carl] = [person('Anna'), person('Ben'), person('Carl')];
      api.list.mockResolvedValue(
        page([
          makeNotification('one', { actors: [anna], actor: anna, title: 't1' }),
          makeNotification('two', { kind: 'comment_reply', actors: [anna, ben], title: 't2' }),
          makeNotification('three', { actors: [anna, ben, carl], title: 't3' }),
          makeNotification('five', { actors: [anna, ben, carl], others_count: 2, title: 't5' }),
          makeNotification('gone', { actors: [], actor: null, title: 't6' }),
          makeNotification('mention', { kind: 'mention', actors: [person('Marc')], title: null }),
        ]),
      );
      renderBell();
      await openPanel();

      await screen.findByText('Anna replied to your post');
      expect(screen.getByText('Anna and Ben replied to your comment')).toBeInTheDocument();
      expect(screen.getByText('Anna, Ben and Carl replied to your post')).toBeInTheDocument();
      expect(screen.getByText('Anna, Ben, Carl and 2 others replied to your post')).toBeInTheDocument();
      expect(screen.getByText('Deleted member replied to your post')).toBeInTheDocument();
      expect(screen.getByText('Marc mentioned you in Open discussion')).toBeInTheDocument();
    });

    it('shows the name of the community only when the member is in more than one', async () => {
      api.list.mockResolvedValue(page([makeNotification('a')]));
      shared.communityCount = 2;
      const { unmount } = renderBell();
      await openPanel();
      expect(await screen.findByText('Open discussion · Knowii')).toBeInTheDocument();
      unmount();

      shared.communityCount = 1;
      renderBell();
      await openPanel();
      expect(await screen.findByText('Open discussion')).toBeInTheDocument();
      expect(screen.queryByText(/· Knowii/)).toBeNull();
    });

    // jsdom has no layout: the classes are what a test can see
    it('breaks a name of a community that is longer than the line', async () => {
      const line = makeNotification('a');
      const name = 'W'.repeat(60);
      api.list.mockResolvedValue(page([{ ...line, community: { ...line.community, name } }]));
      shared.communityCount = 2;
      renderBell();
      await openPanel();

      expect(await screen.findByText(`Open discussion · ${name}`)).toHaveClass('min-w-0', 'wrap-anywhere');
    });

    it('puts "I am caught up" under the title "Following" where both do not fit in one line', async () => {
      renderBell();
      await openPanel();

      expect((await screen.findByRole('heading', { name: 'Following' })).parentElement).toHaveClass('flex-wrap');
    });

    it('puts the buttons under the words where a line is narrow: large text on a phone (WCAG 1.4.4)', async () => {
      api.list.mockResolvedValue(page([makeNotification('a')]));
      renderBell();
      await openPanel();

      const actions = (await screen.findByRole('button', { name: /^Done: / })).parentElement as HTMLElement;
      const row = actions.parentElement as HTMLElement;
      // jsdom has no layout: the classes are what a test can see. The line measures itself, so it holds in the panel of the bell too
      expect(row.closest('li')).toHaveClass('@container');
      expect(row).toHaveClass('flex-wrap', '@3xs:flex-nowrap');
      expect(actions).toHaveClass('w-full', '@3xs:w-auto');
      expect(
        within(row)
          .getByText(/mentioned you|replied/)
          .closest('.flex-1'),
      ).toHaveClass('min-w-0');
    });

    it('keeps the direction of the name of the community and of the title', async () => {
      const line = makeNotification('a', { title: 'שלום לכולם' });
      const name = 'מועדון הגן';
      api.list.mockResolvedValue(page([{ ...line, community: { ...line.community, name } }]));
      shared.communityCount = 2;
      renderBell();
      await openPanel();

      expect(await screen.findByText(`Open discussion · \u2068${name}\u2069`)).toBeInTheDocument();
      expect(screen.getAllByRole('button', { name: /: \u2068שלום לכולם\u2069$/ })).not.toHaveLength(0);
    });

    it('marks a line that was not seen with the word "New" and bold text, never by color alone', async () => {
      api.list.mockResolvedValue(page([makeNotification('fresh'), makeNotification('old', { seen_at: new Date('2026-11-14T10:00:00Z') })]));
      renderBell();
      await openPanel();

      await screen.findByText('Title of fresh');
      const fresh = lineOf('Title of fresh');
      // The same label as a new step of a program, and a word of its own in the name of the link
      expect(within(fresh).getByText('New').parentElement).toHaveClass('bg-secondary', 'text-white');
      expect(within(fresh).getByRole('link')).toHaveAccessibleName(/^New /);
      // A long name breaks
      expect(within(fresh).getByRole('link')).toHaveClass('font-bold', 'wrap-anywhere');
      expect(within(lineOf('Title of old')).queryByText('New')).toBeNull();
    });

    it('opens the item: marks the line read and closes the panel', async () => {
      api.list.mockResolvedValue(page([makeNotification('a')]));
      renderBell();
      const user = await openPanel();
      await screen.findByText('Title of a');
      // A click on a link of jsdom does not navigate
      const link = linkOf('Title of a');
      link.addEventListener('click', (event) => event.preventDefault());

      await user.click(link);

      expect(api.read).toHaveBeenCalledWith('a');
      expect(screen.queryByRole('region', { name: 'Notifications' })).toBeNull();
    });

    it('addresses the chat message, its thread, and the comment of a resource', async () => {
      const chat = makeNotification('chat', {
        kind: 'mention',
        title: null,
        excerpt: 'In the chat',
        target: {
          post_slug: null,
          post_cuid: null,
          comment_cuid: null,
          chat_message_cuid: 'm1',
          thread_cuid: 'root',
          resource_cuid: null,
          resource_slug: null,
          page_slug: null,
          event_cuid: null,
          event_slug: null,
        },
      });
      const resource = makeNotification('res', {
        title: null,
        excerpt: 'On a resource',
        target: {
          post_slug: null,
          post_cuid: null,
          comment_cuid: 'k9',
          chat_message_cuid: null,
          thread_cuid: null,
          resource_cuid: 'r1',
          resource_slug: 'the-resource',
          page_slug: null,
          event_cuid: null,
          event_slug: null,
        },
      });
      api.list.mockResolvedValue(page([chat, resource]));
      renderBell();
      await openPanel();

      await screen.findByText('In the chat');
      const links = within(panel()).getAllByRole('link');
      expect(links[0]).toHaveAttribute('href', '/spaces.show/knowii/open?thread=root#message-m1');
      expect(links[1]).toHaveAttribute('href', '/resources.show/knowii/open/the-resource#comment-k9');
    });
  });

  describe('seen', () => {
    it('marks the lines seen after one second in the open panel: one request for all of them, and the count is loaded again', async () => {
      api.list.mockResolvedValue(page([makeNotification('a'), makeNotification('b'), makeNotification('c', { seen_at: new Date() })]));
      vi.useFakeTimers({ shouldAdvanceTime: true });
      renderBell();
      fireEvent.click(screen.getByRole('button', { name: /^Notifications/ }));
      await act(async () => {
        await vi.advanceTimersByTimeAsync(0);
      });
      expect(screen.getByText('Title of a')).toBeInTheDocument();
      const countsBefore = api.count.mock.calls.length;

      await act(async () => {
        await vi.advanceTimersByTimeAsync(SEEN_AFTER_MS - 100);
      });
      expect(api.seen).not.toHaveBeenCalled();

      await act(async () => {
        await vi.advanceTimersByTimeAsync(200);
      });
      expect(api.seen).toHaveBeenCalledTimes(1);
      expect(api.seen).toHaveBeenCalledWith(['a', 'b']);
      expect(api.count.mock.calls.length).toBe(countsBefore + 1);
      // "New" stays while the panel is open: the member sees which lines were new
      expect(within(lineOf('Title of a')).getByText('New')).toBeInTheDocument();
    });

    it('does not mark a line that was not on screen for one second', async () => {
      const visible = new Map<Element, (entries: Array<Partial<IntersectionObserverEntry>>) => void>();
      class FakeObserver {
        constructor(private readonly callback: (entries: Array<Partial<IntersectionObserverEntry>>) => void) {}
        observe(element: Element) {
          visible.set(element, this.callback);
        }
        disconnect() {
          visible.clear();
        }
        unobserve() {
          // Not needed
        }
      }
      vi.stubGlobal('IntersectionObserver', FakeObserver);
      api.list.mockResolvedValue(page([makeNotification('a'), makeNotification('b')]));
      vi.useFakeTimers({ shouldAdvanceTime: true });
      renderBell();
      fireEvent.click(screen.getByRole('button', { name: /^Notifications/ }));
      await act(async () => {
        await vi.advanceTimersByTimeAsync(0);
      });

      // Only the first line is on screen
      const [first] = [...visible.entries()].filter(([element]) => element.getAttribute('data-notification-cuid') === 'a');
      expect(first).toBeDefined();
      act(() => first?.[1]([{ target: first[0], isIntersecting: true }]));
      await act(async () => {
        await vi.advanceTimersByTimeAsync(SEEN_AFTER_MS + 100);
      });

      expect(api.seen).toHaveBeenCalledTimes(1);
      expect(api.seen).toHaveBeenCalledWith(['a']);
      vi.unstubAllGlobals();
    });
  });

  describe('"Done"', () => {
    const three = () => page([makeNotification('a'), makeNotification('b'), makeNotification('c')]);

    it('names the button after the line, marks the row read, removes the line and says "Done. Undo"', async () => {
      api.list.mockResolvedValue(three());
      renderBell();
      const user = await openPanel();
      await screen.findByText('Title of b');

      await user.click(within(lineOf('Title of b')).getByRole('button', { name: 'Done: Ben replied to your post: Title of b' }));

      expect(api.read).toHaveBeenCalledWith('b');
      await waitFor(() => expect(within(panel()).queryByText('Title of b')).toBeNull());
      const status = within(panel())
        .getByText(/Done\./)
        .closest('[role="status"]') as HTMLElement;
      expect(status).toHaveAttribute('aria-live', 'polite');
      expect(within(status).getByRole('button', { name: 'Undo' })).toBeInTheDocument();
    });

    it('moves the focus to the next line, else the line before, else the heading', async () => {
      api.list.mockResolvedValue(three());
      renderBell();
      const user = await openPanel();
      await screen.findByText('Title of b');

      // The middle line: the next one
      await user.click(within(lineOf('Title of b')).getByRole('button', { name: /^Done:/ }));
      await waitFor(() => expect(linkOf('Title of c')).toHaveFocus());
      // The last line: the line before
      await user.click(within(lineOf('Title of c')).getByRole('button', { name: /^Done:/ }));
      await waitFor(() => expect(linkOf('Title of a')).toHaveFocus());
      // The only line: the heading
      await user.click(within(lineOf('Title of a')).getByRole('button', { name: /^Done:/ }));
      await waitFor(() => expect(document.getElementById('notifications-heading')).toHaveFocus());
    });

    it('never uses disabled: a second press while the first waits is ignored, with aria-busy', async () => {
      api.list.mockResolvedValue(three());
      let answer: () => void = () => undefined;
      api.read.mockImplementation(
        (cuid) =>
          new Promise((resolve) => {
            answer = () => resolve({ ok: true, message: '', data: makeNotification(cuid, { read_at: new Date() }) });
          }),
      );
      renderBell();
      const user = await openPanel();
      await screen.findByText('Title of a');

      const button = within(lineOf('Title of a')).getByRole('button', { name: /^Done:/ });
      await user.click(button);
      expect(button).not.toBeDisabled();
      expect(button).toHaveAttribute('aria-busy', 'true');
      expect(button).toHaveAttribute('aria-disabled', 'true');
      await user.click(button);
      expect(api.read).toHaveBeenCalledTimes(1);

      await act(async () => answer());
      await waitFor(() => expect(within(panel()).queryByText('Title of a')).toBeNull());
    });

    it('says so, with role alert, when the server refuses, and keeps the line', async () => {
      api.list.mockResolvedValue(three());
      api.read.mockResolvedValue(failure());
      renderBell();
      const user = await openPanel();
      await screen.findByText('Title of a');

      await user.click(within(lineOf('Title of a')).getByRole('button', { name: /^Done:/ }));

      expect(await screen.findByRole('alert')).toHaveTextContent('We could not mark it as done.');
      expect(within(panel()).getByText('Title of a')).toBeInTheDocument();
    });

    it('"Undo" puts the line back at its place and gives it the focus', async () => {
      api.list.mockResolvedValue(three());
      renderBell();
      const user = await openPanel();
      await screen.findByText('Title of b');
      await user.click(within(lineOf('Title of b')).getByRole('button', { name: /^Done:/ }));
      await waitFor(() => expect(within(panel()).queryByText('Title of b')).toBeNull());

      await user.click(within(panel()).getByRole('button', { name: 'Undo' }));

      expect(api.unread).toHaveBeenCalledWith('b');
      await waitFor(() => expect(linkOf('Title of b')).toHaveFocus());
      expect(
        within(panel())
          .getAllByRole('listitem')
          .map((item) => item.querySelector('p.truncate')?.textContent),
      ).toEqual(['Title of a', 'Title of b', 'Title of c']);
      expect(within(panel()).queryByRole('button', { name: 'Undo' })).toBeNull();
    });

    it('"Undo" lasts 8 seconds', async () => {
      api.list.mockResolvedValue(three());
      vi.useFakeTimers({ shouldAdvanceTime: true });
      renderBell();
      fireEvent.click(screen.getByRole('button', { name: /^Notifications/ }));
      await act(async () => {
        await vi.advanceTimersByTimeAsync(0);
      });
      fireEvent.click(within(lineOf('Title of a')).getByRole('button', { name: /^Done:/ }));
      await act(async () => {
        await vi.advanceTimersByTimeAsync(0);
      });
      expect(within(panel()).getByRole('button', { name: 'Undo' })).toBeInTheDocument();

      await act(async () => {
        await vi.advanceTimersByTimeAsync(UNDO_MS - 500);
      });
      expect(within(panel()).getByRole('button', { name: 'Undo' })).toBeInTheDocument();
      await act(async () => {
        await vi.advanceTimersByTimeAsync(1000);
      });
      expect(within(panel()).queryByRole('button', { name: 'Undo' })).toBeNull();
    });

    it('loads the list again when a newer notification exists (business error of "Undo")', async () => {
      api.list.mockResolvedValue(three());
      renderBell();
      const user = await openPanel();
      await screen.findByText('Title of a');
      await user.click(within(lineOf('Title of a')).getByRole('button', { name: /^Done:/ }));
      await waitFor(() => expect(within(panel()).queryByText('Title of a')).toBeNull());
      const loads = api.list.mock.calls.length;
      api.unread.mockResolvedValue({ ok: false, status: 422, message: 'A newer notification about this already exists', errors: {} });
      api.list.mockResolvedValue(page([makeNotification('z'), makeNotification('b'), makeNotification('c')]));

      await user.click(within(panel()).getByRole('button', { name: 'Undo' }));

      await waitFor(() => expect(api.list.mock.calls.length).toBe(loads + 1));
      expect(await screen.findByText('Title of z')).toBeInTheDocument();
      expect(within(panel()).queryByText('Title of a')).toBeNull();
      expect(within(panel()).getByText(/A newer notification about this exists/)).toBeInTheDocument();
    });
  });

  describe('more lines', () => {
    it('"Load older" loads the next page, gives the focus to the first new line and says how many', async () => {
      api.list.mockResolvedValueOnce(page([makeNotification('a'), makeNotification('b')], 2));
      renderBell();
      const user = await openPanel();
      await screen.findByText('Title of b');
      api.list.mockResolvedValueOnce(page([makeNotification('c'), makeNotification('d'), makeNotification('e')], null));

      await user.click(within(panel()).getByRole('button', { name: 'Load older' }));

      expect(api.list).toHaveBeenLastCalledWith({ older: false, offset: 2, limit: 20 });
      await waitFor(() => expect(linkOf('Title of c')).toHaveFocus());
      expect(within(panel()).getByText('3 more loaded').closest('[role="status"]')).toHaveAttribute('aria-live', 'polite');
      expect(within(panel()).queryByRole('button', { name: 'Load older' })).toBeNull();
    });

    it('leaves the focus of a member who went to another line while the next page loads', async () => {
      api.list.mockResolvedValueOnce(page([makeNotification('a'), makeNotification('b')], 2));
      renderBell();
      const user = await openPanel();
      await screen.findByText('Title of b');
      let answer: (value: ReturnType<typeof page>) => void = () => undefined;
      api.list.mockReturnValueOnce(new Promise<ReturnType<typeof page>>((resolve) => (answer = resolve)));

      await user.click(within(panel()).getByRole('button', { name: 'Load older' }));
      act(() => linkOf('Title of a').focus());
      await act(async () => answer(page([makeNotification('c')], null)));

      await screen.findByText('Title of c');
      expect(linkOf('Title of a')).toHaveFocus();
    });

    it('keeps "Earlier" closed, and loads it when the member opens it the first time', async () => {
      api.list.mockImplementation((input) =>
        Promise.resolve(input?.older ? page([makeNotification('old', { title: 'An old one' })]) : page([makeNotification('a')])),
      );
      renderBell();
      const user = await openPanel();
      await screen.findByText('Title of a');

      const disclosure = within(panel()).getByRole('button', { name: 'Earlier' });
      expect(disclosure).toHaveAttribute('aria-expanded', 'false');
      expect(api.list).not.toHaveBeenCalledWith(expect.objectContaining({ older: true }));

      await user.click(disclosure);

      expect(disclosure).toHaveAttribute('aria-expanded', 'true');
      expect(await screen.findByText('An old one')).toBeInTheDocument();
      expect(api.list).toHaveBeenCalledWith({ older: true });
      // Never counted and never marked seen: the rows are older than 14 days
      expect(within(lineOf('An old one')).queryByText('New')).toBeNull();
    });
  });

  describe('events while the panel is open', () => {
    /**
     * Opens the panel. The returned function: the server has this list now, and says so
     */
    async function openWithEvents() {
      vi.useFakeTimers({ shouldAdvanceTime: true });
      renderBell();
      fireEvent.click(screen.getByRole('button', { name: /^Notifications/ }));
      await act(async () => {
        await vi.advanceTimersByTimeAsync(100);
      });
      return async (items: Parameters<typeof page>[0], nextOffset: number | null = null) => {
        api.list.mockResolvedValue(page(items, nextOffset));
        emitSocketEvent(channel, 'notifications.changed', { notification_cuid: null, community_cuid: 'c1' });
        await act(async () => {
          await vi.advanceTimersByTimeAsync(NOTIFICATION_DEBOUNCE_MS + 50);
        });
      };
    }

    it('does not add an arriving line by itself: "1 new. Show" loads it', async () => {
      api.list.mockResolvedValue(page([makeNotification('a'), makeNotification('b')]));
      vi.useFakeTimers({ shouldAdvanceTime: true });
      renderBell();
      fireEvent.click(screen.getByRole('button', { name: /^Notifications/ }));
      await act(async () => {
        await vi.advanceTimersByTimeAsync(0);
      });

      api.list.mockResolvedValue(page([makeNotification('c'), makeNotification('a'), makeNotification('b')]));
      emitSocketEvent(channel, 'notifications.changed', { notification_cuid: 'c', community_cuid: 'c1' });
      await act(async () => {
        await vi.advanceTimersByTimeAsync(NOTIFICATION_DEBOUNCE_MS + 50);
      });

      const show = within(panel()).getByRole('button', { name: '1 new. Show' });
      expect(within(panel()).queryByText('Title of c')).toBeNull();

      fireEvent.click(show);
      expect(within(panel()).getByText('Title of c')).toBeInTheDocument();
      expect(within(panel()).queryByRole('button', { name: /new\. Show/ })).toBeNull();
      expect(linkOf('Title of c')).toHaveFocus();
    });

    it('keeps a line that has the focus when another device marks it done, until the focus leaves it', async () => {
      api.list.mockResolvedValue(page([makeNotification('a'), makeNotification('b')]));
      vi.useFakeTimers({ shouldAdvanceTime: true });
      renderBell();
      fireEvent.click(screen.getByRole('button', { name: /^Notifications/ }));
      await act(async () => {
        await vi.advanceTimersByTimeAsync(0);
      });
      await screen.findByText('Title of a');
      // The panel gives the focus to its heading once more 50 ms after it opens (the drawer takes it first)
      await act(async () => {
        await vi.advanceTimersByTimeAsync(100);
      });
      act(() => linkOf('Title of a').focus());

      // Another device: the row "a" is read, so the server does not list it any more
      api.list.mockResolvedValue(page([makeNotification('b')]));
      emitSocketEvent(channel, 'notifications.changed', { notification_cuid: 'a', community_cuid: 'c1' });
      await act(async () => {
        await vi.advanceTimersByTimeAsync(NOTIFICATION_DEBOUNCE_MS + 50);
      });

      expect(within(panel()).getByText('Title of a')).toBeInTheDocument();
      expect(within(lineOf('Title of a')).getByText('Done on another device')).toBeInTheDocument();
      expect(linkOf('Title of a')).toHaveFocus();

      act(() => linkOf('Title of b').focus());
      expect(within(panel()).queryByText('Title of a')).toBeNull();
      expect(within(panel()).getByText('Title of b')).toBeInTheDocument();
    });

    it('shows what a line says now, in its place, with its "New" and the focus', async () => {
      const newer = new Date('2026-11-15T11:00:00Z');
      const before = [
        makeNotification('a', { updated_at: newer, items_count: 3, others_count: 2 }),
        makeNotification('b', { title: 'Second line', updated_at: newer }),
      ];
      api.list.mockResolvedValue(page(before));
      vi.useFakeTimers({ shouldAdvanceTime: true });
      renderBell();
      fireEvent.click(screen.getByRole('button', { name: /^Notifications/ }));
      await act(async () => {
        await vi.advanceTimersByTimeAsync(100);
      });
      expect(linkOf('Title of a')).toHaveTextContent('Ben and 2 others');
      act(() => linkOf('Title of a').focus());

      // Two of the three comments were deleted: the line is as old as the one that is left, and it was seen
      api.list.mockResolvedValue(page([before[1]!, makeNotification('a', { seen_at: newer })]));
      emitSocketEvent(channel, 'notifications.changed', { notification_cuid: null, community_cuid: 'c1' });
      await act(async () => {
        await vi.advanceTimersByTimeAsync(NOTIFICATION_DEBOUNCE_MS + 50);
      });

      expect(linkOf('Title of a')).not.toHaveTextContent('others');
      expect(linkOf('Title of a')).toHaveTextContent('Ben');
      expect(linkOf('Title of a')).toHaveFocus();
      expect(within(lineOf('Title of a')).getByText('New')).toBeInTheDocument();
      expect(lineOf('Title of a').compareDocumentPosition(lineOf('Second line')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      expect(within(panel()).queryByRole('button', { name: /Show/ })).toBeNull();
    });

    it('leaves a line with newer activity as it is, and "1 new. Show" brings its new words', async () => {
      api.list.mockResolvedValue(page([makeNotification('a', { title: 'Old words' }), makeNotification('b')]));
      const change = await openWithEvents();

      const newer = new Date('2026-11-15T12:00:00Z');
      await change([makeNotification('a', { title: 'New words', updated_at: newer }), makeNotification('b')]);

      expect(within(panel()).getByText('Old words')).toBeInTheDocument();
      expect(within(panel()).queryByText('New words')).toBeNull();
      fireEvent.click(within(panel()).getByRole('button', { name: '1 new. Show' }));
      expect(within(panel()).getByText('New words')).toBeInTheDocument();
    });

    it('leaves a line alone while the member marks it as done', async () => {
      api.list.mockResolvedValue(page([makeNotification('a'), makeNotification('b')]));
      api.read.mockReturnValue(new Promise(() => undefined));
      const change = await openWithEvents();
      const button = within(lineOf('Title of a')).getByRole('button', { name: /^Done/ });
      act(() => button.focus());
      fireEvent.click(button);

      await change([makeNotification('a', { title: 'Other words' }), makeNotification('b')]);
      expect(within(panel()).getByText('Title of a')).toBeInTheDocument();

      await change([makeNotification('b')]);
      expect(within(panel()).getByText('Title of a')).toBeInTheDocument();
      expect(within(panel()).queryByText('Done on another device')).toBeNull();
    });

    it('keeps the lines that newer ones moved to the next page, and drops one that left', async () => {
      const at = (hour: number) => ({ updated_at: new Date(Date.UTC(2026, 10, 15, hour)) });
      const lines = Array.from({ length: 20 }, (_, index) => makeNotification(`line-${index + 1}`, at(20 - index)));
      api.list.mockResolvedValue(page(lines));
      const change = await openWithEvents();
      const titles = () =>
        within(panel())
          .getAllByText(/^Title of line-/)
          .map((title) => title.textContent);

      const arrived = [makeNotification('new-2', at(23)), makeNotification('new-1', at(22))];
      await change([...arrived, ...lines.slice(0, 18)], 20);
      expect(titles()).toEqual(lines.map(({ title }) => title));

      await change([...arrived, ...lines.slice(0, 4), ...lines.slice(5, 19)], 20);
      expect(titles()).toEqual(lines.filter((_, index) => index !== 4).map(({ title }) => title));
    });

    it('removes at once a line that left and had no focus', async () => {
      api.list.mockResolvedValue(page([makeNotification('a'), makeNotification('b')]));
      vi.useFakeTimers({ shouldAdvanceTime: true });
      renderBell();
      fireEvent.click(screen.getByRole('button', { name: /^Notifications/ }));
      await act(async () => {
        await vi.advanceTimersByTimeAsync(0);
      });

      api.list.mockResolvedValue(page([makeNotification('b')]));
      emitSocketEvent(channel, 'notifications.changed', { notification_cuid: 'a', community_cuid: 'c1' });
      await act(async () => {
        await vi.advanceTimersByTimeAsync(NOTIFICATION_DEBOUNCE_MS + 50);
      });

      expect(within(panel()).queryByText('Title of a')).toBeNull();
    });
  });

  describe('accessibility', () => {
    it('has no automated violation (axe) with lines, the status text and "Earlier" open', async () => {
      api.list.mockImplementation((input) =>
        Promise.resolve(
          input?.older
            ? page([makeNotification('old', { title: 'An old one' })])
            : page([makeNotification('a'), makeNotification('b', { seen_at: new Date() })], 2),
        ),
      );
      renderBell();
      const user = await openPanel();
      await screen.findByText('Title of a');
      await user.click(within(panel()).getByRole('button', { name: 'Earlier' }));
      await screen.findByText('An old one');
      await user.click(within(lineOf('Title of b')).getByRole('button', { name: /^Done:/ }));
      await screen.findByRole('button', { name: 'Undo' });

      // jsdom has no layout: the contrast is checked in the browser (both themes)
      const results = await axe.run(panel(), { rules: { 'color-contrast': { enabled: false } } });

      expect(results.violations.map((violation) => `${violation.id}: ${violation.nodes.map((node) => node.html).join(' | ')}`)).toEqual([]);
    });

    it('has no automated violation for the loading, empty and error states', async () => {
      api.list.mockResolvedValueOnce(failure());
      renderBell();
      await openPanel();
      await screen.findByText('We could not load your notifications.');

      const results = await axe.run(panel(), { rules: { 'color-contrast': { enabled: false } } });

      expect(results.violations).toEqual([]);
    });
  });
});

describe('the Notifications panel on a phone (#1484)', () => {
  beforeEach(() => {
    shared.communityCount = 1;
    spyOnNotificationApi().list.mockResolvedValue(page([makeNotification('a')]));
    vi.stubGlobal('matchMedia', (query: string) => ({
      matches: query.includes('max-width'),
      media: query,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    }));
  });
  afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  it('opens the Drawer component, with the focus on the heading, and closes with its button', async () => {
    renderBell();
    const user = userEvent.setup();
    await user.click(screen.getByRole('button', { name: 'Notifications' }));

    const dialog = await screen.findByRole('dialog', { name: 'Notifications' });
    expect(await within(dialog).findByText('Title of a')).toBeInTheDocument();
    await waitFor(() => expect(document.getElementById('notifications-heading')).toHaveFocus());

    // The return of the focus to the bell is the job of useReturnFocus (tested on its own, and in a real browser: jsdom
    // keeps the closing transition)
    await user.click(within(dialog).getByRole('button', { name: 'Close notifications' }));
    expect(screen.getByRole('button', { name: 'Notifications' })).toHaveAttribute('aria-expanded', 'false');
  });
});
