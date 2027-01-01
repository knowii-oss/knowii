import type { LineState, PersonLook, PersonPage } from './room-person-page';

/*
 * What holds for a person who loses the line, with the session of the application, the real client, a browser and a real media server
 * (#1934, rooms design 6.11 and 6.12). tools/test/rooms.sh runs it after the contract of one connection (room-contract.ts). Each number is
 * measured: the sound at its source in the browser of the person, and what arrives in the browser of the host.
 */

export interface CutPerson {
  page: PersonPage;
  /**
   * The line of this person, and what their browser knows of it
   */
  line: (state: LineState) => Promise<void>;
}

export interface CutWorld {
  openRoom: () => Promise<string>;
  /**
   * A page of its own for this person. The same cuid twice: two devices of one person
   */
  person: (room: string, cuid: string) => Promise<CutPerson>;
  tells: (line: string) => void;
  /**
   * The pages of before go
   */
  clears: () => Promise<void>;
}

export interface CutCase {
  name: string;
  run: (world: CutWorld) => Promise<void>;
}

type Cut = readonly [how: Exclude<LineState, 'on'>, ms: number];

const wait = (ms: number): Promise<void> => new Promise((done) => setTimeout(done, ms));
// What was on its way arrives
const ARRIVES_MS = 400;
const HEARD_WITHIN_MS = 10_000;
// The level that a browser gives falls to nothing in some tenths of a second after the sound ended
const SILENCE = 1e-4;

const COMES_ON_WITHIN_MS = 25_000;

const LAST_LOOKS = 20;
const lastOf = ({ looks }: PersonPage, what: Exclude<keyof PersonLook, 'from' | 'at'>): number =>
  looks.slice(-LAST_LOOKS).reduce((all, one) => all + one[what], 0);

/**
 * What a page knows, for the words of a failure
 */
function knows(page: PersonPage): string {
  const { session, looks, said } = page;
  const { step, isAway, connection, refusal } = session.getState();
  const people = connection?.getState().people.map((one) => `${one.cuid} ${one.microphone ? 'm' : '-'}${one.camera ? 'c' : '-'}`);
  const me = connection?.getState().people.find((one) => one.isMe)?.cuid ?? 'somebody';
  const last = (what: Parameters<typeof lastOf>[1]) => lastOf(page, what);
  return (
    `${me}: ${step}${isAway ? ' away' : ''}, ${refusal?.text ?? 'no refusal'}, sees ${people?.join(' ') ?? 'nobody'}, said ${said.length}. ` +
    `In the last ${Math.min(LAST_LOOKS, looks.length)} looks the microphone gave ${last('soundOut').toExponential(0)} and sent ${last('soundSent')} packets, ` +
    `the camera gave ${last('picturesMade')} pictures and sent ${last('picturesOut')}, and ${last('soundIn')} packets of sound and ${last('picturesIn')} pictures came`
  );
}

/**
 * Nothing of Ada arrives: is it this trial or the page? A person with a fault of the page talks, and nobody hears it
 */
function whose(what: 'soundIn' | 'picturesIn', ada: PersonPage): string {
  const isSound = what === 'soundIn';
  if (lastOf(ada, isSound ? 'voices' : 'cameras') === 0) {
    return `the PAGE: it gives no ${isSound ? 'microphone' : 'camera'} of Ada to the browser`;
  }
  if (lastOf(ada, isSound ? 'soundOut' : 'picturesMade') === 0) {
    return `the TRIAL: the false ${isSound ? 'microphone' : 'camera'} of Ada gives nothing`;
  }
  return lastOf(ada, isSound ? 'soundSent' : 'picturesOut') === 0
    ? `the PAGE: the ${isSound ? 'microphone' : 'camera'} of Ada gives something, and nothing of it goes out`
    : 'the WAY: it goes out of the page of Ada, and does not arrive';
}

async function within(
  ms: number,
  what: string,
  isTrue: () => boolean,
  pages: readonly PersonPage[] = [],
  why: () => string = () => '',
): Promise<void> {
  const end = Date.now() + ms;
  while (!isTrue()) {
    if (Date.now() > end) {
      throw new Error(`It did not happen: ${what}${why()}${pages.map((page) => ` | ${knows(page)}`).join('')}`);
    }
    await wait(20);
  }
}

interface Measure {
  cut: string;
  faults: string[];
  line: string;
}

/**
 * One person with the microphone, the camera and, for some, the screen: a cut, and all that went out and came in around it
 */
async function measures(world: CutWorld, [how, ms]: Cut, isSharing: boolean): Promise<Measure> {
  const cut = `${how} ${ms / 1000} s`;
  const room = await world.openRoom();
  const host = await world.person(room, 'host');
  await host.page.goesIn([]);
  const ada = await world.person(room, 'ada');
  await ada.page.goesIn(isSharing ? ['microphone', 'camera', 'screen'] : ['microphone', 'camera']);
  const arrives = (what: string, key: 'soundIn' | 'picturesIn') =>
    within(
      15_000,
      `${cut}: the host ${what} Ada before the cut`,
      () => host.page.looks.some((one) => one[key] > 0),
      [host.page, ada.page],
      () => `. It is ${whose(key, ada.page)}`,
    );
  if (!host.page.isInSight()) {
    // Some pictures come all the same, until the browser notices it: without this the case is green or red by chance
    throw new Error(`${cut}: it is the TRIAL: the page of the host is out of sight, so it asks for no picture`);
  }
  await arrives('hears', 'soundIn');
  await arrives('sees', 'picturesIn');
  if (isSharing) {
    // One that our server did not allow yet ends with the cut, and the person shares again
    await within(15_000, `${cut}: the screen of Ada is shared before the cut`, () => ada.page.session.screen.getState().step === 'on');
  }
  await wait(1500);

  const start = Date.now();
  await ada.line(how);
  await wait(ms);
  const back = Date.now();
  await ada.line('on');
  const { session, said } = ada.page;
  await wait(500);
  const awayAt = () => said.find(({ at, isAway }) => at >= start && isAway)?.at ?? null;
  await within(40_000, `${cut}: Ada is back`, () => !session.getState().isAway);
  const returned = Date.now();
  // The page opens the microphone a second after its words
  const isHeard = () => host.page.looks.some(({ from, soundIn }) => from > returned + 1000 && soundIn > 0);
  const isLate = () => Date.now() > returned + (session.devices.getState().microphone.on ? HEARD_WITHIN_MS : 3500);
  while (!isHeard() && !isLate()) {
    await wait(50);
  }

  const away = awayAt();
  // Its right is asked for after the microphone
  const isWithin15 = away === null || returned - away < 15_000;
  if (isSharing && isWithin15) {
    for (const end = Date.now() + HEARD_WITHIN_MS; session.screen.getState().step !== 'on' && Date.now() < end;) {
      await wait(50);
    }
  }
  const screen = session.screen.getState().step;
  const words = said.find(({ at, isAway, notice }) => away !== null && at >= away && !isAway && notice !== null);
  const isOn = session.devices.getState().microphone.on;
  const faults: string[] = isSharing && isWithin15 && screen !== 'on' ? ['the shared screen did not come back'] : [];
  const seconds = (at: number | undefined | null) => (at === undefined || at === null ? '-' : ((at - start) / 1000).toFixed(1));
  let line = `${cut}: no words`;
  if (away !== null) {
    const until = words?.at ?? Date.now();
    const between = (all: readonly PersonLook[]) => all.filter(({ from, at }) => from > away + ARRIVES_MS && at < until);
    const [mine, theirs] = [between(ada.page.looks), between(host.page.looks)];
    const sent = mine.filter(({ soundOut }) => soundOut > SILENCE);
    const shown = mine.filter(({ picturesOut }) => picturesOut > 0);
    const heard = theirs.filter(({ soundIn }) => soundIn > 0);
    const seen = theirs.filter(({ picturesIn }) => picturesIn > 0);
    const firstAfter = host.page.looks.find(({ at, soundIn }) => at >= until && soundIn > 0);
    line = `${cut}: again ${seconds(away)}, network ${seconds(back)}, words ${seconds(words?.at)}, microphone ${isOn ? 'on' : 'off'}, heard again ${seconds(firstAfter?.at)}. Meanwhile: sound out ${sent.length}, pictures out ${shown.length}, heard ${heard.length} (${seconds(heard[0]?.at)}), seen ${seen.length} (${seconds(seen[0]?.at)}) of ${mine.length} and ${theirs.length} looks`;
    if (words === undefined) {
      faults.push('no words');
    }
    if (sent.length > 0) {
      faults.push('sound goes out');
    }
    if (shown.length > 0) {
      faults.push('pictures go out');
    }
    if (heard.length > 0) {
      faults.push('the host hears Ada');
    }
    if (seen.length > 0) {
      faults.push('the host sees Ada');
    }
    if (isOn !== isHeard()) {
      faults.push(`the control says ${isOn ? 'on' : 'off'}, and the host hears something else`);
    }
  } else if (how === 'off' || ms > 20_000) {
    faults.push('the page said nothing');
  }
  return { cut, faults, line: `${line}${faults.length > 0 ? `  <- ${faults.join(', ')}` : ''}` };
}

// Around each limit: what the browser notices, the tries of the page, and the 15 seconds
const CUTS: readonly Cut[] = [
  ['off', 1000],
  ['off', 2000],
  ['off', 3500],
  ['off', 5000],
  ['silent', 14_000],
  ['silent', 16_000],
  ['off', 6500],
  ['off', 8000],
  ['off', 9500],
  ['off', 12_000],
  ['silent', 18_000],
  ['silent', 20_000],
  ['off', 14_000],
  ['off', 20_000],
  ['off', 30_000],
  ['off', 4000],
  ['silent', 24_000],
  ['silent', 30_000],
];
const AT_ONCE = 6;

export const ROOM_CUTS: CutCase[] = [
  {
    name: 'from "Connecting again" until the words, nothing of the person goes out (#1934)',
    run: async (world) => {
      const all: Measure[] = [];
      for (let first = 0; first < CUTS.length; first += AT_ONCE) {
        const some = await Promise.all(CUTS.slice(first, first + AT_ONCE).map((cut, index) => measures(world, cut, index % 2 === 0)));
        some.forEach(({ line }) => world.tells(line));
        all.push(...some);
        await world.clears();
      }
      const bad = all.filter(({ faults }) => faults.length > 0);
      if (bad.length > 0) {
        throw new Error(`${bad.length} of ${all.length} cuts: ${bad.map(({ cut, faults }) => `${cut} (${faults.join(', ')})`).join('; ')}`);
      }
    },
  },
  {
    name: 'a device that comes back does not disturb the device that took its place (#1934)',
    run: async (world) => {
      const cuts: readonly Cut[] = [
        ['off', 3000],
        ['off', 5000],
        ['off', 8000],
        ['off', 12_000],
        ['silent', 8000],
        ['silent', 17_000],
      ];
      const bad: string[] = [];
      await Promise.all(
        cuts.map(async ([how, ms]) => {
          const cut = `${how} ${ms / 1000} s`;
          const room = await world.openRoom();
          const phone = await world.person(room, 'ada');
          await phone.page.goesIn(['microphone', 'camera']);
          await wait(1500);
          await phone.line(how);
          await wait(1000);
          const laptop = await world.person(room, 'ada');
          await laptop.page.goesIn(['microphone', 'camera']);
          const moved = Date.now();
          await wait(Math.max(0, ms - 1000));
          const back = Date.now();
          await phone.line('on');
          await wait(12_000);
          const [first, second] = [phone.page.session.getState(), laptop.page.session.getState()];
          const breaks = laptop.page.said.filter(({ at, isAway }) => at > moved && isAway).length;
          const out = phone.page.said.find(({ step, at }) => step === 'page' && at > moved);
          const faults = [
            ...(breaks > 0 ? [`the second device broke off ${breaks} times`] : []),
            ...(second.step === 'in' && !second.isAway ? [] : ['the second device is not in']),
            ...(first.step === 'page' && first.back === 'elsewhere' ? [] : [`the first device says ${first.step}/${first.back}`]),
          ];
          world.tells(
            `${cut}, then moved: the first one says it ${out === undefined ? '-' : ((out.at - back) / 1000).toFixed(1)} s after its network${faults.length > 0 ? `  <- ${faults.join(', ')}` : ''}`,
          );
          bad.push(...faults.map((one) => `${cut}: ${one}`));
        }),
      );
      await world.clears();
      if (bad.length > 0) {
        throw new Error(bad.join('; '));
      }
    },
  },
  {
    name: 'a cut in the first seconds after "Join" costs nothing that was on at the door (#1934)',
    run: async (world) => {
      const bad: string[] = [];
      await Promise.all(
        [100, 300, 500, 700, 900, 1200, 1600, 2500].map(async (after) => {
          const cut = `off 3 s, ${after} ms after "Join"`;
          const room = await world.openRoom();
          const ada = await world.person(room, 'ada');
          const { page } = ada;
          const pressed = page.goesIn(['microphone', 'camera']);
          // Eight pages open at once, and a busy computer needs long for them. The cut begins after the press
          await within(60_000, `${cut}: a press on "Join"`, () => page.said.some(({ step }) => step === 'joining'));
          await wait(after);
          const step = page.session.getState().step;
          await ada.line('off');
          await wait(3000);
          await ada.line('on');
          const back = Date.now();
          await pressed;
          const isMine = () =>
            page.session
              .getState()
              .connection?.getState()
              .people.find((one) => one.isMe);
          // Each device comes on by itself, a moment after the person. How long that takes is in the line of the case
          const cameOn = { microphone: NaN, camera: NaN };
          for (const end = back + COMES_ON_WITHIN_MS; Date.now() < end && Object.values(cameOn).some(Number.isNaN);) {
            for (const kind of ['microphone', 'camera'] as const) {
              if (Number.isNaN(cameOn[kind]) && isMine()?.[kind]) {
                cameOn[kind] = (Date.now() - back) / 1000;
              }
            }
            await wait(50);
          }
          // What came on stays on
          await wait(Math.max(1000, back + 6000 - Date.now()));
          const { step: now, isAway } = page.session.getState();
          const me = isMine();
          const refusal = page.said.find((one) => one.refusal !== null)?.refusal;
          const faults = [
            ...(now === 'in' && !isAway ? [] : [`the page says ${now}`]),
            ...(me?.camera && me.microphone ? [] : [`microphone ${me?.microphone}, camera ${me?.camera}`]),
            ...(refusal === undefined ? [] : [refusal]),
          ];
          const comesIn = page.said.findLast((one) => one.step === 'in' && !one.isAway)?.at ?? NaN;
          world.tells(
            `${cut} (${step}): in ${((comesIn - back) / 1000).toFixed(1)}, microphone ${cameOn.microphone.toFixed(1)}, camera ${cameOn.camera.toFixed(1)} s after its network${faults.length > 0 ? `  <- ${faults.join(', ')}` : ''}`,
          );
          bad.push(...faults.map((one) => `${cut}: ${one}`));
        }),
      );
      await world.clears();
      if (bad.length > 0) {
        throw new Error(bad.join('; '));
      }
    },
  },
  {
    name: 'a person whose microphone is on reads it when nothing of the voice goes out (#1934)',
    run: async (world) => {
      const room = await world.openRoom();
      const { page } = await world.person(room, 'ada');
      await page.goesIn(['microphone']);
      const says = () => page.session.line.getState().says;
      await within(15_000, 'the voice goes out', () => lastOf(page, 'soundSent') > 0, [page]);
      const read: string[] = [];
      const stop = page.session.line.subscribe(() => read.push(String(says())));
      await wait(8000);
      if (read.includes('unsent')) {
        throw new Error('The page says it of a voice that goes out');
      }
      const held = Date.now();
      await page.holdsVoice(true);
      await within(15_000, 'the page says that nobody hears Ada', () => says() === 'unsent', [page]);
      const told = Date.now();
      await page.holdsVoice(false);
      await within(10_000, 'the page says it no more', () => says() !== 'unsent', [page]);
      const seconds = (ms: number) => (ms / 1000).toFixed(1);
      world.tells(
        `nothing goes out: the page says it after ${seconds(told - held)} s, and ${seconds(Date.now() - told)} s after it no more`,
      );
      stop();
      await world.clears();
      if (told - held < 4000) {
        throw new Error('The page says it too early');
      }
    },
  },
  {
    name: 'a network that comes and goes stays far below the 10 places a minute (#1934)',
    run: async (world) => {
      const all = await Promise.all(
        [5000, 2000].map(async (each) => {
          const room = await world.openRoom();
          const { page, line } = await world.person(room, 'ada');
          await page.goesIn(['microphone']);
          page.places.splice(0);
          const backs: number[] = [];
          for (const end = Date.now() + 60_000; Date.now() < end;) {
            await line('off');
            await wait(each);
            const back = Date.now();
            await line('on');
            await wait(each);
            const isIn = page.said.find(({ at, isAway, step }) => at >= back && step === 'in' && !isAway)?.at;
            backs.push(isIn === undefined ? NaN : (isIn - back) / 1000);
          }
          // The turns together take a little more than a minute, and the rule is one of each minute
          const places = Math.max(0, ...page.places.map((first) => page.places.filter((at) => at >= first && at < first + 60_000).length));
          world.tells(
            `each ${each / 1000} s: ${places} places in a minute, back after ${backs.map((one) => (Number.isNaN(one) ? '-' : one.toFixed(1))).join(', ')} s`,
          );
          return { each, places, isBackEachTime: !backs.some((one) => Number.isNaN(one)) };
        }),
      );
      await world.clears();
      const bad = all.filter(({ each, places, isBackEachTime }) => places > 8 || (each === 5000 && !isBackEachTime));
      if (bad.length > 0) {
        throw new Error(bad.map(({ each, places }) => `each ${each / 1000} s: ${places} places`).join('; '));
      }
    },
  },
];
