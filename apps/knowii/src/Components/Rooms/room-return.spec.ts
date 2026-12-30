import type { MockInstance } from 'vitest';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ApiMetadataResult, ApiResult, RoomPlace } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { EVENT_END, EVENT_START } from '@/test-utils/events';
import { FalseMediaDevices } from '@/test-utils/false-devices';
import { FalseConnection } from '@/test-utils/false-room';
import { FalseRoomApi, ROOM_IDS, refused } from '@/test-utils/false-room-api';
import { RoomSession } from './room-session';
import { ROOM_WORDS } from './room-words';

const { room: calls } = knowiiApiClient.communities.events;

let api: FalseRoomApi;
let browser: FalseMediaDevices;
let session: RoomSession;
let stop: () => void;
let onLine: MockInstance<() => boolean>;
// Both lines on the page at one moment, or a microphone that is heard before the page says that it is on
let wrong: string[];

const settle = (ms = 0) => vi.advanceTimersByTimeAsync(ms);
const state = () => session.getState();
const seenByBen = () =>
  api.others
    .get('u2')
    ?.getState()
    .people.find((one) => one.cuid === 'u1');
const heardTrack = () => api.connection.sent('microphone');
const isHeard = () => heardTrack()?.enabled === true;
const turnedOff = (what: 'microphone' | 'screen') => ({ what, at: new Date() });
const BACK_ON = ROOM_WORDS.isBack(true, false);
const BACK_OFF = ROOM_WORDS.isBack(false, false);

function later<T>(): { promise: Promise<T>; resolve: (value: T) => void } {
  let resolve: (value: T) => void = () => undefined;
  const promise = new Promise<T>((done) => (resolve = done));
  return { promise, resolve: (value) => resolve(value) };
}

beforeEach(async () => {
  localStorage.clear();
  vi.useFakeTimers({ now: Date.parse(EVENT_START) });
  vi.spyOn(Math, 'random').mockReturnValue(0);
  api = new FalseRoomApi().install();
  browser = new FalseMediaDevices().install();
  onLine = vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(true);
  api.openRoom();
  await api.comesIn('u2');
  session = new RoomSession(ROOM_IDS, api.makes);
  stop = session.start({ starts_at: EVENT_START, ends_at: EVENT_END });
  await settle();
  wrong = [];
  let hasSaid = true;
  session.subscribe(() => {
    const { isAway, notice, step } = state();
    hasSaid = !isAway && (hasSaid || step !== 'in');
    if (isAway && notice?.startsWith('You are connected again.')) {
      wrong.push('both lines');
    }
    hasSaid ||= notice?.startsWith('You are connected again.') === true;
    if (!hasSaid && isHeard()) {
      wrong.push('heard before the words');
    }
  });
});
afterEach(() => {
  expect(wrong).toEqual([]);
  stop();
  vi.useRealTimers();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

async function goIn(kinds: readonly ('microphone' | 'camera' | 'screen')[] = ['microphone', 'camera', 'screen']): Promise<void> {
  session.toDoor();
  for (const kind of ['microphone', 'camera'] as const) {
    if (kinds.includes(kind)) {
      await session.devices.turnOn(kind);
    }
  }
  await session.join();
  await settle();
  if (kinds.includes('screen')) {
    session.screen.press();
    await settle();
  }
  vi.mocked(calls.join).mockClear();
}

/**
 * The network goes, and the browser knows it: the connection closes, and nothing gets through
 */
function loses(): void {
  onLine.mockReturnValue(false);
  api.isOffline = true;
  api.connection.end('lost');
}

function isBack(): void {
  onLine.mockReturnValue(true);
  api.isOffline = false;
  window.dispatchEvent(new Event('online'));
}

/**
 * The connection is closed, and nothing gets through for this time
 */
async function cut(ms: number): Promise<void> {
  loses();
  await settle(ms);
  onLine.mockReturnValue(true);
  api.isOffline = false;
}

describe('what comes back after a lost connection, by the clock of the wall (#1934)', () => {
  it('says "Connecting again", and keeps the people on the screen without their pictures', async () => {
    await goIn();
    await cut(3000);
    expect(state()).toMatchObject({ step: 'in', isAway: true, notice: null });
    expect(state().kept?.map(({ cuid, camera, screen }) => [cuid, camera, screen])).toEqual([
      ['u1', false, false],
      ['u2', false, false],
    ]);
    expect(isHeard()).toBe(false);
  });

  it.each([
    ['a new connection', () => cut(10_000)],
    ['a restart of the media server', async () => api.restart()],
  ])('brings everything back within 15 seconds: %s', async (_how, breaks) => {
    await goIn();
    await breaks();
    await settle(4500);
    expect(state()).toMatchObject({ step: 'in', isAway: false, kept: null, notice: BACK_ON });
    expect(isHeard()).toBe(true);
    expect(api.connection.getState().people[0]).toMatchObject({ microphone: true, camera: true, screen: true });
    expect(session.screen.getState().step).toBe('on');
    expect(vi.mocked(calls.join).mock.lastCall?.[3]).toEqual({ device: expect.any(String), again: true });
  });

  it('says that the microphone is on a second before somebody hears it', async () => {
    await goIn(['microphone']);
    api.connection.end('lost');
    await settle(500);
    expect(state()).toMatchObject({ isAway: false, notice: BACK_ON });
    expect(isHeard()).toBe(false);
    expect(seenByBen()?.microphone).toBe(false);
    await settle(1000);
    expect(isHeard()).toBe(true);
    expect(seenByBen()?.microphone).toBe(true);
  });

  it('brings the person and the camera back within a minute, and neither the microphone nor the screen', async () => {
    await goIn();
    await cut(16_500);
    expect(session.devices.getState().microphone.on).toBe(false);
    expect(browser.screens[0]?.readyState).toBe('ended');
    await settle(20_000);
    expect(state()).toMatchObject({ isAway: false });
    expect(api.connection.getState().people[0]).toMatchObject({ microphone: false, camera: true, screen: false });
    expect(session.screen.getState().step).toBe('off');
    // The door does not remember it as a choice of this person
    expect(JSON.parse(localStorage.getItem('knowii:room-devices') ?? '{}')).toMatchObject({ microphone: { off: false } });
  });

  it('throws away a microphone that the browser gives after the 15 seconds, for a press of before', async () => {
    await goIn([]);
    api.isOffline = true;
    api.connection.end('lost');
    await settle(10_000);
    const release = browser.holdBack();
    void session.devices.turnOn('microphone');
    await settle(6000);
    release();
    await settle(100);
    expect(session.devices.getState().microphone).toMatchObject({ on: false, asking: false });
    expect(browser.live('microphone')).toEqual([]);
  });

  it.each([
    [['microphone'] as const, 'You are connected again. Your microphone is off.'],
    [['microphone', 'screen'] as const, 'You are connected again. Your microphone is off. Your screen is not shared any more.'],
  ])('says what is off after more than 15 seconds: %s', async (kinds, words) => {
    await goIn(kinds);
    await cut(16_500);
    // The next try is not later than 15 seconds after the one before
    window.dispatchEvent(new Event('online'));
    await settle(10);
    expect(state().notice).toBe(words);
    await settle(8000);
    expect(state().notice).toBeNull();
    await session.devices.turnOn('microphone');
    await settle();
    expect(isHeard()).toBe(true);
  });

  it('brings nothing back after a minute, and the door turns no microphone on', async () => {
    await goIn();
    await cut(61_500);
    expect(state()).toMatchObject({ step: 'page', back: 'lost', isAway: false, kept: null, connection: null });
    expect([...browser.live('microphone'), ...browser.live('camera')]).toEqual([]);
    vi.mocked(calls.join).mockClear();
    await settle(120_000);
    expect(calls.join).not.toHaveBeenCalled();

    session.toDoor();
    await settle();
    expect(session.devices.getState()).toMatchObject({ microphone: { on: false }, camera: { on: true } });
    session.toPage();
    // The next door is one like the others
    session.toDoor();
    await settle();
    expect(session.devices.getState().microphone.on).toBe(true);
  });

  it('makes the microphone itself silent from the loss on', async () => {
    await goIn(['microphone']);
    const track = heardTrack();
    expect(track?.enabled).toBe(true);
    loses();
    expect(track?.enabled).toBe(false);
  });

  it.each([
    [20, true],
    [61, false],
  ])('counts the time in which the page stands still before the word of our server: %d seconds', async (seconds, isIn) => {
    await goIn(['microphone']);
    const answer = later<void>();
    vi.mocked(calls.get).mockImplementationOnce(() => answer.promise.then(() => ({ ok: true, message: '', data: api.answer() })));
    api.connection.end('lost');
    await settle(100);
    const { connection } = api;
    expect(state().isAway).toBe(true);
    vi.setSystemTime(Date.now() + seconds * 1000);
    answer.resolve();
    await settle();
    expect(state().step).toBe(isIn ? 'in' : 'page');
    expect(connection.getState().status).toBe(isIn ? 'open' : 'closed');
    expect(session.devices.getState().microphone.on).toBe(false);
  });

  it('ends at once when this person is removed before the word of our server', async () => {
    await goIn(['microphone']);
    const answer = later<void>();
    vi.mocked(calls.get).mockImplementationOnce(() => answer.promise.then(() => ({ ok: true, message: '', data: api.answer() })));
    api.connection.end('lost');
    await settle(100);
    api.connection.end('out');
    answer.resolve();
    await settle(3000);
    expect(state()).toMatchObject({ step: 'page', back: 'out' });
    expect(calls.join).toHaveBeenCalledOnce();
  });

  it('keeps the place of the device that got the last one, when another device still comes in with an earlier one', async () => {
    const early = api.media.sign(api.name, 'u1');
    await goIn(['microphone']);
    await settle(1500);
    const other = new FalseConnection(api.media);
    await other.connect(early);
    await settle(3000);
    expect(state()).toMatchObject({ step: 'in', isAway: false });
    expect(isHeard()).toBe(true);
    expect(other.getState()).toMatchObject({ status: 'closed', closed: 'elsewhere' });
  });

  it('ends at once when the person goes on with another device later than that', async () => {
    await goIn(['microphone']);
    await settle(10_100);
    api.connection.end('elsewhere');
    expect(state()).toMatchObject({ step: 'page', back: 'elsewhere' });
    await settle(1000);
    expect(calls.join).not.toHaveBeenCalled();
  });

  it('counts a page that stood still from its last sign of life', async () => {
    await goIn(['microphone']);
    await settle(1000);
    vi.setSystemTime(Date.now() + 30_000);
    api.connection.end('lost');
    await settle(100);
    expect(state()).toMatchObject({ isAway: false, notice: BACK_OFF });

    await session.devices.turnOn('microphone');
    vi.setSystemTime(Date.now() + 5 * 60_000);
    // The page wakes up, and notices the lost connection some seconds later
    await settle(9000);
    expect(state().isAway).toBe(false);
    api.connection.end('lost');
    await settle(100);
    expect(state()).toMatchObject({ step: 'page', back: 'lost' });
  });

  it('counts a page that stands still while it connects again', async () => {
    await goIn(['microphone']);
    api.isOffline = true;
    api.connection.end('lost');
    await settle(3000);
    vi.setSystemTime(Date.now() + 14_000);
    api.isOffline = false;
    window.dispatchEvent(new Event('online'));
    await settle(100);
    expect(state()).toMatchObject({ isAway: false, notice: BACK_OFF });
  });

  it.each([
    ['half a minute', 30_000],
    ['an hour', 3_600_000],
  ])('counts the same when somebody sets the clock of the device back by %s meanwhile', async (_what, ms) => {
    await goIn(['microphone', 'camera']);
    api.isOffline = true;
    api.connection.end('lost');
    await settle(5000);
    vi.setSystemTime(Date.now() - ms);
    await settle(12_000);
    expect(session.devices.getState().microphone.on).toBe(false);
    api.isOffline = false;
    window.dispatchEvent(new Event('online'));
    await settle(100);
    expect(state()).toMatchObject({ isAway: false, notice: BACK_OFF });

    api.isOffline = true;
    api.connection.end('lost');
    await settle(5000);
    vi.setSystemTime(Date.now() - ms);
    await settle(57_000);
    expect(state()).toMatchObject({ step: 'page', back: 'lost' });
  });

  it('keeps what the person does meanwhile', async () => {
    await goIn(['microphone', 'camera']);
    await cut(5000);
    session.devices.turnOff('microphone', { keepsOpen: true });
    session.devices.turnOff('camera');
    await settle(5000);
    expect(state().notice).toBe(BACK_OFF);
    expect(seenByBen()).toMatchObject({ microphone: false, camera: false });

    await cut(20_000);
    await session.devices.turnOn('microphone');
    expect(isHeard()).toBe(false);
    window.dispatchEvent(new Event('online'));
    await settle(500);
    expect(state().notice).toBe(BACK_ON);
    await settle(1000);
    expect(isHeard()).toBe(true);
  });

  it('sends no camera that went off meanwhile', async () => {
    await goIn(['camera']);
    loses();
    session.devices.turnOff('camera');
    await settle(1000);
    isBack();
    await settle(100);
    expect(seenByBen()?.camera).toBe(false);
    expect(api.media.rights(api.name, 'u1')).toEqual([]);
  });

  it('says it again when the connection breaks again before the microphone is on', async () => {
    await goIn(['microphone']);
    api.connection.end('lost');
    await settle(500);
    expect(state().notice).toBe(BACK_ON);
    loses();
    expect(state()).toMatchObject({ isAway: true, notice: null });
    await settle(3000);
    expect(isHeard()).toBe(false);
    isBack();
    await settle(500);
    expect(state().notice).toBe(BACK_ON);
    expect(isHeard()).toBe(false);
    await settle(1000);
    expect(isHeard()).toBe(true);
  });
});

describe('the tries (#1934)', () => {
  const times = () => vi.mocked(calls.join).mock.calls.length;

  it('come with more and more time between them, and one of them just before the 15 seconds are over', async () => {
    await goIn(['microphone']);
    api.isOffline = true;
    api.connection.end('lost');
    const seen: number[] = [];
    for (let second = 0; second <= 59; second += 1) {
      await settle(second === 0 ? 0 : 1000);
      if (times() > seen.length) {
        seen.push(second);
      }
    }
    expect(seen).toEqual([0, 1, 3, 7, 13, 23, 38, 53]);
  });

  it.each([
    ['the network is there again', () => window.dispatchEvent(new Event('online'))],
    ['the page shows again', () => document.dispatchEvent(new Event('visibilitychange'))],
  ])('come at once when %s', async (_when, wakes) => {
    await goIn(['microphone']);
    await cut(8000);
    expect(times()).toBe(4);
    wakes();
    await settle(10);
    expect(times()).toBe(5);
    expect(state().isAway).toBe(false);
  });

  it('stay far below the 10 places a minute with a network that comes and goes', async () => {
    await goIn(['microphone']);
    const given: number[] = [];
    vi.mocked(calls.join).mockClear();
    const { join } = calls;
    const before = vi.mocked(join).getMockImplementation();
    vi.mocked(join).mockImplementation(async (...asked) => {
      const answer = await before?.(...asked);
      if (answer?.ok) {
        given.push(Date.now());
      }
      return answer ?? refused(0);
    });
    const inOneMinute = () => Math.max(...given.map((from) => given.filter((at) => at >= from && at < from + 60_000).length));
    const comesAndGoes = async (each: number, times: number) => {
      for (let time = 0; time < times && state().step === 'in'; time += 1) {
        loses();
        await settle(each);
        isBack();
        await settle(each);
      }
    };
    // Each 5 seconds: the person is back each time
    await comesAndGoes(5000, 12);
    expect(state()).toMatchObject({ step: 'in', isAway: false });
    expect(given).toHaveLength(12);
    expect(inOneMinute()).toBeLessThanOrEqual(8);
    // Each second: some of them wait
    await comesAndGoes(1000, 60);
    expect(inOneMinute()).toBe(8);
  });

  it('count when they go out, also when the answers get lost', async () => {
    await goIn(['microphone']);
    vi.mocked(calls.join).mockResolvedValue(refused(0));
    api.connection.end('lost');
    // Each look at the page is a try at once
    for (let look = 0; look < 20; look += 1) {
      await settle(1000);
      document.dispatchEvent(new Event('visibilitychange'));
    }
    await settle(20_000);
    expect(times()).toBe(8);
    expect(state()).toMatchObject({ step: 'in', isAway: true });
  });

  it('count nothing while the browser has no network', async () => {
    await goIn(['microphone']);
    loses();
    for (let look = 0; look < 12; look += 1) {
      await settle(1000);
      document.dispatchEvent(new Event('visibilitychange'));
    }
    expect(times()).toBeGreaterThan(8);
    isBack();
    await settle(10);
    expect(state().isAway).toBe(false);
  });

  it('never end the session after a 429: the person is back when our server takes a question again', async () => {
    await goIn(['camera']);
    const before = vi.mocked(calls.join).getMockImplementation();
    vi.mocked(calls.join).mockResolvedValue(refused(429));
    api.connection.end('lost');
    await settle(50_000);
    expect(times()).toBe(7);
    expect(state()).toMatchObject({ step: 'in', isAway: true, back: null });
    vi.mocked(calls.join).mockImplementation(async (...asked) => (await before?.(...asked)) ?? refused(0));
    await settle(5000);
    expect(state()).toMatchObject({ step: 'in', isAway: false });
  });

  it('do not come in the same moment for everybody, but for the first one', async () => {
    vi.mocked(Math.random).mockReturnValue(0.9);
    await goIn(['microphone']);
    vi.mocked(calls.join).mockResolvedValue(refused(503));
    api.connection.end('lost');
    const seen: number[] = [];
    for (let tenth = 0; tenth <= 160; tenth += 1) {
      await settle(tenth === 0 ? 0 : 100);
      if (times() > seen.length) {
        seen.push(tenth / 10);
      }
    }
    // One of them still comes just before the 15 seconds are over
    expect(seen).toEqual([0, 1.9, 3.9, 7.9, 13.9]);
  });

  it('go on to the end of the minute when our server answers and the media server does not', async () => {
    await goIn(['camera']);
    const refuses = Promise.reject(new Error('The media server does not answer'));
    refuses.catch(() => undefined);
    api.connectsAfter = refuses;
    loses();
    isBack();
    await settle(50_000);
    expect(state()).toMatchObject({ step: 'in', isAway: true });
    api.connectsAfter = Promise.resolve();
    await settle(5000);
    expect(state()).toMatchObject({ step: 'in', isAway: false });
  });

  it('wait as long as before after a network that came and went', async () => {
    await goIn(['microphone']);
    api.isOffline = true;
    api.connection.end('lost');
    await settle(8000);
    expect(times()).toBe(4);
    window.dispatchEvent(new Event('online'));
    await settle(10);
    expect(times()).toBe(5);
    await settle(5000);
    expect(times()).toBe(5);
  });

  it.each([refused(409), refused(429), refused(503), refused(500), refused(0)])(
    'go on after an answer that gets better',
    async (answer) => {
      await goIn(['microphone']);
      api.next.join = [answer, answer];
      api.connection.end('lost');
      await settle(4000);
      expect(times()).toBe(3);
      expect(state()).toMatchObject({ step: 'in', isAway: false });
    },
  );

  it('do not wait for an answer longer than 8 seconds, and use the newest place', async () => {
    await goIn(['microphone']);
    const answer = later<ApiMetadataResult<RoomPlace>>();
    vi.mocked(calls.join).mockImplementationOnce(() => answer.promise);
    api.connection.end('lost');
    await settle(9100);
    expect(times()).toBe(2);
    expect(state().isAway).toBe(false);
    const { connection } = api;
    answer.resolve({ ok: true, message: '', data: { ...api.media.sign(api.name, 'u1'), expires_at: new Date(0) } });
    await settle(5000);
    expect(api.connection).toBe(connection);
    expect(connection.getState().status).toBe('open');
  });

  it('do not wait for a connection that does not come, and close it first', async () => {
    await goIn(['microphone']);
    const comes = later<void>();
    api.connectsAfter = comes.promise;
    api.connection.end('lost');
    await settle(100);
    const slow = api.connection;
    api.connectsAfter = Promise.resolve();
    await settle(8100);
    expect(times()).toBe(1);
    comes.resolve();
    await settle(2000);
    // By the page, and not by the next one that comes in
    expect(slow.getState()).toMatchObject({ status: 'closed', closed: 'left' });
    expect(state()).toMatchObject({ isAway: false, step: 'in' });
    expect(api.connection).not.toBe(slow);
  });

  it('begin again when the new connection breaks before the person is back', async () => {
    await goIn(['microphone']);
    const answer = later<never>();
    vi.mocked(calls.get).mockImplementationOnce(() => answer.promise);
    api.connection.end('lost');
    await settle(100);
    api.connection.end('lost');
    await settle(6000);
    expect(state()).toMatchObject({ step: 'in', isAway: false });
    expect(times()).toBe(2);
  });
});

describe('what holds while the connection is lost (#1934)', () => {
  it('a "Leave", for the device that took the place', async () => {
    session.toDoor();
    await session.join();
    const device = vi.mocked(calls.join).mock.lastCall?.[3].device;
    expect(device).toBeTruthy();
    await session.leave();
    expect(calls.leave).toHaveBeenCalledExactlyOnceWith(...ROOM_IDS, { device });
  });

  it('a "Leave", also when the answer of our server arrives after it', async () => {
    await goIn();
    const answer = later<ApiMetadataResult<RoomPlace>>();
    vi.mocked(calls.join).mockImplementationOnce(() => answer.promise);
    api.connection.end('lost');
    await settle(100);
    await session.leave();
    expect(state()).toMatchObject({ step: 'page', back: 'left', isAway: false });
    const place = { ...api.media.sign(api.name, 'u1'), expires_at: new Date(Date.now() + 120_000) };
    answer.resolve({ ok: true, message: '', data: place });
    await settle(120_000);
    expect(calls.giveBack).toHaveBeenCalledExactlyOnceWith(...ROOM_IDS, { expires_at: place.expires_at });
    expect(api.made).toHaveLength(1);
    expect(api.media.people(api.name)).toEqual(['u2']);
    expect(calls.join).toHaveBeenCalledOnce();
  });

  it.each([
    ['a "Leave"', () => session.leave()],
    ['a page that closes', () => window.dispatchEvent(new Event('pagehide'))],
  ])('%s while the new connection is on its way', async (_what, ends) => {
    await goIn();
    const comes = later<void>();
    api.connectsAfter = comes.promise;
    api.connection.end('lost');
    await settle(100);
    void ends();
    // In the same moment: a page that closes does nothing later
    expect(calls.giveBack).toHaveBeenCalledOnce();
    comes.resolve();
    await settle(120_000);
    // And once more after the connection that was on its way, which can have come in meanwhile
    expect(api.connection.getState().status).toBe('closed');
    expect(calls.giveBack).toHaveBeenCalledTimes(2);
    expect(state()).toMatchObject({ step: 'page', back: 'left' });
    expect(api.media.people(api.name)).toEqual(['u2']);
    expect([...browser.live('microphone'), ...browser.live('camera')]).toEqual([]);
  });

  it('a "Leave" while our server is asked what the team turned off', async () => {
    await goIn();
    const answer = later<never>();
    vi.mocked(calls.get).mockImplementationOnce(() => answer.promise);
    api.connection.end('lost');
    await settle(100);
    expect(api.media.people(api.name)).toContain('u1');
    void session.leave();
    await settle(10);
    expect(api.media.people(api.name)).toEqual(['u2']);
    await settle(5000);
    expect(state()).toMatchObject({ step: 'page', back: 'left', notice: null });
  });

  it('what the team turned off: it stays off', async () => {
    await goIn();
    api.room = { ...api.room, turned_off: [turnedOff('microphone'), turnedOff('screen')] };
    api.connection.end('lost');
    await settle(2000);
    expect(state().notice).toBe('You are connected again. Your microphone is off. Your screen is not shared any more.');
    expect(session.devices.getState()).toMatchObject({ microphone: { on: false }, camera: { on: true } });
    expect(seenByBen()).toMatchObject({ microphone: false, screen: false, camera: true });
    expect(browser.screens[0]?.readyState).toBe('ended');
  });

  describe('a mute by the team that this person answered', () => {
    const mutes = async () => {
      api.room = { ...api.room, turned_off: [turnedOff('microphone')] };
      api.media.mute(api.name, 'u1');
      await settle(3000);
      expect(state().notice).toBe(ROOM_WORDS.microphoneTurnedOff);
    };

    it('does not count: they turned the microphone on again', async () => {
      await goIn(['microphone']);
      await mutes();
      await session.devices.turnOn('microphone');
      await settle(1000);
      expect(isHeard()).toBe(true);
      api.connection.end('lost');
      await settle(3000);
      expect(state()).toMatchObject({ isAway: false, notice: BACK_ON });
      expect(seenByBen()?.microphone).toBe(true);
      // Nor after a second cut in the same minute
      api.connection.end('lost');
      await settle(3000);
      expect(state().notice).toBe(BACK_ON);
    });

    it('counts again when the team did it once more during the cut', async () => {
      await goIn(['microphone']);
      await mutes();
      await session.devices.turnOn('microphone');
      await settle(1000);
      api.connection.end('lost');
      api.room = { ...api.room, turned_off: [turnedOff('microphone')] };
      await settle(3000);
      expect(state().notice).toBe(BACK_OFF);
      expect(isHeard()).toBe(false);
    });

    it('counts when they turned the microphone on before the page had read of it', async () => {
      await goIn(['microphone']);
      vi.mocked(calls.get).mockImplementationOnce(() => new Promise<never>(() => undefined));
      await mutes();
      await session.devices.turnOn('microphone');
      await settle(1000);
      api.connection.end('lost');
      await settle(3000);
      expect(state().notice).toBe(BACK_OFF);
    });
  });

  it('a silent server: without its word the microphone and the shared screen stay off', async () => {
    await goIn(['microphone', 'screen']);
    api.next.get = [refused(503)];
    api.connection.end('lost');
    await settle(100);
    expect(state().notice).toBe(ROOM_WORDS.isBack(false, true));
    expect(browser.screens[0]?.readyState).toBe('ended');

    await session.devices.turnOn('microphone');
    vi.mocked(calls.get).mockImplementationOnce(() => new Promise<never>(() => undefined));
    api.connection.end('lost');
    await settle(2900);
    expect(state().isAway).toBe(true);
    await settle(200);
    expect(state()).toMatchObject({ isAway: false, notice: BACK_OFF });
  });

  it('the removal by the team, and the end of the session', async () => {
    await goIn();
    const words = 'The team removed you from this session.';
    api.next.join = [refused(404, words, { isRule: true })];
    api.next.get = [refused(404, words, { isRule: true })];
    api.connection.end('lost');
    await settle();
    expect(state()).toMatchObject({ step: 'page', back: 'out', outWords: words });

    await session.look();
    await goIn();
    api.closeRoom();
    session.toPage();
    await settle();
    expect(state()).toMatchObject({ step: 'page', back: 'over' });
  });

  it('the other device: it has the place, and this one never takes it back', async () => {
    await goIn();
    api.connection.end('lost');
    api.next.join = [refused(503)];
    await settle(100);
    const laptop = await api.goesElsewhere();
    await settle(5000);
    expect(state()).toMatchObject({ step: 'page', back: 'elsewhere' });
    vi.mocked(calls.join).mockClear();
    window.dispatchEvent(new Event('online'));
    document.dispatchEvent(new Event('visibilitychange'));
    await settle(120_000);
    expect(calls.join).not.toHaveBeenCalled();
    expect(laptop.getState().status).toBe('open');
    // This one takes nobody out there
    expect(calls.leave).not.toHaveBeenCalled();
  });

  it('an answer of before about the camera, which arrives after the return', async () => {
    await goIn([]);
    const answer = later<ApiResult<undefined>>();
    vi.mocked(calls.setCamera).mockImplementationOnce(() => answer.promise);
    await session.devices.turnOn('camera');
    await settle();
    api.connection.end('lost');
    await settle(100);
    expect(seenByBen()?.camera).toBe(true);
    answer.resolve(refused(422, '2 cameras are on, and that is the most.'));
    await settle();
    expect(session.devices.getState().camera.on).toBe(true);
    expect(seenByBen()?.camera).toBe(true);
  });

  it('an answer of before about the camera, which arrives while the page connects again', async () => {
    await goIn([]);
    const answer = later<ApiResult<undefined>>();
    vi.mocked(calls.setCamera).mockImplementationOnce(() => answer.promise);
    await session.devices.turnOn('camera');
    await settle();
    loses();
    answer.resolve(refused(503));
    await settle();
    expect(session.devices.getState().camera.on).toBe(true);
    expect(state()).toMatchObject({ isAway: true, notice: null });
    isBack();
    await settle(100);
    expect(seenByBen()?.camera).toBe(true);
  });

  it('a camera that finds no place any more goes off, with the words of our server', async () => {
    await goIn(['camera']);
    api.next.setCamera = [refused(422, '2 cameras are on, and that is the most.')];
    api.connection.end('lost');
    await settle(100);
    expect(session.devices.getState().camera.on).toBe(false);
    expect(state().notice).toBe('2 cameras are on, and that is the most.');
  });
});

describe('the shared screen after a lost connection (#1934)', () => {
  const asked = () => vi.mocked(calls.setScreen).mock.calls.map(([, , , isOn, insteadOf]) => [isOn, insteadOf]);

  it('asks for its right again, and says who shares when somebody else has it', async () => {
    await goIn(['microphone', 'screen']);
    vi.mocked(calls.setScreen).mockClear();
    await cut(500);
    await api.shares('u2');
    await settle(3000);
    expect(asked()).toEqual([[true, undefined]]);
    expect(session.screen.getState()).toEqual({ step: 'off', holder: null, hasSound: false });
    expect(state().notice).toBe(`${BACK_ON} ${ROOM_WORDS.sharesNow('Ben Host')}`);
    expect(browser.screens[0]?.readyState).toBe('ended');
  });

  it('says that it is not shared any more when our server does not give it', async () => {
    await goIn(['microphone', 'screen']);
    vi.mocked(calls.setScreen).mockClear();
    api.next.setScreen = [refused(503)];
    api.connection.end('lost');
    await settle(3000);
    expect(state().notice).toBe('You are connected again. Your microphone is on. Your screen is not shared any more.');
    // Our server can have given it before the answer got lost
    expect(asked()).toEqual([
      [true, undefined],
      [false, undefined],
    ]);
  });

  it('is not chosen, asked for or shared while the page connects again', async () => {
    await goIn(['microphone']);
    loses();
    session.screen.press();
    await settle();
    expect(session.screen.getState().step).toBe('off');
    expect(browser.screens).toEqual([]);
    isBack();
    await settle(2000);

    const release = browser.holdBack();
    session.screen.press();
    await settle();
    expect(session.screen.getState().step).toBe('choosing');
    loses();
    expect(session.screen.getState().step).toBe('off');
    release();
    await settle();
    expect(browser.screens.map((one) => one.readyState)).toEqual(['ended']);
    expect(calls.setScreen).not.toHaveBeenCalled();
  });

  it('gives a right back that came while the connection was lost', async () => {
    await goIn(['microphone']);
    const answer = later<ApiMetadataResult<undefined>>();
    vi.mocked(calls.setScreen).mockImplementationOnce(() => answer.promise);
    session.screen.press();
    await settle();
    loses();
    answer.resolve({ ok: true, message: '', data: undefined });
    await settle();
    expect(asked()).toEqual([[true, undefined]]);
    isBack();
    await settle(2000);
    expect(asked()).toEqual([
      [true, undefined],
      [false, undefined],
    ]);
  });

  it('waits for the return, and nothing says that it ended', async () => {
    await goIn(['microphone', 'screen']);
    loses();
    await settle(5000);
    expect(session.screen.getState().step).toBe('on');
    expect(browser.screens[0]?.readyState).toBe('live');
    expect(state().notice).toBeNull();
    isBack();
    await settle(2000);
    expect(state().notice).toBe(BACK_ON);
    expect(seenByBen()?.screen).toBe(true);
  });

  it('is gone in the same moment in which the page says so', async () => {
    await goIn(['microphone', 'screen']);
    loses();
    await settle(20_000);
    isBack();
    await settle(10);
    expect(state().notice).toBe(ROOM_WORDS.isBack(false, true));
    expect(api.connection.getState().people[0]?.screen).toBe(false);
    expect(api.media.rights(api.name, 'u1')).toEqual([]);
  });

  it('stops with a press meanwhile, and is free for somebody else after the return', async () => {
    await goIn(['microphone', 'screen']);
    loses();
    session.screen.press();
    expect(browser.screens[0]?.readyState).toBe('ended');
    isBack();
    await settle(2000);
    expect(state().notice).toBe(BACK_ON);
    expect(seenByBen()?.screen).toBe(false);
    expect(api.media.rights(api.name, 'u1')).toEqual([]);
  });
});
