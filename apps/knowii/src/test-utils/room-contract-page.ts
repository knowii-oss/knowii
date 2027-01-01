import { LiveKitConnection } from '@/Components/Rooms/livekit-connection';
import type { ConnectionPlace } from '@/Components/Rooms/connection';
import type { ContractWorld } from './room-contract';
import { ROOM_CONTRACT } from './room-contract';
import type { CutPerson, CutWorld } from './room-cuts';
import { ROOM_CUTS } from './room-cuts';
import type { LinePorts, OurServer, PersonStart } from './room-person-page';
import { beginsPerson } from './room-person-page';

/*
 * The page of tools/test/room-browser.mjs (#1933): the contract of the live room with the real connection, in a browser, against a real
 * media server. The program that opens it does what our server does: only it has the secret
 */

async function ask<T>(name: string, ...given: unknown[]): Promise<T> {
  const answer = await fetch(`/${name}`, { method: 'POST', body: JSON.stringify(given) });
  if (!answer.ok) {
    throw new Error(`${name}: ${await answer.text()}`);
  }
  return (await answer.json()) as T;
}

/**
 * Everything stays at one place, in sight: the client asks for no picture of an element that a person would have to scroll to, and this
 * window is small
 */
const IN_SIGHT = 'position: fixed; top: 0; left: 0';

const sound = new AudioContext();

// Made here and not asked for, so that the test gets as many as it wants, at once
function microphoneTrack(): MediaStreamTrack {
  const voice = sound.createOscillator();
  const out = sound.createMediaStreamDestination();
  voice.connect(out);
  voice.start();
  return firstOf(out.stream);
}

function cameraTrack(): MediaStreamTrack {
  const picture = document.createElement('canvas');
  picture.width = 640;
  picture.height = 360;
  const pen = picture.getContext('2d');
  let turn = 0;
  setInterval(() => {
    if (pen) {
      pen.fillStyle = `hsl(${(turn += 5) % 360} 80% 50%)`;
      pen.fillRect(0, 0, 640, 360);
    }
  }, 50);
  return firstOf(picture.captureStream(20));
}

function firstOf(stream: MediaStream): MediaStreamTrack {
  const [track] = stream.getTracks();
  if (track === undefined) {
    throw new Error('No track');
  }
  return track;
}

const world: ContractWorld = {
  connection: () => new LiveKitConnection(),
  openRoom: () => ask<string>('openRoom'),
  sign: (...place) => ask<ConnectionPlace>('sign', ...place),
  allow: (...right) => ask('allow', ...right),
  mute: (...who) => ask('mute', ...who),
  people: (room) => ask('people', room),
  hand: (...hand) => ask('hand', ...hand),
  mark: (...mark) => ask('mark', ...mark),
  remove: (...who) => ask('remove', ...who),
  endRoom: (room) => ask('endRoom', room),
  cut: (ms) => ask('cut', ms),
  restart: () => ask('restart'),
  track: (kind) => (kind === 'microphone' || kind === 'screen-sound' ? microphoneTrack() : cameraTrack()),
  element: () => {
    const video = document.createElement('video');
    video.muted = true;
    video.style.cssText = IN_SIGHT;
    document.body.append(video);
    return video;
  },
};

/**
 * What our server does, for everybody: it knows the device that got the last place, and gives the rights
 */
function ourServer(room: string, cuid: string): OurServer {
  const key = `${room}/${cuid}`;
  const done = { ok: true, message: '', data: undefined } as const;
  return {
    get: async () => ({
      ok: true,
      message: '',
      data: {
        open: true,
        session: 'cksession',
        opened_at: new Date(),
        opens_at: new Date(),
        closes_at: null,
        closes_because: null,
        ended_at: null,
        ended_because: null,
        max_people: 12,
        can_join: true,
        can_run: false,
        can_moderate: false,
        turned_off: [],
        access_ends_at: null,
        people: [],
      },
    }),
    join: async ({ device, again }) => {
      const last = devices.get(key);
      if (again && last !== undefined && last !== device) {
        return { ok: false, status: 409, message: 'You went on with another device.', errors: {}, metadata: { elsewhere: true } };
      }
      devices.set(key, device);
      rights.delete(key);
      return { ok: true, message: '', data: { ...(await world.sign(room, cuid)), expires_at: new Date(Date.now() + 120_000) } };
    },
    gives: async (what, isOn) => {
      const all = new Set(rights.get(key));
      if (isOn) {
        all.add(what);
      } else {
        all.delete(what);
      }
      rights.set(key, all);
      await world.allow(room, cuid, [...all]);
      return done;
    },
    leave: async ({ device }) => {
      if (devices.get(key) === device) {
        await world.remove(room, cuid);
      }
      return done;
    },
  };
}
const devices = new Map<string, string>();
const rights = new Map<string, Set<'camera' | 'screen'>>();

const pages: { frame: HTMLIFrameElement; id: number }[] = [];

async function personPage(room: string, cuid: string): Promise<CutPerson> {
  const { id, ports, from } = await ask<{ id: number; ports: LinePorts; from: PersonStart['from'] }>('openLine');
  const frame = document.createElement('iframe');
  frame.src = '/person';
  frame.allow = 'autoplay';
  frame.style.cssText = IN_SIGHT;
  const isThere = new Promise((done) => frame.addEventListener('load', done, { once: true }));
  document.body.append(frame);
  pages.push({ frame, id });
  await isThere;
  const page = frame.contentWindow?.beginsPerson?.({ ours: ourServer(room, cuid), ports, from });
  if (page === undefined) {
    throw new Error('The page of a person did not start');
  }
  return {
    page,
    line: async (state) => {
      // Our server and the media server go together: what the page asks after it reaches nobody
      if (state !== 'on') {
        page.lineIs(state);
      }
      await ask('line', id, state);
      if (state === 'on') {
        page.lineIs(state);
      }
    },
  };
}

const cutWorld: CutWorld = {
  openRoom: () => world.openRoom(),
  person: personPage,
  tells: (line) => void ask('tells', line),
  clears: async () => {
    for (const { frame, id } of pages.splice(0)) {
      frame.remove();
      await ask('closeLine', id);
    }
  },
};

async function runs(name: string, run: () => Promise<void>): Promise<void> {
  let error: string | null = null;
  try {
    await run();
  } catch (caught) {
    error = String(caught);
  }
  await ask('result', { name, error });
}

if (window.location.pathname === '/person') {
  window.beginsPerson = beginsPerson;
} else {
  const only = new URLSearchParams(window.location.search).get('only') ?? '';
  const all = [
    ...ROOM_CONTRACT.map(({ name, run }) => ({ name, run: () => run(world) })),
    ...ROOM_CUTS.map(({ name, run }) => ({ name, run: () => run(cutWorld) })),
  ].filter(({ name }) => name.includes(only));
  for (const { name, run } of all) {
    await runs(name, run);
  }
  await cutWorld.clears();
  await ask('done', all.length);
}
