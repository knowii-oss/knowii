import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, renderHook } from '@testing-library/react';
import { leaveAllPresenceChannels, usePresence } from '@knowii/common';
import { emitPresenceHere, emitWhisper, fakeEcho } from '@/test-utils/fake-echo';

const channel = 'community.c1.online';

const renderPresence = () =>
  renderHook(
    ({ visible, name = channel }: { visible: boolean; name?: string }) =>
      usePresence({
        channel: name,
        visible,
        fetchMembers: () => Promise.resolve({ ok: true, message: '', data: [] }),
        currentUserCuid: 'me',
      }),
    { initialProps: { visible: true } as { visible: boolean; name?: string } },
  );

describe('leaving every presence channel at once (#1187)', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.spyOn(fakeEcho, 'leaveChannel');
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  it('a page that went leaves its channel a little later, once', () => {
    renderPresence().unmount();
    expect(fakeEcho.leaveChannel).not.toHaveBeenCalled();

    vi.advanceTimersByTime(3000);

    expect(fakeEcho.leaveChannel).toHaveBeenCalledExactlyOnceWith(`presence-${channel}`);
  });

  it('a page that comes back to a channel after it left joins it again', () => {
    vi.spyOn(fakeEcho, 'join');
    const page = renderPresence();
    page.rerender({ visible: true, name: 'community.c2.online' });
    vi.advanceTimersByTime(5000);
    expect(fakeEcho.leaveChannel).toHaveBeenCalledExactlyOnceWith(`presence-${channel}`);

    page.rerender({ visible: true });
    const ada = { cuid: 'ada', name: 'Ada', username: 'ada', avatar_url: null };
    act(() => emitPresenceHere(channel, [ada]));
    vi.advanceTimersByTime(10_000);

    expect(fakeEcho.join).toHaveBeenCalledTimes(3);
    expect(page.result.current.members).toEqual([ada]);
  });

  it('leaves now, and nothing of a page that went runs later', () => {
    const page = renderPresence();
    act(() => emitPresenceHere(channel, [{ cuid: 'ada', name: 'Ada', username: 'ada', avatar_url: null }]));
    act(() => emitWhisper(channel, 'typing', { scope: '', typing: true }, 'ada'));
    page.unmount();
    // The end of the typing signal, and the leave
    expect(vi.getTimerCount()).toBe(2);

    leaveAllPresenceChannels();

    expect(fakeEcho.leaveChannel).toHaveBeenCalledExactlyOnceWith(`presence-${channel}`);
    expect(vi.getTimerCount()).toBe(0);
  });

  it('a member who hides their status and shows it again at once stays in the channel', () => {
    const page = renderPresence();
    leaveAllPresenceChannels();
    page.rerender({ visible: false });
    vi.mocked(fakeEcho.leaveChannel).mockClear();

    page.rerender({ visible: true });
    vi.advanceTimersByTime(10_000);

    expect(fakeEcho.leaveChannel).not.toHaveBeenCalled();
  });
});
