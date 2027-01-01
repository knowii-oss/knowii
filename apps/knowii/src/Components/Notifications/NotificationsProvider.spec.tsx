import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import { hearPageAccount, pageAccountAnswered, setPageAccount } from '@knowii/common';
import { emitConnectionState, fakeEcho, joinedPresenceChannels, subscribedAgain } from '@/test-utils/fake-echo';
import { spyOnNotificationApi } from '@/test-utils/notifications';
import { forgetHistory, forgetHistoryOfClosedSpaces } from '../../history-spaces';
import { NotificationsProvider } from './NotificationsProvider';

const shown = vi.hoisted((): { props: Record<string, unknown> } => ({ props: { communityCount: 1 } }));

vi.mock('@inertiajs/react', () => ({
  router: { clearHistory: vi.fn(), reload: vi.fn(), visit: vi.fn() },
  usePage: () => ({ props: shown.props, url: '/' }),
}));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));

describe('the live connection of a signed-in page (ADR 0075)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('joins the presence channel of the account at once, so that the server can end the connections of the account', () => {
    spyOnNotificationApi();
    const join = vi.spyOn(window.Echo, 'join');

    const { unmount } = render(<NotificationsProvider userCuid="u1">{null}</NotificationsProvider>);

    expect(joinedPresenceChannels()).toEqual(['user.u1']);
    expect(join).toHaveBeenCalledWith('user.u1');

    // The next page of the same account keeps the channel: it is never left while the page lives
    const leave = vi.spyOn(window.Echo, 'leaveChannel');
    unmount();
    expect(leave).not.toHaveBeenCalledWith('presence-user.u1');
  });

  it('closes on the page of another account than the one of now, and comes back with the account of the page (ADR 0107)', () => {
    spyOnNotificationApi();
    setPageAccount('u1');
    const { unmount } = render(<NotificationsProvider userCuid="u1">{null}</NotificationsProvider>);
    const state = () => fakeEcho.connector.pusher.connection.state;
    const isOfAnother = (name: string | null) => act(() => void hearPageAccount({ metadata: { signed_in_as: name } }, false));

    for (const name of ['Cem', null]) {
      isOfAnother(name);
      expect(state()).toBe('disconnected');
      act(() => pageAccountAnswered());
      expect(state()).toBe('connected');
    }

    // The sign-in page has no connection. The next page of the account opens it, and asks for its own channel again
    isOfAnother(null);
    act(() => setPageAccount(null));
    unmount();
    expect(state()).toBe('disconnected');
    subscribedAgain.mockClear();
    setPageAccount('u1');
    const next = render(<NotificationsProvider userCuid="u1">{null}</NotificationsProvider>);
    expect(state()).toBe('connected');
    expect(subscribedAgain.mock.calls).toContainEqual(['presence-user.u1']);

    // Only the page of an account has a connection to close
    next.unmount();
    isOfAnother('Cem');
    expect(state()).toBe('connected');
    setPageAccount(null);
  });
});

/*
 * The server ends the connections of an account whose access shrinks: a connection that starts says that the pages of the
 * communities that are not on the screen may be closed now (history-spaces.ts)
 */
describe('the history of the tab when the live connection starts', () => {
  const clearHistory = vi.mocked(router.clearHistory);
  const propsOf = (community: string, space: string) => ({
    community: { cuid: community },
    spaceGroups: [{ cuid: 'g1', spaces: [{ cuid: space }] }],
  });

  beforeEach(() => {
    spyOnNotificationApi();
    forgetHistory();
    forgetHistoryOfClosedSpaces({ component: 'Spaces/Show', props: propsOf('harbour', 'plans') });
    clearHistory.mockClear();
  });

  afterEach(() => {
    shown.props = { communityCount: 1 };
  });

  it.each([
    ['after a drop', 'unavailable'],
    // The page was opened during the drop
    ['for the first time', 'connecting'],
  ])('forgets the pages of another community %s, and an open form keeps its text', async (_when, previous) => {
    shown.props = propsOf('library', 'books');
    forgetHistoryOfClosedSpaces({ component: 'Spaces/Show', props: shown.props });
    render(
      <NotificationsProvider userCuid="u1">
        <textarea aria-label="Your post" />
      </NotificationsProvider>,
    );
    const field = screen.getByLabelText('Your post');
    await userEvent.type(field, 'Not sent yet');

    act(() => emitConnectionState('connected', previous));
    expect(clearHistory).not.toHaveBeenCalled();
    act(() => emitConnectionState(previous, 'connected'));

    expect(clearHistory).toHaveBeenCalledOnce();
    expect(screen.getByLabelText('Your post')).toBe(field);
    expect(field).toHaveValue('Not sent yet');
    expect(router.visit).not.toHaveBeenCalled();
    expect(router.reload).not.toHaveBeenCalled();
  });

  it('keeps the pages when the tab read the community on the screen only: its shell loads the navigation again', () => {
    shown.props = propsOf('harbour', 'plans');
    render(<NotificationsProvider userCuid="u1">{null}</NotificationsProvider>);

    act(() => emitConnectionState('unavailable', 'connected'));

    expect(clearHistory).not.toHaveBeenCalled();
  });
});
