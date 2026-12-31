import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from '@knowii/common';
import { EVENT_END, EVENT_START } from '@/test-utils/events';
import { FalseMediaDevices, deviceError, falseTrack } from '@/test-utils/false-devices';
import { FalseRoomApi, ROOM_IDS, refused } from '@/test-utils/false-room-api';
import { canShareScreen } from './room-screen';
import { RoomSession } from './room-session';

const { room: calls } = knowiiApiClient.communities.events;

let api: FalseRoomApi;
let browser: FalseMediaDevices;
let session: RoomSession;
let stop: () => void;

const settle = (ms = 0) => vi.advanceTimersByTimeAsync(ms);
const state = () => session.screen.getState();
const notice = () => session.getState().notice;
// What Ben sees of the people who share
const seen = () =>
  api.others
    .get('u2')
    ?.getState()
    .people.filter((one) => one.screen)
    .map((one) => one.cuid);
const asked = () => vi.mocked(calls.setScreen).mock.calls.map(([, , , isOn, insteadOf]) => [isOn, insteadOf]);
const press = async () => {
  session.screen.press();
  await settle();
};
const later = () => {
  let resolve: () => void = () => undefined;
  const promise = new Promise<void>((done) => (resolve = done));
  return { promise, resolve: () => resolve() };
};
const OFF = { step: 'off', holder: null, hasSound: false };

beforeEach(async () => {
  localStorage.clear();
  vi.useFakeTimers({ now: Date.parse(EVENT_START) });
  api = new FalseRoomApi().install();
  browser = new FalseMediaDevices().install();
  api.openRoom();
  await api.comesIn('u2');
  await api.comesIn('u3');
  session = new RoomSession(ROOM_IDS, api.makes);
  stop = session.start({ starts_at: EVENT_START, ends_at: EVENT_END });
  await settle();
  session.toDoor();
  await session.join();
  await settle();
});
afterEach(() => {
  stop();
  vi.useRealTimers();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe('the shared screen of this person (#1934)', () => {
  it('asks the browser, then our server, and only then somebody sees it', async () => {
    browser.hasScreenSound = true;
    const answers = later();
    vi.mocked(calls.setScreen).mockImplementationOnce(async () => {
      await answers.promise;
      return refused(503, 'The rooms do not answer at the moment. Try again.');
    });
    await press();
    expect(browser.screens).toHaveLength(2);
    expect(state().step).toBe('asking');
    expect(seen()).toEqual([]);
    answers.resolve();
    await settle();
    expect(state()).toEqual(OFF);
    expect(notice()).toBe('The rooms do not answer at the moment. Try again.');
    expect(browser.screens.every((one) => one.readyState === 'ended')).toBe(true);

    await press();
    expect(state()).toEqual({ step: 'on', holder: null, hasSound: true });
    expect(seen()).toEqual(['u1']);
    expect(api.connection.sent('screen-sound')).toBeDefined();
    expect(browser.screens[2]?.contentHint).toBe('detail');
  });

  it.each([
    ['the button of the room', () => session.screen.press()],
    ['the button of the browser, or a window that closed', () => browser.screens[0]?.emit('ended')],
  ])('stops with %s, and the right goes back', async (_name, ends) => {
    await press();
    ends();
    await settle();
    expect(state()).toEqual(OFF);
    expect(seen()).toEqual([]);
    expect(browser.screens[0]?.readyState).toBe('ended');
    expect(asked()).toEqual([
      [true, undefined],
      [false, undefined],
    ]);
    expect(notice()).toBeNull();
  });

  it('asks for a sharp picture, 15 times a second at most, and neither for this page nor for the sound of the whole system', async () => {
    const asks = vi.spyOn(navigator.mediaDevices, 'getDisplayMedia');
    await press();
    expect(asks).toHaveBeenCalledExactlyOnceWith(
      expect.objectContaining({
        video: { width: { max: 1920 }, height: { max: 1080 }, frameRate: { max: 15 } },
        selfBrowserSurface: 'exclude',
        systemAudio: 'exclude',
      }),
    );
  });

  it('asks once more for its largest size when the browser gives a larger picture, now or after the next choice', async () => {
    const track = falseTrack('camera', 'screen');
    const sizes = vi.spyOn(track, 'getSettings').mockReturnValue({ width: 1920, height: 1080 });
    const applies = vi.fn().mockRejectedValue(deviceError('OverconstrainedError'));
    track.applyConstraints = applies;
    const stream = { getTracks: () => [track], getVideoTracks: () => [track], getAudioTracks: () => [] };
    vi.spyOn(navigator.mediaDevices, 'getDisplayMedia').mockResolvedValue(stream as unknown as MediaStream);
    await press();
    expect(applies).not.toHaveBeenCalled();

    // Another window, in the bar of the browser
    sizes.mockReturnValue({ width: 1500, height: 2880 });
    track.emit('configurationchange');
    await settle();
    expect(applies).toHaveBeenCalledExactlyOnceWith({ width: { max: 1920 }, height: { max: 1080 }, frameRate: { max: 15 } });
    expect(state().step).toBe('on');
  });

  it('says nothing when the person closes the question of the browser, and what to do when the system holds the screen back', async () => {
    browser.refusesScreen = deviceError('NotAllowedError', 'Permission denied');
    await press();
    expect([state(), notice()]).toEqual([OFF, null]);
    browser.refusesScreen = deviceError('NotAllowedError', 'Permission denied by system');
    await press();
    expect(notice()).toBe(
      'Your computer does not let this browser show the screen. Allow it in the settings of the system, then try again.',
    );
    browser.refusesScreen = deviceError('NotReadableError');
    await press();
    expect(notice()).toBe('We could not share your screen. Try again.');
    expect(calls.setScreen).not.toHaveBeenCalled();
  });

  it('asks before it takes the place of somebody, and the browser asks after the press', async () => {
    await api.shares('u2');
    await press();
    expect(state()).toMatchObject({ step: 'off', holder: { cuid: 'u2', name: 'Ben Host' } });
    expect(browser.screens).toEqual([]);
    session.screen.cancel();
    expect(state()).toEqual(OFF);
    expect(seen()).toEqual(['u2']);

    await press();
    session.screen.takesPlace();
    await settle();
    expect(state()).toMatchObject({ step: 'on', holder: null });
    expect(seen()).toEqual(['u1']);
    expect(asked()).toEqual([[true, 'u2']]);
  });

  it('asks when somebody was faster, and the chosen screen waits unseen', async () => {
    // Ben has the right, and his picture is not there yet
    api.media.allow(api.name, 'u2', ['screen']);
    await press();
    expect(state()).toMatchObject({ step: 'asking', holder: { cuid: 'u2', name: 'Ben Host' } });
    expect(seen()).toEqual([]);
    expect(browser.screens.map((one) => one.readyState)).toEqual(['live']);

    // Meanwhile Cem took it from Ben: the question comes again, with his name
    api.media.allow(api.name, 'u2', []);
    api.media.allow(api.name, 'u3', ['screen']);
    session.screen.takesPlace();
    await settle();
    expect(state().holder).toEqual({ cuid: 'u3', name: 'Cem Aksoy' });
    session.screen.takesPlace();
    await settle();
    expect(state().step).toBe('on');
    expect(seen()).toEqual(['u1']);
    // One question of the browser for all of it
    expect(browser.shared).toHaveLength(1);
  });

  it('stops the chosen screen on "Cancel"', async () => {
    api.media.allow(api.name, 'u2', ['screen']);
    await press();
    session.screen.cancel();
    await settle();
    expect(state()).toEqual(OFF);
    expect(browser.screens[0]?.readyState).toBe('ended');
    expect(asked()).toEqual([[true, undefined]]);
  });

  it('ends at once when somebody takes the place, and says who', async () => {
    await press();
    api.media.allow(api.name, 'u1', []);
    await api.shares('u2');
    await settle();
    expect(state()).toEqual(OFF);
    expect(browser.screens[0]?.readyState).toBe('ended');
    expect(notice()).toBe('Ben Host shares now, in place of your screen.');
    // Our server took the right already
    expect(asked()).toEqual([[true, undefined]]);
  });

  it('ends when the team ends it, and can start again', async () => {
    await press();
    api.media.allow(api.name, 'u1', []);
    await settle(500);
    expect(state().step).toBe('on');
    await settle(600);
    expect(state()).toEqual(OFF);
    expect(notice()).toBe('Your shared screen was ended. You can share it again.');
    await press();
    expect(seen()).toEqual(['u1']);
    expect(notice()).toBeNull();
  });

  it('gives the right back when the person stopped before the answer came', async () => {
    const answers = later();
    const real = vi.mocked(calls.setScreen).getMockImplementation();
    vi.mocked(calls.setScreen).mockImplementationOnce(async (...given) => {
      await answers.promise;
      return real ? real(...given) : refused(500);
    });
    await press();
    browser.screens[0]?.emit('ended');
    answers.resolve();
    await settle();
    expect(state()).toEqual(OFF);
    expect(seen()).toEqual([]);
    expect(api.media.rights(api.name, 'u1')).toEqual([]);
  });

  it('shares after a quick "stop, share"', async () => {
    await press();
    session.screen.press();
    session.screen.press();
    await settle();
    expect(state().step).toBe('on');
    expect(seen()).toEqual(['u1']);
    expect(api.media.rights(api.name, 'u1')).toEqual(['screen']);
  });

  it('asks the browser once after a double press on "Share my screen instead", and keeps no capture after the end', async () => {
    await api.shares('u2');
    await press();
    session.screen.takesPlace();
    // The second press comes while the question closes: on the button, or beside it
    session.screen.takesPlace();
    session.screen.cancel();
    await settle();
    expect(state().step).toBe('on');
    expect(browser.shared).toHaveLength(1);
    expect(asked()).toEqual([[true, 'u2']]);
    session.screen.stop();
    await settle();
    expect(browser.screens.map((one) => one.readyState)).toEqual(['ended']);
  });

  it('goes on with a new screen when the answer about the one before comes late', async () => {
    const answers = later();
    const real = vi.mocked(calls.setScreen).getMockImplementation();
    vi.mocked(calls.setScreen).mockImplementationOnce(async (...given) => {
      await answers.promise;
      return real ? real(...given) : refused(500);
    });
    await press();
    browser.screens[0]?.emit('ended');
    await press();
    answers.resolve();
    await settle(3000);
    expect(state().step).toBe('on');
    expect(seen()).toEqual(['u1']);
    expect(api.media.rights(api.name, 'u1')).toEqual(['screen']);
  });

  it('names the person who took the place, also when their screen comes late', async () => {
    await press();
    api.media.allow(api.name, 'u1', []);
    await settle(1500);
    expect(notice()).toBe('Your shared screen was ended. You can share it again.');
    await api.shares('u2');
    await settle();
    expect(notice()).toBe('Ben Host shares now, in place of your screen.');
    // Once, and not for each person who shares later
    session.say(null);
    await api.shares('u3');
    await settle();
    expect(notice()).toBeNull();
  });

  it('can stop as soon as somebody sees it, also while its sound is on its way', async () => {
    browser.hasScreenSound = true;
    const waits = later();
    const { send } = api.connection;
    vi.spyOn(api.connection, 'send').mockImplementation(async (source, track) => {
      if (source === 'screen-sound' && track !== null) {
        await waits.promise;
      }
      return send(source, track);
    });
    await press();
    expect(seen()).toEqual(['u1']);
    expect(state()).toEqual({ step: 'on', holder: null, hasSound: true });
    session.screen.press();
    waits.resolve();
    await settle();
    expect(seen()).toEqual([]);
    expect(state()).toEqual(OFF);
    expect(browser.screens.every((one) => one.readyState === 'ended')).toBe(true);
  });

  it('ends with the session, also while the browser asks', async () => {
    const release = browser.holdBack();
    session.screen.press();
    await settle();
    expect(state().step).toBe('choosing');
    await session.leave();
    release();
    await settle();
    expect(state()).toEqual(OFF);
    expect(browser.screens.map((one) => one.readyState)).toEqual(['ended']);
    expect(calls.setScreen).not.toHaveBeenCalled();

    session.toDoor();
    // A place of the second in which this person left opens nothing yet
    const going = session.join();
    await settle(3000);
    await going;
    await press();
    expect(state().step).toBe('on');
    await session.leave();
    expect(browser.screens.map((one) => one.readyState)).toEqual(['ended', 'ended']);
    expect(state()).toEqual(OFF);
  });

  it('goes on while the connection comes back', async () => {
    await press();
    api.isOffline = true;
    api.connection.end('lost');
    await settle(3000);
    expect(state().step).toBe('on');
    api.isOffline = false;
    await settle(5000);
    expect(state().step).toBe('on');
  });

  it.each([refused(0), refused(500), refused(503)])('gives the right back when nobody knows if our server gave it', async (answer) => {
    api.next.setScreen = [answer];
    await press();
    expect(state()).toEqual(OFF);
    expect(notice()).toBe(answer.message);
    expect(asked()).toEqual([
      [true, undefined],
      [false, undefined],
    ]);
  });

  it('knows a browser that cannot share', () => {
    expect(canShareScreen()).toBe(true);
    browser.shared = null;
    browser.install();
    expect(canShareScreen()).toBe(false);
  });
});
