import { beforeEach, describe, expect, it, vi } from 'vitest';
import { falseTrack } from '@/test-utils/false-devices';

// The rest of the real connection is held by the contract, with a real media server (tools/test/rooms.sh). Here is what no other person in
// a room can see: how a picture goes out, and what the client is not left to do by itself
const client = vi.hoisted(() => {
  class FalseRoom {
    static last: FalseRoom;
    readonly listeners = new Map<string, ((...given: unknown[]) => void)[]>();
    state = 'disconnected';
    canPlaybackAudio = true;
    readonly remoteParticipants = new Map();
    readonly localParticipant = {
      identity: 'ada',
      isLocal: true,
      permissions: { canPublish: true, canPublishSources: [] },
      getTrackPublication: () => undefined,
      publishTrack: vi.fn<(...given: unknown[]) => Promise<void>>(() => Promise.resolve()),
    };
    constructor(readonly options: { publishDefaults: Record<string, unknown> }) {
      FalseRoom.last = this;
    }
    on(event: string, listener: (...given: unknown[]) => void): this {
      this.listeners.set(event, [...(this.listeners.get(event) ?? []), listener]);
      return this;
    }
    once = this.on;
    emit(event: string, ...given: unknown[]): void {
      this.listeners.get(event)?.forEach((listener) => listener(...given));
    }
    connect = async () => {
      this.state = 'connected';
    };
    disconnect = vi.fn<(stopsTracks?: boolean) => Promise<void>>(() => {
      this.state = 'disconnected';
      this.emit('disconnected', 1);
      return Promise.resolve();
    });
  }
  return { FalseRoom };
});

vi.mock('livekit-client', async (original) => ({ ...(await original<object>()), Room: client.FalseRoom }));

const { LiveKitConnection } = await import('./livekit-connection');

async function connected() {
  const connection = new LiveKitConnection();
  await connection.connect({ url: 'wss://rooms.test', token: 'a.b.c' });
  return { connection, room: client.FalseRoom.last };
}

describe('the real connection (#1934)', () => {
  beforeEach(() => vi.clearAllMocks());

  it('sends a shared screen in one full size, with fewer pictures before smaller ones, and its sound as it is', async () => {
    const { connection, room } = await connected();
    const { publishTrack } = room.localParticipant;
    const [picture, sound] = [falseTrack('camera'), falseTrack('microphone')];
    await connection.send('screen', picture);
    await connection.send('screen-sound', sound);
    expect(publishTrack.mock.calls).toEqual([
      [
        picture,
        {
          source: 'screen_share',
          simulcast: false,
          degradationPreference: 'maintain-resolution',
          screenShareEncoding: { maxBitrate: 2_500_000, maxFramerate: 15, priority: 'medium' },
        },
      ],
      [sound, { source: 'screen_share_audio', dtx: false, audioPreset: { maxBitrate: 64_000 } }],
    ]);
  });

  it('sends a camera in two sizes', async () => {
    const { connection, room } = await connected();
    await connection.send('camera', falseTrack('camera'));
    expect(room.localParticipant.publishTrack.mock.lastCall?.[1]).toEqual({ source: 'camera' });
    expect(room.options.publishDefaults).toMatchObject({ simulcast: true, videoSimulcastLayers: [{ width: 320, height: 180 }] });
  });

  it('goes on with the same connection, and closes when the client would make a new one by itself', async () => {
    const { connection, room } = await connected();
    room.emit('connectionStateChanged', 'signalReconnecting');
    expect(connection.getState().status).toBe('again');
    room.emit('connectionStateChanged', 'connected');
    expect(connection.getState().status).toBe('open');
    expect(room.disconnect).not.toHaveBeenCalled();

    const seen: unknown[] = [];
    connection.subscribe(() => seen.push(connection.getState().status));
    room.emit('connectionStateChanged', 'reconnecting');
    room.emit('reconnecting');
    expect(room.disconnect).toHaveBeenCalledExactlyOnceWith(false);
    expect(connection.getState()).toMatchObject({ status: 'closed', closed: 'lost', people: [] });
    expect(seen).toEqual(['again', 'closed']);
  });
});
