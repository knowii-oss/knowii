import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from '@knowii/common';
import type { FalseMediaDevices } from '@/test-utils/false-devices';
import type { FalseRoomApi } from '@/test-utils/false-room-api';
import { refused, roomPerson } from '@/test-utils/false-room-api';
import { ROOM_TIMES, endRoomWorld, startRoomWorld } from '@/test-utils/room-page';
import { CannotConnect } from './connection';
import type { GroupRef } from './room-groups';
import { noMarkOf } from './room-recording';
import type { RoomSession } from './room-session';

const MINUTE = 60_000;
const BACK = 'You are back in the session. Your microphone is off.';
const { room: calls } = knowiiApiClient.communities.events;

let api: FalseRoomApi;
let browser: FalseMediaDevices;
let session: RoomSession;
let stop: () => void;

const settle = (ms = 0) => vi.advanceTimersByTimeAsync(ms);
const state = () => session.getState();
const where = () => session.groups.getState();
const peopleIn = (room: string) => api.media.people(room);
// A track that is there and holds silence is not heard
const isHeard = () => api.connection.sent('microphone')?.enabled === true;

beforeEach(async () => {
  ({ api, browser, session } = startRoomWorld());
  vi.useFakeTimers({ now: new Date(ROOM_TIMES.starts_at) });
  vi.spyOn(Math, 'random').mockReturnValue(0);
  api.openRoom();
  await api.comesIn('u2');
  stop = session.start(ROOM_TIMES);
  await settle();
});
afterEach(() => {
  stop();
  endRoomWorld();
});

async function goIn(kinds: readonly ('microphone' | 'camera')[] = []): Promise<void> {
  session.toDoor();
  for (const kind of kinds) {
    await session.devices.turnOn(kind);
  }
  await session.join();
  await settle();
}

// Ada belongs to group 2, with Cem
async function opens(minutes = 10): Promise<GroupRef & { room: string }> {
  const [, mine] = api.opensGroups([['u4'], ['u1', 'u3']], minutes);
  session.lookAtGroups();
  await settle();
  if (mine === undefined) throw new Error('No group');
  return mine;
}

async function goToGroup(minutes = 10) {
  const group = await opens(minutes);
  await session.groups.goTo(group);
  await settle();
  return group;
}

describe('the way to a small group and back (#2049)', () => {
  it('opens the new connection before the old one closes, and sends nothing to both', async () => {
    await goIn(['microphone', 'camera']);
    const before = api.connection;
    const group = await opens();
    expect(state().room?.groups?.yours).toMatchObject({ id: group.id, number: 2 });
    let comesIn = () => undefined as void;
    api.connectsAfter = new Promise((done) => (comesIn = done));
    expect(state().room?.people?.map(({ author }) => author.name)).toEqual(['Ada Lovelace', 'Ben Host']);
    const gone = session.groups.goTo(group);
    void session.groups.goTo(group);
    void session.groups.goTo(null);
    await settle(3000);
    expect(calls.join).toHaveBeenCalledTimes(2);
    // Until the new room is there, this person is heard and seen in the session
    expect(where()).toMatchObject({ group: null, moving: { to: { id: group.id }, isLate: true } });
    expect([before.sent('microphone'), before.sent('camera')]).not.toContain(undefined);
    expect(peopleIn(api.name)).toContain('u1');
    comesIn();
    await gone;
    await settle();
    expect(before.getState().status).toBe('closed');
    expect([peopleIn(api.name), peopleIn(group.room)]).toEqual([['u2'], ['u1']]);
    expect(where()).toMatchObject({ group: { id: group.id }, moving: null });
    expect([api.connection.sent('microphone'), api.connection.sent('camera')]).not.toContain(undefined);
    expect(state().notice).toBe('You are in Group 2. Your microphone is on.');
    // Back with a press. The camera was on in the session, so it stays
    await session.groups.goTo(null);
    await settle();
    expect(state().notice).toBe(BACK);
    expect([peopleIn(api.name), peopleIn(group.room)]).toEqual([['u2', 'u1'], []]);
    expect([api.connection.sent('microphone'), api.connection.sent('camera')]).toEqual([undefined, expect.anything()]);
    expect(browser.asked).toHaveLength(2);
  });

  it('leaves the person where they were when it fails at any step, and goes with "Try again"', async () => {
    await goIn(['microphone']);
    const before = api.connection;
    const group = await opens();
    api.next.join = [refused(503)];
    const enter = vi.spyOn(api.media, 'enter').mockImplementation(() => {
      throw new CannotConnect('network');
    });
    void session.groups.goTo(group);
    await settle(8000);
    enter.mockRestore();
    expect(where()).toMatchObject({ group: null, moving: null, notMoved: { to: { id: group.id } } });
    expect(state()).toMatchObject({ step: 'in', isAway: false, connection: before });
    expect(before.sent('microphone')).toBeDefined();
    expect(peopleIn(api.name)).toContain('u1');
    expect(calls.giveBack).toHaveBeenCalledOnce();
    session.groups.triesAgain();
    await settle();
    expect(where()).toMatchObject({ group: { id: group.id }, notMoved: null });
  });

  it('comes back at the end by the clock of our server, with the microphone off', async () => {
    await goIn(['microphone']);
    api.clockIsOff = -7 * MINUTE;
    vi.spyOn(Math, 'random').mockReturnValue(0.5);
    const group = await goToGroup();
    await session.devices.turnOn('camera');
    await settle(10 * MINUTE - 1100);
    expect(where().group?.id).toBe(group.id);
    expect(api.connection.sent('microphone')).toBeDefined();
    const [inGroup, asked] = [api.connection, vi.mocked(calls.join).mock.calls.length];
    await settle(1500);
    // From the end on nothing goes into the group. Each page goes back at its own moment of the next 2 seconds
    expect([inGroup.sent('microphone'), inGroup.sent('camera')]).toEqual([undefined, undefined]);
    expect(calls.join).toHaveBeenCalledTimes(asked);
    await settle(800);
    expect(where()).toMatchObject({ group: null, isOver: false });
    expect(state().notice).toBe(BACK);
    // The camera was off in the session before
    expect(session.devices.getState()).toMatchObject({ microphone: { on: false }, camera: { on: false } });
    expect(peopleIn(api.name)).toEqual(['u2', 'u1']);
  });

  it('sends nothing into the group after the end without an answer of our server, and tries until it is back', async () => {
    await goIn(['microphone', 'camera']);
    const group = await goToGroup();
    const inGroup = api.connection;
    api.isOffline = true;
    await settle(10 * MINUTE + 100);
    expect([inGroup.sent('microphone'), inGroup.sent('camera')]).toEqual([undefined, undefined]);
    expect(where()).toMatchObject({ group: { id: group.id }, notMoved: { to: null } });
    expect(state().isAway).toBe(false);
    await settle(7000);
    expect(vi.mocked(calls.join).mock.calls.filter(([, , , from]) => from.group === null)).toHaveLength(4);
    api.isOffline = false;
    session.groups.triesAgain();
    await settle();
    expect(where()).toMatchObject({ group: null, notMoved: null });
    expect(state().notice).toBe(BACK);
    expect(api.connection.sent('camera')).toBeDefined();
  });

  it('goes to the session when the room of the group is over before the page', async () => {
    await goIn(['microphone']);
    const group = await goToGroup();
    api.isOffline = true;
    api.round = null;
    api.media.endRoom(group.room);
    await settle(100);
    expect(where()).toMatchObject({ group: { id: group.id }, moving: { to: null } });
    api.isOffline = false;
    await settle(5000);
    expect(where().group).toBeNull();
    expect(state()).toMatchObject({ step: 'in', isAway: false, notice: BACK });
  });

  it.each(['before the way to one', 'on the way'])('stays in the session when the groups close %s', async (when) => {
    await goIn();
    const group = await opens();
    if (when === 'on the way') {
      api.connectsAfter = new Promise(() => undefined);
      void session.groups.goTo(group);
      await settle();
      session.lookAtGroups();
    }
    api.closesGroups();
    void session.groups.goTo(group);
    await settle(100);
    expect(where()).toMatchObject({ group: null, moving: null, notMoved: null });
    expect(state()).toMatchObject({ step: 'in', notice: 'We could not bring you to Group 2. You are still where you were.' });
  });

  it.each(['in the group', 'on the way back'])('reads that the session is over when the host ends it: %s', async (when) => {
    await goIn(['microphone']);
    const group = await goToGroup();
    if (when === 'on the way back') {
      api.connectsAfter = new Promise((done) => setTimeout(done, 500));
      void session.groups.goTo(null);
      await settle();
    }
    const backs: unknown[] = [];
    session.subscribe(() => backs.push(state().back));
    api.closeRoom();
    api.media.endRoom(group.room);
    await settle(1000);
    expect(state()).toMatchObject({ step: 'page', back: 'over', connection: null });
    expect(backs).not.toContain('lost');
    expect(browser.live('microphone')).toEqual([]);
  });

  it('leaves nothing open when the person leaves on the way', async () => {
    await goIn(['camera']);
    const group = await opens();
    let comesIn = () => undefined as void;
    api.connectsAfter = new Promise((done) => (comesIn = done));
    void session.groups.goTo(group);
    await settle();
    const left = session.leave();
    comesIn();
    await left;
    await settle();
    expect([peopleIn(api.name), peopleIn(group.room)]).toEqual([['u2'], []]);
    expect(where()).toMatchObject({ group: null, moving: null });
    expect(browser.live('camera')).toEqual([]);
  });

  it('ends the own shared screen and lowers the hand with the room, and shares in the group', async () => {
    await goIn();
    session.screen.press();
    await session.turnHand(true);
    await settle();
    const notices: unknown[] = [];
    session.subscribe(() => notices.push(state().notice));
    const group = await goToGroup();
    expect(browser.screens[0]?.readyState).toBe('ended');
    expect(api.connection.getState().people[0]).toMatchObject({ hand: null, screen: false });
    expect(notices).not.toContain('Your hand was lowered.');
    session.screen.press();
    await settle();
    expect(api.media.rights(group.room, 'u1')).toContain('screen');
    expect(api.connection.sent('screen')).toBeDefined();
  });
});

describe('each person ends where they can go on, as they left their sound and camera (#2049)', () => {
  it('is heard in the next room, also in the first second after a lost connection', async () => {
    await goIn(['microphone']);
    const group = await opens();
    for (const to of [group, null]) {
      api.connection.end('lost');
      await settle(100);
      expect(state()).toMatchObject({ isAway: false });
      await session.groups.goTo(to);
      await session.devices.turnOn('microphone');
      await settle(1500);
      expect(where().group?.id).toBe(to?.id);
      expect(isHeard()).toBe(true);
    }
  });

  it('leaves the group of a round that is over when another one opens at once', async () => {
    await goIn(['microphone']);
    const first = await goToGroup();
    api.closesGroups();
    const second = await opens();
    await settle(100);
    expect([peopleIn(first.room), peopleIn(second.room), peopleIn(api.name)]).toEqual([[], [], ['u2', 'u1']]);
    expect(state().notice).toBe(BACK);
    expect(session.groups.msLeft()).toBeGreaterThan(9 * MINUTE);
  });

  it('stays in a group of others, as a person who moderates, and gives back only the place that nobody used', async () => {
    api.room = { can_moderate: true };
    await goIn();
    const [one, other] = api.opensGroups([['u4'], ['u1', 'u3']], 1);
    await session.groups.goTo(one ?? null);
    await session.look();
    await settle(MINUTE - 10_000);
    expect(where()).toMatchObject({ group: { id: one?.id }, isOver: false });
    let comesIn = () => undefined as void;
    api.connectsAfter = new Promise((done) => (comesIn = done));
    void session.groups.goTo(other ?? null);
    await settle();
    const unused = new Date(Date.now() + 120_000);
    api.connectsAfter = new Promise((done) => setTimeout(done, 12_000));
    // The end, and the way back has its own place before the first connection is closed
    await settle(10_100);
    comesIn();
    await settle(4000);
    expect(where()).toMatchObject({ group: null, isOver: false });
    expect(vi.mocked(calls.giveBack).mock.calls.map(([, , , place]) => place)).toEqual([{ expires_at: unused }]);
  });

  it('asks our server for the time again after the page stood still', async () => {
    await goIn(['microphone']);
    const group = await goToGroup(2);
    // A laptop that slept: the wall clock went on, and the one of the page did not
    vi.setSystemTime(Date.now() + 2 * MINUTE);
    await settle(1100);
    expect(where().group).toBeNull();
    expect(peopleIn(group.room)).toEqual([]);
  });

  it.each(['back', 'to the group', 'to a group that closed'])('goes where the person pressed while the line was lost: %s', async (way) => {
    await goIn(['microphone']);
    const group = way === 'back' ? await goToGroup() : await opens();
    api.isOffline = true;
    api.connection.end('lost');
    await settle(100);
    void session.groups.goTo(way === 'back' ? null : group);
    expect(where().moving).toMatchObject({ to: way === 'back' ? null : { id: group.id } });
    if (way === 'to a group that closed') api.closesGroups();
    api.isOffline = false;
    await settle(5000);
    expect(where()).toMatchObject({ group: way === 'to the group' ? { id: group.id } : null, moving: null, notMoved: null });
    expect(state()).toMatchObject({ step: 'in', isAway: false });
    expect(state().notice).toMatch({ back: BACK, 'to the group': 'You are in Group 2.' }[way] ?? 'We could not bring you to Group 2.');
  });

  it('keeps off what the team turned off a moment before', async () => {
    await goIn(['microphone']);
    const group = await opens();
    api.media.mute(api.name, 'u1');
    await session.groups.goTo(group);
    await settle(2000);
    expect(state().notice).toBe('You are in Group 2. Your microphone is off.');
    expect(isHeard()).toBe(false);
  });

  it('keeps the camera of the session when the line was lost on the way to the group', async () => {
    await goIn(['camera']);
    const group = await opens();
    api.connectsAfter = new Promise(() => undefined);
    void session.groups.goTo(group);
    await settle(100);
    api.connectsAfter = Promise.resolve();
    api.made[0]?.end('lost');
    await settle(2000);
    expect(where().group?.id).toBe(group.id);
    await session.groups.goTo(null);
    await settle(100);
    expect(api.connection.sent('camera')).toBeDefined();
  });

  it('brings nothing into the session that was for a group, when it closed while the person stood at the door', async () => {
    const group = await opens();
    session.toDoor();
    await session.devices.turnOn('microphone');
    await session.devices.turnOn('camera');
    api.closesGroups();
    await session.join(null, group);
    await settle(1500);
    expect(state()).toMatchObject({ step: 'in', notice: BACK });
    expect([api.connection.sent('microphone'), api.connection.sent('camera')]).toEqual([undefined, undefined]);
    expect(session.devices.getState()).toMatchObject({ microphone: { on: false }, camera: { on: false } });
  });
});

describe('a lost connection, a second device and a page that is loaded again (#2049)', () => {
  it('comes back into the group while it is open, and into the session after it', async () => {
    await goIn(['microphone']);
    const group = await goToGroup(2);
    api.connection.end('lost');
    await settle(1100);
    expect(where().group?.id).toBe(group.id);
    expect(state().notice).toBe('You are connected again. Your microphone is on.');
    await settle(2 * MINUTE - 2000);
    api.isOffline = true;
    api.connection.end('lost');
    await settle(5000);
    expect(state()).toMatchObject({ step: 'in', isAway: true });
    api.isOffline = false;
    await settle(6000);
    expect(where().group).toBeNull();
    expect(state()).toMatchObject({ isAway: false, notice: BACK });
    expect(session.devices.getState().microphone.on).toBe(false);
  });

  it.each(['the same', 'another', 'no'])('reads that they went on with another device, in %s room, and goes nowhere', async (room) => {
    await goIn();
    const group = await goToGroup();
    if (room === 'no') {
      api.device = 'another device';
      void session.groups.goTo(null);
    } else {
      await api.goesElsewhere(room === 'the same' ? group.room : api.name);
    }
    await settle(1000);
    expect(state()).toMatchObject({ step: 'page', back: 'elsewhere' });
    const asked = vi.mocked(calls.join).mock.calls.length;
    await settle(11 * MINUTE);
    expect(calls.join).toHaveBeenCalledTimes(asked);
  });

  it.each(['in a group', 'on the way'])('is out when the team removed them %s', async (when) => {
    await goIn();
    const group = when === 'on the way' ? await opens() : await goToGroup();
    api.next.join = [refused(404)];
    if (when === 'on the way') {
      await session.groups.goTo(group);
    } else {
      api.media.remove(group.room, 'u1');
    }
    await settle(100);
    expect(state()).toMatchObject({ step: 'page', back: 'out' });
  });

  it('comes back when a slow line held them in two rooms for too long', async () => {
    await goIn();
    const group = await opens();
    api.connectsAfter = new Promise(() => undefined);
    void session.groups.goTo(group);
    await settle(11_000);
    api.connectsAfter = Promise.resolve();
    api.media.remove(api.name, 'u1');
    await settle(1100);
    expect(state()).toMatchObject({ step: 'in', isAway: false });
    expect(where().group?.id).toBe(group.id);
  });

  it('stays in the group while the media server does not answer, and goes back one time after the end', async () => {
    await goIn();
    const group = await goToGroup(2);
    const { groups: _, ...silent } = { ...api.answer(), people: null };
    api.next.get = [{ ok: true, data: silent } as never];
    await session.look();
    expect(session.groups.msLeft()).toBeGreaterThan(MINUTE);
    vi.spyOn(Math, 'random').mockReturnValue(0.5);
    await settle(2 * MINUTE + 500);
    expect(where()).toMatchObject({ group: { id: group.id }, isOver: true });
    // An answer meanwhile moves nothing
    await session.look();
    await settle(700);
    expect(where()).toMatchObject({ group: null, isOver: false });
  });

  it('asks a person at the door about the recording, and takes their answer along to each room', async () => {
    api.records({ is_planned: true });
    const group = await opens();
    session.toDoor();
    await settle();
    await session.join(null, group);
    // A question is not a closed group
    expect(calls.join).toHaveBeenCalledOnce();
    expect(state().step).toBe('door');
    await session.join(false, group);
    await settle();
    expect(where().group?.id).toBe(group.id);
    await session.groups.goTo(null);
    await settle();
    api.recordingIs('running');
    session.recording.yes();
    await settle(100);
    expect(api.joins.at(-1)).toMatchObject({ group: null, recorded: false });
    expect(api.answers.at(-1)).toMatchObject({ place: `p${api.joins.length}`, recorded: true });
  });

  it('counts only the people of the own room for "many people are here"', async () => {
    const people = Array.from({ length: 8 }, (_, at) => roomPerson(`p${at}`, { in_other_room: at > 0 }));
    api.room = { people };
    await session.look();
    expect(session.isCrowded()).toBe(false);
    api.room = { people: people.map((one) => ({ ...one, in_other_room: false })) };
    await session.look();
    expect(session.isCrowded()).toBe(true);
  });

  it('goes through the door back to the group, and to the session when it closed meanwhile', async () => {
    const group = await opens();
    session.toDoor();
    await settle();
    const closed = { ...group, id: 'closed' };
    await session.join(null, closed);
    expect(where().group).toBeNull();
    await session.leave();
    await settle();
    session.toDoor();
    await session.join(null, group);
    await settle();
    expect(where().group?.id).toBe(group.id);
    expect(peopleIn(group.room)).toEqual(['u1']);
    expect(state().notice).toBe('You are in Group 2. Your microphone is off.');
  });
});

it('says nothing of a recording that could come while the groups are open (#2049)', () => {
  api.records({ is_planned: true });
  const seen = { mark: null, hasRun: false, over: null };
  expect(noMarkOf(seen, api.answer())).toBe('yet');
  api.opensGroups([['u1', 'u2']]);
  expect(noMarkOf(seen, api.answer())).toBeNull();
});
