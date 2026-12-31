import { beforeEach, describe, expect, it, onTestFinished, vi } from 'vitest';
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
      attributes: {},
      permissions: { canPublish: true, canPublishSources: [] as number[] },
      getTrackPublication: () => undefined,
      publishTrack: vi.fn<(...given: unknown[]) => Promise<void>>(() => Promise.resolve()),
    };
    constructor(
      readonly options: { publishDefaults: Record<string, unknown>; reconnectPolicy: { nextRetryDelayInMs: () => number | null } },
    ) {
      FalseRoom.last = this;
    }
    on(event: string, listener: (...given: unknown[]) => void): this {
      this.listeners.set(event, [...(this.listeners.get(event) ?? []), listener]);
      return this;
    }
    once = this.on;
    off = () => this;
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

  it('says at once what our server writes on the room (#1939)', async () => {
    const { connection, room } = await connected();
    expect(connection.getState().mark).toBe('');
    Object.assign(room, { metadata: 'a mark' });
    room.emit('roomMetadataChanged');
    expect(connection.getState().mark).toBe('a mark');
  });

  it('says since when a hand is up, as our server writes it (#1935)', async () => {
    const { connection, room } = await connected();
    const hand = () => connection.getState().people[0]?.hand;
    expect(hand()).toBeNull();
    Object.assign(room.localParticipant.attributes, { hand: '1767000000001' });
    room.emit('participantAttributesChanged');
    expect(hand()).toBe(1_767_000_000_001);
  });

  it('sends a camera in two sizes', async () => {
    const { connection, room } = await connected();
    await connection.send('camera', falseTrack('camera'));
    expect(room.localParticipant.publishTrack.mock.lastCall?.[1]).toEqual({ source: 'camera' });
    expect(room.options.publishDefaults).toMatchObject({ simulcast: true, videoSimulcastLayers: [{ width: 320, height: 180 }] });
  });

  it('sends a camera whose right comes after 7 seconds', async () => {
    vi.useFakeTimers();
    onTestFinished(() => void vi.useRealTimers());
    const { connection, room } = await connected();
    const { localParticipant: me } = room;
    const MICROPHONE = 2;
    me.permissions.canPublishSources = [MICROPHONE];
    const isOut = connection.send('camera', falseTrack('camera'));
    await vi.advanceTimersByTimeAsync(7000);
    expect(me.publishTrack).not.toHaveBeenCalled();
    me.permissions.canPublishSources = [];
    room.emit('participantPermissionsChanged');
    await isOut;
    expect(me.publishTrack).toHaveBeenCalledOnce();
  });

  it.each(['signalReconnecting', 'reconnecting'])('closes when it breaks, in the same moment: %s', async (state) => {
    const { connection, room } = await connected();
    const seen: unknown[] = [];
    connection.subscribe(() => seen.push(connection.getState().status));
    room.emit('connectionStateChanged', state);
    expect(room.disconnect).toHaveBeenCalledExactlyOnceWith(false);
    expect(connection.getState()).toMatchObject({ status: 'closed', closed: 'lost', people: [] });
    expect(seen).toEqual(['closed']);
  });

  it('leaves the client no try of its own', async () => {
    const { room } = await connected();
    expect(room.options.reconnectPolicy.nextRetryDelayInMs()).toBeNull();
  });
});
