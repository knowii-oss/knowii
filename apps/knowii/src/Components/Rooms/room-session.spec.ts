import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ApiResult } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { EVENT_END, EVENT_START } from '@/test-utils/events';
import { FalseMediaDevices, deviceError } from '@/test-utils/false-devices';
import { FalseRoomApi, ROOM_IDS, refused, refusedByPlan } from '@/test-utils/false-room-api';
import { CannotConnect } from './connection';
import type { NoWay } from './connection';
import { RoomSession, hasSessionEnded, nextLookIn } from './room-session';

const TIMES = { starts_at: EVENT_START, ends_at: EVENT_END };
const START = Date.parse(EVENT_START);
const MINUTE = 60_000;
const { room: calls } = knowiiApiClient.communities.events;

let api: FalseRoomApi;
let browser: FalseMediaDevices;
let session: RoomSession;
let stop: () => void;

const settle = (ms = 0) => vi.advanceTimersByTimeAsync(ms);
const state = () => session.getState();

beforeEach(async () => {
  localStorage.clear();
  vi.useFakeTimers({ now: START });
  vi.spyOn(Math, 'random').mockReturnValue(0);
  api = new FalseRoomApi().install();
  browser = new FalseMediaDevices().install();
  api.openRoom();
  await api.comesIn('u2');
  session = new RoomSession(ROOM_IDS, api.makes);
  stop = session.start(TIMES);
  await settle();
});
afterEach(() => {
  stop();
  vi.useRealTimers();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

async function goIn(kinds: readonly ('microphone' | 'camera')[] = []): Promise<void> {
  session.toDoor();
  for (const kind of kinds) {
    await session.devices.turnOn(kind);
  }
  await session.join();
  await settle();
}

describe('when the page asks for the room again (#1933)', () => {
  const closed = { open: false, opens_at: new Date(START - 60 * MINUTE), ended_at: null };
  const roomOf = (changes: object) => ({ ...api.answer(), ...closed, ...changes });

  it.each([
    ['a day before: at most once an hour', -24 * 60, 60 * MINUTE],
    ['70 minutes before: when it can open', -70, 10 * MINUTE],
    ['30 minutes before: once a minute', -30, MINUTE],
    ['10 minutes before: each 10 seconds', -10, 10_000],
    ['after the start, while nobody opened it', 20, 10_000],
    ['2 hours after the end: not any more', 180, null],
  ])('%s', (_when, minutes, delay) => {
    const now = START + minutes * MINUTE;
    expect(nextLookIn({ step: 'page', noAnswer: false, room: roomOf({}) }, TIMES, now)).toBe(delay);
    // The same before the first answer
    expect(nextLookIn({ step: 'page', noAnswer: false, room: null }, TIMES, now)).toBe(delay);
  });

  it.each(['page', 'door'] as const)('asks each 5 seconds for a minute without an answer, then each 30 seconds: %s', (step) => {
    const next = (silentFor: number, minutes = 5) =>
      nextLookIn({ step, noAnswer: true, room: roomOf({ open: true }) }, TIMES, START + minutes * MINUTE, silentFor);
    expect([next(0), next(59_000), next(MINUTE), next(60 * MINUTE)]).toEqual([5000, 5000, 30_000, 30_000]);
    // The event lasts an hour. From 2 hours after it no room is open
    expect([next(0, 179), next(0, 180), next(60 * MINUTE, 180)]).toEqual([5000, null, null]);
    // A press on "Join" is on its way: its own answer ends it
    expect(nextLookIn({ step: 'joining', noAnswer: true, room: null }, TIMES, START + 180 * MINUTE)).toBe(5000);
  });

  it('asks once a minute while it is open and after its end, and more often at the door and in the room', () => {
    const now = START + 5 * MINUTE;
    expect(nextLookIn({ step: 'page', noAnswer: false, room: roomOf({ open: true }) }, TIMES, now)).toBe(MINUTE);
    expect(nextLookIn({ step: 'page', noAnswer: false, room: roomOf({ ended_at: new Date(now) }) }, TIMES, now)).toBe(MINUTE);
    expect(nextLookIn({ step: 'door', noAnswer: false, room: roomOf({ open: true }) }, TIMES, now)).toBe(10_000);
    expect(nextLookIn({ step: 'in', noAnswer: false, room: roomOf({ open: true }) }, TIMES, now + 600 * MINUTE)).toBe(30_000);
  });

  it('counts an end only when it is one of this session', () => {
    const ended = (minutes: number) => hasSessionEnded({ open: false, ended_at: new Date(START + minutes * MINUTE) }, TIMES);
    // An event that moved, a try of the host, the real one
    expect([ended(-3 * 24 * 60), ended(-30), ended(0), ended(50)]).toEqual([false, false, true, true]);
    expect(hasSessionEnded({ open: true, ended_at: new Date(START + MINUTE) }, TIMES)).toBe(false);
  });

  it('adds some seconds that differ for each page', async () => {
    vi.mocked(Math.random).mockReturnValue(1);
    api.closeRoom('event', new Date(START - 60 * MINUTE));
    await session.look();
    vi.mocked(calls.get).mockClear();
    await settle(12_900);
    expect(calls.get).not.toHaveBeenCalled();
    await settle(200);
    expect(calls.get).toHaveBeenCalledOnce();
  });

  it('asks nothing while the page is hidden, and at once when it shows again', async () => {
    const visible = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden');
    vi.mocked(calls.get).mockClear();
    await settle(10 * MINUTE);
    expect(calls.get).not.toHaveBeenCalled();
    visible.mockReturnValue('visible');
    document.dispatchEvent(new Event('visibilitychange'));
    expect(calls.get).toHaveBeenCalledOnce();
  });

  it('asks nothing after its stop', async () => {
    stop();
    vi.mocked(calls.get).mockClear();
    await settle(60 * MINUTE);
    expect(calls.get).not.toHaveBeenCalled();
  });
});

describe('what our server says about the room', () => {
  it('knows who is there', () => {
    expect(state()).toMatchObject({ step: 'page', isKnown: true, noAnswer: false });
    expect(state().room?.people?.map((one) => one.author.name)).toEqual(['Ben Host']);
  });

  it('says that the rooms do not answer, and keeps what it knew', async () => {
    api.next.get = [refused(503)];
    await session.look();
    expect(state()).toMatchObject({ noAnswer: true, room: { open: true } });
    api.isAnswering = false;
    await session.look();
    expect(state()).toMatchObject({ noAnswer: true, room: { people: null } });
    // Nobody becomes "Somebody new" because the media server is away for a moment
    expect([...state().named.values()].map((one) => one.author.name)).toEqual(['Ben Host']);
    api.isAnswering = true;
    await session.look();
    expect(state().noAnswer).toBe(false);
  });

  it('knows some seconds later that the rooms answer again', async () => {
    api.next.get = [refused(503)];
    await session.look();
    await settle(5100);
    expect(state().noAnswer).toBe(false);
  });

  it('asks less often after a minute without an answer, and soon again the next time', async () => {
    const asks = async (ms: number) => {
      vi.mocked(calls.get).mockClear();
      await settle(ms);
      return vi.mocked(calls.get).mock.calls.length;
    };
    vi.mocked(calls.get).mockResolvedValue(refused(503));
    await session.look();
    expect(await asks(MINUTE)).toBe(12);
    expect(await asks(MINUTE)).toBe(2);
    vi.mocked(calls.get).mockResolvedValueOnce({ ok: true, message: '', data: api.answer() });
    await session.look();
    expect(state().noAnswer).toBe(false);
    await session.look();
    expect(await asks(20_000)).toBe(4);
  });

  it.each(['page', 'door'] as const)('says no more that it tries again 2 hours after the event: %s', async (step) => {
    if (step === 'door') {
      session.toDoor();
      await settle();
    }
    vi.mocked(calls.get).mockResolvedValue(refused(503));
    vi.setSystemTime(START + 179 * MINUTE);
    await session.look();
    expect(state()).toMatchObject({ step, noAnswer: true });
    await settle(2 * MINUTE);
    expect(state()).toMatchObject({ step: 'page', noAnswer: false, room: { open: false } });
    vi.mocked(calls.get).mockClear();
    await settle(60 * MINUTE);
    expect(calls.get).not.toHaveBeenCalled();
  });

  it('waits a minute after a 429, and does not say that the rooms do not answer', async () => {
    api.next.get = [refused(503)];
    await session.look();
    api.next.get = [refused(429)];
    session.toDoor();
    await settle();
    expect(state()).toMatchObject({ step: 'door', noAnswer: false, isFresh: false, room: { open: true } });
    vi.mocked(calls.get).mockClear();
    await settle(59_000);
    expect(calls.get).not.toHaveBeenCalled();
    await settle(2000);
    expect(calls.get).toHaveBeenCalledOnce();
    expect(state().isFresh).toBe(true);
  });

  it('keeps the word of our server about the media server after a 429', async () => {
    api.isAnswering = false;
    await session.look();
    api.next.get = [refused(429)];
    await session.look();
    expect(state()).toMatchObject({ noAnswer: true, room: { people: null } });
  });

  it('ends for a person who is signed out, and says so', async () => {
    await goIn(['microphone']);
    vi.mocked(calls.get).mockResolvedValue(refused(401, 'You are signed out.'));
    await settle(31_000);
    expect(state()).toMatchObject({ step: 'page', back: 'out', room: null, noAnswer: false, outWords: 'You are signed out.' });
    expect(browser.live('microphone')).toEqual([]);
  });

  it.each([404, 403])('says nothing but the end when the access of this person ended: %s', async (status) => {
    await goIn(['microphone']);
    vi.mocked(calls.get).mockResolvedValue(refused(status));
    await settle(31_000);
    expect(state()).toMatchObject({ step: 'page', back: 'out', room: null, noAnswer: false });
    expect(browser.live('microphone')).toEqual([]);
  });

  describe('"The host left"', () => {
    const leaves = () => (api.room = { closes_at: new Date(Date.now() + 10 * MINUTE), closes_because: 'no_host' });

    it('waits until the host is away for 20 seconds, and comes then', async () => {
      leaves();
      await session.look();
      expect(state().room).toMatchObject({ open: true, closes_at: null, closes_because: null });
      await settle(19_000);
      expect(state().room?.closes_because).toBeNull();
      await settle(1500);
      expect(state().room).toMatchObject({ closes_because: 'no_host', closes_at: expect.any(Date) });
    });

    it('does not come for a host who is back before, and counts again the next time', async () => {
      leaves();
      await session.look();
      await settle(15_000);
      api.room = {};
      await session.look();
      await settle(MINUTE);
      leaves();
      await session.look();
      await settle(15_000);
      expect(state().room?.closes_because).toBeNull();
    });

    it('comes after 20 seconds for a person whose clock is late', async () => {
      api.room = { closes_at: new Date(Date.now() + 15 * MINUTE), closes_because: 'no_host' };
      await session.look();
      await settle(10_000);
      await session.look();
      await settle(10_600);
      expect(state().room?.closes_because).toBe('no_host');
    });

    it('is there at once for a person who comes later', async () => {
      leaves();
      vi.setSystemTime(Date.now() + MINUTE);
      await session.look();
      expect(state().room?.closes_because).toBe('no_host');
    });

    it('is no word about another end of the room', async () => {
      api.room = { closes_at: new Date(Date.now() + 10 * MINUTE), closes_because: 'booked' };
      await session.look();
      expect(state().room?.closes_because).toBe('booked');
    });
  });

  it('drops an older answer that comes after a newer one', async () => {
    let late: (value: Awaited<ReturnType<typeof calls.get>>) => void = () => undefined;
    const old = { ok: true, data: { ...api.answer(), open: false } } as Awaited<ReturnType<typeof calls.get>>;
    vi.mocked(calls.get).mockImplementationOnce(() => new Promise((done) => (late = done)));
    const first = session.look();
    await session.look();
    late(old);
    await first;
    expect(state().room?.open).toBe(true);
  });

  it('goes back to the page when the room closes at the door, and when this person may not know it any more', async () => {
    session.toDoor();
    await session.devices.turnOn('camera');
    api.closeRoom();
    await settle(10_000);
    expect(state()).toMatchObject({ step: 'page', room: { open: false } });
    expect(browser.live('camera')).toEqual([]);

    api.openRoom();
    await session.look();
    session.toDoor();
    api.next.get = [refused(404)];
    await session.look();
    expect(state()).toMatchObject({ step: 'page', back: 'out', room: null });
  });
});

describe('opening the room', () => {
  beforeEach(async () => {
    api.closeRoom('event', new Date(START - 60 * MINUTE));
    await session.look();
  });

  it('leads to the door', async () => {
    expect(await session.open()).toBeNull();
    expect(state()).toMatchObject({ step: 'door', opening: false, room: { open: true } });
  });

  it('gives the words of a refusal, and opens once for two presses', async () => {
    api.next.open = [refused(422, 'The rooms are free at 16:30.')];
    const both = await Promise.all([session.open(), session.open()]);
    expect(both).toEqual(['The rooms are free at 16:30.', null]);
    expect(calls.open).toHaveBeenCalledOnce();
    expect(state()).toMatchObject({ step: 'page', opening: false });
  });

  it.each([
    ['the room went away', () => (api.next.get = [refused(404)]), null],
    [
      'the room has another size',
      () => (api.room = { can_run: true, max_people: 7 }),
      { max_people: 7, cannot_open: { message: 'No live rooms.' } },
    ],
  ])('writes a refusal of the plan on the newest answer about the room: %s', async (_name, change, room) => {
    let refuse: () => void = () => undefined;
    vi.mocked(calls.open).mockImplementationOnce(() => new Promise((done) => (refuse = () => done(refusedByPlan('No live rooms.')))));
    const opens = session.open();
    change();
    await session.look();
    refuse();
    expect(await opens).toBe(room === null ? 'No live rooms.' : null);
    if (room === null) {
      expect(state().room).toBeNull();
    } else {
      expect(state().room).toMatchObject(room);
    }
  });

  it('does not hear an answer from before the opening', async () => {
    let late: () => void = () => undefined;
    const before = { ok: true, data: api.answer() } as Awaited<ReturnType<typeof calls.get>>;
    vi.mocked(calls.get).mockImplementationOnce(() => new Promise((done) => (late = () => done(before))));
    const look = session.look();
    await session.open();
    late();
    await look;
    expect(state().step).toBe('door');
  });
});

describe('going in', () => {
  it('sends what is on, and asks for the camera first', async () => {
    await goIn(['microphone', 'camera']);
    expect(state()).toMatchObject({ step: 'in', refusal: null });
    expect(calls.setCamera).toHaveBeenCalledWith(...ROOM_IDS, true);
    expect(api.connection.asPerson(true)).toMatchObject({ microphone: true, camera: true });
    // One question to the browser for each device, from the door into the room
    expect(browser.asked).toHaveLength(2);
  });

  it('works without any device', async () => {
    browser.refuses = { camera: deviceError('NotFoundError'), microphone: deviceError('NotFoundError') };
    await goIn(['microphone', 'camera']);
    expect(state().step).toBe('in');
    expect(calls.setCamera).not.toHaveBeenCalled();
  });

  it('loads the connection after the press only, and unlocks the sound with it', async () => {
    session.toDoor();
    await settle(MINUTE);
    expect(api.made).toEqual([]);
    const unlock = vi.fn(() => Promise.resolve());
    session = new RoomSession(ROOM_IDS, async () => Object.assign(await api.makes(), { unlockSound: unlock }));
    session.toDoor();
    await session.join();
    expect(unlock).toHaveBeenCalledOnce();
  });

  it('tries again when something changed at the same moment', async () => {
    api.next.join = [refused(409), refused(409), refused(409)];
    session.toDoor();
    const going = session.join();
    await settle(2000);
    expect(state().step).toBe('joining');
    await settle(1000);
    await going;
    expect(state().step).toBe('in');
  });

  it('says after four tries that it did not work', async () => {
    const changed = refused(409, 'The room changed meanwhile. Try again.');
    api.next.join = [changed, changed, changed, changed];
    session.toDoor();
    void session.join();
    await settle(5000);
    expect(state()).toMatchObject({ step: 'door', refusal: { text: 'The room changed meanwhile. Try again.', againAt: null } });
    await session.join();
    expect(state()).toMatchObject({ step: 'in', refusal: null });
  });

  describe('when nothing comes through after "Join" (#1934)', () => {
    const joinsBlocked = async (isReached: boolean) => {
      session = new RoomSession(ROOM_IDS, async () =>
        Object.assign(await api.makes(), { connect: () => Promise.reject(new CannotConnect('network', isReached)) }),
      );
      session.toDoor();
      await settle();
      void session.join();
      await settle(1000);
      return state().refusal;
    };

    it.each([
      [true, 'We reached the rooms, and no sound and no picture came through.'],
      [false, 'Our server reaches the rooms, and your browser does not.'],
    ])('says that the network blocks it, and what the page tried (%s)', async (isReached, tried) => {
      expect(await joinsBlocked(isReached)).toEqual({
        text: 'Your network blocks the session. Try your phone with mobile data.',
        againAt: null,
        tried,
      });
    });

    it('blames no network while the media server is away', async () => {
      api.isAnswering = false;
      const refusal = await joinsBlocked(false);
      expect(refusal?.text).toBe('We could not join the room. Try again.');
      expect(refusal?.tried).toBeUndefined();
      expect(state().noAnswer).toBe(true);
    });

    it('blames no network when our server does not answer either', async () => {
      const joining = joinsBlocked(false);
      await settle(100);
      api.isOffline = true;
      expect((await joining)?.text).toBe('We could not join the room. Try again.');
    });
  });

  it('leaves the camera as this person chose it at the next door, after "Stop the pictures" (#1934)', async () => {
    await goIn(['camera']);
    session.stopPictures(true);
    await settle();
    expect(session.devices.getState().camera.on).toBe(false);
    await session.leave();
    session.toDoor();
    await settle();
    expect(session.devices.getState().camera.on).toBe(true);
  });

  describe('without a network for a moment after "Join" (#1934)', () => {
    let isOnline: boolean;
    const network = (is: boolean) => {
      isOnline = is;
      api.isOffline = !is;
      window.dispatchEvent(new Event(is ? 'online' : 'offline'));
    };
    const blocked = () => {
      const never = Promise.reject(new CannotConnect('network'));
      never.catch(() => undefined);
      return never;
    };
    // The connection is on its way, and the line goes
    const joinsAndLoses = async (kinds: readonly ('microphone' | 'camera')[] = ['microphone', 'camera']) => {
      isOnline = true;
      vi.spyOn(navigator, 'onLine', 'get').mockImplementation(() => isOnline);
      session.toDoor();
      for (const kind of kinds) {
        await session.devices.turnOn(kind);
      }
      let breaks: () => void = () => undefined;
      const slow = new Promise<void>((_done, fail) => (breaks = () => fail(new CannotConnect('network'))));
      slow.catch(() => undefined);
      api.connectsAfter = slow;
      void session.join();
      await settle(700);
      api.connectsAfter = Promise.resolve();
      api.connection.waits = Promise.resolve();
      network(false);
      breaks();
      await settle();
    };

    it('goes in by itself with all that was on, when the network is back within 15 seconds', async () => {
      await joinsAndLoses();
      await settle(9000);
      expect(state()).toMatchObject({ step: 'joining', refusal: null });
      network(true);
      await settle(300);
      expect(state()).toMatchObject({ step: 'in', notice: null });
      expect(api.connection.asPerson(true)).toMatchObject({ microphone: true, camera: true });
    });

    it('counts from the first loss when the network comes and goes', async () => {
      await joinsAndLoses();
      await settle(8000);
      network(true);
      network(false);
      await settle(8000);
      expect(state().step).toBe('joining');
      expect(session.devices.getState().microphone.on).toBe(false);
    });

    it('goes in with the camera only after 15 seconds, and says so', async () => {
      await joinsAndLoses();
      await settle(16_000);
      expect(session.devices.getState()).toMatchObject({ microphone: { on: false }, camera: { on: true } });
      network(true);
      await settle(300);
      expect(state()).toMatchObject({ step: 'in', notice: 'Your microphone was turned off. You can turn it on again.' });
      expect(api.connection.asPerson(true)).toMatchObject({ microphone: false, camera: true });
    });

    it('stays at the door after a minute, and blames no network', async () => {
      await joinsAndLoses();
      const asked = vi.mocked(calls.join).mock.calls.length;
      await settle(61_000);
      expect(state()).toMatchObject({
        step: 'door',
        refusal: { text: 'Could not reach the server. Check your connection, then try again.' },
      });
      expect(session.devices.getState().microphone.on).toBe(false);
      // Nobody asks a server that the browser cannot reach
      expect(calls.join).toHaveBeenCalledTimes(asked);
      network(true);
      await settle(MINUTE);
      expect(state().step).toBe('door');
    });

    it('goes in by itself when the connection fails before the browser says that it is offline', async () => {
      isOnline = true;
      vi.spyOn(navigator, 'onLine', 'get').mockImplementation(() => isOnline);
      api.connectsAfter = blocked();
      session.toDoor();
      await session.devices.turnOn('camera');
      void session.join();
      await settle(100);
      api.connection.waits = Promise.resolve();
      network(false);
      await settle(3000);
      expect(state()).toMatchObject({ step: 'joining', refusal: null });
      network(true);
      await settle(300);
      expect(state().step).toBe('in');
      expect(api.connection.asPerson(true).camera).toBe(true);
    });

    it('counts the 15 seconds until the connection is there', async () => {
      await joinsAndLoses();
      await settle(14_000);
      let arrives: () => void = () => undefined;
      api.connection.waits = new Promise((done) => (arrives = done));
      network(true);
      await settle(2000);
      expect(session.devices.getState().microphone.on).toBe(true);
      arrives();
      await settle();
      expect(state().step).toBe('in');
      expect(session.devices.getState().microphone.on).toBe(false);
      expect(api.connection.asPerson(true).microphone).toBe(false);
    });

    it.each([
      ['offline at the press', false],
      ['offline on the way', true],
      ['never offline', null],
    ])('blames the network only when it was there all the time: %s', async (_when, wasOnline) => {
      if (wasOnline === true) {
        await joinsAndLoses([]);
        api.connection.waits = blocked();
        network(true);
      } else {
        vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(wasOnline === null);
        api.connectsAfter = blocked();
        session.toDoor();
        void session.join();
      }
      await settle(10_000);
      expect(state().step).toBe('door');
      expect(state().refusal?.text.startsWith('Your network blocks the session.')).toBe(wasOnline === null);
    });

    it('goes nowhere after "Back to the event"', async () => {
      await joinsAndLoses();
      session.toPage();
      network(true);
      await settle(MINUTE);
      expect(state().step).toBe('page');
      expect(api.media.people(api.name)).toEqual(['u2']);
    });

    it('stops after four tries when the network goes away each time', async () => {
      await joinsAndLoses([]);
      vi.mocked(calls.join).mockClear();
      vi.mocked(calls.join).mockResolvedValue(refused(0));
      network(true);
      await settle(1500);
      expect(vi.mocked(calls.join).mock.calls.length).toBeLessThanOrEqual(2);
      await settle(8500);
      expect(calls.join).toHaveBeenCalledTimes(3);
      expect(state()).toMatchObject({ step: 'door', refusal: { againAt: null } });
      expect(state().refusal?.text).not.toContain('blocks');
    });

    it('keeps a camera whose right got no answer', async () => {
      api.next.setCamera = [refused(0), refused(0)];
      await goIn(['camera']);
      expect(session.devices.getState().camera.on).toBe(true);
      await settle(2000);
      expect(api.connection.asPerson(true).camera).toBe(true);
      expect(state().notice).toBeNull();
    });

    it('asks no more for a camera that went off meanwhile', async () => {
      api.next.setCamera = [refused(0)];
      await goIn(['camera']);
      await settle(500);
      session.devices.turnOff('camera');
      await settle(3000);
      expect(vi.mocked(calls.setCamera).mock.calls.filter(([, , , isOn]) => isOn)).toHaveLength(1);
      expect(state().notice).toBeNull();
    });

    it('keeps the camera when the line breaks before our server gave its right', async () => {
      api.next.setCamera = [refused(0)];
      await goIn(['camera']);
      api.connection.end('lost');
      await settle(3000);
      expect(state()).toMatchObject({ step: 'in', isAway: false });
      expect(api.connection.asPerson(true).camera).toBe(true);
    });

    it('says it when our server gives no answer about the camera four times', async () => {
      api.next.setCamera = Array.from({ length: 4 }, () => refused(0, 'No answer.'));
      await goIn(['camera']);
      await settle(4000);
      expect(session.devices.getState().camera.on).toBe(false);
      expect(state().notice).toBe('No answer.');
    });
  });

  it('takes a new place when the first one opens nothing yet', async () => {
    api.media.remove(api.name, 'u1');
    session.toDoor();
    void session.join();
    await settle(3000);
    expect(state().step).toBe('in');
    expect(vi.mocked(calls.join).mock.calls.length).toBeGreaterThan(1);
  });

  it('waits before a full room, asks again after 30 seconds, and goes in with a press only', async () => {
    api.next.join = [refused(422, '12 of 12 places are taken.')];
    session.toDoor();
    await session.join();
    expect(state()).toMatchObject({ step: 'door', refusal: { text: '12 of 12 places are taken.', againAt: Date.now() + 30_000 } });
    api.next.join = [refused(422, '11 of 12 places are taken.'), refused(503, 'No answer.')];
    await settle(30_000);
    expect(state()).toMatchObject({ step: 'door', refusal: { text: '11 of 12 places are taken.' } });
    // No answer is no other reason
    await settle(30_000);
    expect(state()).toMatchObject({ step: 'door', refusal: { text: '11 of 12 places are taken.' } });
    await settle(30_000);
    expect(state()).toMatchObject({ step: 'door', refusal: { hasPlace: true, againAt: null } });
    const asked = vi.mocked(calls.join).mock.calls.length;
    await settle(MINUTE);
    expect(state().step).toBe('door');
    expect(calls.join).toHaveBeenCalledTimes(asked);
    await session.join();
    expect(state()).toMatchObject({ step: 'in', refusal: null });
  });

  it('keeps a place for three minutes, as our server does, and says when it went', async () => {
    api.next.join = [refused(422, 'Full.')];
    session.toDoor();
    await session.join();
    await settle(30_000);
    await settle(2 * MINUTE);
    expect(state().refusal?.hasPlace).toBe(true);
    await settle(MINUTE);
    expect(state()).toMatchObject({
      step: 'door',
      refusal: { text: 'We kept a place for you for three minutes. It is free for others now.' },
    });
    expect(state().refusal?.hasPlace).toBeUndefined();
  });

  it('asks for a place only while the page is visible', async () => {
    const stop = session.start(TIMES);
    const visibility = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible');
    api.next.join = [refused(422, 'Full.')];
    session.toDoor();
    await session.join();
    visibility.mockReturnValue('hidden');
    await settle(5 * MINUTE);
    expect(calls.join).toHaveBeenCalledOnce();
    visibility.mockReturnValue('visible');
    document.dispatchEvent(new Event('visibilitychange'));
    await settle(0);
    expect(calls.join).toHaveBeenCalledTimes(2);
    expect(state()).toMatchObject({ step: 'door', refusal: { hasPlace: true } });
    stop();
  });

  /**
   * The next connection is on its way until this is called
   */
  const connectsLater = (): (() => void) => {
    let arrives = (): void => undefined;
    api.connectsAfter = new Promise((done) => (arrives = done));
    return () => {
      api.connectsAfter = Promise.resolve();
      arrives();
    };
  };

  it('ends the connection that is on its way with "Back": the devices at once, and nobody stays there (#1976)', async () => {
    const arrives = connectsLater();
    session.toDoor();
    await session.devices.turnOn('microphone');
    await session.devices.turnOn('camera');
    const going = session.join();
    await settle(0);
    session.toPage();
    expect(state()).toMatchObject({ step: 'page', connection: null });
    expect([...browser.live('microphone'), ...browser.live('camera')]).toEqual([]);
    // The media server would keep somebody who breaks off half way
    expect(api.connection.getState().status).toBe('connecting');
    expect(calls.giveBack).not.toHaveBeenCalled();
    arrives();
    await going;
    await settle();
    expect(api.connection.getState().status).toBe('closed');
    expect(api.media.people(api.name)).toEqual(['u2']);
    expect(api.placed.has('u1')).toBe(false);
    expect(calls.leave).not.toHaveBeenCalled();
    expect(state()).toMatchObject({ step: 'page', connection: null });
  });

  /**
   * Our server gives the next place when this is called
   */
  const placeComesLater = (): (() => void) => {
    let answers = (): void => undefined;
    const waits = new Promise<void>((done) => (answers = done));
    const join = vi.mocked(calls.join).getMockImplementation();
    vi.mocked(calls.join).mockImplementationOnce(async (...ids) => {
      const answer = await join?.(...ids);
      await waits;
      return answer as Awaited<ReturnType<typeof calls.join>>;
    });
    return answers;
  };

  it('goes in again after "Back" only when the connection of before is out (#1976)', async () => {
    const arrives = connectsLater();
    session.toDoor();
    void session.join();
    await settle(0);
    session.toPage();
    session.toDoor();
    void session.join();
    await settle(3000);
    expect(calls.join).toHaveBeenCalledOnce();
    arrives();
    await settle(3000);
    expect(state().step).toBe('in');
    expect(api.connection.getState().status).toBe('open');
    expect(vi.mocked(calls.join).mock.calls.length).toBeGreaterThan(1);
  });

  it('goes in again only when the place of before is given back (#1976)', async () => {
    api.next.join = [refused(422, 'Full.')];
    session.toDoor();
    await session.join();
    await settle(30_000);
    expect(state().refusal?.hasPlace).toBe(true);
    let answers = (): void => undefined;
    const giveBack = vi.mocked(calls.giveBack).getMockImplementation();
    vi.mocked(calls.giveBack).mockImplementationOnce(async (...ids) => {
      await new Promise<void>((done) => (answers = done));
      return (await giveBack?.(...ids)) as Awaited<ReturnType<typeof calls.giveBack>>;
    });
    session.toPage();
    vi.mocked(calls.join).mockClear();
    session.toDoor();
    void session.join();
    await settle(3000);
    expect(calls.join).not.toHaveBeenCalled();
    answers();
    await settle(3000);
    expect(state().step).toBe('in');
  });

  it('goes in again also when the connection of before did not close as it must (#1976)', async () => {
    const arrives = connectsLater();
    session.toDoor();
    const going = session.join().catch(() => undefined);
    await settle(0);
    Object.assign(api.connection, { close: () => Promise.reject(new Error('It broke')) });
    session.toPage();
    arrives();
    await going;
    session.toDoor();
    void session.join();
    await settle(3000);
    expect(state().step).toBe('in');
  });

  it('never ends the first device with "Back" on a second one that is not in the room (#1976)', async () => {
    const first = await api.comesIn('u1');
    session.toDoor();
    session.toPage();
    // While our server gives the place
    const answers = placeComesLater();
    session.toDoor();
    const going = session.join();
    await settle();
    session.toPage();
    answers();
    await settle(2000);
    await going;
    expect(calls.giveBack).toHaveBeenCalledOnce();
    // With a place that is not used
    api.next.join = [refused(422, 'Full.')];
    session.toDoor();
    await session.join();
    await settle(30_000);
    expect(state().refusal?.hasPlace).toBe(true);
    session.toPage();
    await settle(MINUTE);
    expect(first.getState().status).toBe('open');
    expect(calls.leave).not.toHaveBeenCalled();
  });

  describe('gives a place back that was not used (#1976)', () => {
    const waitsWithPlace = async () => {
      api.next.join = [refused(422, 'Full.')];
      session.toDoor();
      await session.join();
      await settle(30_000);
      expect(api.placed.has('u1')).toBe(true);
    };

    it.each([
      ['"Back to the event"', () => session.toPage()],
      ['the page that goes away', () => void window.dispatchEvent(new Event('pagehide'))],
    ])('with %s', async (_name, goes) => {
      await waitsWithPlace();
      goes();
      // At once: the page can be gone a moment later
      expect(calls.giveBack).toHaveBeenCalledOnce();
      await settle();
      expect(api.placed.has('u1')).toBe(false);
      session.toDoor();
      session.toPage();
      expect(calls.giveBack).toHaveBeenCalledOnce();
    });

    it('and says which one: a newer one of another device stays', async () => {
      await waitsWithPlace();
      const expires_at = new Date(Date.now() + 120_000);
      await settle(5000);
      // Another device asks
      await calls.join(...ROOM_IDS, { device: 'another device' });
      session.toPage();
      await settle();
      expect(calls.giveBack).toHaveBeenCalledExactlyOnceWith(...ROOM_IDS, { expires_at });
      expect(api.placed.has('u1')).toBe(true);
    });

    it('with the page that goes away while the connection is on its way', async () => {
      connectsLater();
      session.toDoor();
      void session.join();
      await settle(0);
      expect(api.connection.getState().status).toBe('connecting');
      window.dispatchEvent(new Event('pagehide'));
      // Nothing waits for the connection: the page is gone
      expect(calls.giveBack).toHaveBeenCalledOnce();
      expect(calls.leave).not.toHaveBeenCalled();
      await settle();
      expect(calls.giveBack).toHaveBeenCalledOnce();
    });

    it('at the end of its time', async () => {
      await waitsWithPlace();
      await settle(3 * MINUTE);
      expect(calls.giveBack).toHaveBeenCalledOnce();
      expect(state().step).toBe('door');
    });

    it('when the answer comes after "Back"', async () => {
      const answers = placeComesLater();
      session.toDoor();
      const going = session.join();
      await settle();
      session.toPage();
      expect(api.placed.has('u1')).toBe(true);
      answers();
      await going;
      await settle();
      expect(api.placed.has('u1')).toBe(false);
      expect(calls.giveBack).toHaveBeenCalledOnce();
    });

    it('after a connection that did not work', async () => {
      session = new RoomSession(ROOM_IDS, async () =>
        Object.assign(await api.makes(), { connect: () => Promise.reject(new CannotConnect('network')) }),
      );
      session.toDoor();
      void session.join();
      await settle(500);
      expect(state().step).toBe('door');
      expect(calls.giveBack).not.toHaveBeenCalled();
      session.toPage();
      expect(calls.giveBack).toHaveBeenCalledOnce();
    });

    it('and never one that was used, or none', async () => {
      session.toDoor();
      session.toPage();
      await goIn();
      await session.leave();
      session.toDoor();
      session.toPage();
      await settle();
      expect(calls.giveBack).not.toHaveBeenCalled();
    });
  });

  it('asks who is there when the door opens, and says nothing about it before the answer (#1976)', async () => {
    await api.comesIn('u3');
    vi.mocked(calls.get).mockClear();
    session.toDoor();
    expect(calls.get).toHaveBeenCalledOnce();
    expect(state().isFresh).toBe(false);
    await settle();
    expect(state()).toMatchObject({ isFresh: true });
    expect(state().room?.people).toHaveLength(2);
    session.toPage();

    // An answer to a question of the page is older than the door
    let answers = (): void => undefined;
    const get = vi.mocked(calls.get).getMockImplementation();
    vi.mocked(calls.get).mockImplementationOnce(async (...ids) => {
      await new Promise<void>((done) => (answers = done));
      return (await get?.(...ids)) as Awaited<ReturnType<typeof calls.get>>;
    });
    void session.look();
    vi.mocked(calls.get).mockImplementationOnce(() => new Promise(() => undefined));
    session.toDoor();
    answers();
    await settle();
    expect(state().isFresh).toBe(false);
  });

  it('takes nobody out with "Back" from the door: another device can be in the room', async () => {
    api.next.join = [refused(422, 'Full.')];
    session.toDoor();
    await session.join();
    await settle(30_000);
    expect(state().refusal?.hasPlace).toBe(true);
    session.toPage();
    expect(calls.leave).not.toHaveBeenCalled();
  });

  it('asks for no place after "Back" and after going in, and drops an answer that comes late', async () => {
    api.next.join = [refused(422, 'Full.')];
    session.toDoor();
    await session.join();
    session.toPage();
    await settle(MINUTE);
    expect(calls.join).toHaveBeenCalledOnce();

    api.next.join = [refused(422, 'Full.')];
    session.toDoor();
    await session.join();
    let answers = (): void => undefined;
    const { sign } = api.media;
    vi.mocked(calls.join).mockImplementationOnce(async () => {
      await new Promise<void>((done) => (answers = done));
      return { ok: true, data: { ...sign.call(api.media, api.name, 'u1'), expires_at: new Date() } } as Awaited<
        ReturnType<typeof calls.join>
      >;
    });
    await settle(30_000);
    session.toPage();
    answers();
    await settle();
    expect(state()).toMatchObject({ step: 'page', refusal: null });

    api.next.join = [refused(422, 'Full.')];
    session.toDoor();
    await session.join();
    void session.join();
    await settle(3000);
    expect(state().step).toBe('in');
    const asked = vi.mocked(calls.join).mock.calls.length;
    await settle(MINUTE);
    expect(calls.join).toHaveBeenCalledTimes(asked);
  });

  it('goes to the page when this person loses the access while they wait for a place', async () => {
    api.next.join = [refused(422, 'Full.'), refused(404)];
    session.toDoor();
    await session.join();
    await settle(30_000);
    expect(state()).toMatchObject({ step: 'page', back: 'out' });
  });

  it('takes nobody out with "Back" from a door after the room, or after a connection that did not work', async () => {
    await goIn();
    await session.leave();
    expect(calls.leave).toHaveBeenCalledOnce();
    session.toDoor();
    session.toPage();
    expect(calls.leave).toHaveBeenCalledOnce();

    session = new RoomSession(ROOM_IDS, async () =>
      Object.assign(await api.makes(), { connect: () => Promise.reject(new CannotConnect('network')) }),
    );
    session.toDoor();
    void session.join();
    await settle(500);
    expect(state().step).toBe('door');
    session.toPage();
    expect(calls.leave).toHaveBeenCalledOnce();
  });

  it('opens no door to a room that closed', async () => {
    api.closeRoom();
    await session.look();
    session.toDoor();
    expect(state().step).toBe('page');
  });

  it('opens no door on a page that is gone', async () => {
    session.start(TIMES)();
    session.toDoor();
    expect(state().step).toBe('page');
  });

  it('does not go in by itself after the way back to the page', async () => {
    api.next.join = [refused(422, 'Full.')];
    session.toDoor();
    await session.join();
    session.toPage();
    await settle(MINUTE);
    expect(state().step).toBe('page');
    expect(api.made).toHaveLength(1);
  });

  it('goes to the page when the room closed before the press', async () => {
    session.toDoor();
    api.closeRoom();
    await session.join();
    expect(state()).toMatchObject({ step: 'page', refusal: null, room: { open: false } });
  });

  it('goes to the page when this person is not in it any more', async () => {
    api.next.join = [refused(404)];
    session.toDoor();
    await session.join();
    expect(state()).toMatchObject({ step: 'page', back: 'out' });
  });

  it.each<[NoWay, string]>([
    ['network', 'Your network blocks the session. Try your phone with mobile data.'],
    ['browser', 'This browser cannot open a live room. Try a newer version, or another browser.'],
  ])('says what stops it: %s', async (why, text) => {
    session = new RoomSession(ROOM_IDS, async () =>
      Object.assign(await api.makes(), { connect: () => Promise.reject(new CannotConnect(why)) }),
    );
    session.toDoor();
    void session.join();
    await settle(500);
    expect(state()).toMatchObject({ step: 'door', refusal: { text } });
  });

  it('says that it did not work when the client does not load', async () => {
    session = new RoomSession(ROOM_IDS, () => Promise.reject(new TypeError('Failed to fetch')));
    session.toDoor();
    await session.join();
    expect(state()).toMatchObject({ step: 'door', refusal: { text: 'We could not join the room. Try again.' } });
  });

  it('ends a connection that comes after the way back', async () => {
    let made: () => void = () => undefined;
    const waits = new Promise<void>((done) => (made = done));
    session = new RoomSession(ROOM_IDS, async () => waits.then(api.makes));
    session.toDoor();
    const going = session.join();
    session.toPage();
    made();
    await going;
    expect(state()).toMatchObject({ step: 'page', connection: null });
    expect(api.connection.getState().status).toBe('closed');
  });
});

describe('the camera in the room', () => {
  it('asks again for each new place and after each stop, and gives the right back', async () => {
    await goIn(['camera']);
    session.devices.turnOff('camera');
    await settle();
    await session.devices.turnOn('camera');
    await settle();
    expect(vi.mocked(calls.setCamera).mock.calls.map((call) => call[3])).toEqual([true, false, true]);
    await session.leave();
    session.toDoor();
    await settle();
    void session.join();
    await settle(3000);
    expect(vi.mocked(calls.setCamera).mock.calls.map((call) => call[3])).toEqual([true, false, true, true]);
    expect(api.connection.asPerson(true).camera).toBe(true);
  });

  it('keeps the right for a camera that is on again before the first one ended (#1976)', async () => {
    await goIn(['camera']);
    vi.mocked(calls.setCamera).mockClear();
    session.devices.turnOff('camera');
    void session.devices.turnOn('camera');
    await settle(3000);
    expect(vi.mocked(calls.setCamera).mock.calls.map((call) => call[3])).toEqual([true]);
    expect(api.connection.sent('camera')).toBeDefined();
  });

  it('turns it off when the most cameras are on, with the words of our server', async () => {
    api.next.setCamera = [refused(422, '12 cameras are on, and that is the most.')];
    await goIn(['microphone', 'camera']);
    expect(state().notice).toBe('12 cameras are on, and that is the most.');
    expect(session.devices.getState().camera.on).toBe(false);
    expect(api.connection.asPerson(true)).toMatchObject({ microphone: true, camera: false });
    // Nothing to give back
    expect(calls.setCamera).toHaveBeenCalledOnce();
    await settle(8000);
    expect(state().notice).toBeNull();
  });

  it('says that it did not work when our server or the media server refuses', async () => {
    api.next.setCamera = [refused(503, 'We could not turn the camera on or off. Try again.')];
    await goIn(['camera']);
    expect(state().notice).toBe('We could not turn the camera on or off. Try again.');
    vi.mocked(calls.setCamera).mockResolvedValueOnce({ ok: true, data: undefined } as never);
    await session.devices.turnOn('camera');
    await settle();
    expect(session.devices.getState().camera.on).toBe(false);
    expect(state().notice).toBe('We could not turn your camera on. Try again.');
    // The right that was given is free again
    expect(vi.mocked(calls.setCamera).mock.calls.at(-1)?.[3]).toBe(false);
  });

  it.each([
    ['microphone', 'on'],
    ['microphone', 'off'],
    ['camera', 'off'],
  ] as const)('names the device and what did not work: the %s, %s (#1589)', async (kind, way) => {
    await goIn(way === 'off' ? [kind] : []);
    vi.spyOn(api.connection, 'send').mockRejectedValueOnce(new Error('The media server is away.'));
    if (way === 'on') {
      await session.devices.turnOn(kind);
    } else {
      session.devices.turnOff(kind);
    }
    await settle();
    expect(state().notice).toBe(`We could not turn your ${kind} ${way}. Try again.`);
  });

  it('never ends as "on" after a quick "on, off"', async () => {
    await goIn();
    const on = session.devices.turnOn('camera');
    await on;
    session.devices.turnOff('camera');
    await settle(100);
    expect(api.connection.asPerson(true).camera).toBe(false);
    expect(vi.mocked(calls.setCamera).mock.calls.at(-1)?.[3]).not.toBe(true);
  });

  it('follows our server when it takes the right back, and the team when it turns the microphone off', async () => {
    await goIn(['microphone', 'camera']);
    api.media.allow(api.name, 'u1', []);
    await settle(1000);
    expect(session.devices.getState().camera.on).toBe(false);
    expect(state().notice).toBe('Your camera was turned off. You can turn it on again.');
    api.media.mute(api.name, 'u1');
    await settle(1000);
    expect(session.devices.getState().microphone).toMatchObject({ on: false });
    expect(session.devices.getState().microphone.track).not.toBeNull();
    expect(state().notice).toBe('Your microphone was turned off. You can turn it on again.');
    await session.devices.turnOn('microphone');
    await settle();
    expect(api.connection.asPerson(true).microphone).toBe(true);
    expect(state().notice).toBeNull();
  });

  it('turns nothing off while the connection breaks', async () => {
    await goIn(['microphone']);
    api.isOffline = true;
    api.connection.end('lost');
    await settle(5000);
    expect(session.devices.getState().microphone.on).toBe(true);
  });
});

describe('the end', () => {
  it('leaves: the devices stop, the connection closes, and then our server frees the place', async () => {
    await goIn(['microphone', 'camera']);
    const { connection } = api;
    const order: string[] = [];
    vi.mocked(calls.leave).mockImplementationOnce(async () => {
      order.push(`${browser.live('camera').length} ${browser.live('microphone').length} ${connection.getState().status}`);
      return { ok: true, data: undefined } as never;
    });
    await Promise.all([session.leave(), session.leave()]);
    expect(order).toEqual(['0 0 closed']);
    expect(calls.leave).toHaveBeenCalledOnce();
    expect(state()).toMatchObject({ step: 'page', back: 'left', connection: null });
    // The camera that stopped here asks for nothing
    expect(calls.setCamera).toHaveBeenCalledOnce();
  });

  it('hands "off" to the connection at once, also while the microphone is still on its way', async () => {
    await goIn();
    const send = vi.spyOn(api.connection, 'send').mockImplementation(() => new Promise(() => undefined));
    await session.devices.turnOn('microphone');
    await settle();
    session.devices.turnOff('microphone', { keepsOpen: true });
    await settle();
    expect(send.mock.calls.map(([kind, track]) => [kind, track === null])).toEqual([
      ['microphone', false],
      ['microphone', true],
    ]);
  });

  it('leaves when the page goes away', async () => {
    await goIn(['camera']);
    window.dispatchEvent(new Event('pagehide'));
    await settle();
    expect(browser.live('camera')).toEqual([]);
    expect(state()).toMatchObject({ step: 'page', back: 'left' });
  });

  it('goes back in right after a "Leave"', async () => {
    await goIn();
    await session.leave();
    session.toDoor();
    void session.join();
    await settle(3000);
    expect(state()).toMatchObject({ step: 'in', back: null });
  });

  it('ends for everyone', async () => {
    await goIn();
    api.next.end = [refused(503, 'The rooms do not answer at the moment. Try again.')];
    expect(await session.endForEveryone()).toBe('The rooms do not answer at the moment. Try again.');
    expect(state().step).toBe('in');
    expect(await session.endForEveryone()).toBeNull();
    expect(state()).toMatchObject({ step: 'page', back: 'over' });
    expect(api.others.get('u2')?.getState().closed).toBe('over');
  });

  it.each(['over', 'out', 'elsewhere'] as const)('says why the media server closed it: %s', async (closed) => {
    await goIn(['microphone']);
    if (closed === 'elsewhere') {
      api.device = 'another device';
    }
    api.connection.end(closed);
    await settle();
    expect(state()).toMatchObject({ step: 'page', back: closed, connection: null });
    expect(browser.live('microphone')).toEqual([]);
    expect(calls.leave).not.toHaveBeenCalled();
  });

  it('ends when our server says so before the media server does', async () => {
    await goIn(['microphone']);
    api.next.get = [{ ok: true, data: { ...api.answer(), open: false } } as unknown as ApiResult<never>];
    await session.look();
    await settle();
    expect(state()).toMatchObject({ step: 'page', back: 'over', connection: null });
    expect(browser.live('microphone')).toEqual([]);

    await goIn();
    api.next.get = [refused(404)];
    await session.look();
    await settle();
    expect(state()).toMatchObject({ step: 'page', back: 'out' });
  });

  it('asks our server why a connection broke', async () => {
    await goIn();
    api.name = '';
    api.connection.end('lost');
    await settle();
    expect(state().back).toBe('over');

    api.openRoom();
    await session.look();
    session.toDoor();
    await session.join();
    api.next.join = [refused(404)];
    api.next.get = [refused(404)];
    api.connection.end('lost');
    await settle();
    expect(state().back).toBe('out');
  });
});

it('asks once for the name of a person who came', async () => {
  await goIn();
  vi.mocked(calls.get).mockClear();
  await api.comesIn('u3');
  await settle();
  expect(calls.get).toHaveBeenCalledOnce();
  expect(state().room?.people?.map((one) => one.author.cuid)).toContain('u3');
  api.others.get('u3')?.is({ speaking: true });
  await settle();
  expect(calls.get).toHaveBeenCalledOnce();
});
