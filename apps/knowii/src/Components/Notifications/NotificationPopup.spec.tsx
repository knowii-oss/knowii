import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen } from '@testing-library/react';
import axe from 'axe-core';
import type { Notification } from '@knowii/common';
import { formatEventRange, formatEventSoon } from '@knowii/common';
import { AccountTimeZoneProvider } from '@/Components/ui';
import { emitConnectionState, emitSocketEvent } from '@/test-utils/fake-echo';
import { makeNotification, page, person, spyOnNotificationApi } from '@/test-utils/notifications';
import { NotificationBell } from './NotificationBell';
import { NotificationPopup, popupDurationMs, POPUP_MAX_MS } from './NotificationPopup';
import { NOTIFICATION_DEBOUNCE_MS, NOTIFICATION_POPUP_WINDOW_MS, NotificationsProvider } from './NotificationsProvider';

const shared = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  usePage: () => ({ props: shared.props, url: '/' }),
}));
vi.mock('ziggy-js', () => ({
  useRoute: () => (name: string, params: Record<string, string>) => `/${name}/${Object.values(params).join('/')}`,
}));

const channel = 'user.u1';

async function settle(milliseconds = 0) {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(milliseconds);
  });
}

function setVisibility(state: 'visible' | 'hidden') {
  Object.defineProperty(document, 'visibilityState', { value: state, configurable: true });
  document.dispatchEvent(new Event('visibilitychange'));
}

describe('the duration of the pop-up (#1476, design 5.3.3)', () => {
  it('is 8 seconds plus 1 second per 20 characters, 20 seconds at most', () => {
    expect(popupDurationMs('')).toBe(8000);
    expect(popupDurationMs('x'.repeat(20))).toBe(9000);
    expect(popupDurationMs('x'.repeat(40))).toBe(10_000);
    expect(popupDurationMs('x'.repeat(100))).toBe(13_000);
    expect(popupDurationMs('x'.repeat(5000))).toBe(POPUP_MAX_MS);
  });
});

describe('the pop-up (#1476, design 5.3 and 9.4)', () => {
  const text = 'Ben replied to your post';
  const renderPopup = (props: Partial<React.ComponentProps<typeof NotificationPopup>> = {}) => {
    const onClose = vi.fn();
    const onOpen = vi.fn();
    const view = render(<NotificationPopup text={text} href="/posts/a" onOpen={onOpen} onClose={onClose} {...props} />);
    return { ...view, onClose, onOpen };
  };

  beforeEach(() => {
    vi.useFakeTimers();
    setVisibility('visible');
  });
  afterEach(() => {
    vi.useRealTimers();
    setVisibility('visible');
  });

  it('holds the sentence as one link and a close button named "Close the notification", and nothing else', () => {
    renderPopup();

    const popup = screen.getByTestId('notification-popup');
    expect(screen.getByRole('link', { name: text })).toHaveAttribute('href', '/posts/a');
    expect(screen.getByRole('button', { name: 'Close the notification' })).toBeInTheDocument();
    expect(popup.querySelectorAll('a, button')).toHaveLength(2);
    // The text is not a live region: the one polite region of the layout says it
    expect(popup.querySelector('[aria-live], [role="status"], [role="alert"]')).toBeNull();
  });

  it('is a landmark of its own, so no part of the page is outside the landmarks (axe)', async () => {
    vi.useRealTimers();
    render(
      <>
        <main>
          <h1>The page</h1>
        </main>
        <NotificationPopup text={text} href="/posts/a" onOpen={vi.fn()} onClose={vi.fn()} />
      </>,
    );

    expect(screen.getByRole('region', { name: 'New for you' })).toBe(screen.getByTestId('notification-popup'));
    const { violations } = await axe.run(document.body, { runOnly: ['region', 'landmark-unique'] });
    expect(violations).toEqual([]);
  });

  it('never takes the focus', () => {
    renderPopup();

    expect(document.body).toHaveFocus();
  });

  it('closes itself after the time of its text', async () => {
    const { onClose } = renderPopup();

    await settle(popupDurationMs(text) - 1);
    expect(onClose).not.toHaveBeenCalled();
    await settle(1);
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it('stops the timer while the pointer is on it, and goes on with the time that was left', async () => {
    const { onClose } = renderPopup();
    const popup = screen.getByTestId('notification-popup');

    await settle(5000);
    fireEvent.pointerEnter(popup);
    await settle(60_000);
    expect(onClose).not.toHaveBeenCalled();

    fireEvent.pointerLeave(popup);
    await settle(popupDurationMs(text) - 5000 - 1);
    expect(onClose).not.toHaveBeenCalled();
    await settle(1);
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it('stops the timer while the focus is in it', async () => {
    const { onClose } = renderPopup();

    screen.getByRole('button', { name: 'Close the notification' }).focus();
    await settle(60_000);
    expect(onClose).not.toHaveBeenCalled();

    screen.getByRole('button', { name: 'Close the notification' }).blur();
    await settle(popupDurationMs(text));
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it('stops the timer while the tab is hidden', async () => {
    const { onClose } = renderPopup();

    await settle(4000);
    act(() => setVisibility('hidden'));
    await settle(60_000);
    expect(onClose).not.toHaveBeenCalled();

    act(() => setVisibility('visible'));
    await settle(popupDurationMs(text) - 4000);
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it('closes with Escape only when the focus is in it', async () => {
    const { onClose } = renderPopup();

    fireEvent.keyDown(document.body, { key: 'Escape' });
    expect(onClose).not.toHaveBeenCalled();

    screen.getByRole('link', { name: text }).focus();
    fireEvent.keyDown(screen.getByRole('link', { name: text }), { key: 'Escape' });
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it('closes with the button, and tells when the link was followed', () => {
    const { onClose, onOpen } = renderPopup();

    fireEvent.click(screen.getByRole('link', { name: text }));
    expect(onOpen).toHaveBeenCalledTimes(1);
    fireEvent.click(screen.getByRole('button', { name: 'Close the notification' }));
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it('sits at the top and does not slide with prefers-reduced-motion', () => {
    renderPopup();

    const popup = screen.getByTestId('notification-popup');
    // At the top, so that it covers neither a composer nor the bottom navigation at 360 px
    expect(popup.className).toContain('top-20');
    expect(popup.className).not.toContain('bottom-');
    // The slide only exists under motion-safe
    expect(popup.className).toContain('motion-safe:animate-toast-in');
    expect(popup.className.split(' ').filter((name) => name.startsWith('animate-'))).toEqual([]);
  });

  it('has no automated violation (axe)', async () => {
    vi.useRealTimers();
    const { container } = renderPopup();

    const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });

    expect(results.violations.map((violation) => violation.id)).toEqual([]);
  });
});

describe('when a pop-up shows (#1476, design 5.3.1 and 5.3.2)', () => {
  let api: ReturnType<typeof spyOnNotificationApi>;

  beforeEach(() => {
    vi.useFakeTimers();
    setVisibility('visible');
    shared.props = { communityCount: 1, auth: { user: { cuid: 'u1', notification_popups: true } } };
    window.history.pushState({}, '', '/');
    api = spyOnNotificationApi();
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    setVisibility('visible');
  });

  const renderApp = () =>
    render(
      <NotificationsProvider userCuid="u1">
        <NotificationBell />
      </NotificationsProvider>,
    );

  // The list of the server: the newest line first
  let lines: Notification[] = [];
  beforeEach(() => {
    lines = [];
  });
  const arrival = async (cuid: string, name: string, changes = {}) => {
    lines = [makeNotification(cuid, { actor: person(name), actors: [person(name)], ...changes }), ...lines];
    api.list.mockResolvedValue(page(lines));
    emitSocketEvent(channel, 'notifications.changed', { notification_cuid: cuid, community_cuid: 'c1' });
    await settle(NOTIFICATION_DEBOUNCE_MS);
  };

  const popup = () => screen.queryByTestId('notification-popup');

  it('shows a pop-up for a new level 1 line, with the sentence as the link to the item', async () => {
    renderApp();
    await settle();

    await arrival('n1', 'Ben');

    expect(popup()).toBeInTheDocument();
    const link = screen.getByRole('link', { name: 'Ben replied to your post' });
    expect(link).toHaveAttribute('href', '/posts.show/knowii/open/post-n1#comment-comment-n1');
    // The same sentence goes through the one polite live region, once
    expect(screen.getAllByRole('status')).toHaveLength(1);
    expect(screen.getByRole('status')).toHaveTextContent('Ben replied to your post');
  });

  it('shows nothing for a line of Following (level 2)', async () => {
    renderApp();
    await settle();

    await arrival('n1', 'Ben', { level: 2, kind: 'thread_comment' });

    expect(popup()).toBeNull();
  });

  it('shows nothing when the member turned the pop-ups off', async () => {
    shared.props = { communityCount: 1, auth: { user: { cuid: 'u1', notification_popups: false } } };
    renderApp();
    await settle();

    await arrival('n1', 'Ben');

    expect(popup()).toBeNull();
    // The live region still says it
    expect(screen.getByRole('status')).toHaveTextContent('Ben replied to your post');
  });

  it('shows nothing while the tab is hidden', async () => {
    renderApp();
    await settle();
    setVisibility('hidden');

    await arrival('n1', 'Ben');

    expect(popup()).toBeNull();
  });

  it('shows nothing for the thread that is open on the page', async () => {
    window.history.pushState({}, '', '/posts.show/knowii/open/post-n1');
    renderApp();
    await settle();

    await arrival('n1', 'Ben');

    expect(popup()).toBeNull();
  });

  it('shows one for another thread than the open one', async () => {
    window.history.pushState({}, '', '/posts.show/knowii/open/post-other');
    renderApp();
    await settle();

    await arrival('n1', 'Ben');

    expect(popup()).toBeInTheDocument();
  });

  it('shows nothing while the panel is open, and closes the pop-up that is there when the panel opens', async () => {
    renderApp();
    await settle();
    await arrival('n1', 'Ben');
    expect(popup()).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: /^Notifications/ }));
    await settle();
    expect(popup()).toBeNull();

    await arrival('n2', 'Carl');
    expect(popup()).toBeNull();
  });

  it('shows one at a time: a second line within 30 seconds replaces the first with "<N> new for you"', async () => {
    renderApp();
    await settle();

    await arrival('n1', 'Ben');
    await settle(5000);
    await arrival('n2', 'Carl');

    expect(screen.getAllByTestId('notification-popup')).toHaveLength(1);
    expect(screen.getByRole('link', { name: '2 new for you' })).toHaveAttribute('href', '/notifications.index/');

    await settle(5000);
    await arrival('n3', 'Dana');
    expect(screen.getByRole('link', { name: '3 new for you' })).toBeInTheDocument();
    expect(screen.getAllByTestId('notification-popup')).toHaveLength(1);
  });

  it('counts a line that comes within 30 seconds after the first pop-up closed', async () => {
    renderApp();
    await settle();

    await arrival('n1', 'Ben');
    await settle(POPUP_MAX_MS);
    expect(popup()).toBeNull();
    await arrival('n2', 'Carl');

    expect(screen.getByRole('link', { name: '2 new for you' })).toHaveAttribute('href', '/notifications.index/');
  });

  it('starts again with the sentence of the line when the 30 seconds are over', async () => {
    renderApp();
    await settle();

    await arrival('n1', 'Ben');
    await settle(NOTIFICATION_POPUP_WINDOW_MS + 1000);
    // The first pop-up is gone after 20 seconds at most
    expect(popup()).toBeNull();
    await arrival('n2', 'Carl');

    expect(screen.getByRole('link', { name: 'Carl replied to your post' })).toBeInTheDocument();
  });

  it('closes after its time, and the close button works', async () => {
    renderApp();
    await settle();
    await arrival('n1', 'Ben');

    fireEvent.click(screen.getByRole('button', { name: 'Close the notification' }));
    expect(popup()).toBeNull();

    await arrival('n2', 'Carl');
    expect(popup()).toBeInTheDocument();
    await settle(POPUP_MAX_MS);
    expect(popup()).toBeNull();
  });

  // The server says that lines went, or changed: no line in the event
  const listBecomes = async (next: Notification[]) => {
    lines = next;
    api.list.mockResolvedValue(page(lines));
    emitSocketEvent(channel, 'notifications.changed', { notification_cuid: null, community_cuid: null });
    await settle(NOTIFICATION_DEBOUNCE_MS);
  };

  it('goes when its line goes', async () => {
    renderApp();
    await settle();
    await arrival('n1', 'Ben');
    expect(popup()).toBeInTheDocument();

    // Another change leaves it
    await listBecomes(lines);
    expect(popup()).toBeInTheDocument();

    await listBecomes([]);
    expect(popup()).toBeNull();

    // The line that went does not count for the next one
    await arrival('n2', 'Carl');
    expect(screen.getByRole('link', { name: 'Carl replied to your post' })).toBeInTheDocument();
  });

  it('speaks about the lines that are left when one of several goes', async () => {
    renderApp();
    await settle();
    await arrival('n1', 'Ben');
    await arrival('n2', 'Carl');
    await arrival('n3', 'Dana');
    expect(screen.getByRole('link', { name: '3 new for you' })).toBeInTheDocument();

    await listBecomes(lines.filter((line) => line.cuid !== 'n3'));
    expect(screen.getByRole('link', { name: '2 new for you' })).toBeInTheDocument();

    await listBecomes(lines.filter((line) => line.cuid !== 'n1'));
    expect(screen.getByRole('link', { name: 'Carl replied to your post' })).toHaveAttribute(
      'href',
      '/posts.show/knowii/open/post-n2#comment-comment-n2',
    );
  });

  it('shows what its line says now', async () => {
    renderApp();
    await settle();
    await arrival('n1', 'Ben');

    const changed = makeNotification('n1', { actor: person('Benjamin'), actors: [person('Benjamin')] });
    await listBecomes([changed]);

    expect(screen.getByRole('link', { name: 'Benjamin replied to your post' })).toBeInTheDocument();
  });

  it('asks for as many lines as one page has while it has lines to follow, and for nothing without a pop-up', async () => {
    renderApp();
    await settle();
    await listBecomes([]);
    expect(api.list).not.toHaveBeenCalled();

    await arrival('n1', 'Ben');
    expect(api.list).toHaveBeenLastCalledWith({ limit: 5 });
    await listBecomes(lines);
    expect(api.list).toHaveBeenLastCalledWith({ limit: 100 });
  });

  it('looks again after a new connection', async () => {
    renderApp();
    await settle();
    await arrival('n1', 'Ben');
    api.list.mockResolvedValue(page([]));

    act(() => emitConnectionState('connected', 'unavailable'));
    act(() => emitConnectionState('unavailable', 'connected'));
    await settle();

    expect(popup()).toBeNull();
  });

  /**
   * The next request waits: the returned function gives its answer
   */
  const holdNextList = () => {
    let answer: (items: Notification[]) => void = () => undefined;
    api.list.mockReturnValueOnce(new Promise((resolve) => (answer = (items) => resolve(page(items)))));
    return async (items: Notification[]) => {
      answer(items);
      await settle();
    };
  };
  const changed = async (cuid: string | null) => {
    emitSocketEvent(channel, 'notifications.changed', { notification_cuid: cuid, community_cuid: 'c1' });
    await settle(NOTIFICATION_DEBOUNCE_MS);
  };

  it('keeps a line that came while an older request was on its way', async () => {
    renderApp();
    await settle();
    await arrival('n1', 'Ben');
    const before = lines;
    const answer = holdNextList();
    await changed(null);
    await arrival('n2', 'Carl');
    expect(screen.getByRole('link', { name: '2 new for you' })).toBeInTheDocument();

    await answer(before);

    expect(screen.getByRole('link', { name: '2 new for you' })).toBeInTheDocument();
  });

  it('goes when its line went while the request for its arrival was on its way', async () => {
    renderApp();
    await settle();
    const line = makeNotification('n1', { actor: person('Ben'), actors: [person('Ben')] });
    const answer = holdNextList();
    await changed('n1');
    // The comment is deleted at once: no pop-up is there yet
    api.list.mockResolvedValue(page([]));
    await changed(null);
    expect(popup()).toBeNull();
    expect(api.list).toHaveBeenCalledTimes(1);

    await answer([line]);

    expect(popup()).toBeNull();
    expect(api.list).toHaveBeenCalledTimes(2);
  });

  it('waits with the focus in it when its line goes, and goes when the focus leaves', async () => {
    renderApp();
    await settle();
    await arrival('n1', 'Ben');
    act(() => screen.getByRole('link', { name: 'Ben replied to your post' }).focus());

    await listBecomes([]);
    expect(screen.getByRole('link', { name: 'Ben replied to your post' })).toHaveFocus();

    act(() => screen.getByRole('button', { name: /^Notifications/ }).focus());
    expect(popup()).toBeNull();
  });

  it('marks the line as read when the member follows its link', async () => {
    renderApp();
    await settle();
    await arrival('n1', 'Ben');

    fireEvent.click(screen.getByRole('link', { name: 'Ben replied to your post' }));

    expect(api.read).toHaveBeenCalledWith('n1');
    expect(popup()).toBeNull();
  });
});

describe('the pop-up of a line of an event that the member answered (#1482)', () => {
  const zone = 'Asia/Singapore';
  const start = new Date('2026-11-18T16:00:00Z');
  const end = new Date('2026-11-18T17:00:00Z');
  let api: ReturnType<typeof spyOnNotificationApi>;

  beforeEach(() => {
    vi.useFakeTimers();
    setVisibility('visible');
    shared.props = { communityCount: 1, auth: { user: { cuid: 'u1', notification_popups: true } } };
    window.history.pushState({}, '', '/');
    api = spyOnNotificationApi();
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  const eventLine = (cuid: string, changes: Parameters<typeof makeNotification>[1]) =>
    makeNotification(cuid, {
      kind: 'event_changed',
      reason: 'answered_event',
      event_change: 'moved',
      actor: null,
      actors: [],
      title: 'Weekly review office hour',
      event_starts_at: start,
      event_ends_at: end,
      target: {
        ...makeNotification(cuid).target,
        post_slug: null,
        post_cuid: null,
        comment_cuid: null,
        event_cuid: 'e1',
        event_slug: 'weekly-review',
      },
      ...changes,
    });

  const arrive = async (line: ReturnType<typeof makeNotification>) => {
    api.list.mockResolvedValue(page([line]));
    emitSocketEvent(channel, 'notifications.changed', { notification_cuid: line.cuid, community_cuid: 'c1' });
    await settle(NOTIFICATION_DEBOUNCE_MS);
  };

  const renderApp = () =>
    render(
      <AccountTimeZoneProvider value={zone}>
        <NotificationsProvider userCuid="u1">
          <NotificationBell />
        </NotificationsProvider>
      </AccountTimeZoneProvider>,
    );

  it('writes the new time in the zone of the account, in the pop-up and in the live region', async () => {
    renderApp();
    await settle();

    await arrive(eventLine('n1', {}));

    const text = `Moved: Weekly review office hour. New time: ${formatEventRange(start, end, zone)}`;
    expect(text).toContain('Singapore Standard Time');
    expect(screen.getByRole('link', { name: text })).toHaveAttribute('href', '/events.show/knowii/open/weekly-review');
    expect(screen.getByRole('status')).toHaveTextContent(text);
  });

  it('writes a reminder in the zone of the account, with "Join" for an event with a meeting address, and has no violation (axe)', async () => {
    const { container } = renderApp();
    await settle();

    await arrive(eventLine('n2', { kind: 'event_reminder_1h', reason: 'said_yes', event_change: null, can_join: true }));

    const text = `${formatEventSoon(start, zone)}: Weekly review office hour. Join`;
    expect(screen.getByRole('link', { name: text })).toBeInTheDocument();
    expect(screen.getByRole('status')).toHaveTextContent(text);

    vi.useRealTimers();
    const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
    expect(results.violations.map((violation) => violation.id)).toEqual([]);
  });
});

describe('a line about what the open page shows is seen (#1393, design 6.1)', () => {
  let api: ReturnType<typeof spyOnNotificationApi>;

  beforeEach(() => {
    vi.useFakeTimers();
    setVisibility('visible');
    shared.props = { communityCount: 1, auth: { user: { cuid: 'u1' } } };
    window.history.pushState({}, '', '/posts.show/knowii/open/post-n1');
    api = spyOnNotificationApi();
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    setVisibility('visible');
  });

  const arrival = async (cuid: string, changes = {}) => {
    api.list.mockResolvedValue(page([makeNotification(cuid, changes)]));
    emitSocketEvent(channel, 'notifications.changed', { notification_cuid: cuid, community_cuid: 'c1' });
    await settle(NOTIFICATION_DEBOUNCE_MS);
  };
  const open = async () => {
    render(<NotificationsProvider userCuid="u1">{null}</NotificationsProvider>);
    await settle();
  };

  it('marks the line of a new comment of the open page, once', async () => {
    await open();

    await arrival('n1');
    act(() => setVisibility('visible'));

    expect(api.seen).toHaveBeenCalledExactlyOnceWith(['n1'], { n1: makeNotification('n1').updated_at.toISOString() });
  });

  it('marks no line of another page, and no line that is about no comment and no message', async () => {
    await open();

    await arrival('n2');
    await arrival('n1', { kind: 'mention', target: { ...makeNotification('n1').target, comment_cuid: null } });

    expect(api.seen).not.toHaveBeenCalled();
  });

  it('waits in a hidden tab until the member comes back', async () => {
    await open();
    setVisibility('hidden');
    await arrival('n1');
    expect(api.seen).not.toHaveBeenCalled();

    act(() => setVisibility('visible'));

    expect(api.seen).toHaveBeenCalledExactlyOnceWith(['n1'], { n1: makeNotification('n1').updated_at.toISOString() });
  });

  const showPage = (lines: { cuid: string; updated_at: string }[]) => {
    shared.props = { ...shared.props, unseenNotifications: lines };
  };
  const at = '2026-11-23T10:00:00Z';

  it('marks the lines about the page that loads, and loads the number again', async () => {
    showPage([
      { cuid: 'load1', updated_at: at },
      { cuid: 'load2', updated_at: at },
    ]);

    await open();

    expect(api.seen).toHaveBeenCalledExactlyOnceWith(['load1', 'load2'], { load1: at, load2: at });
    expect(api.count).toHaveBeenCalledTimes(2);
  });

  it('marks nothing for a page that loads, or loads again, in a hidden tab, until the member comes', async () => {
    setVisibility('hidden');
    showPage([{ cuid: 'hidden1', updated_at: at }]);
    const { rerender } = render(<NotificationsProvider userCuid="u1">{null}</NotificationsProvider>);
    await settle();
    showPage([
      { cuid: 'hidden1', updated_at: at },
      { cuid: 'hidden2', updated_at: at },
    ]);
    rerender(<NotificationsProvider userCuid="u1">{null}</NotificationsProvider>);
    await settle();
    expect(api.seen).not.toHaveBeenCalled();

    act(() => setVisibility('visible'));
    await settle();

    expect(api.seen).toHaveBeenCalledExactlyOnceWith(['hidden1', 'hidden2'], { hidden1: at, hidden2: at });
  });

  it('marks a line of an old page once, and again when a newer page has it with a new reply', async () => {
    showPage([{ cuid: 'old1', updated_at: at }]);
    const first = render(<NotificationsProvider userCuid="u1">{null}</NotificationsProvider>);
    await settle();
    first.unmount();

    // "Back": the same props again
    const back = render(<NotificationsProvider userCuid="u1">{null}</NotificationsProvider>);
    await settle();
    expect(api.seen).toHaveBeenCalledTimes(1);
    back.unmount();

    showPage([{ cuid: 'old1', updated_at: '2026-11-23T10:05:00Z' }]);
    await open();
    expect(api.seen).toHaveBeenCalledTimes(2);
  });

  it('tries again at the next return to the tab when the server did not answer', async () => {
    api.seen.mockResolvedValueOnce({ ok: false, status: 500, message: 'Failed', errors: {} });
    showPage([{ cuid: 'again1', updated_at: at }]);
    await open();

    act(() => setVisibility('visible'));
    await settle();

    expect(api.seen).toHaveBeenCalledTimes(2);
  });

  it('forgets the line when the member comes back to another page', async () => {
    await open();
    setVisibility('hidden');
    await arrival('n1');
    window.history.pushState({}, '', '/posts.show/knowii/open/post-other');

    act(() => setVisibility('visible'));

    expect(api.seen).not.toHaveBeenCalled();
  });
});
