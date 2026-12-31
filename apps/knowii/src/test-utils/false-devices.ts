import { vi } from 'vitest';

type Kind = 'microphone' | 'camera';

/**
 * A track without a browser. `emit` plays what the system does with it: `ended`, `mute`, `unmute`, `configurationchange`
 */
export type FalseTrack = MediaStreamTrack & { emit: (event: 'ended' | 'mute' | 'unmute' | 'configurationchange') => void };

let count = 0;

export function falseTrack(kind: Kind, deviceId = `${kind}-1`, label = `The ${kind}`, groupId = ''): FalseTrack {
  const listeners = new Map<string, Set<() => void>>();
  const track = {
    id: `track-${(count += 1)}`,
    kind: kind === 'microphone' ? 'audio' : 'video',
    label,
    readyState: 'live' as MediaStreamTrackState,
    enabled: true,
    getSettings: () => ({ deviceId, groupId }),
    // As a browser: a stop by the page tells nobody
    stop: () => {
      track.readyState = 'ended';
    },
    clone: () => falseTrack(kind, deviceId, label, groupId),
    addEventListener: (event: string, listener: () => void) => {
      listeners.set(event, (listeners.get(event) ?? new Set()).add(listener));
    },
    removeEventListener: (event: string, listener: () => void) => listeners.get(event)?.delete(listener),
    emit: (event: string) => {
      if (event === 'ended') {
        track.readyState = 'ended';
      }
      listeners.get(event)?.forEach((listener) => listener());
    },
  };
  return track as unknown as FalseTrack;
}

/**
 * The devices of a browser. `refuses` gives the error of the next questions, `permission` what the browser says about its question
 */
export class FalseMediaDevices {
  readonly tracks: FalseTrack[] = [];
  readonly asked: MediaStreamConstraints[] = [];
  refuses: Partial<Record<Kind, DOMException>> = {};
  permission: PermissionState | null = 'granted';
  /**
   * The camera has no picture under a limit
   */
  isLarge = false;
  /**
   * Holds the answers of the browser back until it is called
   */
  #release: (() => void) | null = null;
  #waits: Promise<void> = Promise.resolve();
  devices: { kind: string; deviceId: string; label: string; groupId?: string }[] = [
    { kind: 'audioinput', deviceId: 'microphone-1', label: 'The microphone' },
    { kind: 'videoinput', deviceId: 'camera-1', label: 'The camera' },
  ];
  readonly #listeners = new Set<() => void>();
  /**
   * What the person chose in the question "Which screen?" of the browser, each time. Null: a browser that cannot share
   */
  shared: FalseTrack[][] | null = [];
  refusesScreen: DOMException | null = null;
  hasScreenSound = false;

  get screens(): FalseTrack[] {
    return (this.shared ?? []).flat();
  }

  holdBack(): () => void {
    this.#waits = new Promise((done) => (this.#release = done));
    return () => this.#release?.();
  }

  changed(): void {
    this.#listeners.forEach((listener) => listener());
  }

  live(kind: Kind): FalseTrack[] {
    return this.tracks.filter((one) => one.kind === (kind === 'microphone' ? 'audio' : 'video') && one.readyState === 'live');
  }

  install(): this {
    const mediaDevices = {
      getUserMedia: async (constraints: MediaStreamConstraints) => {
        this.asked.push(constraints);
        const kind: Kind = constraints.audio ? 'microphone' : 'camera';
        await this.#waits;
        const error = this.refuses[kind];
        if (error) {
          throw error;
        }
        const { width } = (constraints.video ?? {}) as { width?: { max?: number } };
        if (this.isLarge && width?.max !== undefined) {
          throw Object.assign(deviceError('OverconstrainedError'), { constraint: 'width' });
        }
        const wanted = (constraints.audio ?? constraints.video) as { deviceId?: { ideal?: string; exact?: string } };
        const { exact, ideal } = wanted.deviceId ?? {};
        if (exact !== undefined && !this.devices.some((one) => one.deviceId === exact)) {
          throw deviceError('OverconstrainedError');
        }
        const device =
          this.devices.find((one) => one.deviceId === (exact ?? ideal)) ??
          this.devices.find((one) => one.kind === (kind === 'microphone' ? 'audioinput' : 'videoinput'));
        const track = falseTrack(kind, device?.deviceId, device?.label, device?.groupId);
        this.tracks.push(track);
        return { getTracks: () => [track] };
      },
      ...(this.shared !== null && {
        getDisplayMedia: async () => {
          await this.#waits;
          if (this.refusesScreen) {
            throw this.refusesScreen;
          }
          const tracks = [falseTrack('camera', 'screen'), ...(this.hasScreenSound ? [falseTrack('microphone', 'screen-sound')] : [])];
          this.shared?.push(tracks);
          return {
            getTracks: () => tracks,
            getVideoTracks: () => tracks.filter((one) => one.kind === 'video'),
            getAudioTracks: () => tracks.filter((one) => one.kind === 'audio'),
          };
        },
      }),
      enumerateDevices: async () => this.devices,
      addEventListener: (_event: string, listener: () => void) => this.#listeners.add(listener),
      removeEventListener: (_event: string, listener: () => void) => this.#listeners.delete(listener),
    };
    vi.stubGlobal('navigator', {
      userAgent: 'Mozilla/5.0 Chrome/140.0',
      maxTouchPoints: 0,
      onLine: true,
      language: 'en',
      platform: 'Linux',
      mediaDevices,
      permissions: {
        query: async () => {
          if (this.permission === null) {
            throw new TypeError('Not known here');
          }
          return { state: this.permission };
        },
      },
    });
    return this;
  }
}

export const deviceError = (name: string, message = ''): DOMException => new DOMException(message, name);
