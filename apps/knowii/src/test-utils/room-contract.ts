import type { ConnectedPerson, ConnectionPlace, ConnectionState, RoomConnection, RoomSource } from '@/Components/Rooms/connection';
import { CannotConnect, NotAllowed } from '@/Components/Rooms/connection';

/*
 * What a RoomConnection does, for the two that exist (#1933): Vitest runs it with FalseConnection (room-contract.spec.ts), and
 * tools/test/rooms.sh with LiveKitConnection, a browser and a real media server (tools/test/room-browser.mjs). So the tests of the
 * screens stand on what the media server does. It imports no library of tests, because it runs in a page too.
 */

export interface ContractWorld {
  connection: () => RoomConnection;
  /**
   * Our server: it makes a room, signs places, says what a person may send beside the microphone, turns a microphone off, shows a raised hand, says
   * who is there, writes a mark on the room, takes a person out and ends a room
   */
  openRoom: () => Promise<string>;
  sign: (room: string, cuid: string, options?: { isOld?: boolean; isOurs?: boolean; hand?: number }) => Promise<ConnectionPlace>;
  allow: (room: string, cuid: string, what: readonly ('camera' | 'screen')[]) => Promise<void>;
  mute: (room: string, cuid: string) => Promise<void>;
  hand: (room: string, cuid: string, hand: number | null) => Promise<void>;
  people: (room: string) => Promise<string[]>;
  mark: (room: string, mark: string) => Promise<void>;
  remove: (room: string, cuid: string) => Promise<void>;
  endRoom: (room: string) => Promise<void>;
  /**
   * Nothing gets through between the media server and everybody for this time (#1934)
   */
  cut: (ms: number) => Promise<void>;
  /**
   * The media server starts again, and knows no room
   */
  restart: () => Promise<void>;
  track: (kind: RoomSource) => MediaStreamTrack;
  /**
   * A video element that is in the page
   */
  element: () => HTMLVideoElement;
}

export interface ContractCase {
  name: string;
  run: (world: ContractWorld) => Promise<void>;
}

const WAITS_MS = 10_000;
const wait = (ms: number): Promise<void> => new Promise((done) => setTimeout(done, ms));

function holds(isTrue: boolean, what: string): void {
  if (!isTrue) {
    throw new Error(`It does not hold: ${what}`);
  }
}

async function becomes(what: string, isTrue: () => boolean): Promise<void> {
  const end = Date.now() + WAITS_MS;
  while (!isTrue()) {
    if (Date.now() > end) {
      throw new Error(`It did not happen: ${what}`);
    }
    await wait(20);
  }
}

const reaches = (one: RoomConnection, what: string, isTrue: (state: ConnectionState) => boolean): Promise<void> =>
  becomes(what, () => isTrue(one.getState()));

const person = (one: RoomConnection, cuid: string): ConnectedPerson | undefined => one.getState().people.find((each) => each.cuid === cuid);

async function refusal(promise: Promise<unknown>): Promise<unknown> {
  try {
    await promise;
  } catch (error) {
    return error;
  }
  throw new Error('It was not refused');
}

async function goIn(world: ContractWorld, room: string, cuid: string): Promise<RoomConnection> {
  const connection = world.connection();
  await connection.connect(await world.sign(room, cuid));
  return connection;
}

/**
 * Counts the sockets of this page that the page closes before the media server said a word. The connection of the tests has none
 */
function watchSockets(): { early: () => number; stop: () => void } {
  const { WebSocket: Real } = globalThis;
  const heard = new WeakSet<WebSocket>();
  let count = 0;
  globalThis.WebSocket = class extends Real {
    constructor(...given: ConstructorParameters<typeof WebSocket>) {
      super(...given);
      this.addEventListener('message', () => heard.add(this), { once: true });
    }
    override close(...given: Parameters<WebSocket['close']>): void {
      count += heard.has(this) ? 0 : 1;
      super.close(...given);
    }
  };
  return { early: () => count, stop: () => void (globalThis.WebSocket = Real) };
}

async function opensNothing(world: ContractWorld, place: ConnectionPlace): Promise<void> {
  const connection = world.connection();
  const error = await refusal(connection.connect(place));
  holds(error instanceof CannotConnect && error.why === 'place', `the place opens nothing (${String(error)})`);
  holds(connection.getState().status === 'new' && connection.getState().people.length === 0, 'the connection is new again');
  await connection.close();
}

export const ROOM_CONTRACT: ContractCase[] = [
  {
    name: 'a place that is too old opens nothing',
    run: async (world) => {
      const room = await world.openRoom();
      // The real one accepts a place for a minute more
      await opensNothing(world, await world.sign(room, 'ada', { isOld: true }));
    },
  },
  {
    name: 'a place with another signature opens nothing',
    run: async (world) => opensNothing(world, await world.sign(await world.openRoom(), 'ada', { isOurs: false })),
  },
  {
    name: 'a place for a room that is not there opens nothing',
    run: async (world) => {
      await opensNothing(world, await world.sign('room-of-nobody', 'ada'));
      const room = await world.openRoom();
      const place = await world.sign(room, 'ada');
      await world.endRoom(room);
      await opensNothing(world, place);
    },
  },
  {
    name: 'the same connection takes another place after a refusal',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = world.connection();
      await refusal(ada.connect(await world.sign(room, 'ada', { isOurs: false })));
      await ada.connect(await world.sign(room, 'ada'));
      await reaches(ada, 'Ada is in', (state) => state.status === 'open' && state.people.length === 1);
      holds(ada.getState().closed === null, 'nothing says that it closed');
      await ada.close();
    },
  },
  {
    name: 'two people see each other, and what they send',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = await goIn(world, room, 'ada');
      const ben = await goIn(world, room, 'ben');
      await reaches(ada, 'Ada sees Ben', () => person(ada, 'ben') !== undefined);
      await reaches(ben, 'Ben sees Ada', () => person(ben, 'ada') !== undefined);
      holds(ada.getState().people[0]?.isMe === true && person(ada, 'ben')?.isMe === false, 'the own person comes first');
      holds(
        ada.getState().people.every((one) => !one.microphone && !one.camera),
        'nobody sends anything at first',
      );
      const track = world.track('microphone');
      await ada.send('microphone', track);
      holds(person(ada, 'ada')?.microphone === true, 'the own microphone is on');
      await reaches(ben, 'Ben hears Ada', () => person(ben, 'ada')?.microphone === true);
      await ada.send('microphone', null);
      await reaches(ben, 'the microphone of Ada is off', () => person(ben, 'ada')?.microphone === false);
      holds(track.readyState === 'live', 'the track is not stopped');
      await ada.send('microphone', track);
      await reaches(ben, 'Ben hears Ada again', () => person(ben, 'ada')?.microphone === true);
      // Another microphone, in the place of the first
      await ada.send('microphone', world.track('microphone'));
      holds(track.readyState === 'live' && person(ada, 'ada')?.microphone === true, 'the first track is not stopped');
      await ada.close();
      await reaches(ben, 'Ada is gone', () => person(ben, 'ada') === undefined);
      await becomes('no sound of her is left in the page', () => document.querySelectorAll('audio').length === 0);
      holds(ada.getState().status === 'closed' && ada.getState().closed === 'left', 'Ada left');
      await ben.close();
    },
  },
  {
    name: 'six people go into two small groups, hear nobody of the other one, and are all back after the end (#2048)',
    run: async (world) => {
      const [session, ...groups] = [await world.openRoom(), await world.openRoom(), await world.openRoom()];
      const six = ['ada', 'ben', 'cleo', 'dan', 'eva', 'finn'];
      // Each person goes into the new room, and then out of the one of before
      const go = async (room: (at: number) => string, before: RoomConnection[]): Promise<RoomConnection[]> => {
        const there = await Promise.all(six.map((cuid, at) => goIn(world, room(at), cuid)));
        await Promise.all(before.map((one) => one.close()));
        await Promise.all(there.map((one) => one.send('microphone', world.track('microphone'))));
        return there;
      };
      const holdsFor = async (all: RoomConnection[], who: (at: number) => string[]): Promise<void> => {
        const hears = (one: RoomConnection, at: number): boolean =>
          one.getState().people.every((each) => each.microphone && who(at).includes(each.cuid)) &&
          one.getState().people.length === who(at).length;
        await Promise.all(all.map((one, at) => reaches(one, `${six[at]} hears ${who(at)}`, () => hears(one, at))));
        await wait(1000);
        holds(all.every(hears), 'and nobody else');
      };
      const together = await go(() => session, []);
      await holdsFor(together, () => six);
      const apart = await go((at) => groups[at % 2] ?? '', together);
      await holdsFor(apart, (at) => six.filter((_, other) => other % 2 === at % 2));
      holds((await world.people(session)).length === 0, 'nobody is in the room of the session');
      const back = await go(() => session, apart);
      await Promise.all(groups.map((room) => world.endRoom(room)));
      await holdsFor(back, () => six);
      holds(String((await world.people(session)).sort()) === String(six), 'our server sees all six');
      await Promise.all(back.map((one) => one.close()));
    },
  },
  {
    name: 'a camera needs the right of our server, and ends with it',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = await goIn(world, room, 'ada');
      const ben = await goIn(world, room, 'ben');
      await ada.send('microphone', world.track('microphone'));
      const camera = world.track('camera');
      holds((await refusal(ada.send('camera', camera))) instanceof NotAllowed, 'no camera without the right');
      holds(person(ada, 'ada')?.camera === false, 'the camera is off');
      await world.allow(room, 'ada', ['camera']);
      await ada.send('camera', camera);
      await reaches(ben, 'Ben sees the camera of Ada', () => person(ben, 'ada')?.camera === true);
      const [mine, hers] = [world.element(), world.element()];
      const stops = [ada.show('ada', 'camera', mine), ben.show('ada', 'camera', hers)];
      await becomes('the two pictures show', () => mine.srcObject !== null && hers.srcObject !== null);
      stops.forEach((stop) => stop());
      holds(mine.srcObject === null && hers.srcObject === null, 'the pictures are gone after the stop');

      await world.allow(room, 'ada', []);
      await reaches(ada, 'Ada reads that her camera is off', () => person(ada, 'ada')?.camera === false);
      await reaches(ben, 'Ben does not see her', () => person(ben, 'ada')?.camera === false);
      holds(person(ben, 'ada')?.microphone === true && ada.getState().status === 'open', 'the microphone goes on');
      await ada.close();
      await ben.close();
    },
  },
  {
    name: 'a microphone goes off at once while a camera waits for its right',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = await goIn(world, room, 'ada');
      const ben = await goIn(world, room, 'ben');
      await ada.send('microphone', world.track('microphone'));
      await reaches(ben, 'Ben hears Ada', () => person(ben, 'ada')?.microphone === true);
      const camera = refusal(ada.send('camera', world.track('camera')));
      const start = Date.now();
      await ada.send('microphone', null);
      await reaches(ben, 'the microphone of Ada is off', () => person(ben, 'ada')?.microphone === false);
      holds(Date.now() - start < 1500, `it does not wait for the camera (${Date.now() - start} ms)`);
      holds((await camera) instanceof NotAllowed, 'no camera without the right');
      await ada.close();
      await ben.close();
    },
  },
  {
    name: 'a microphone that is off sends nothing, whatever is still on its way',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = await goIn(world, room, 'ada');
      const ben = await goIn(world, room, 'ben');
      let heard = false;
      const stop = ben.subscribe(() => (heard ||= person(ben, 'ada')?.microphone === true));
      // "On" and "off" in one moment, then with more and more time between them: "off" comes in each step of an "on"
      for (const ms of [null, 0, 5, 20, 60, 150]) {
        const track = world.track('microphone');
        const on = ada.send('microphone', track);
        if (ms !== null) {
          await wait(ms);
        }
        track.enabled = false;
        const off = ada.send('microphone', null);
        let isDone = false;
        const done = Promise.all([on, off]).then(() => (isDone = true));
        while (!isDone) {
          holds(!track.enabled, `the sound stays off (${ms} ms)`);
          await wait(1);
        }
        await done;
        holds(!track.enabled && person(ada, 'ada')?.microphone === false, `it is off at the end (${ms} ms)`);
        if (ms === null) {
          await wait(300);
          holds(!heard, 'the others never read that it was on');
        }
      }
      await reaches(ben, 'the microphone of Ada is off', () => person(ben, 'ada')?.microphone === false);
      stop();
      await ada.close();
      await ben.close();
    },
  },
  {
    name: 'a connection that closes on its way in is in no room',
    run: async (world) => {
      const room = await world.openRoom();
      const all: string[] = [];
      const sockets = watchSockets();
      const isThere = async (who: string[]) => (await world.people(room)).some((cuid) => who.includes(cuid));
      for (const [index, ms] of [null, 0, 10, 40, 100, 200].entries()) {
        const cuid = `ada${index}`;
        const ada = world.connection();
        const going = ada.connect(await world.sign(room, cuid)).catch(() => undefined);
        if (ms !== null) {
          await wait(ms);
        }
        await ada.close();
        await going;
        all.push(cuid);
        holds(ada.getState().status === 'closed' && ada.getState().people.length === 0, `it is closed (${ms} ms)`);
        await wait(300);
        holds(!(await isThere([cuid])), `nobody is there (${ms} ms)`);
      }
      await wait(2000);
      holds(!(await isThere(all)), 'nobody came later');
      sockets.stop();
      holds(sockets.early() === 0, `each connection arrived before it closed (${sockets.early()} did not)`);
      const early = world.connection();
      await early.close();
      await refusal(early.connect(await world.sign(room, 'ada')));
      holds(!(await isThere(['ada'])), 'a closed connection does not open');
    },
  },
  {
    name: 'a connection that gets no answer closes within some seconds',
    run: async (world) => {
      const { token } = await world.sign(await world.openRoom(), 'ada');
      const ada = world.connection();
      // An address where nobody answers
      const going = ada.connect({ url: 'ws://10.255.255.1:7880', token }).catch(() => undefined);
      await wait(100);
      const start = Date.now();
      await ada.close();
      holds(Date.now() - start < 6500, `it does not wait for the end of the try (${Date.now() - start} ms)`);
      holds(ada.getState().status === 'closed', 'it is closed');
      await going;
    },
  },
  {
    name: 'a camera that goes off and on again shows again',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = await goIn(world, room, 'ada');
      const ben = await goIn(world, room, 'ben');
      for (let turn = 0; turn < 2; turn += 1) {
        await world.allow(room, 'ada', ['camera']);
        await ada.send('camera', world.track('camera'));
        await reaches(ben, 'Ben sees Ada', () => person(ben, 'ada')?.camera === true);
        await ada.send('camera', null);
        await reaches(ben, 'Ben does not see Ada', () => person(ben, 'ada')?.camera === false);
      }
      await ada.close();
      await ben.close();
    },
  },
  {
    name: 'pictures stop in their order and come back, and the others see that the own one is off (#1934)',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = await goIn(world, room, 'ada');
      const ben = await goIn(world, room, 'ben');
      for (const [cuid, one] of [
        ['ada', ada],
        ['ben', ben],
      ] as const) {
        await world.allow(room, cuid, ['camera']);
        await one.send('camera', world.track('camera'));
      }
      await reaches(ada, 'Ada gets the picture of Ben', () => person(ada, 'ben')?.camera === true);
      await reaches(ben, 'Ben gets the picture of Ada', () => person(ben, 'ada')?.camera === true);
      const element = world.element();
      const stop = ada.show('ben', 'camera', element);
      await becomes('the picture shows', () => element.srcObject !== null);
      const isStopped = (cuid: string) => person(ada, cuid)?.stopped;
      ada.stops('small');
      await wait(1500);
      holds(isStopped('ben') === false && element.srcObject !== null, 'the only one is no small picture');
      ada.stops('people');
      await reaches(ada, 'the picture of Ben stops', () => isStopped('ben') === true && element.srcObject === null);
      holds(isStopped('ada') === false && person(ben, 'ada')?.camera === true, 'the own one goes on');
      ada.stops('own');
      await reaches(ben, 'Ben sees that the camera of Ada is off', () => person(ben, 'ada')?.camera === false);
      holds(isStopped('ada') === true && person(ada, 'ada')?.camera === true, 'Ada reads that her camera is on, and that it stopped');
      ada.stops('nothing');
      await reaches(ben, 'Ben sees Ada again', () => person(ben, 'ada')?.camera === true);
      await reaches(ada, 'Ada sees Ben again', () => isStopped('ben') === false && element.srcObject !== null);
      stop();
      let line = await ada.measures();
      for (let more = 0; more < 5 && line.invented === null; more += 1) {
        await wait(1000);
        line = await ada.measures();
      }
      const { invented, isSilent, isUnheard, isUnsent } = line;
      // The rest says how busy this computer is
      holds((invented ?? 1) < 0.05 && !isSilent && !isUnheard && !isUnsent, 'nothing of the sound is missing, and both ways are there');
      await ada.close();
      await ben.close();
    },
  },
  {
    name: 'a shared screen comes with its sound, beside the camera, and ends with its right',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = await goIn(world, room, 'ada');
      const ben = await goIn(world, room, 'ben');
      const [screen, sound] = [world.track('screen'), world.track('screen-sound')];
      await world.allow(room, 'ada', ['camera']);
      holds((await refusal(ada.send('screen', screen))) instanceof NotAllowed, 'no screen without the right');
      await ada.send('camera', world.track('camera'));
      await world.allow(room, 'ada', ['camera', 'screen']);
      await ada.send('screen', screen);
      await ada.send('screen-sound', sound);
      await reaches(ben, 'Ben sees the screen and the camera of Ada', () => {
        const seen = person(ben, 'ada');
        return seen?.screen === true && seen.camera;
      });
      holds(person(ben, 'ada')?.microphone === false, 'the sound of a screen is no microphone');
      const [face, shared] = [world.element(), world.element()];
      const stops = [ben.show('ada', 'camera', face), ben.show('ada', 'screen', shared)];
      await becomes('the two pictures show', () => face.srcObject !== null && shared.srcObject !== null);
      stops.forEach((stop) => stop());

      await world.allow(room, 'ada', ['camera']);
      await reaches(ada, 'Ada reads that her screen is off', () => person(ada, 'ada')?.screen === false);
      await reaches(ben, 'Ben does not see her screen', () => person(ben, 'ada')?.screen === false);
      await becomes('no sound of it is left in the page', () => document.querySelectorAll('audio').length === 0);
      holds(person(ben, 'ada')?.camera === true, 'the camera goes on');
      holds(screen.readyState === 'live', 'the track is not stopped');
      holds((await refusal(ada.send('screen', screen))) instanceof NotAllowed, 'the same screen does not come back');
      await ada.close();
      await ben.close();
    },
  },
  {
    name: 'a shared screen goes from one person to the next one, and the first one can have it back',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = await goIn(world, room, 'ada');
      const ben = await goIn(world, room, 'ben');
      const both = { ada, ben };
      let was: 'ada' | 'ben' | null = null;
      for (const now of ['ada', 'ben', 'ada'] as const) {
        if (was !== null) {
          await world.allow(room, was, []);
        }
        await world.allow(room, now, ['screen']);
        await both[now].send('screen', world.track('screen'));
        const other = now === 'ada' ? 'ben' : 'ada';
        await reaches(both[other], `the screen of ${now} is there, and it is the only one`, ({ people }) =>
          people.every((one) => one.screen === (one.cuid === now)),
        );
        was = now;
      }
      await ada.close();
      await ben.close();
    },
  },
  {
    name: 'our server turns a microphone off, and the person turns it on again',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = await goIn(world, room, 'ada');
      const track = world.track('microphone');
      await ada.send('microphone', track);
      // The real one knows the track a moment later
      await wait(300);
      await world.mute(room, 'ada');
      await reaches(ada, 'the microphone of Ada is off', () => person(ada, 'ada')?.microphone === false);
      await ada.send('microphone', track);
      holds(person(ada, 'ada')?.microphone === true, 'it is on again');
      await ada.close();
    },
  },
  {
    name: 'the same person on a second device ends the first',
    run: async (world) => {
      const room = await world.openRoom();
      const phone = await goIn(world, room, 'ada');
      const laptop = await goIn(world, room, 'ada');
      await reaches(phone, 'the phone is closed', (state) => state.status === 'closed');
      holds(phone.getState().closed === 'elsewhere', `it says why (${phone.getState().closed})`);
      await wait(1500);
      holds(phone.getState().status === 'closed' && laptop.getState().status === 'open', 'the phone does not come back');
      await laptop.close();
    },
  },
  {
    name: 'a person whom our server took out is out, and comes in again with a new place',
    run: async (world) => {
      const room = await world.openRoom();
      const earlier = await world.sign(room, 'ada');
      const ada = await goIn(world, room, 'ada');
      await world.remove(room, 'ada');
      await reaches(ada, 'Ada is out', (state) => state.status === 'closed');
      holds(ada.getState().closed === 'out' && ada.getState().people.length === 0, `it says why (${ada.getState().closed})`);
      await opensNothing(world, earlier);
      // Each place of this person from before the next second is refused, and a place knows whole seconds only
      await wait(3000);
      const again = await goIn(world, room, 'ada');
      holds(again.getState().status === 'open', 'Ada is in again');
      await again.close();
    },
  },
  {
    name: 'the end of the room ends it for everybody',
    run: async (world) => {
      const room = await world.openRoom();
      const all = [await goIn(world, room, 'ada'), await goIn(world, room, 'ben')];
      await world.endRoom(room);
      for (const one of all) {
        await reaches(one, 'it is closed', (state) => state.status === 'closed');
        holds(one.getState().closed === 'over', `it says why (${one.getState().closed})`);
      }
    },
  },
  {
    name: 'before the start and after the end nothing is sent, without an error',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = world.connection();
      await ada.send('microphone', world.track('microphone'));
      await ada.connect(await world.sign(room, 'ada'));
      holds(person(ada, 'ada')?.microphone === false, 'what came before the start is not sent');
      await ada.close();
      await ada.send('microphone', world.track('microphone'));
      await ada.close();
      holds(ada.getState().closed === 'left' && ada.getState().people.length === 0, 'it stays closed');
    },
  },
  {
    name: 'a cut of a few seconds ends nothing (#1934)',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = await goIn(world, room, 'ada');
      const ben = await goIn(world, room, 'ben');
      await ada.send('microphone', world.track('microphone'));
      await reaches(ben, 'Ben hears Ada', () => person(ben, 'ada')?.microphone === true);
      let changes = 0;
      const stop = ada.subscribe(() => (changes += ada.getState().status === 'open' ? 0 : 1));
      // With the time that the commands need, and one ping of the client before it, this stays far under the 15 seconds
      await world.cut(3000);
      await wait(4000);
      stop();
      holds(changes === 0 && ada.getState().status === 'open', 'Ada reads nothing about it');
      holds(person(ada, 'ada')?.microphone === true && person(ben, 'ada')?.microphone === true, 'the microphone goes on');
      await ada.close();
      await ben.close();
    },
  },
  {
    name: 'everybody sees a raised hand, also a person who comes later, and it goes with the connection (#1935)',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = await goIn(world, room, 'ada');
      await reaches(ada, 'Ada is there, with the hand down', () => person(ada, 'ada')?.hand === null);
      await world.hand(room, 'ada', 1_767_000_000_001);
      await reaches(ada, 'Ada sees it herself', () => person(ada, 'ada')?.hand === 1_767_000_000_001);
      // A place brings the hand of a person who comes back
      const ben = world.connection();
      await ben.connect(await world.sign(room, 'ben', { hand: 1_767_000_000_002 }));
      await reaches(
        ben,
        'Ben sees both',
        () => person(ben, 'ada')?.hand === 1_767_000_000_001 && person(ben, 'ben')?.hand === 1_767_000_000_002,
      );
      await reaches(ada, 'Ada sees the one of Ben', () => person(ada, 'ben')?.hand === 1_767_000_000_002);
      await world.hand(room, 'ada', null);
      await reaches(ben, 'it is down for Ben too', () => person(ben, 'ada')?.hand === null);
      const again = await goIn(world, room, 'ben');
      await reaches(ada, 'the next connection of Ben has none', () => person(ada, 'ben')?.hand === null);
      await Promise.all([ada, ben, again].map((one) => one.close()));
      await world.endRoom(room);
    },
  },
  {
    name: 'everybody reads the mark of the room, also a person who comes later (#1939)',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = await goIn(world, room, 'ada');
      holds(ada.getState().mark === '', 'a room has no mark');
      await world.mark(room, '{"one":1}');
      await reaches(ada, 'Ada reads it', (state) => state.mark === '{"one":1}');
      const ben = await goIn(world, room, 'ben');
      await reaches(ben, 'Ben reads it', (state) => state.mark === '{"one":1}');
      await world.mark(room, '');
      await reaches(ada, 'it goes', (state) => state.mark === '');
      await reaches(ben, 'it goes for Ben too', (state) => state.mark === '');
      await ada.close();
      await ben.close();
    },
  },
  {
    name: 'each shared screen has a name of its own on the media server (#1939)',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = await goIn(world, room, 'ada');
      holds(ada.trackId('screen') === null, 'what is not sent has no name');
      await world.allow(room, 'ada', ['screen']);
      await ada.send('screen', world.track('screen'));
      await ada.send('screen-sound', world.track('screen-sound'));
      const [first, sound] = [ada.trackId('screen'), ada.trackId('screen-sound')];
      holds(
        first !== null && /^TR_[A-Za-z0-9]+$/.test(first) && sound !== null && sound !== first,
        `the picture and the sound (${first}, ${sound})`,
      );
      await ada.send('screen', null);
      await reaches(ada, 'it is gone', () => ada.trackId('screen') === null);
      await ada.send('screen', world.track('screen'));
      holds(ada.trackId('screen') !== null && ada.trackId('screen') !== first, 'the next one has another name');
      await ada.close();
    },
  },
  {
    name: 'a connection that broke never makes a new one by itself (#1934)',
    run: async (world) => {
      const room = await world.openRoom();
      const ada = await goIn(world, room, 'ada');
      await ada.send('microphone', world.track('microphone'));
      // From the state of now: the news about her microphone can still come before the cut
      const seen = [ada.getState().status];
      const stop = ada.subscribe(() => {
        const { status } = ada.getState();
        if (seen.at(-1) !== status) {
          seen.push(status);
        }
      });
      await world.cut(40_000);
      await reaches(ada, 'it is closed', (state) => state.status === 'closed');
      stop();
      holds(seen.join() === 'open,closed' && ada.getState().closed === 'lost', `it says so (${seen.join()}, ${ada.getState().closed})`);
      await wait(5000);
      holds(!(await world.people(room)).includes('ada'), 'nobody came in by itself');
      const again = await goIn(world, room, 'ada');
      holds(again.getState().status === 'open' && person(again, 'ada')?.microphone === false, 'a new place opens a new one');
      await again.close();
    },
  },
  {
    name: 'a media server that starts again closes each connection as lost (#1934)',
    run: async (world) => {
      const room = await world.openRoom();
      const all = [await goIn(world, room, 'ada'), await goIn(world, room, 'ben')];
      await all[0]?.send('microphone', world.track('microphone'));
      const earlier = await world.sign(room, 'ada');
      await world.restart();
      for (const one of all) {
        await reaches(one, 'it is closed', (state) => state.status === 'closed');
        holds(one.getState().closed === 'lost', `it says why (${one.getState().closed})`);
      }
      await opensNothing(world, earlier);
      const again = await goIn(world, await world.openRoom(), 'ada');
      holds(again.getState().status === 'open', 'Ada is in another room');
      await again.close();
    },
  },
];
