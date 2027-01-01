import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ApiResult } from '@knowii/common';
import { EVENT_END, EVENT_START } from '@/test-utils/events';
import { FalseMediaDevices } from '@/test-utils/false-devices';
import { FalseRoomApi, RECORDING_NOTICE, ROOM_IDS, refused } from '@/test-utils/false-room-api';
import { CannotConnect } from './connection';
import { COUNTDOWN_SECONDS, markOf } from './room-recording';
import { RoomSession } from './room-session';
import { ROOM_WORDS } from './room-words';

let api: FalseRoomApi;
let browser: FalseMediaDevices;
let session: RoomSession;
let stop: () => void;

const settle = (ms = 0) => vi.advanceTimersByTimeAsync(ms);
const recording = () => session.recording.getState();
const microphone = () => session.devices.outgoing('microphone');
const camera = () => session.devices.outgoing('camera');

beforeEach(async () => {
  localStorage.clear();
  vi.useFakeTimers({ now: Date.parse(EVENT_START) });
  vi.spyOn(Math, 'random').mockReturnValue(0);
  api = new FalseRoomApi().install();
  browser = new FalseMediaDevices().install();
  api.openRoom();
  api.records();
  await api.comesIn('u2');
  session = new RoomSession(ROOM_IDS, api.makes);
  stop = session.start({ starts_at: EVENT_START, ends_at: EVENT_END });
  await settle();
});
afterEach(() => {
  stop();
  vi.useRealTimers();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

async function goIn(said: boolean | null, kinds: readonly ('microphone' | 'camera')[] = ['microphone', 'camera']): Promise<void> {
  session.toDoor();
  await settle();
  for (const kind of kinds) {
    await session.devices.turnOn(kind);
  }
  await session.join(said);
  await settle();
}

async function isRecorded(): Promise<void> {
  api.recordingIs('starting');
  await settle(COUNTDOWN_SECONDS * 1000);
  api.recordingIs('running');
  await settle();
}

/**
 * An answer that does not come until the returned function is called
 */
function holdsAnswers(): () => void {
  let go: () => void = () => undefined;
  api.answersAfter = new Promise((done) => (go = done));
  return go;
}

describe('the mark on the room (#1939)', () => {
  it('reads what our server writes, and nothing else', () => {
    expect(markOf('{"recording":{"id":"r1","state":"running"}}')).toEqual({ id: 'r1', state: 'running' });
    for (const text of ['', 'no', '{}', '{"recording":{"id":"r1","state":"other"}}', '{"recording":null}']) {
      expect(markOf(text)).toBeNull();
    }
  });
});

describe('the answer of a person (#1939)', () => {
  it('goes with the press at the door, for the notice that they read', async () => {
    api.records({ is_planned: true });
    await goIn(true);
    expect(api.joins).toEqual([{ device: expect.any(String), recorded: true, notice_version: RECORDING_NOTICE.version }]);
    expect(recording()).toMatchObject({ said: true, isAsked: false });
    expect(api.answers).toEqual([]);
  });

  it('is asked at the door when the session is recorded since a moment', async () => {
    session.toDoor();
    await settle();
    expect(session.recording.isAskedAtDoor()).toBe(false);
    api.recordingIs('running');
    await session.join();
    await settle();
    expect(session.getState()).toMatchObject({ step: 'door', refusal: { text: 'This session is recorded.', againAt: null } });
    expect(session.recording.isAskedAtDoor()).toBe(true);
    // Once: a question to a person is not asked again by itself
    expect(api.joins).toHaveLength(1);
    await session.join(false);
    await settle();
    expect(session.getState().step).toBe('in');
    expect(api.joins.at(-1)).toMatchObject({ recorded: false });
    expect(recording()).toMatchObject({ said: false, isAsked: false });
  });

  it('is asked in the room when somebody records, and a closed question is no answer', async () => {
    await goIn(null);
    expect(api.joins[0]).not.toHaveProperty('recorded');
    api.recordingIs('starting');
    await settle();
    expect(recording()).toMatchObject({ isAsked: true, said: null, beginsAt: Date.now() + COUNTDOWN_SECONDS * 1000 });
    session.recording.later();
    await settle(COUNTDOWN_SECONDS * 1000);
    api.recordingIs('running');
    await settle(60_000);
    expect(recording()).toMatchObject({ isAsked: false, said: null, beginsAt: null });
    expect(api.answers).toEqual([]);
    session.recording.yes();
    await settle();
    expect(api.answers).toEqual([{ place: 'p1', number: 1, recorded: true, notice_version: RECORDING_NOTICE.version }]);
    expect(recording()).toMatchObject({ said: true, step: 'still' });
    expect(session.getState().notice).toBe(ROOM_WORDS.isIn);
  });

  it('asks a person who said nothing for the next recording again, and nobody who answered', async () => {
    await goIn(null);
    await isRecorded();
    session.recording.later();
    api.recordingIs(null);
    await settle();
    api.recordingIs('starting', 'r2');
    await settle();
    expect(recording().isAsked).toBe(true);
    session.recording.no();
    await settle();
    api.recordingIs(null);
    await settle();
    api.recordingIs('starting', 'r3');
    await settle();
    expect(recording()).toMatchObject({ isAsked: false, said: false });
  });

  it('shows the words again when they changed since', async () => {
    await goIn(null);
    await isRecorded();
    const next = { ...RECORDING_NOTICE, version: '2-30' };
    api.records({ notice: next });
    session.recording.yes();
    await settle();
    expect(recording()).toMatchObject({ said: null, step: 'still', isAsked: true });
    expect(session.recording.notice()).toEqual(next);
    session.recording.yes();
    await settle();
    expect(api.answers.at(-1)).toMatchObject({ number: 2, notice_version: '2-30' });
    expect(recording().said).toBe(true);
  });

  it('sends a yes again until our server took it, and says so', async () => {
    await goIn(null);
    await isRecorded();
    api.next.answer = [refused(503), refused(0)];
    session.recording.yes();
    await settle();
    expect(recording()).toMatchObject({ step: 'yes', isLate: true, said: null, isHeld: false });
    await settle(10_000);
    expect(api.answers.map(({ number }) => number)).toEqual([1, 2, 3]);
    expect(recording()).toMatchObject({ step: 'still', isLate: false, said: true });
  });
});

describe('what our server knows of the answer (#1939)', () => {
  it('asks again when our server counts the yes no more', async () => {
    api.records({ is_planned: true });
    await goIn(true);
    await isRecorded();
    await settle(31_000);
    expect(recording()).toMatchObject({ said: true, isAsked: false });
    // They went to another device that never came in, the words changed, or our server lost it. The recorder can have the list of before
    api.counts = null;
    const arrives = holdsAnswers();
    await session.look();
    await settle();
    expect(api.answers.at(-1)).toMatchObject({ recorded: false });
    expect(recording()).toMatchObject({ said: true, step: 'no', isAsked: false, isHeld: false });
    // Only the word of our server says that they are out
    arrives();
    await settle();
    expect(recording()).toMatchObject({ said: null, step: 'still', isAsked: true, isHeld: false });
    session.recording.yes();
    await settle(31_000);
    expect(recording()).toMatchObject({ said: true, isAsked: false });
  });

  it('says why when the people who run the event took them out, and does not ask them again (#1941)', async () => {
    api.records({ is_planned: true });
    await goIn(true);
    await isRecorded();
    api.counts = false;
    api.records({ taken_out_by_team: true });
    const arrives = holdsAnswers();
    await session.look();
    await settle();
    expect(recording()).toMatchObject({ isTakenOut: true, step: 'no', isAsked: false, isHeld: false });
    arrives();
    await settle();
    expect(recording()).toMatchObject({ isTakenOut: true, said: false, step: 'still', isAsked: false });
    await settle(120_000);
    expect(recording()).toMatchObject({ isTakenOut: true, said: false });
    // A new yes is their own word, and ends it
    session.recording.yes();
    await settle();
    expect(recording()).toMatchObject({ isTakenOut: false, said: true });
  });

  it.each(['before the recording', 'with the yes that the page repeats'])('says it too %s', async (when) => {
    api.records({ is_planned: true });
    await goIn(true);
    if (when !== 'before the recording') {
      await isRecorded();
    }
    api.counts = null;
    api.records({ taken_out_by_team: true });
    if (when === 'before the recording') {
      await session.look();
    } else {
      session.recording.connected();
    }
    await settle();
    expect(recording()).toMatchObject({ isTakenOut: true, said: false, isAsked: false });
    session.recording.readsTakenOut();
    expect(recording()).toMatchObject({ isTakenOut: false, said: false });
  });

  it('is asked for the place that this page has now', async () => {
    api.records({ is_planned: true });
    session.toDoor();
    await settle();
    expect(api.asksFrom).toBeUndefined();
    await goIn(true);
    await session.look();
    expect(api.asksFrom).toBe('p1');
    api.connection.end('lost');
    await settle(4000);
    await session.look();
    expect(api.joins).toHaveLength(2);
    expect(api.asksFrom).toBe('p2');
  });

  it('asks again when the yes that it repeats counts no more, for example after a no on another device', async () => {
    api.records({ is_planned: true });
    await goIn(true);
    await isRecorded();
    api.counts = null;
    session.recording.connected();
    await settle();
    expect(api.answers).toEqual([
      { place: 'p1', number: 1, recorded: true, notice_version: RECORDING_NOTICE.version, again: true },
      { place: 'p1', number: 2, recorded: false },
    ]);
    expect(recording()).toMatchObject({ said: null, isAsked: true });
    // A press is a new word
    session.recording.yes();
    await settle();
    expect(api.answers.at(-1)).toEqual({ place: 'p1', number: 3, recorded: true, notice_version: RECORDING_NOTICE.version });
    expect(recording()).toMatchObject({ said: true, isAsked: false });
  });

  it('takes a press on a yes as a new word, also while the page takes this person out', async () => {
    api.records({ is_planned: true });
    await goIn(true);
    await isRecorded();
    api.counts = null;
    const arrives = holdsAnswers();
    await session.look();
    session.recording.yes();
    arrives();
    await settle();
    expect(api.answers.map(({ recorded, again }) => [recorded, again])).toEqual([
      [false, undefined],
      [true, undefined],
    ]);
    expect(recording()).toMatchObject({ said: true, step: 'still', isAsked: false });
  });

  it('goes with a no of this person that comes in between, and asks nothing after it', async () => {
    api.records({ is_planned: true });
    await goIn(true);
    await isRecorded();
    api.counts = null;
    const arrives = holdsAnswers();
    await session.look();
    session.recording.no();
    arrives();
    await settle();
    expect(recording()).toMatchObject({ said: false, step: 'still', isAsked: false, isHeld: false });
  });

  it('takes a person out before it shows other words, when they were in the recording', async () => {
    api.records({ is_planned: true });
    await goIn(true);
    await isRecorded();
    api.records({ notice: { ...RECORDING_NOTICE, version: '2-30' } });
    // A new connection says the yes of before again
    session.recording.connected();
    await settle();
    expect(api.answers.map(({ recorded }) => recorded)).toEqual([true, false]);
    expect(recording()).toMatchObject({ said: null, isAsked: true });
  });

  it.each([400, 401, 403, 404, 422])('takes a person out when a yes is refused with %d after one that nobody heard of', async (status) => {
    await goIn(null);
    await isRecorded();
    api.next.answer = [refused(0), refused(status), refused(0)];
    session.recording.yes();
    await settle(1500);
    // Nothing goes out until our server said it
    expect(recording()).toMatchObject({ step: 'no', isHeld: true });
    await settle(5000);
    expect(api.answers.at(-1)).toMatchObject({ recorded: false });
    expect(recording()).toMatchObject({ said: false, step: 'still', isHeld: false });
  });

  it('asks at the next recording when nothing is recorded now', async () => {
    api.records({ is_planned: true });
    await goIn(true);
    api.counts = null;
    await session.look();
    expect(recording()).toMatchObject({ said: null, isAsked: false });
    await isRecorded();
    expect(recording().isAsked).toBe(true);
  });

  it('does not take an older word of our server for the one after the answer', async () => {
    api.records({ is_planned: true });
    await goIn(false);
    const { room } = (await import('@knowii/common')).knowiiApiClient.communities.events;
    const old = { ok: true, data: api.answer() } as Awaited<ReturnType<typeof room.get>>;
    let comes: () => void = () => undefined;
    vi.mocked(room.get).mockImplementationOnce(() => new Promise((done) => (comes = () => done(old))));
    const looking = session.look();
    session.recording.yes();
    await settle();
    expect(recording().said).toBe(true);
    comes();
    await looking;
    expect(recording()).toMatchObject({ said: true, step: 'still' });
  });
});

describe('an answer that is on its way (#1939)', () => {
  it('is taken back like a yes: our server can have it already', async () => {
    await goIn(null);
    await isRecorded();
    holdsAnswers();
    session.recording.yes();
    await settle();
    expect(recording()).toMatchObject({ said: null, step: 'yes' });
    session.recording.no();
    expect(recording().isHeld).toBe(true);
    expect([microphone()?.enabled, camera()?.enabled]).toEqual([false, false]);
  });

  it.each([
    ['a no that did not arrive, after another device took the place', 'elsewhere', true, 'elsewhereWithoutNo'],
    ['nothing else, after another device took the place', 'elsewhere', false, 'elsewhere'],
    // No other device is there to say it on
    ['nothing else, when the person is out for another reason', 'out', true, 'out'],
  ] as const)('names on the page: %s', async (_case, end, isNo, back) => {
    await goIn(true);
    await isRecorded();
    await settle(10_100);
    if (isNo) {
      holdsAnswers();
      session.recording.no();
      await settle();
    }
    api.connection.end(end);
    await settle();
    expect(session.getState()).toMatchObject({ step: 'page', back });
    expect(ROOM_WORDS[back].includes('Your no did not arrive.')).toBe(back === 'elsewhereWithoutNo');
  });

  it('does not say that nothing was recorded, when a yes got lost', async () => {
    await goIn(null);
    await isRecorded();
    api.next.answer = [refused(0), refused(0)];
    session.recording.yes();
    await settle(500);
    expect(recording()).toMatchObject({ said: null, step: 'yes' });
    session.recording.no();
    await settle(5000);
    expect(recording()).toMatchObject({ said: false, isHeld: false });
    expect(session.getState().notice).toBe(ROOM_WORDS.notRecordedAnyMore);
  });

  it('is no yes to hold after a first no', async () => {
    await goIn(null);
    await isRecorded();
    holdsAnswers();
    session.recording.no();
    expect(recording().isHeld).toBe(false);
    expect(microphone()?.enabled).toBe(true);
  });

  it.each([true, false])('goes on with the next place, the first one of a person too (%s)', async (said) => {
    await goIn(null);
    await isRecorded();
    api.connection.end('lost');
    if (said) {
      session.recording.yes();
    } else {
      session.recording.no();
    }
    await settle(3000);
    expect(session.getState().isAway).toBe(false);
    expect(api.answers.at(-1)).toMatchObject({ place: 'p2', recorded: said });
    expect(recording()).toMatchObject({ said, step: 'still' });
  });

  it('ends when our server refuses a yes for good, and a no does not', async () => {
    await goIn(null);
    await isRecorded();
    api.next.answer = [refused(403, 'You cannot join this room.')];
    session.recording.yes();
    await settle(10_000);
    expect(api.answers).toHaveLength(1);
    expect(recording()).toMatchObject({ said: null, step: 'still' });
    api.next.answer = [refused(403), refused(422)];
    session.recording.no();
    await settle(10_000);
    expect(api.answers.map(({ recorded }) => recorded)).toEqual([true, false, false, false]);
    expect(recording().said).toBe(false);
  });

  it('goes with the question for a free place too', async () => {
    api.records({ is_planned: true });
    api.next.join = [refused(422, 'The room is full.')];
    await goIn(false, []);
    expect(session.getState().step).toBe('door');
    await settle(31_000);
    expect(api.joins.at(-1)).toMatchObject({ recorded: false });
  });
});

describe('"Stop recording me" (#1939)', () => {
  beforeEach(async () => {
    api.records({ is_planned: true });
    await goIn(true);
    await isRecorded();
  });

  it('takes the older line away at once', async () => {
    session.say(ROOM_WORDS.isIn);
    holdsAnswers();
    session.recording.no();
    expect(session.getState().notice).toBeNull();
    expect(recording().isHeld).toBe(true);
  });

  it('sends nothing of the person until our server confirmed it', async () => {
    const go = holdsAnswers();
    expect([microphone()?.enabled, camera()?.enabled]).toEqual([true, true]);
    session.recording.no();
    // Now, and not after the call
    expect([microphone()?.enabled, camera()?.enabled]).toEqual([false, false]);
    expect(recording()).toMatchObject({ isHeld: true, isLate: false });
    await settle(2000);
    expect([microphone()?.enabled, camera()?.enabled]).toEqual([false, false]);
    go();
    await settle();
    expect(api.answers.at(-1)).toEqual({ place: 'p1', number: 1, recorded: false });
    expect([microphone()?.enabled, camera()?.enabled]).toEqual([true, true]);
    expect(recording()).toMatchObject({ said: false, isHeld: false });
    expect(session.getState().notice).toBe(ROOM_WORDS.notRecordedAnyMore);
  });

  it('takes no yes before the no is confirmed', async () => {
    const go = holdsAnswers();
    session.recording.no();
    await settle();
    session.recording.yes();
    await settle();
    expect(recording()).toMatchObject({ step: 'no', isHeld: true });
    go();
    await settle();
    expect(api.answers.map(({ recorded }) => recorded)).toEqual([false]);
    expect(recording()).toMatchObject({ said: false, isHeld: false });
  });

  it('holds what the person turns on meanwhile, also another device', async () => {
    const go = holdsAnswers();
    session.recording.no();
    session.devices.turnOff('camera', { keepsOpen: true });
    session.devices.turnOff('microphone', { keepsOpen: true });
    await settle();
    const sent = vi.spyOn(api.connection, 'send');
    await session.devices.turnOn('camera');
    await session.devices.turnOn('microphone');
    await settle(1000);
    expect([microphone()?.enabled, camera()?.enabled]).toEqual([false, false]);
    expect(sent.mock.calls.filter(([, track]) => track !== null)).toEqual([]);
    go();
    await settle(100);
    expect([microphone()?.enabled, camera()?.enabled]).toEqual([true, true]);
    expect(sent.mock.calls.filter(([, track]) => track !== null).map(([source]) => source)).toEqual(['microphone', 'camera']);
  });

  it('asks again until it is confirmed, and says it. A mark that goes confirms nothing', async () => {
    api.next.answer = [refused(503), refused(0), refused(500)];
    session.recording.no();
    await settle();
    expect(recording()).toMatchObject({ isHeld: true, isLate: true });
    api.recordingIs(null);
    await settle(900);
    expect(recording().isHeld).toBe(true);
    expect(microphone()?.enabled).toBe(false);
    await settle(10_000);
    expect(api.answers.map(({ number, recorded }) => [number, recorded])).toEqual([1, 2, 3, 4].map((number) => [number, false]));
    expect(recording()).toMatchObject({ isHeld: false, said: false });
  });

  it('counts the newest answer only', async () => {
    let first: (answer: ApiResult<never>) => void = () => undefined;
    api.answersAfter = Promise.resolve();
    const { room } = (await import('@knowii/common')).knowiiApiClient.communities.events;
    vi.mocked(room.answer).mockImplementationOnce(() => new Promise((done) => (first = done as typeof first)));
    session.recording.no();
    await settle();
    const go = holdsAnswers();
    // "Try again"
    session.recording.no();
    first({ ok: true, data: { in_recording: false } } as unknown as ApiResult<never>);
    await settle();
    expect(recording().isHeld).toBe(true);
    go();
    await settle();
    expect(recording().isHeld).toBe(false);
  });

  it('stays closed when the client of the media server turns on what it sends', async () => {
    const go = holdsAnswers();
    const { connection } = api;
    session.devices.turnOff('camera', { keepsOpen: true });
    await settle(500);
    let isSent: () => void = () => undefined;
    const send = connection.send;
    vi.spyOn(connection, 'send').mockImplementation(async (source, track) => {
      if (track !== null) {
        await new Promise<void>((done) => (isSent = done));
        track.enabled = true;
      }
      return send(source, track);
    });
    await session.devices.turnOn('camera');
    await settle(500);
    session.recording.no();
    isSent();
    await settle();
    expect(camera()?.enabled).toBe(false);
    go();
    await settle();
    expect(camera()?.enabled).toBe(true);
  });

  it('holds nothing after "Leave", when the person comes in again', async () => {
    holdsAnswers();
    session.recording.no();
    void session.leave();
    await settle(5000);
    api.answersAfter = Promise.resolve();
    await goIn(false);
    await settle(500);
    expect(session.getState().step).toBe('in');
    expect([microphone()?.enabled, camera()?.enabled]).toEqual([true, true]);
    expect(
      api.media
        .inRoom(api.name)
        .find((one) => one.cuid === 'u1')
        ?.asPerson(true),
    ).toMatchObject({ microphone: true, camera: true });
  });

  it('does not hold "Leave"', async () => {
    holdsAnswers();
    const { connection } = api;
    session.recording.no();
    await session.leave();
    expect(session.getState()).toMatchObject({ step: 'page', back: 'left' });
    expect(connection.getState().status).toBe('closed');
    expect(recording()).toMatchObject({ said: null, isHeld: false, mark: null });
  });

  it('holds over a lost connection: the new place begins with a no, and waits for its own confirmation', async () => {
    holdsAnswers();
    session.recording.no();
    await settle();
    api.connection.end('lost');
    await settle(3000);
    expect(session.getState().isAway).toBe(false);
    expect(api.joins.at(-1)).toMatchObject({ again: true, recorded: false });
    expect([microphone()?.enabled, camera()?.enabled]).toEqual([false, false]);
    expect(api.answers.at(-1)).toEqual({ place: 'p2', number: 1, recorded: false });
    expect(recording().isHeld).toBe(true);
    api.answersAfter = Promise.resolve();
    session.recording.no();
    await settle(2000);
    expect(recording()).toMatchObject({ isHeld: false, said: false });
    expect(microphone()?.enabled).toBe(true);
  });
});

describe('what a person reads when the recording stopped', () => {
  /**
   * A no that our server has not taken after 4 seconds
   */
  const noIsLate = async () => {
    api.isOffline = true;
    session.recording.no();
    await settle(4000);
    expect(recording()).toMatchObject({ isHeld: true, isLate: true });
  };
  const online = async () => {
    api.isOffline = false;
    await settle(10_000);
    expect(recording()).toMatchObject({ isHeld: false, step: 'still' });
  };
  beforeEach(async () => {
    api.records({ is_planned: true });
    await goIn(true);
  });

  it('is only that it stopped, for a person who said yes again after the late no', async () => {
    await isRecorded();
    await noIsLate();
    await online();
    session.recording.yes();
    await settle();
    expect(recording().said).toBe(true);
    api.recordingIs(null);
    await settle();
    expect(recording().ended).toBe('stopped');
  });

  it('is the same while this yes is on its way', async () => {
    await isRecorded();
    await noIsLate();
    await online();
    holdsAnswers();
    session.recording.yes();
    await settle();
    api.recordingIs(null);
    await settle();
    expect(recording()).toMatchObject({ step: 'yes', ended: 'stopped' });
  });

  it('counts a no that our server refused once as late, also when it took the next one at once', async () => {
    await isRecorded();
    api.next.answer = [refused(503)];
    session.recording.no();
    await settle(1500);
    expect(recording()).toMatchObject({ said: false, isHeld: false });
    api.recordingIs(null);
    await settle();
    expect(recording().ended).toBe('out');
  });

  it('counts a no that is on its way for 4 seconds as late', async () => {
    await isRecorded();
    const go = holdsAnswers();
    session.recording.no();
    await settle(4000);
    go();
    await settle();
    api.recordingIs(null);
    await settle();
    expect(recording().ended).toBe('out');
  });

  it('is nothing of the kind after a no in time, and after a late yes', async () => {
    session.recording.no();
    await settle();
    await isRecorded();
    api.next.answer = [refused(503)];
    session.recording.yes();
    await settle(1500);
    session.recording.no();
    await settle();
    expect(recording()).toMatchObject({ said: false, isHeld: false });
    api.recordingIs(null);
    await settle();
    expect(recording().ended).toBe('stopped');
  });

  it('does not count for a recording that this person was never in', async () => {
    api.recordingIs('starting');
    await settle();
    await noIsLate();
    await online();
    api.recordingIs('running');
    await settle();
    api.recordingIs(null);
    await settle();
    expect(recording().ended).toBe('stopped');
  });

  it('does not count for the next recording', async () => {
    await isRecorded();
    await noIsLate();
    await online();
    api.recordingIs(null);
    await settle();
    expect(recording().ended).toBe('out');
    api.recordingIs('starting', 'r2');
    await settle();
    expect(recording().ended).toBeNull();
    api.recordingIs('running', 'r2');
    await settle();
    api.recordingIs(null);
    await settle();
    expect(recording().ended).toBe('stopped');
  });

  it('does not count after "Leave" and a new "Join"', async () => {
    await isRecorded();
    await noIsLate();
    await online();
    void session.leave();
    await settle(5000);
    void goIn(true, []);
    await settle(500);
    expect(recording()).toMatchObject({ said: true, mark: { state: 'running' } });
    api.recordingIs(null);
    await settle();
    expect(recording().ended).toBe('stopped');
  });

  it('is nothing after a countdown that ended before a recording', async () => {
    api.recordingIs('starting');
    await settle(1000);
    api.recordingIs(null);
    await settle();
    expect(recording()).toMatchObject({ mark: null, ended: null });
  });

  it('is one line, and not a second one from the answer', async () => {
    await isRecorded();
    await noIsLate();
    api.recordingIs(null);
    await settle();
    expect(recording()).toMatchObject({ isHeld: true, ended: 'stopped' });
    const said: (string | null)[] = [];
    const stops = session.subscribe(() => said.push(session.getState().notice));
    await online();
    stops();
    expect(recording().ended).toBe('out');
    expect(said.filter((words) => words !== null)).toEqual([]);
  });

  it('never goes back to "We could not take you out", when the no came after the stop', async () => {
    await isRecorded();
    api.recordingIs(null);
    await settle(1000);
    await noIsLate();
    expect(recording().ended).toBe('stopped');
    await settle(10_000);
    expect(recording()).toMatchObject({ isHeld: true, ended: 'stopped' });
    await online();
    await settle(10_000);
    expect(recording()).toMatchObject({ isHeld: false, said: false });
  });
});

describe('a yes that is taken back before a recording (#1939)', () => {
  it('says that the person will not be in it, and nothing about what was recorded', async () => {
    api.records({ is_planned: true });
    await goIn(true);
    session.recording.no();
    await settle();
    expect(session.getState().notice).toBe(ROOM_WORDS.willNotBeIn);
  });

  it('says that the part of an earlier recording stays', async () => {
    api.records({ is_planned: true });
    await goIn(true);
    await isRecorded();
    api.recordingIs(null);
    await settle();
    session.recording.no();
    await settle();
    expect(session.getState().notice).toBe(ROOM_WORDS.notRecordedAnyMore);
  });
});

describe('a lost connection (#1939)', () => {
  it('gives the shared screen that comes back its new name', async () => {
    api.records({ is_planned: true });
    await goIn(true, []);
    await isRecorded();
    session.screen.press();
    await settle(1000);
    const before = api.answers.at(-1)?.screen?.track;
    expect(before).toBeDefined();
    api.connection.end('lost');
    await settle(4000);
    expect(session.screen.getState().step).toBe('on');
    const now = api.connection.trackId('screen');
    expect(now).not.toBe(before);
    expect(api.answers.at(-1)).toMatchObject({ place: 'p2', recorded: true, screen: { track: now } });
    expect(recording().isCovered).toBe(true);
  });

  it('keeps the yes, and says it to our server for the new place', async () => {
    api.records({ is_planned: true });
    await goIn(true);
    await isRecorded();
    api.connection.end('lost');
    await settle(3000);
    expect(api.joins.at(-1)).toMatchObject({ again: true, recorded: true });
    expect(api.answers).toEqual([{ place: 'p2', number: 1, recorded: true, notice_version: RECORDING_NOTICE.version, again: true }]);
    expect(recording()).toMatchObject({ said: true, isAsked: false });
  });

  it('says a no of the time of "Connecting again" with the next place, and nothing goes out before it is confirmed', async () => {
    api.records({ is_planned: true });
    await goIn(true);
    await isRecorded();
    api.isOffline = true;
    api.connection.end('lost');
    await settle(2000);
    expect(session.getState().isAway).toBe(true);
    session.recording.no();
    const go = holdsAnswers();
    api.isOffline = false;
    await settle(8000);
    expect(session.getState().isAway).toBe(false);
    expect(api.joins.at(-1)).toMatchObject({ again: true, recorded: false });
    expect([microphone()?.enabled, camera()?.enabled]).toEqual([false, false]);
    go();
    await settle(2000);
    expect(api.answers.map(({ recorded }) => recorded)).not.toContain(true);
    expect(recording()).toMatchObject({ said: false, isAsked: false, isHeld: false });
  });

  it('keeps the answer of the door for each try after a cut at the door', async () => {
    api.records({ is_planned: true });
    let isOnline = true;
    vi.spyOn(navigator, 'onLine', 'get').mockImplementation(() => isOnline);
    const network = (isThere: boolean) => {
      isOnline = isThere;
      window.dispatchEvent(new Event(isThere ? 'online' : 'offline'));
    };
    let breaks: () => void = () => undefined;
    api.connectsAfter = new Promise<void>((_done, fail) => (breaks = () => fail(new CannotConnect('network'))));
    api.connectsAfter.catch(() => undefined);
    session.toDoor();
    await settle();
    void session.join(true);
    await settle(700);
    api.connectsAfter = Promise.resolve();
    api.connection.waits = Promise.resolve();
    network(false);
    breaks();
    await settle(5000);
    network(true);
    await settle(300);
    expect(session.getState().step).toBe('in');
    expect(api.joins.length).toBeGreaterThan(1);
    expect(api.joins.map(({ recorded }) => recorded)).toEqual(api.joins.map(() => true));
    expect(recording()).toMatchObject({ said: true, isAsked: false });
  });

  it('gives the answer with "Move it here"', async () => {
    api.records({ is_planned: true });
    await goIn(true);
    // In the first seconds the place of this page can still win
    await settle(10_100);
    api.connection.end('elsewhere');
    await settle();
    await goIn(false, []);
    expect(session.getState().step).toBe('in');
    expect(api.joins.at(-1)).toMatchObject({ recorded: false });
    expect(recording()).toMatchObject({ said: false, isAsked: false });
  });

  it('comes back without an answer as a person who said nothing, and the question stays', async () => {
    await goIn(null);
    api.connection.end('lost');
    api.recordingIs('starting');
    await settle(3000);
    expect(api.joins.at(-1)).toEqual({ device: expect.any(String), again: true });
    expect(recording()).toMatchObject({ said: null, isAsked: true });
    expect(api.answers).toEqual([]);
  });

  it('asks again after a lost connection when the words changed meanwhile', async () => {
    api.records({ is_planned: true });
    await goIn(true);
    await isRecorded();
    api.records({ notice: { ...RECORDING_NOTICE, version: '2-30' } });
    api.connection.end('lost');
    await settle(8000);
    expect(session.getState()).toMatchObject({ step: 'in', isAway: false });
    // Our server lets the page in without the older yes
    expect(api.joins).toHaveLength(2);
    expect(api.answers).toMatchObject([
      { place: 'p2', recorded: true, notice_version: RECORDING_NOTICE.version },
      // The yes to the words of before is over for the recorder too, before the page asks
      { place: 'p2', recorded: false },
    ]);
    expect(recording()).toMatchObject({ said: null, step: 'still', isAsked: true });
  });
});

describe('a shared screen (#1939)', () => {
  const shares = async (surface = 'monitor') => {
    browser.hasScreenSound = true;
    session.screen.press();
    await settle();
    const [picture, sound] = browser.shared?.at(-1) ?? [];
    if (!picture || !sound) {
      throw new Error('Nothing was chosen');
    }
    // Before the page asks for it
    vi.spyOn(picture, 'getSettings').mockReturnValue({ displaySurface: surface } as MediaTrackSettings);
    picture.emit('configurationchange');
    await settle(1000);
    return { picture, sound };
  };

  it('of a person who said yes: the pictures of the others close first, and then our server hears its name', async () => {
    api.records({ is_planned: true });
    await goIn(true, []);
    await isRecorded();
    let wasCovered: boolean | null = null;
    const times: number[] = [];
    session.recording.subscribe(() => recording().isCovered && times.push(Date.now()));
    const { connection } = api;
    const send = connection.send;
    vi.spyOn(connection, 'send').mockImplementation((source, track) => {
      if (source === 'screen' && track !== null && wasCovered === null) {
        wasCovered = recording().isCovered;
        times.push(Date.now());
      }
      return send(source, track);
    });
    await shares();
    expect(wasCovered).toBe(true);
    // The page was drawn without them, twice
    expect((times[1] ?? 0) - (times[0] ?? 0)).toBeGreaterThan(16);
    expect(api.answers.at(-1)).toMatchObject({
      recorded: true,
      screen: { recording: 'r1', track: connection.trackId('screen'), sound: null },
    });
    session.screen.stop();
    expect(recording().isCovered).toBe(false);
  });

  it('gives the sound of a tab, and not the one of a window that the person chose after it', async () => {
    api.records({ is_planned: true });
    await goIn(true, []);
    await isRecorded();
    const { picture } = await shares('browser');
    expect(api.answers.at(-1)?.screen?.sound).toBe(api.connection.trackId('screen-sound'));
    vi.mocked(picture.getSettings).mockReturnValue({ displaySurface: 'window' } as MediaTrackSettings);
    picture.emit('configurationchange');
    await settle(1000);
    expect(api.answers.at(-1)?.screen).toMatchObject({ track: api.connection.trackId('screen'), sound: null });
  });

  it('gets a word of its own for the next recording', async () => {
    api.records({ is_planned: true });
    await goIn(true, []);
    await shares();
    expect(api.answers).toEqual([]);
    expect(recording().isCovered).toBe(false);
    api.recordingIs('starting', 'r7');
    await settle(1000);
    expect(recording().isCovered).toBe(true);
    expect(api.answers.at(-1)?.screen?.recording).toBe('r7');
    api.recordingIs(null);
    await settle();
    expect(recording().isCovered).toBe(false);
  });

  it('of a person who said no stays out, and they read it before they choose', async () => {
    await goIn(null, []);
    await isRecorded();
    session.recording.no();
    await settle();
    api.answers.splice(0);
    const picked = shares();
    expect(session.getState().notice).toBe(ROOM_WORDS.screenNotRecorded);
    await picked;
    expect(api.connection.trackId('screen')).not.toBeNull();
    expect(recording().isCovered).toBe(false);
    expect(api.answers).toEqual([]);
  });

  it('closes the pictures of the others with the press on a yes, before our server has it', async () => {
    await goIn(null, []);
    await isRecorded();
    session.screen.press();
    await settle(1000);
    expect(recording().isCovered).toBe(false);
    holdsAnswers();
    session.recording.yes();
    await settle();
    expect(recording()).toMatchObject({ step: 'yes', isCovered: true });
  });

  it('waits while a yes is taken back', async () => {
    api.records({ is_planned: true });
    await goIn(true, []);
    await isRecorded();
    const go = holdsAnswers();
    session.recording.no();
    const { picture } = await shares();
    expect(api.connection.trackId('screen')).toBeNull();
    expect(picture.enabled).toBe(false);
    // The client of the media server turns on what it sends
    const { connection } = api;
    const send = connection.send;
    vi.spyOn(connection, 'send').mockImplementation(async (source, track) => {
      await send(source, track);
      if (source === 'screen' && track !== null) {
        track.enabled = true;
        // "Stop recording me" once more, while the screen is on its way
        session.screen.gate(true);
        track.enabled = true;
      }
    });
    go();
    await settle(1000);
    expect(api.connection.trackId('screen')).not.toBeNull();
    expect(picture.enabled).toBe(false);
  });
});

describe('the people who run the room (#1939)', () => {
  it('start and stop, and read a refusal', async () => {
    api.room = { ...api.room, can_run: true };
    await goIn(null, []);
    api.next.startRecording = [refused(503, 'The recording did not start. The session goes on.')];
    await expect(session.recording.start()).resolves.toBe('The recording did not start. The session goes on.');
    await expect(session.recording.start()).resolves.toBeNull();
    await settle();
    expect(recording()).toMatchObject({ mark: { id: 'r1', state: 'starting' }, isAsked: true, pressed: null });
    const { startRecording } = (await import('@knowii/common')).knowiiApiClient.communities.events.room;
    const calls = vi.mocked(startRecording).mock.calls.length;
    await Promise.all([session.recording.start(), session.recording.start()]);
    expect(vi.mocked(startRecording).mock.calls.length).toBe(calls + 1);
    await session.recording.stop();
    await settle();
    expect(recording()).toMatchObject({ mark: null, isAsked: false });
  });
});

describe('an instance without a recorder (#1939)', () => {
  it('asks nothing, and its calls are the ones of before', async () => {
    api.recordsNothing();
    await goIn(null);
    expect(session.recording.notice()).toBeNull();
    expect(api.joins).toEqual([{ device: expect.any(String) }]);
    api.connection.end('lost');
    await settle(3000);
    expect(api.joins.at(-1)).toEqual({ device: expect.any(String), again: true });
    expect(api.answers).toEqual([]);
  });
});
