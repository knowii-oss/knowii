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

  describe('with a weak line', () => {
    const picture = (cuid: string, width: number, room: InstanceType<typeof client.FalseRoom>) => {
      const attachedElements: unknown[] = [];
      const track = {
        attachedElements,
        attach: vi.fn((to: unknown) => (attachedElements.push(to), to)),
        detach: vi.fn((from: unknown) => attachedElements.splice(attachedElements.indexOf(from), 1)),
        isMuted: false,
      };
      const one = {
        identity: cuid,
        isLocal: false,
        attributes: {},
        isSpeaking: false,
        getTrackPublication: () => ({ track, isMuted: false }),
        videoTrackPublications: new Map([['camera', { track }]]),
      };
      room.remoteParticipants.set(cuid, one as never);
      const frames = { totalVideoFrames: 0 };
      const element = Object.assign(document.createElement('video'), { getVideoPlaybackQuality: () => frames });
      Object.defineProperties(element, { clientWidth: { value: width }, clientHeight: { value: 100 } });
      return { track, element, frames };
    };
    const stopped = (connection: { getState: () => { people: readonly { cuid: string; stopped: boolean }[] } }) =>
      connection
        .getState()
        .people.filter((one) => one.stopped)
        .map((one) => one.cuid);

    it('takes the small pictures out of their elements first, and never asks the client to turn one on', async () => {
      const { connection, room } = await connected();
      const [small, large] = [picture('b', 100, room), picture('c', 600, room)];
      connection.show('b', 'camera', small.element);
      connection.show('c', 'camera', large.element);
      connection.stops('small');
      expect(small.track.detach).toHaveBeenCalledExactlyOnceWith(small.element);
      expect(large.track.detach).not.toHaveBeenCalled();
      expect(stopped(connection)).toEqual(['b']);
      connection.stops('people');
      expect(stopped(connection)).toEqual(['b', 'c']);
      connection.stops('nothing');
      expect(small.track.attach).toHaveBeenCalledTimes(2);
      expect(stopped(connection)).toEqual([]);
    });

    it('says that a picture stopped when it stands still, and not in a page that nobody sees', async () => {
      vi.useFakeTimers();
      onTestFinished(() => void vi.useRealTimers());
      const { connection, room } = await connected();
      const one = picture('b', 100, room);
      connection.show('b', 'camera', one.element);
      const passes = async (seconds: number, each: number) => {
        for (let second = 0; second < seconds; second += 1) {
          one.frames.totalVideoFrames += each;
          await vi.advanceTimersByTimeAsync(1000);
        }
        return stopped(connection);
      };
      expect(await passes(4, 20)).toEqual([]);
      const hidden = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden');
      expect(await passes(10, 0)).toEqual([]);
      hidden.mockRestore();
      expect(await passes(4, 0)).toEqual(['b']);
      expect(await passes(3, 20)).toEqual([]);
    });

    it('sends no camera when everything stops, and says so on the own picture', async () => {
      const { connection, room } = await connected();
      const mine = {
        isUpstreamPaused: false,
        mediaStreamTrack: { muted: false },
        pauseUpstream: vi.fn<() => Promise<void>>(() => Promise.resolve(void (mine.isUpstreamPaused = true))),
        resumeUpstream: vi.fn<() => Promise<void>>(() => Promise.resolve(void (mine.isUpstreamPaused = false))),
      };
      Object.assign(room.localParticipant, { getTrackPublication: () => ({ track: mine, isMuted: false }) });
      connection.stops('screen');
      expect(mine.pauseUpstream).not.toHaveBeenCalled();
      connection.stops('own');
      expect(mine.pauseUpstream).toHaveBeenCalledOnce();
      expect(stopped(connection)).toEqual(['ada']);
      connection.stops('nothing');
      expect(mine.resumeUpstream).toHaveBeenCalledOnce();
      // Another program took the camera, and the client pauses it: this page does not send it again
      await mine.pauseUpstream();
      connection.stops('small');
      expect(mine.resumeUpstream).toHaveBeenCalledOnce();
    });

    it('tells the client once that nobody sees a picture that never had an element, or it comes all the time', async () => {
      vi.useFakeTimers();
      onTestFinished(() => void vi.useRealTimers());
      const { connection, room } = await connected();
      const [seen, unseen] = [picture('b', 100, room), picture('c', 100, room)];
      connection.show('b', 'camera', seen.element);
      await vi.advanceTimersByTimeAsync(3000);
      expect(seen.track.detach).not.toHaveBeenCalled();
      expect(unseen.track.attach).toHaveBeenCalledOnce();
      expect(unseen.track.attachedElements).toEqual([]);
      // While everything is stopped, a new picture is refused too
      connection.stops('own');
      const late = picture('d', 100, room);
      connection.show('d', 'camera', late.element);
      await vi.advanceTimersByTimeAsync(3000);
      expect(late.track.attach).toHaveBeenCalledOnce();
      expect(late.track.attach.mock.lastCall?.[0]).not.toBe(late.element);
      expect(late.track.attachedElements).toEqual([]);
    });

    it('says how much of the worst voice the browser invented since the last question, without the silence', async () => {
      const { connection, room } = await connected();
      const voice = () => {
        const heard = { type: 'inbound-rtp', totalSamplesReceived: 480_000, concealedSamples: 90_000, silentConcealedSamples: 0 };
        const getRTCStatsReport = vi.fn(() => Promise.resolve(new Map([['a', heard]])));
        room.emit('trackSubscribed', { kind: 'audio', attach: () => document.createElement('audio'), getRTCStatsReport });
        return { heard, getRTCStatsReport };
      };
      const [whole, broken] = [voice(), voice()];
      // What was before says nothing about now
      expect(await connection.invented()).toBe(0);
      whole.heard.totalSamplesReceived += 48_000;
      broken.heard.totalSamplesReceived += 48_000;
      broken.heard.concealedSamples += 24_000;
      broken.heard.silentConcealedSamples += 4800;
      expect(await connection.invented()).toBeCloseTo(0.4);
      expect(await connection.invented()).toBe(0);
      broken.getRTCStatsReport.mockRejectedValue(new Error('It is gone'));
      expect(await connection.invented()).toBe(0);
    });
  });

  it('leaves the client no try of its own', async () => {
    const { room } = await connected();
    expect(room.options.reconnectPolicy.nextRetryDelayInMs()).toBeNull();
  });
});
