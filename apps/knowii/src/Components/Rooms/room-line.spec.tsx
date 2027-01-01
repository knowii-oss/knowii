import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, within } from '@testing-library/react';
import { EVENT_END } from '@/test-utils/events';
import { falseTrack } from '@/test-utils/false-devices';
import type { RoomWorld } from '@/test-utils/room-page';
import { CHAT_IDS, ROOM_TIMES, endRoomWorld, passes, show, startRoomWorld } from '@/test-utils/room-page';
import type { ConnectedPerson, Stops } from './connection';
import { GOOD_LINE } from './connection';
import { Motion, WeakLine } from './room-line';
import { RoomFrame } from './RoomFrame';

vi.mock('@inertiajs/react', () => ({ router: { on: vi.fn() } }));

const WEAK = 'Your connection is weak. We stopped the pictures to keep the sound.';
const SOME = 'Your connection is weak. We stopped some pictures to keep the sound.';
const GOOD = 'Your connection is good again. The pictures are back.';
const WHOLE = 0;
const BROKEN = 0.4;
// The line is full, and no voice says so
const FULL = null;

const person = (cuid: string, more: Partial<ConnectedPerson> = {}): ConnectedPerson => ({
  cuid,
  isMe: cuid === 'me',
  microphone: true,
  camera: true,
  screen: false,
  speaking: false,
  weak: false,
  stopped: false,
  hand: null,
  ...more,
});
const EVERYBODY = [person('me'), person('a'), person('b', { screen: true })];

/**
 * A line, and what it says second by second: each stop with the second in which it came
 */
function hears(sound: (second: number, stops: Stops) => number | null, seconds: number, people = EVERYBODY): [number, Stops][] {
  const line = new WeakLine();
  // It is connected for some seconds
  line.connects(-5000);
  const seen: [number, Stops][] = [];
  for (let second = 1; second <= seconds; second += 1) {
    const before = line.stops;
    const now = line.hears(sound(second, before), people, second * 1000);
    if (now !== before) {
      seen.push([second, now]);
    }
  }
  return seen;
}
const order = (seen: [number, Stops][]) => seen.map(([, stops]) => stops);

describe('what stops for the sound, and what comes back (#1934, rooms design 6.10)', () => {
  it('stops the small pictures, then the speaker, then the shared screen, and the own picture last', () => {
    const seen = hears(() => BROKEN, 60);
    expect(order(seen)).toEqual(['small', 'people', 'screen', 'own']);
    // Nobody waits long for a whole sentence
    expect(seen.at(-1)?.[0]).toBeLessThanOrEqual(15);
  });

  it('brings them back in the other order, one at a time', () => {
    const seen = hears((second) => (second < 15 ? BROKEN : WHOLE), 120);
    expect(order(seen).slice(4)).toEqual(['screen', 'people', 'small', 'nothing']);
    const times = seen.slice(4).map(([second]) => second);
    times.slice(1).forEach((second, at) => expect(second - (times[at] ?? 0)).toBeGreaterThanOrEqual(10));
  });

  it('stops where the sound is whole', () => {
    expect(order(hears((_second, stops) => (stops === 'nothing' ? BROKEN : WHOLE), 9))).toEqual(['small']);
  });

  it('waits twice as long after each return that broke the sound again', () => {
    // The line has no room for the small pictures, for ten minutes
    const seen = hears((_second, stops) => (stops === 'nothing' ? BROKEN : WHOLE), 600);
    const returns = seen.filter(([, stops]) => stops === 'nothing').map(([second]) => second);
    const waits = returns.slice(1).map((second, at) => second - (returns[at] ?? 0));
    expect(returns.length).toBeLessThanOrEqual(8);
    expect(waits.every((wait, at) => at === 0 || wait >= (waits[at - 1] ?? 0))).toBe(true);
    expect(waits.at(-1)).toBeGreaterThan(110);
  });

  it('gives up bringing them back while the line goes up and down each minute', () => {
    const seen = hears((second) => (second % 60 < 15 ? BROKEN : WHOLE), 900, [person('me', { camera: false }), person('a')]);
    // The first minutes try, and the rest stays as it is
    expect(seen.filter(([, stops]) => stops === 'nothing').length).toBeLessThanOrEqual(4);
    expect(seen.filter(([second]) => second > 300)).toEqual([]);
  });

  it('brings nothing back while the line is full, and stops nothing for it', () => {
    expect(hears(() => FULL, 60)).toEqual([]);
    expect(order(hears((_second, stops) => (stops === 'nothing' ? BROKEN : FULL), 120))).toEqual(['small']);
  });

  it('takes back a return that fills the line, also when nobody speaks', () => {
    const seen = hears((second, stops) => (second < 5 ? BROKEN : stops === 'nothing' ? FULL : WHOLE), 42);
    expect(order(seen)).toEqual(['small', 'nothing', 'small', 'nothing']);
    const [, back = 0, again = 0, later = 0] = seen.map(([second]) => second);
    expect(again - back).toBeLessThanOrEqual(8);
    expect(later - again).toBeGreaterThanOrEqual(20);
  });

  it('does not say that a line is good while it is full', () => {
    const line = new WeakLine();
    line.connects(-5000);
    let second = 0;
    const passes = (sound: number | null, seconds: number) => {
      for (let each = 0; each < seconds; each += 1) {
        second += 1;
        line.hears(sound, EVERYBODY, second * 1000);
      }
      return [line.stops, line.isGood(second * 1000)];
    };
    expect(passes(BROKEN, 2)).toEqual(['small', false]);
    expect(passes(WHOLE, 15)).toEqual(['nothing', false]);
    expect(passes(WHOLE, 10)).toEqual(['nothing', false]);
    // A tunnel: nothing comes for some seconds
    expect(passes(FULL, 4)).toEqual(['nothing', false]);
    expect(passes(WHOLE, 15)).toEqual(['nothing', false]);
    expect(passes(WHOLE, 6)).toEqual(['nothing', true]);
  });

  it('leaves out what has nothing to stop', () => {
    const two = [person('me', { camera: false }), person('a')];
    expect(order(hears(() => BROKEN, 60, two))).toEqual(['people']);
    expect(hears(() => BROKEN, 60, [person('me', { camera: false }), person('a', { camera: false })])).toEqual([]);
  });

  it('does nothing for one bad second now and then, for a click, or for the first sound of a connection', () => {
    expect(hears((second) => (second % 10 === 0 ? 0.6 : 0), 60)).toEqual([]);
    const line = new WeakLine();
    line.connects(0);
    expect([1, 2, 3, 4, 5].map((second) => line.hears(second < 5 ? 0.6 : 0, EVERYBODY, second * 1000))).toEqual(Array(5).fill('nothing'));
    expect(hears(() => 0.03, 60)).toEqual([]);
  });
});

describe('a picture that stands still (#1934)', () => {
  const motion = (each: number[]) => {
    const one = new Motion();
    let count = 0;
    return each.map((came) => {
      one.shows((count += came));
      return one.isStill;
    });
  };

  it('is still after three seconds, and moves again after two good ones', () => {
    expect(motion([20, 20, 0, 1, 0, 0])).toEqual([false, false, false, false, true, true]);
    expect(motion([0, 0, 0, 20, 20, 20])).toEqual([false, false, true, true, false, false]);
  });

  it('stays still while a picture comes now and then', () => {
    expect(motion([0, 0, 0, 3, 0, 3, 20, 0]).slice(2)).toEqual([true, true, true, true, true, true]);
  });
});

describe('a weak line in the room (#1934)', () => {
  let world: RoomWorld;
  let stop: () => void;
  const me = { cuid: 'u1', name: 'Ada Lovelace', username: 'ada', avatar_url: null };
  const press = async (name: string | RegExp) => {
    fireEvent.click(screen.getByRole('button', { name }));
    await passes(50);
  };
  const closes = async () => {
    fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Escape' });
    await passes(1500);
  };
  const other = (cuid: string) => {
    const connection = world.api.others.get(cuid);
    if (!connection) throw new Error(`${cuid} is not there`);
    return connection;
  };
  const tile = (name: string) => {
    const one = within(screen.getByRole('list', { name: 'Who is here' }))
      .getAllByRole('listitem')
      .find((each) => each.textContent.includes(name));
    if (!one) throw new Error(`${name} has no picture`);
    return one;
  };
  const isSeen = (name: string) => tile(name).querySelector('video:not(.opacity-0)') !== null;
  const sendsCamera = async (cuid: string) => {
    world.api.media.allow(world.api.name, cuid, ['camera', 'screen']);
    await other(cuid).send('camera', falseTrack('camera'));
  };

  beforeEach(async () => {
    world = startRoomWorld();
    world.api.openRoom();
    for (const cuid of ['u2', 'u3']) {
      await world.api.comesIn(cuid);
      await sendsCamera(cuid);
    }
    stop = world.session.start(ROOM_TIMES);
    await passes();
    world.session.toDoor();
    await show(
      <RoomFrame
        chatIds={CHAT_IDS}
        session={world.session}
        title="Review of the week"
        when=""
        endsAt={EVENT_END}
        me={me}
        hostName="Ben Host"
      />,
    );
    await press('Join');
    await press('Camera off');
    await passes(5000);
  });
  afterEach(async () => {
    stop();
    await passes();
    endRoomWorld();
  });

  it('shows who the others are in place of their pictures, and says why', async () => {
    expect([isSeen('Ben Host'), isSeen('Cem Aksoy'), isSeen('You')]).toEqual([true, true, true]);
    world.api.connection.misses = BROKEN;
    await passes(20_000);
    expect(screen.getByText(WEAK)).toBeVisible();
    expect([isSeen('Ben Host'), isSeen('Cem Aksoy'), isSeen('You')]).toEqual([false, false, false]);
    expect(tile('Ben Host')).toHaveTextContent('picture stopped');
    // The others see that the camera of this person is off, and not a picture that stands still
    expect(
      other('u2')
        .getState()
        .people.find((one) => one.cuid === 'u1')?.camera,
    ).toBe(false);
  });

  it('says it once while the line goes up and down, and once that the pictures are back', async () => {
    const said: string[] = [];
    const watch = new MutationObserver((changes) =>
      changes.forEach(({ addedNodes }) => addedNodes.forEach((node) => said.push(node.textContent ?? ''))),
    );
    watch.observe(document.body, { childList: true, subtree: true });
    const seen: boolean[] = [];
    // The line has no room for the small picture, two times. Then it has
    for (const [part, ms] of [
      [BROKEN, 4000],
      [WHOLE, 13_000],
      [BROKEN, 4000],
      [WHOLE, 23_000],
    ] as const) {
      world.api.connection.misses = part;
      await passes(ms);
      seen.push(isSeen('Cem Aksoy'));
    }
    expect(seen).toEqual([false, true, false, true]);
    expect(screen.getByText(SOME)).toBeVisible();
    await passes(20_000);
    watch.disconnect();
    expect(screen.queryByText(SOME)).not.toBeInTheDocument();
    expect(said.filter((words) => words.includes(SOME))).toHaveLength(1);
    expect(said.filter((words) => words.includes(WEAK))).toEqual([]);
    expect(said.filter((words) => words.includes(GOOD))).toHaveLength(1);
  });

  it('keeps what is stopped after "Connecting again"', async () => {
    world.api.connection.misses = BROKEN;
    await passes(20_000);
    world.api.connection.misses = WHOLE;
    const words = screen.getByText(WEAK);
    world.api.connection.end('lost');
    await passes(4000);
    expect(screen.queryByText('Connecting again')).not.toBeInTheDocument();
    // The same element: a screen reader does not say it again
    expect(screen.getByText(WEAK)).toBe(words);
    expect(isSeen('Ben Host')).toBe(false);
  });

  it('says that some pictures stopped while the large one still comes, and then that all did', async () => {
    world.api.connection.misses = BROKEN;
    await passes(3000);
    expect([isSeen('Ben Host'), isSeen('Cem Aksoy')].filter(Boolean)).toHaveLength(1);
    const words = screen.getByText(SOME);
    await passes(5000);
    expect([isSeen('Ben Host'), isSeen('Cem Aksoy')]).toEqual([false, false]);
    // The same message, which says more now
    expect(words).toHaveTextContent(WEAK);
    world.api.connection.misses = WHOLE;
    await passes(14_000);
    expect([isSeen('Ben Host'), isSeen('Cem Aksoy')].filter(Boolean)).toHaveLength(1);
    expect(screen.getByText(WEAK)).toBeVisible();
  });

  const SILENT = 'Nothing comes through at the moment. We keep trying.';
  const FEWER = 'Your connection is weak. Some pictures do not come.';
  const UNHEARD = 'The others may not hear you well.';
  const UNSENT = 'The others do not hear you. If this stays, leave and join again.';
  const BUSY = 'This device is very busy. To help it, stop the pictures or close other programs.';
  const messages = () => [WEAK, SOME, SILENT, FEWER, UNHEARD, UNSENT, BUSY].filter((words) => screen.queryByText(words) !== null);

  it('says at once that nothing comes, and leaves it to "Connecting again" when the connection is gone', async () => {
    world.api.connection.line = { isSilent: true };
    await passes(1200);
    expect(messages()).toEqual([SILENT]);
    expect(screen.getByText(SILENT).closest('[role="status"]')).not.toBeNull();
    world.api.isOffline = true;
    const ended = world.api.connection;
    ended.end('lost');
    await passes(100);
    expect(screen.getByText('Connecting again')).toBeVisible();
    expect(messages()).toEqual([]);
    // A connection that is over says nothing about the line any more
    ended.misses = BROKEN;
    await passes(5000);
    expect(world.session.line.getState().stops).toBe('nothing');
    world.api.isOffline = false;
    const seen = new Set<string>();
    for (let looks = 0; looks < 200; looks += 1) {
      await passes(50);
      messages().forEach((words) => seen.add(words));
    }
    expect(screen.queryByText('Connecting again')).not.toBeInTheDocument();
    // Not for a moment either
    expect([...seen]).toEqual([]);
  });

  it('says that pictures do not come over a full line, and nothing about one that stands still for another reason', async () => {
    world.api.connection.line = { isFull: true };
    await passes(8000);
    expect(messages()).toEqual([]);
    other('u2').is({ stopped: true, weak: true });
    await passes(8000);
    expect(messages()).toEqual([]);
    other('u2').is({ stopped: true, weak: false });
    await passes(4000);
    expect(messages()).toEqual([]);
    await passes(3000);
    expect(messages()).toEqual([FEWER]);
    // A computer that is too busy answers late, and measures each line as full
    const measures = vi.spyOn(world.api.connection, 'measures').mockImplementation(async () => {
      await new Promise((done) => setTimeout(done, 1500));
      return { ...GOOD_LINE, isFull: true };
    });
    await passes(10_000);
    expect(messages()).toEqual([]);
    measures.mockRestore();
    // Now the page stops them itself, and says so in place of it
    world.api.connection.misses = BROKEN;
    await passes(3000);
    expect(messages()).toEqual([SOME]);
  });

  it('does not say that pictures do not come when it stopped them itself and said so a moment before', async () => {
    world.api.connection.misses = BROKEN;
    await passes(3000);
    expect(messages()).toEqual([SOME]);
    world.api.connection.line = { isFull: true, isSilent: true };
    await passes(2000);
    expect(messages()).toEqual([SILENT]);
    world.api.connection.line = { isFull: true };
    await passes(10_000);
    expect(messages()).toEqual([]);
  });

  it('says "good again" only to somebody who read that it was weak', async () => {
    const turn = async () => {
      world.api.connection.misses = BROKEN;
      await passes(3000);
      const words = messages();
      world.api.connection.misses = WHOLE;
      let isGood = false;
      for (let second = 0; second < 50; second += 1) {
        await passes(1000);
        isGood ||= screen.queryByText(GOOD) !== null;
      }
      return [words, isGood];
    };
    expect(await turn()).toEqual([[SOME], true]);
    // The same again within two minutes: neither of them
    expect(await turn()).toEqual([[], false]);
  });

  it('says after ten seconds that the others may not hear this person, and after ten good ones no more', async () => {
    world.api.connection.line = { isUnheard: true };
    await passes(9000);
    expect(messages()).toEqual([]);
    await passes(3000);
    expect(messages()).toEqual([UNHEARD]);
    world.api.connection.line = {};
    await passes(8000);
    expect(messages()).toEqual([UNHEARD]);
    await passes(3000);
    expect(messages()).toEqual([]);
  });

  it('says after five seconds that nobody hears this person, also in place of the message about the pictures', async () => {
    world.api.connection.line = { isUnsent: true, isUnheard: true };
    await passes(4000);
    expect(messages()).toEqual([]);
    await passes(3000);
    expect(messages()).toEqual([UNSENT]);
    world.api.connection.line = {};
    await passes(5000);
    expect(messages()).toEqual([]);
  });

  it('says it also to somebody who stopped the pictures', async () => {
    world.session.stopPictures(true);
    world.api.connection.line = { isUnheard: true };
    await passes(12_000);
    expect(messages()).toEqual([UNHEARD]);
  });

  it('says that the device is busy, with the button that stops the pictures', async () => {
    world.api.connection.line = { isBusy: true };
    await passes(12_000);
    expect(messages()).toEqual([BUSY]);
    const button = screen.getByRole('button', { name: 'Stop the pictures' });
    button.focus();
    fireEvent.click(button);
    await passes(100);
    expect(world.session.line.getState()).toMatchObject({ isOff: true, stops: 'own' });
    expect(screen.getByRole('heading', { name: 'Review of the week' })).toHaveFocus();
    expect(screen.queryByRole('button', { name: 'Stop the pictures' })).not.toBeInTheDocument();
    expect(screen.getByText('This device is very busy. To help it, close other programs.')).toBeVisible();
    expect(messages()).toEqual([]);
  });

  it('offers no such button where nobody has a picture', async () => {
    await press('Camera on');
    await Promise.all(['u2', 'u3'].map((cuid) => other(cuid).send('camera', null)));
    world.api.connection.line = { isBusy: true };
    await passes(12_000);
    expect(screen.getByText('This device is very busy. To help it, close other programs.')).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Stop the pictures' })).not.toBeInTheDocument();
  });

  it('shows no picture that stands still, and says nothing about the line of this person', async () => {
    other('u2').is({ stopped: true, weak: true });
    await passes(3000);
    expect(isSeen('Ben Host')).toBe(false);
    expect(tile('Ben Host')).toHaveTextContent('weak connection');
    expect(screen.queryByText(WEAK)).not.toBeInTheDocument();
  });

  it('shows words in place of a shared screen that stopped', async () => {
    await other('u2').send('screen', falseTrack('camera'));
    await passes(100);
    const shared = () => screen.getByRole('region', { name: /Ben Host.* shares the screen/ });
    expect(shared().querySelector('video')).not.toBeNull();
    world.api.connection.misses = BROKEN;
    // The people first
    await passes(7000);
    expect(world.session.line.getState().stops).toBe('people');
    expect(shared().querySelector('video')).not.toBeNull();
    await passes(13_000);
    expect(shared().querySelector('video')).toBeNull();
    expect(shared()).toHaveTextContent('We stopped this picture to keep the sound. It comes back by itself.');
    world.session.stopPictures(true);
    await passes(100);
    expect(shared()).toHaveTextContent('You stopped the pictures. You can turn them on again in "More".');
    expect(screen.queryByText(WEAK)).not.toBeInTheDocument();
  });

  it('ends the large view of a shared screen that stops, and does not open it again by itself', async () => {
    await other('u2').send('screen', falseTrack('camera'));
    await passes(100);
    const enlarge = () => screen.getByRole('button', { name: /^Enlarge/ });
    const isLarge = () => screen.queryByRole('button', { name: 'Back to the room' }) !== null;
    for (const opens of [false, true]) {
      if (opens) {
        fireEvent.click(enlarge());
        await passes(1500);
      } else {
        enlarge().focus();
      }
      expect(isLarge()).toBe(opens);
      world.api.connection.misses = BROKEN;
      await passes(20_000);
      expect(isLarge()).toBe(false);
      expect(screen.getByRole('heading', { name: 'Review of the week' })).toHaveFocus();
      world.api.connection.misses = WHOLE;
      await passes(60_000);
      expect(isLarge()).toBe(false);
      expect(enlarge()).toBeVisible();
    }
  });

  it('stops every picture when the person wants it, until they turn it off', async () => {
    const sends = () => (['camera', 'screen'] as const).filter((source) => world.api.connection.sent(source) !== undefined);
    // One screen at a time: nobody else has the right to it
    ['u2', 'u3'].forEach((cuid) => world.api.media.allow(world.api.name, cuid, ['camera']));
    await press('Share screen');
    expect(sends()).toEqual(['camera', 'screen']);
    await press('More');
    fireEvent.click(screen.getByRole('switch', { name: 'Stop the pictures' }));
    await passes(2000);
    expect(sends()).toEqual([]);
    expect(screen.queryByRole('button', { name: 'Use my camera' })).not.toBeInTheDocument();
    await closes();
    expect([isSeen('Ben Host'), isSeen('Cem Aksoy')]).toEqual([false, false]);
    expect(screen.queryByText(WEAK)).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Camera off' })).toHaveAttribute('aria-disabled', 'true');
    // Neither a press nor a good line turns a picture on
    await press('Camera off');
    await press('Share screen');
    expect(screen.getByText('You stopped the pictures. Turn them on again in "More" first.')).toBeVisible();
    await passes(30_000);
    expect(sends()).toEqual([]);
    expect(isSeen('Ben Host')).toBe(false);
    await press('More');
    fireEvent.click(screen.getByRole('switch', { name: 'Stop the pictures' }));
    await closes();
    expect([isSeen('Ben Host'), isSeen('Cem Aksoy')]).toEqual([true, true]);
    expect(sends()).toEqual([]);
  });

  it('begins anew after "Leave": neither the line of before nor the switch holds for the next session', async () => {
    world.api.connection.misses = BROKEN;
    await passes(20_000);
    world.session.stopPictures(true);
    await world.session.leave();
    await passes(1000);
    world.session.toDoor();
    await passes(100);
    await press('Join');
    await passes(1000);
    expect(world.session.line.getState()).toEqual({ stops: 'nothing', says: null, isOff: false });
    expect([isSeen('Ben Host'), isSeen('Cem Aksoy')]).toEqual([true, true]);
  });

  it('brings back one at a time what the line had stopped, when the person wants the pictures again', async () => {
    const turns = () => {
      fireEvent.click(screen.getByRole('switch', { name: 'Stop the pictures' }));
      return passes(1000);
    };
    world.api.connection.misses = BROKEN;
    await passes(20_000);
    world.api.connection.misses = WHOLE;
    await press('More');
    await turns();
    // The sound is whole without the pictures: this says nothing about the room for them
    await passes(60_000);
    await turns();
    await closes();
    expect([isSeen('Ben Host'), isSeen('Cem Aksoy')]).toEqual([false, false]);
    expect(screen.getByText(WEAK)).toBeVisible();
    await passes(20_000);
    expect([isSeen('Ben Host'), isSeen('Cem Aksoy')].filter(Boolean)).toHaveLength(1);
    await passes(15_000);
    expect([isSeen('Ben Host'), isSeen('Cem Aksoy')]).toEqual([true, true]);
    // After a long time, nobody knows the line any more
    world.api.connection.misses = BROKEN;
    await passes(20_000);
    world.api.connection.misses = WHOLE;
    await press('More');
    await turns();
    await passes(5 * 60_000);
    await turns();
    await closes();
    expect([isSeen('Ben Host'), isSeen('Cem Aksoy')]).toEqual([true, true]);
    expect(screen.queryByText(WEAK)).not.toBeInTheDocument();
    // Minutes of a room: a busy computer needs more than the usual five seconds for them
  }, 20_000);
});
