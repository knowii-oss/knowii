import { z } from 'zod';
import { Watched } from './watched';

/*
 * The camera and the microphone of this person (#1933): the one owner of their tracks, from the door to the end of the session. A
 * phone stops the first track when a page asks for the same device a second time, so nobody else asks the browser for one.
 */

export type RoomDeviceKind = 'microphone' | 'camera';
export const ROOM_DEVICE_KINDS = ['microphone', 'camera'] as const;

/**
 * `dismissed`: the question of the browser got no answer. `refused`: the browser keeps a "no" for this site. `system`: the device
 * refuses the browser itself. `gone`: it was there, and it went away in the middle
 */
export type DeviceProblem = 'dismissed' | 'refused' | 'system' | 'none' | 'busy' | 'gone' | 'other';

export interface RoomDevice {
  on: boolean;
  asking: boolean;
  /**
   * The system took the device away for a while: a call that comes in, another application. The track is there and holds nothing
   */
  held: boolean;
  problem: DeviceProblem | null;
  /**
   * The name of the device of the problem, when the browser says it
   */
  name: string | null;
  track: MediaStreamTrack | null;
  chosen: string | null;
  choices: readonly { id: string; label: string }[];
}

export type RoomDevicesState = Record<RoomDeviceKind, RoomDevice>;

/**
 * What the door remembers in this browser: the device, and whether it was off. Never an answer about a recording
 */
export const ROOM_DEVICES_KEY = 'knowii:room-devices';

const keptSchema = z.object({ id: z.string().nullable(), off: z.boolean() });
const keptDevicesSchema = z.object({ microphone: keptSchema.optional(), camera: keptSchema.optional() });
type KeptDevices = z.infer<typeof keptDevicesSchema>;

function readKept(): KeptDevices {
  try {
    return keptDevicesSchema.parse(JSON.parse(localStorage.getItem(ROOM_DEVICES_KEY) ?? '{}'));
  } catch {
    // Blocked, or not ours: the door remembers nothing
    return {};
  }
}

const NONE: RoomDevice = { on: false, asking: false, held: false, problem: null, name: null, track: null, chosen: null, choices: [] };
const OFF = { on: false, asking: false, held: false, track: null } as const;
const MEDIA_KIND = { microphone: 'audioinput', camera: 'videoinput' } as const;
// How long a phone can need to give a device back after a call
const COMES_BACK_MS = 1000;

/**
 * What the browser is asked for. 640 by 360 is the size that the media server was measured with (design 7.1), and the film of a
 * recording needs no larger camera (`isLimited`)
 */
function wanted(kind: RoomDeviceKind, id: string | null, isExact: boolean, isLimited = true): MediaStreamConstraints {
  const device = id === null ? {} : { deviceId: isExact ? { exact: id } : { ideal: id } };
  return kind === 'microphone'
    ? { audio: { ...device, echoCancellation: true, noiseSuppression: true, autoGainControl: true } }
    : {
        video: {
          ...device,
          ...(id === null ? { facingMode: 'user' } : {}),
          width: { ideal: 640, ...(isLimited && { max: 1280 }) },
          height: { ideal: 360, ...(isLimited && { max: 720 }) },
          frameRate: { ideal: 24 },
        },
      };
}

/**
 * Whether the camera has only pictures over the limit of `wanted`
 */
function isTooLarge(error: unknown): boolean {
  const { constraint } = (error ?? {}) as Partial<OverconstrainedError>;
  return constraint === 'width' || constraint === 'height';
}

async function permissionOf(kind: RoomDeviceKind): Promise<PermissionState | null> {
  try {
    return (await navigator.permissions.query({ name: kind as PermissionName })).state;
  } catch {
    // Not every browser answers for a camera
    return null;
  }
}

async function problemOf(kind: RoomDeviceKind, error: unknown): Promise<DeviceProblem> {
  const { name = '', message = '' } = (error ?? {}) as Partial<DOMException>;
  switch (name) {
    case 'NotAllowedError':
    case 'SecurityError':
      if (/system/i.test(message)) {
        return 'system';
      }
      return (await permissionOf(kind)) === 'prompt' ? 'dismissed' : 'refused';
    case 'NotFoundError':
    case 'OverconstrainedError':
      return 'none';
    case 'NotReadableError':
    case 'AbortError':
      return 'busy';
    default:
      return 'other';
  }
}

interface Meter {
  read: () => number;
  stop: () => void;
}

function meterOf(track: MediaStreamTrack): Meter | null {
  try {
    const context = new AudioContext();
    const ear = context.createAnalyser();
    ear.fftSize = 1024;
    context.createMediaStreamSource(new MediaStream([track])).connect(ear);
    const data = new Float32Array(ear.fftSize);
    return {
      read: () => {
        if (context.state !== 'running') {
          // A call that came in stops it
          void context.resume().catch(() => undefined);
        }
        ear.getFloatTimeDomainData(data);
        const loud = Math.sqrt(data.reduce((sum, one) => sum + one * one, 0) / data.length);
        // From -60 dB (0) to -10 dB (1)
        return Math.min(1, Math.max(0, (20 * Math.log10(loud || 1e-6) + 60) / 50));
      },
      stop: () => void context.close().catch(() => undefined),
    };
  } catch {
    // No level then, and the microphone works
    return null;
  }
}

export class RoomDevices extends Watched<RoomDevicesState> {
  #meter: Meter | null = null;
  /**
   * The room gets a copy of the microphone: a person who is muted is still heard here, to read "You are muted"
   */
  #copy: MediaStreamTrack | null = null;
  #isHushed = false;
  #isGated = false;
  // The last press wins: an answer of the browser that comes after "off" is thrown away
  readonly #presses: Record<RoomDeviceKind, number> = { microphone: 0, camera: 0 };
  // It was on, and the system took it while the page was away: a call, another application (design 6, 9). Only then does it come back by
  // itself, and only when the device was there the whole time: a headset that somebody pulled out stays off
  readonly #takenAway: Record<RoomDeviceKind, boolean> = { microphone: false, camera: false };
  // The person chose it in the list since the page opened: this one, and no other. For `ideal`, a browser can give another device. One that
  // is remembered from another day can be gone, and then any device is good
  readonly #picked: Record<RoomDeviceKind, string | null> = { microphone: null, camera: null };
  // The piece of hardware behind the id: "default" can be another one a moment later
  readonly #hardware: Partial<Record<RoomDeviceKind, string | undefined>> = {};

  constructor() {
    const kept = readKept();
    super({
      microphone: { ...NONE, chosen: kept.microphone?.id ?? null },
      camera: { ...NONE, chosen: kept.camera?.id ?? null },
    });
  }

  /**
   * Follows the devices that come and go, and takes back what the system took away. Returns the stop
   */
  readonly start = (): (() => void) => {
    const media = navigator.mediaDevices as MediaDevices | undefined;
    const list = () => void this.#list();
    let timer: ReturnType<typeof setTimeout> | undefined;
    const back = () => {
      clearTimeout(timer);
      if (document.visibilityState === 'visible') {
        // The phone gives them back by itself most of the time
        timer = setTimeout(() => void this.#takeBack(), COMES_BACK_MS);
      }
    };
    media?.addEventListener('devicechange', list);
    document.addEventListener('visibilitychange', back);
    return () => {
      clearTimeout(timer);
      media?.removeEventListener('devicechange', list);
      document.removeEventListener('visibilitychange', back);
    };
  };

  /**
   * What the room sends now. Null: nothing
   */
  outgoing(kind: RoomDeviceKind): MediaStreamTrack | null {
    const { on, track } = this.getState()[kind];
    return on ? (kind === 'microphone' ? this.#copy : track) : null;
  }

  /**
   * Nobody hears the microphone, also when it is on or comes on: the page says first that the person is connected again (#1934)
   */
  hush(isHushed: boolean): void {
    this.#isHushed = isHushed;
    this.#opensCopy(this.getState().microphone.on);
  }

  /**
   * This person took back a yes, and the recorder has not confirmed it yet (#1939): silence, and a black picture, whatever they turn on
   */
  gate(isClosed: boolean): void {
    this.#isGated = isClosed;
    const { microphone, camera } = this.getState();
    this.#opensCopy(microphone.on);
    if (camera.track !== null) {
      camera.track.enabled = !isClosed;
    }
  }

  #opensCopy(isOpen: boolean): void {
    if (this.#copy !== null) {
      this.#copy.enabled = isOpen && !this.#isHushed && !this.#isGated;
    }
  }

  /**
   * How loud the microphone is now, from 0 to 1. Not in the state: a bar reads it for each picture, and no component renders for it
   */
  readonly level = (): number => this.#meter?.read() ?? 0;

  /**
   * Turns on what this person had on the last time, and only what the browser gives without a question
   */
  async turnOnAsBefore(isWanted: (kind: RoomDeviceKind) => boolean): Promise<void> {
    const kept = readKept();
    // One after the other: a phone can lose the first question when a second one comes
    for (const kind of ROOM_DEVICE_KINDS) {
      if (kept[kind]?.off === false && (await permissionOf(kind)) === 'granted' && isWanted(kind) && !this.getState()[kind].on) {
        await this.turnOn(kind);
      }
    }
  }

  /**
   * The door remembers it when the person chose it (`isChoice`). `isSame`: this device, and never another one in its place
   */
  async turnOn(
    kind: RoomDeviceKind,
    id: string | null = this.getState()[kind].chosen,
    { isChoice = true, isSame = false } = {},
  ): Promise<boolean> {
    const before = this.getState()[kind];
    const press = (this.#presses[kind] += 1);
    this.#takenAway[kind] = false;
    if (kind === 'microphone' && before.track?.readyState === 'live' && !before.held && id === before.chosen) {
      // It is open already, and it was not sent
      this.#opensCopy(true);
      this.#change(kind, { on: true, asking: false, problem: null });
      if (isChoice) {
        this.#keep(kind);
      }
      return true;
    }
    this.#change(kind, { asking: true, problem: null });
    if (kind === 'camera') {
      // Some systems give a camera to one track at a time
      this.#change(kind, { ...OFF, asking: true });
      before.track?.stop();
    }
    const isPicked = id !== null && id === this.#picked[kind];
    try {
      const media = navigator.mediaDevices as MediaDevices | undefined;
      if (media === undefined) {
        throw new Error('No media devices');
      }
      let stream: MediaStream;
      try {
        stream = await media.getUserMedia(wanted(kind, id, isSame || isPicked));
      } catch (error) {
        if (!isTooLarge(error)) {
          throw error;
        }
        // A large picture is better than none
        stream = await media.getUserMedia(wanted(kind, id, isSame || isPicked, false));
      }
      const [track] = stream.getTracks();
      if (track === undefined) {
        throw new Error('No track');
      }
      if (press !== this.#presses[kind]) {
        track.stop();
        return false;
      }
      if (isSame && (track.getSettings().groupId || undefined) !== this.#hardware[kind]) {
        track.stop();
        throw new DOMException('Another device', 'NotFoundError');
      }
      this.#take(kind, track, track.getSettings().deviceId ?? id);
      if (kind === 'microphone') {
        before.track?.stop();
      }
      if (isChoice) {
        this.#keep(kind);
      }
      await this.#list();
      return true;
    } catch (error) {
      let problem = await problemOf(kind, error);
      if (press === this.#presses[kind]) {
        if (problem === 'none' && isPicked) {
          // This one is gone. "Try again" takes another one
          problem = 'gone';
          this.#picked[kind] = null;
        }
        const name = before.choices.find((one) => one.id === id)?.label ?? null;
        if (kind === 'microphone') {
          this.#closeMicrophone();
        }
        this.#change(kind, { ...OFF, problem, name });
      }
      return false;
    }
  }

  /**
   * At the door, off gives the device back. In the room (`keepsOpen`), the microphone stays open and nothing of it is sent. The door
   * remembers what the person chose, and not what the page did for them (`isChoice`)
   */
  turnOff(kind: RoomDeviceKind, { keepsOpen = false, isChoice = true } = {}): void {
    this.#presses[kind] += 1;
    this.#takenAway[kind] = false;
    if (keepsOpen && kind === 'microphone' && this.getState().microphone.track !== null) {
      // Silent from this moment on, also while the connection still does something else
      this.#opensCopy(false);
      this.#change(kind, { on: false, asking: false });
    } else {
      this.#close(kind);
    }
    if (isChoice) {
      this.#keep(kind);
    }
  }

  /**
   * Another device. One that is off stays off: it is the one of the next "on"
   */
  choose(kind: RoomDeviceKind, id: string): void {
    this.#picked[kind] = id;
    if (this.getState()[kind].on) {
      void this.turnOn(kind, id);
      return;
    }
    this.turnOff(kind);
    this.#change(kind, { chosen: id });
    this.#keep(kind);
  }

  /**
   * What is on now stays on, and what is off stays off: an answer of the browser that comes later is thrown away
   */
  stopAsking(): void {
    ROOM_DEVICE_KINDS.filter((kind) => this.getState()[kind].asking).forEach((kind) => {
      this.#presses[kind] += 1;
      this.#change(kind, { asking: false });
    });
  }

  /**
   * Gives both back at the end. What the person had on stays remembered
   */
  stop(): void {
    ROOM_DEVICE_KINDS.forEach((kind) => {
      this.#presses[kind] += 1;
      this.#takenAway[kind] = false;
      this.#close(kind);
    });
  }

  #close(kind: RoomDeviceKind): void {
    const { track } = this.getState()[kind];
    if (kind === 'microphone') {
      this.#closeMicrophone();
    }
    this.#change(kind, { ...OFF, problem: null });
    track?.stop();
  }

  #closeMicrophone(): void {
    this.getState().microphone.track?.stop();
    this.#copy?.stop();
    this.#copy = null;
    this.#meter?.stop();
    this.#meter = null;
  }

  #take(kind: RoomDeviceKind, track: MediaStreamTrack, chosen: string | null): void {
    const isNow = (): boolean => this.getState()[kind].track === track;
    this.#hardware[kind] = track.getSettings().groupId || undefined;
    track.addEventListener('ended', () => {
      if (isNow()) {
        const wasOn = this.getState()[kind].on;
        this.#close(kind);
        if (!wasOn) {
          // It is off, and the next "on" asks for a device. No "Try again" here: it would turn on what was off
          return;
        }
        this.#takenAway[kind] = document.visibilityState === 'hidden';
        // The page says that it is gone, and "Try again" takes another one
        this.#picked[kind] = null;
        this.#change(kind, { problem: 'gone', name: track.label || null });
        void this.#list();
      }
    });
    track.addEventListener('mute', () => isNow() && this.#change(kind, { held: true }));
    track.addEventListener('unmute', () => isNow() && this.#change(kind, { held: false }));
    if (kind === 'microphone') {
      const copy = this.#copy;
      this.#copy = track.clone();
      this.#opensCopy(true);
      this.#meter?.stop();
      this.#meter = meterOf(track);
      copy?.stop();
    } else {
      track.enabled = !this.#isGated;
    }
    this.#change(kind, { on: true, asking: false, held: false, problem: null, track, chosen, name: track.label || null });
  }

  readonly #takeBack = async (): Promise<void> => {
    if (ROOM_DEVICE_KINDS.some((kind) => this.#takenAway[kind])) {
      await this.#list();
    }
    if (document.visibilityState !== 'visible') {
      return;
    }
    ROOM_DEVICE_KINDS.forEach((kind) => {
      const { on, held, asking, chosen } = this.getState()[kind];
      // Without the name of the device, nobody knows that the next one is the same
      if (!asking && chosen !== null && ((on && held) || this.#takenAway[kind])) {
        void this.turnOn(kind, chosen, { isChoice: false, isSame: true });
      }
    });
  };

  #change(kind: RoomDeviceKind, change: Partial<RoomDevice>): void {
    this.set({ [kind]: { ...this.getState()[kind], ...change } });
  }

  #keep(kind: RoomDeviceKind): void {
    const { chosen, on } = this.getState()[kind];
    try {
      const kept: KeptDevices = { ...readKept(), [kind]: { id: chosen, off: !on } };
      localStorage.setItem(ROOM_DEVICES_KEY, JSON.stringify(kept));
    } catch {
      // A browser without storage remembers nothing
    }
  }

  async #list(): Promise<void> {
    const media = navigator.mediaDevices as MediaDevices | undefined;
    const all = (await media?.enumerateDevices().catch(() => [])) ?? [];
    // Without a permission some browsers give no ids: then the list does not say what is there
    const isTold = all.some((one) => one.deviceId !== '');
    ROOM_DEVICE_KINDS.forEach((kind) => {
      if (
        isTold &&
        !all.some((one) => one.deviceId === this.getState()[kind].chosen && (one.groupId || undefined) === this.#hardware[kind])
      ) {
        this.#takenAway[kind] = false;
      }
      // Without a permission, a device has no name to show
      const choices = all
        .filter((one) => one.kind === MEDIA_KIND[kind] && one.deviceId !== '' && one.label !== '')
        .map((one) => ({ id: one.deviceId, label: one.label }));
      this.#change(kind, { choices });
    });
  }
}
