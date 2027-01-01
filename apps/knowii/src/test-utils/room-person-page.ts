import type { ApiMetadataResult, ApiResult, EventRoom, RoomPlace } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import type { RoomConnection } from '@/Components/Rooms/connection';
import { LiveKitConnection } from '@/Components/Rooms/livekit-connection';
import type { RoomDeviceKind } from '@/Components/Rooms/room-devices';
import { RoomSession } from '@/Components/Rooms/room-session';

/*
 * One person in a live room, in a page of their own (#1934): the session of the application, the real client of the media server, and a
 * network that only this person loses (tools/test/room-line.mjs). It measures what this person sends, at its source, and what arrives
 * from the others. room-cuts.ts tells what must hold.
 */

export type LineState = 'on' | 'off' | 'silent';

export interface LinePorts {
  signal: number;
  tcp: number;
  udp: number;
}

type Answer<T> = Promise<ApiResult<T>>;

/**
 * What our server does for one person. The page of the tests plays it, for everybody
 */
export interface OurServer {
  get: () => Answer<EventRoom>;
  join: (from: { device: string; again?: true }) => Promise<ApiMetadataResult<RoomPlace>>;
  gives: (what: 'camera' | 'screen', isOn: boolean) => Answer<undefined>;
  leave: (from: { device: string }) => Answer<undefined>;
}

/**
 * One look, each LOOKS_MS: what went out and what came in since the look before
 */
export interface PersonLook {
  /**
   * The look before. A busy machine looks late, so it can be long ago
   */
  from: number;
  at: number;
  /**
   * What the microphone and the camera give: the energy of the sound, and the pictures
   */
  soundOut: number;
  picturesMade: number;
  /**
   * How many microphones and how many pictures (the camera, the screen) the page gave to the browser to send
   */
  voices: number;
  cameras: number;
  /**
   * What the browser sends of it: the packets of the voice, and the pictures
   */
  soundSent: number;
  picturesOut: number;
  /**
   * The packets with sound in them, at the moment at which they arrive: a busy browser plays them seconds later. And the pictures
   */
  soundIn: number;
  picturesIn: number;
}

export interface PersonStart {
  ours: OurServer;
  ports: LinePorts;
  /**
   * The ports of the media server that the line takes the place of
   */
  from: Pick<LinePorts, 'tcp' | 'udp'>;
}

export interface PersonPage {
  session: RoomSession;
  looks: PersonLook[];
  /**
   * What the page said, with its moment
   */
  said: { at: number; step: string; back: string | null; isAway: boolean; notice: string | null; refusal: string | null }[];
  goesIn: (kinds: readonly (RoomDeviceKind | 'screen')[]) => Promise<void>;
  /**
   * What the browser knows of its network, at the moment at which the line changes
   */
  lineIs: (state: LineState) => void;
  /**
   * A person would see this page. The client asks for no picture that is out of sight
   */
  isInSight: () => boolean;
  /**
   * The microphone goes on, and the browser sends nothing of it
   */
  holdsVoice: (isHeld: boolean) => Promise<void>;
  /**
   * When our server gave this person a place
   */
  places: number[];
}

declare global {
  interface Window {
    beginsPerson?: (start: PersonStart) => PersonPage;
  }
}

const LOOKS_MS = 100;
// When a track ends, the media server itself sends 0.2 s of its own to each listener: silence of 81 bytes a packet, and pictures of 8 x 8 with
// 32 bytes. A packet of a microphone that is off has a few bytes
const SOUND_BYTES = 40;
const SERVER_SILENCE_BYTES = 81;
const SERVER_PICTURE_WIDTH = 8;
const SMALLEST_PICTURE_BYTES = 65;
const HOUR = 3_600_000;
const NO_NETWORK = { ok: false, status: 0, message: 'Could not reach the server.', errors: {} } as Extract<ApiResult<never>, { ok: false }>;

interface NewCalls {
  addIceCandidate: (this: RTCPeerConnection, candidate: RTCIceCandidateInit) => Promise<void>;
  setRemoteDescription: (this: RTCPeerConnection, description: RTCSessionDescriptionInit) => Promise<void>;
  createOffer: (this: RTCPeerConnection, options?: RTCOfferOptions) => Promise<RTCSessionDescriptionInit>;
  createAnswer: (this: RTCPeerConnection, options?: RTCAnswerOptions) => Promise<RTCSessionDescriptionInit>;
}

/**
 * The browser reaches the media server only through the line, and the media server learns no other way to the browser
 */
function leadsThroughLine(ports: LinePorts, from: PersonStart['from']): RTCPeerConnection[] {
  const all: RTCPeerConnection[] = [];
  const Real = globalThis.RTCPeerConnection;
  const { prototype } = Real;
  const leads = (text: string): string | null => {
    const [, transport, , address, port] = /candidate:\S+ \d+ (\S+) (\d+) (\S+) (\d+)/.exec(text) ?? [];
    const isTcp = transport?.toLowerCase() === 'tcp';
    return address === '127.0.0.1' && port === String(isTcp ? from.tcp : from.udp)
      ? text.replace(` 127.0.0.1 ${port} `, ` 127.0.0.1 ${isTcp ? ports.tcp : ports.udp} `)
      : null;
  };
  const leadsAll = (sdp: string | undefined, line: (text: string) => string | null): string | undefined =>
    sdp
      ?.split('\r\n')
      .map((one) => (one.startsWith('a=candidate:') ? line(one) : one))
      .filter((one) => one !== null)
      .join('\r\n');
  // Without the forms with two functions of long ago
  const { addIceCandidate, setRemoteDescription, createOffer, createAnswer } = prototype as unknown as NewCalls;
  prototype.addIceCandidate = async function (candidate?: RTCIceCandidateInit | null) {
    const text = candidate?.candidate ? leads(candidate.candidate) : null;
    if (candidate && text !== null) {
      const { sdpMid = null, sdpMLineIndex = null } = candidate;
      await addIceCandidate.call(this, { candidate: text, sdpMid, sdpMLineIndex });
    }
  };
  prototype.setRemoteDescription = function ({ type, sdp }: RTCSessionDescriptionInit) {
    return setRemoteDescription.call(this, { type, sdp: leadsAll(sdp, leads) ?? '' });
  };
  const bare = ({ type, sdp }: RTCSessionDescriptionInit) => ({ type, sdp: leadsAll(sdp, () => null) ?? '' });
  Object.assign(prototype, {
    async createOffer(this: RTCPeerConnection, options?: RTCOfferOptions) {
      return bare(await createOffer.call(this, options));
    },
    async createAnswer(this: RTCPeerConnection, options?: RTCAnswerOptions) {
      return bare(await createAnswer.call(this, options));
    },
  });
  globalThis.RTCPeerConnection = class extends Real {
    constructor(configuration?: RTCConfiguration) {
      // No relay of the media server: it is another way in
      super({ ...configuration, iceServers: [], iceTransportPolicy: 'all' });
      all.push(this);
    }
    override setConfiguration(configuration: RTCConfiguration): void {
      super.setConfiguration({ ...configuration, iceServers: [], iceTransportPolicy: 'all' });
    }
    // The candidates of this browser go to nobody
    override set onicecandidate(listener: ((event: RTCPeerConnectionIceEvent) => unknown) | null) {
      super.onicecandidate = listener && ((event) => event.candidate === null && listener.call(this, event));
    }
    override get onicecandidate() {
      return super.onicecandidate;
    }
  };
  return all;
}

/**
 * Devices that ask nothing: a tone, and a picture that moves
 */
function makesDevices(): void {
  // No output: on a busy machine the clock of the output of the browser stops, and the tone with it
  const sound = new AudioContext({ sinkId: { type: 'none' } } as AudioContextOptions);
  const tone = (): MediaStreamTrack[] => {
    const voice = sound.createOscillator();
    const out = sound.createMediaStreamDestination();
    voice.connect(out);
    voice.start();
    return out.stream.getTracks();
  };
  const picture = (): MediaStreamTrack[] => {
    const canvas = document.createElement('canvas');
    canvas.width = 320;
    canvas.height = 180;
    const pen = canvas.getContext('2d');
    let turn = 0;
    setInterval(() => {
      if (pen) {
        pen.fillStyle = `hsl(${(turn += 5) % 360} 80% 50%)`;
        pen.fillRect(0, 0, 320, 180);
      }
    }, 100);
    return canvas.captureStream(10).getTracks();
  };
  navigator.mediaDevices.getUserMedia = async (wanted) => new MediaStream(wanted?.audio ? tone() : picture());
  navigator.mediaDevices.getDisplayMedia = async () => new MediaStream([...picture(), ...tone()]);
}

/**
 * As the page of a room: a picture comes only while an element shows it. Without this, the page refuses each one after a second
 */
function showsPictures(): (connection: RoomConnection | null) => void {
  const begun = new WeakSet<RoomConnection>();
  return (connection) => {
    if (connection === null || begun.has(connection)) {
      return;
    }
    begun.add(connection);
    const seen = new Set<string>();
    const shows = () => {
      connection.getState().people.forEach(({ cuid, isMe }) => {
        if (isMe || seen.has(cuid)) {
          return;
        }
        seen.add(cuid);
        (['camera', 'screen'] as const).forEach((source) => {
          const element = document.createElement('video');
          Object.assign(element, { muted: true, width: 120, height: 68 });
          // All at one place: one that is out of sight brings no picture
          element.style.cssText = 'position: fixed; top: 0; left: 0';
          document.body.append(element);
          connection.show(cuid, source, element);
        });
      });
    };
    connection.subscribe(shows);
    shows();
  };
}

type Counts = Omit<PersonLook, 'from' | 'at'>;

/**
 * What went through these connections since the last call
 */
function counterOf(connections: readonly RTCPeerConnection[]): () => Promise<Counts> {
  const before = new Map<string, number>();
  return async () => {
    const counts: Counts = { soundOut: 0, picturesMade: 0, voices: 0, cameras: 0, soundSent: 0, picturesOut: 0, soundIn: 0, picturesIn: 0 };
    await Promise.all(
      connections.map(async (one, index) => {
        if (one.connectionState === 'closed') {
          return;
        }
        (await one.getStats()).forEach((stat: Record<string, unknown> & RTCStats) => {
          const more = (key: string): number => {
            const [name, now] = [`${index}/${stat.id}/${key}`, stat[key]];
            const count = typeof now === 'number' ? now - (before.get(name) ?? 0) : 0;
            before.set(name, typeof now === 'number' ? now : 0);
            return Math.max(0, count);
          };
          const isSound = stat['kind'] === 'audio';
          const type: string = stat.type;
          if (type === 'media-source' && isSound) {
            counts.voices += 1;
            counts.soundOut += more('totalAudioEnergy');
          } else if (type === 'media-source') {
            counts.cameras += 1;
            counts.picturesMade += more('frames');
          } else if (type === 'outbound-rtp' && isSound) {
            counts.soundSent += more('packetsSent');
          } else if (type === 'outbound-rtp') {
            counts.picturesOut += more('framesSent');
          } else if (type === 'inbound-rtp' && isSound) {
            const [bytes, packets] = [more('bytesReceived'), more('packetsReceived')];
            counts.soundIn += bytes > packets * SOUND_BYTES && bytes !== packets * SERVER_SILENCE_BYTES ? packets : 0;
          } else if (type === 'inbound-rtp') {
            const [bytes, pictures, width] = [more('bytesReceived'), more('framesReceived'), stat['frameWidth']];
            // The size is the one of the last picture that the browser showed
            const isServer = (typeof width === 'number' && width <= SERVER_PICTURE_WIDTH) || bytes < pictures * SMALLEST_PICTURE_BYTES;
            counts.picturesIn += isServer ? 0 : pictures;
          }
        });
      }),
    );
    return counts;
  };
}

export function beginsPerson({ ours, ports, from }: PersonStart): PersonPage {
  const connections = leadsThroughLine(ports, from);
  makesDevices();

  let line: LineState = 'on';
  let passes = Promise.resolve();
  let opens: () => void = () => undefined;
  const reaches = async <T>(ask: () => Promise<T>): Promise<T | typeof NO_NETWORK> => {
    if (line === 'off') {
      return NO_NETWORK;
    }
    await passes;
    const answer = await ask();
    await passes;
    return (line as LineState) === 'off' ? NO_NETWORK : answer;
  };
  const place = (one: RoomPlace): RoomPlace => ({ ...one, url: `ws://127.0.0.1:${ports.signal}` });
  Object.assign(knowiiApiClient.communities.events.room, {
    get: () => reaches(ours.get),
    join: (...[, , , device]: [string, string, string, Parameters<OurServer['join']>[0]]) =>
      reaches(async () => {
        const answer = await ours.join(device);
        if (answer.ok) {
          page.places.push(Date.now());
        }
        return answer.ok ? { ...answer, data: place(answer.data) } : answer;
      }),
    setCamera: (...[, , , isOn]: [string, string, string, boolean]) => reaches(() => ours.gives('camera', isOn)),
    setScreen: (...[, , , isOn]: [string, string, string, boolean]) => reaches(() => ours.gives('screen', isOn)),
    leave: (...[, , , device]: [string, string, string, { device: string }]) => reaches(() => ours.leave(device)),
    giveBack: () => reaches(async () => ({ ok: true, message: '', data: undefined })),
  });
  Object.defineProperty(navigator, 'onLine', { get: () => line !== 'off' });

  const session = new RoomSession(['c', 's', 'e'], async () => new LiveKitConnection());
  const page: PersonPage = {
    session,
    looks: [],
    said: [],
    places: [],
    goesIn: async (kinds) => {
      session.toDoor();
      for (const kind of ['microphone', 'camera'] as const) {
        if (kinds.includes(kind)) {
          await session.devices.turnOn(kind);
        }
      }
      await session.join();
      if (kinds.includes('screen')) {
        session.screen.press();
      }
    },
    lineIs: (state) => {
      const was = line;
      line = state;
      if (state === 'silent') {
        passes = new Promise((done) => (opens = done));
      } else {
        opens();
      }
      if ((state === 'off') !== (was === 'off')) {
        window.dispatchEvent(new Event(state === 'off' ? 'offline' : 'online'));
      }
    },
    isInSight: () => {
      const place = window.frameElement?.getBoundingClientRect();
      const { innerWidth = 0, innerHeight = 0 } = window.top ?? {};
      return place !== undefined && place.bottom > 0 && place.right > 0 && place.top < innerHeight && place.left < innerWidth;
    },
    holdsVoice: async (isHeld) => {
      const voices = connections.flatMap((one) => one.getSenders()).filter(({ track }) => track?.kind === 'audio');
      await Promise.all(
        voices.map(async (voice) => {
          const now = voice.getParameters();
          now.encodings.forEach((one) => (one.active = !isHeld));
          await voice.setParameters(now);
        }),
      );
    },
  };
  const now = Date.now();
  session.start({ starts_at: new Date(now), ends_at: new Date(now + HOUR) });
  session.subscribe(() => {
    const { step, back, isAway, notice, refusal } = session.getState();
    const next = { step, back, isAway, notice, refusal: refusal?.text ?? null };
    const last = page.said.at(-1);
    if (last === undefined || (Object.keys(next) as (keyof typeof next)[]).some((key) => next[key] !== last[key])) {
      page.said.push({ at: Date.now(), ...next });
    }
  });

  const shows = showsPictures();
  session.subscribe(() => shows(session.getState().connection));

  const counts = counterOf(connections);
  let lastLook = Date.now();
  const looks = async (): Promise<void> => {
    const asked = Date.now();
    const since = await counts();
    page.looks.push({ from: lastLook, at: Date.now(), ...since });
    lastLook = asked;
    setTimeout(() => void looks(), LOOKS_MS);
  };
  void looks();
  return page;
}
