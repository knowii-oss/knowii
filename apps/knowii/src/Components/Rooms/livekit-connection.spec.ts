import { beforeEach, describe, expect, it, onTestFinished, vi } from 'vitest';
import { falseTrack } from '@/test-utils/false-devices';
import { GOOD_LINE } from './connection';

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
const { ConnectionError } = await import('livekit-client');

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
        // The client has the word "screen_share" for a shared screen
        getTrackPublication: (source: string) => (source === 'camera' || one.shares ? { track, isMuted: false } : undefined),
        videoTrackPublications: new Map([['camera', { track }]]),
        shares: false,
      };
      room.remoteParticipants.set(cuid, one as never);
      const frames = { totalVideoFrames: 0 };
      const element = Object.assign(document.createElement('video'), { getVideoPlaybackQuality: () => frames });
      Object.defineProperties(element, { clientWidth: { value: width }, clientHeight: { value: 100 } });
      return { track, element, frames, one };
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

    it('keeps the largest of the others, and the one who speaks between two that are as large', async () => {
      vi.useFakeTimers();
      onTestFinished(() => void vi.useRealTimers());
      const { connection, room } = await connected();
      const [ben, cem] = [picture('b', 300, room), picture('c', 300, room)];
      // The own picture is larger, and stops last
      const mine = picture('ada', 900, room);
      room.remoteParticipants.delete('ada');
      connection.show('ada', 'camera', mine.element);
      connection.show('b', 'camera', ben.element);
      connection.show('c', 'camera', cem.element);
      ben.one.isSpeaking = true;
      connection.stops('small');
      expect(stopped(connection)).toEqual(['c']);
      ben.one.isSpeaking = false;
      cem.one.isSpeaking = true;
      room.emit('activeSpeakersChanged');
      for (let second = 0; second < 3; second += 1) {
        ben.frames.totalVideoFrames += 20;
        await vi.advanceTimersByTimeAsync(1000);
      }
      expect(cem.track.attach).toHaveBeenLastCalledWith(cem.element);
      expect(ben.track.detach).toHaveBeenCalledWith(ben.element);
      expect(stopped(connection)).toEqual(['b']);
    });

    it('stops a shared screen after the people', async () => {
      const { connection, room } = await connected();
      const shared = picture('b', 900, room);
      shared.one.shares = true;
      connection.show('b', 'screen', shared.element);
      connection.stops('people');
      expect(shared.track.detach).not.toHaveBeenCalled();
      connection.stops('screen');
      expect(shared.track.detach).toHaveBeenCalledExactlyOnceWith(shared.element);
    });

    it('does not say that a picture stopped when the camera is off', async () => {
      const { connection, room } = await connected();
      const ben = picture('b', 300, room);
      ben.one.getTrackPublication = () => undefined;
      connection.stops('people');
      expect(stopped(connection)).toEqual([]);
    });

    it('says that a picture stopped when it stands still, and not in a page that nobody sees', async () => {
      vi.useFakeTimers();
      onTestFinished(() => void vi.useRealTimers());
      const { connection, room } = await connected();
      const one = picture('b', 100, room);
      const hides = connection.show('b', 'camera', one.element);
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
      // A new picture of the same person begins as a new one
      expect(await passes(4, 0)).toEqual(['b']);
      hides();
      room.remoteParticipants.delete('b');
      expect(await passes(1, 0)).toEqual([]);
      const next = picture('b', 100, room);
      connection.show('b', 'camera', next.element);
      expect(await passes(1, 0)).toEqual([]);
      // And nothing asks after the end
      room.emit('disconnected', 1);
      expect(vi.getTimerCount()).toBe(0);
    });

    it('counts the pictures itself where the browser says 0 for a person in a call (Firefox), and judges nothing where it cannot', async () => {
      vi.useFakeTimers();
      onTestFinished(() => void vi.useRealTimers());
      const { connection, room } = await connected();
      const [counted, unknown] = [picture('b', 100, room), picture('c', 100, room)];
      const waiting: { next?: () => void } = {};
      const cancelVideoFrameCallback = vi.fn<(id: number) => void>();
      Object.assign(counted.element, {
        requestVideoFrameCallback: (then: () => void) => {
          waiting.next = then;
          return 7;
        },
        cancelVideoFrameCallback,
      });
      const hides = connection.show('b', 'camera', counted.element);
      connection.show('c', 'camera', unknown.element);
      const passes = async (seconds: number, each: number) => {
        for (let second = 0; second < seconds; second += 1) {
          Array.from({ length: each }).forEach(() => waiting.next?.());
          await vi.advanceTimersByTimeAsync(1000);
        }
        return stopped(connection);
      };
      expect(await passes(6, 20)).toEqual([]);
      expect(await passes(4, 0)).toEqual(['b']);
      expect(await passes(3, 20)).toEqual([]);
      hides();
      expect(cancelVideoFrameCallback).toHaveBeenCalledExactlyOnceWith(7);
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
      // It took the camera while this page held it back: the client sends it when it is there again
      await mine.resumeUpstream();
      mine.resumeUpstream.mockClear();
      connection.stops('own');
      await Promise.resolve();
      mine.mediaStreamTrack.muted = true;
      connection.stops('nothing');
      expect(mine.resumeUpstream).not.toHaveBeenCalled();
    });

    it('holds back a camera that comes on while everything is stopped', async () => {
      vi.useFakeTimers();
      onTestFinished(() => void vi.useRealTimers());
      const { connection, room } = await connected();
      connection.stops('own');
      const mine = { isUpstreamPaused: false, pauseUpstream: vi.fn(() => Promise.resolve()) };
      Object.assign(room.localParticipant, { getTrackPublication: () => ({ track: mine, isMuted: false }) });
      await vi.advanceTimersByTimeAsync(1000);
      expect(mine.pauseUpstream).toHaveBeenCalled();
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

    describe('says how much of the worst voice the browser invented since the last question', () => {
      type Heard = { voice: number; packets: number; lost: number };
      /**
       * Each of these people sends a voice and a picture. `second` is what came of each of them since the last question, and how long a
       * packet takes to the media server and back
       */
      const world = async (...cuids: string[]) => {
        const { connection, room } = await connected();
        const way = {
          type: 'candidate-pair',
          id: 'p',
          nominated: true,
          bytesReceived: 0,
          responsesReceived: 0,
          currentRoundTripTime: 0.03,
        };
        let last = GOOD_LINE;
        const people = cuids.map((cuid) => {
          const voice = {
            type: 'inbound-rtp',
            totalSamplesReceived: 480_000,
            concealedSamples: 90_000,
            silentConcealedSamples: 0,
            packetsReceived: 0,
            packetsLost: 0,
          };
          const picture = { type: 'inbound-rtp', packetsReceived: 0, packetsLost: 0 };
          const report = (one: object) =>
            vi.fn(() =>
              Promise.resolve(
                new Map<string, object>([
                  ['a', one],
                  ['p', way],
                ]),
              ),
            );
          const [voiceReport, pictureReport] = [report(voice), report(picture)] as const;
          const track = (kind: string, getRTCStatsReport: unknown) => ({ track: { kind, getRTCStatsReport, attachedElements: [{}] } });
          const trackPublications = new Map([
            ['microphone', track('audio', voiceReport)],
            ['camera', track('video', pictureReport)],
          ]);
          room.remoteParticipants.set(cuid, {
            identity: cuid,
            attributes: {},
            getTrackPublication: () => undefined,
            trackPublications,
            videoTrackPublications: new Map(),
          });
          return { voice, picture, voiceReport };
        });
        const second = async (each: Partial<Heard>[], takes: number | null = 0.03, brings = 10_000) => {
          Object.assign(way, takes === null ? { currentRoundTripTime: undefined } : { currentRoundTripTime: takes });
          way.bytesReceived += brings;
          people.forEach(({ voice, picture }, at) => {
            const { voice: part = 0, packets = 60, lost = 0 } = each[at] ?? {};
            voice.totalSamplesReceived += 48_000;
            voice.concealedSamples += part * 48_000;
            picture.packetsReceived += packets;
            picture.packetsLost += lost;
          });
          last = await connection.measures();
          return last.invented;
        };
        // What was before says nothing about now
        expect(await second([])).toBe(0);
        // The rest of the last answer
        const line = () => (['isFull', 'isSilent', 'isUnheard', 'isUnsent', 'isBusy'] as const).filter((one) => last[one]);
        return { people, second, connection, room, line, way };
      };

      it('on a line that loses packets of most people, without the silence', async () => {
        const { people, second } = await world('b', 'c', 'd');
        expect(await second([{ lost: 3 }, { voice: 0.4, lost: 5 }, { lost: 3 }])).toBeCloseTo(0.4);
        expect(await second([])).toBe(0);
        people.forEach(({ voice }) => (voice.silentConcealedSamples += 24_000));
        expect(await second([{ lost: 3 }, { voice: 0.5, lost: 5 }, { lost: 3 }])).toBe(0);
        people[1]?.voiceReport.mockRejectedValue(new Error('It is gone'));
        expect(await second([{ lost: 3 }, { voice: 0.5, lost: 5 }, { lost: 3 }])).toBe(0);
      });

      it('on a line that has no room for the pictures of the others any more', async () => {
        const { second } = await world('b', 'c', 'd');
        await second([]);
        expect(await second([{ voice: 0.4 }, { packets: 3 }, { packets: 3 }])).toBeCloseTo(0.4);
        expect(await second([{ voice: 0.4 }, { packets: 3 }, { packets: 3 }])).toBeCloseTo(0.4);
      });

      it('nor for one packet of somebody else that got lost in the same second', async () => {
        const { second } = await world('b', 'c');
        expect(await second([{ voice: 0.4, lost: 20 }, { lost: 1 }])).toBe(0);
      });

      it('and not for the pictures that this page stopped itself a moment before', async () => {
        const { second, connection } = await world('b', 'c', 'd');
        await second([]);
        connection.stops('people');
        expect(await second([{ voice: 0.4, lost: 20 }, { packets: 3 }, { packets: 3 }])).toBeNull();
      });

      it('on a full line, where each packet waits', async () => {
        const { second } = await world('b', 'c');
        expect(await second([{ voice: 0.4 }], 0.5)).toBeCloseTo(0.4);
        // Nobody speaks, or the voices come whole: no voice breaks, and the line is not good
        expect(await second([], 0.5)).toBeNull();
        expect(await second([])).toBe(0);
      });

      it('and a line that is always long is not full', async () => {
        const { connection, room } = await connected();
        const way = { type: 'candidate-pair', id: 'p', nominated: true, bytesReceived: 1, currentRoundTripTime: 0.6 };
        const track = {
          kind: 'audio',
          getRTCStatsReport: () => Promise.resolve(new Map([['p', { ...way, bytesReceived: (way.bytesReceived += 9) }]])),
        };
        room.remoteParticipants.set('b', { identity: 'b', trackPublications: new Map([['microphone', { track }]]) });
        expect([await connection.measures(), await connection.measures()]).toEqual([GOOD_LINE, GOOD_LINE]);
      });

      it('and a line that brings nothing at all is not good', async () => {
        const { second, line, way } = await world('b', 'c');
        const nothing = () => second([{ packets: 0 }, { packets: 0 }], 0.03, 0);
        // A quiet room hears nothing for some seconds too
        expect(await nothing()).toBe(0);
        const clock = vi.spyOn(performance, 'now').mockReturnValue(performance.now() + 3000);
        // The media server answers the browser
        way.responsesReceived += 1;
        expect(await nothing()).toBe(0);
        clock.mockReturnValue(performance.now() + 3000);
        expect([await nothing(), line()]).toEqual([0, []]);
        clock.mockReturnValue(performance.now() + 1100);
        expect([await nothing(), line()]).toEqual([null, ['isFull', 'isSilent']]);
        expect([await second([]), line()]).toEqual([0, []]);
        clock.mockRestore();
      });

      it('and nothing for the voice of a person whose own line is weak', async () => {
        const { second, line } = await world('b', 'c', 'd');
        expect(await second([{ voice: 0.6, lost: 20 }])).toBe(0);
        // Also when nobody else sends much
        expect(await second([{ voice: 0.6, lost: 20 }, { packets: 2 }])).toBe(0);
        expect(line()).toEqual([]);
      });

      it('and a voice that breaks while each packet of it came is a computer with too much to do', async () => {
        const { second, line } = await world('b', 'c');
        expect([await second([{ voice: 0.4 }]), line()]).toEqual([0, ['isBusy']]);
        expect([await second([]), line()]).toEqual([0, []]);
        // The line is full: it is the line
        expect([await second([{ voice: 0.4 }], 0.5), line()]).toEqual([0.4, ['isFull']]);
        // Nobody else is there to compare with, and each packet of this voice came
        const two = await world('b');
        expect([await two.second([{ voice: 0.4 }]), two.line()]).toEqual([null, ['isBusy']]);
      });

      it('unless the line of the person who speaks is weak: what they sent came late to the media server', async () => {
        const { second, line, room } = await world('b', 'c');
        Object.assign(room.remoteParticipants.get('b') ?? {}, { connectionQuality: 'poor' });
        room.emit('connectionQualityChanged');
        expect([await second([{ voice: 0.4 }]), line()]).toEqual([0, []]);
      });

      it.each([
        [0.06, false, ['isUnheard']],
        [0.04, false, []],
        [0.06, true, []],
      ])('and %f of the own voice that does not arrive, muted: %s', async (fractionLost, isMuted, says) => {
        const { second, line, room } = await world('b');
        const report = new Map<string, object>([
          ['o', { type: 'outbound-rtp' }],
          ['r', { type: 'remote-inbound-rtp', fractionLost }],
        ]);
        Object.assign(room.localParticipant, {
          getTrackPublication: (source: string) =>
            source === 'microphone' ? { isMuted, track: { getRTCStatsReport: () => Promise.resolve(report) } } : undefined,
        });
        await second([]);
        expect(line()).toEqual(says);
      });

      it('and that nothing of the own voice goes out, while the microphone gives something', async () => {
        const { second, line, room } = await world('b');
        const source: { type: string; totalAudioEnergy?: number } = { type: 'media-source', totalAudioEnergy: 1 };
        const sent = { type: 'outbound-rtp', packetsSent: 50 };
        const report = new Map<string, object>([
          ['s', source],
          ['o', sent],
        ]);
        const own = (isMuted = false) => ({ isMuted, track });
        const track = { getRTCStatsReport: () => Promise.resolve(report) };
        let publication: object | undefined = own();
        Object.assign(room.localParticipant, {
          getTrackPublication: (name: string) => (name === 'microphone' ? publication : undefined),
        });
        const after = async (given: number, packets: number) => {
          source.totalAudioEnergy = (source.totalAudioEnergy ?? 0) + given;
          sent.packetsSent += packets;
          await second([]);
          return line();
        };
        // The first question has nothing to compare with
        expect(await after(0.1, 0)).toEqual([]);
        expect(await after(0.1, 0)).toEqual(['isUnsent']);
        // Nobody speaks, and some packets go out all the same
        expect(await after(0.1, 2)).toEqual([]);
        // The microphone gives nothing: the line has no part in it
        expect(await after(0, 0)).toEqual([]);
        expect(await after(0.1, 0)).toEqual(['isUnsent']);
        publication = own(true);
        expect(await after(0.1, 0)).toEqual([]);
        // What was before the press says nothing about now
        publication = own();
        expect(await after(0.1, 0)).toEqual([]);
        expect(await after(0.1, 0)).toEqual(['isUnsent']);
        // Another voice in its place counts anew
        publication = { isMuted: false, track: { ...track } };
        expect(await after(0.1, 0)).toEqual([]);
        // A browser that does not measure it
        expect(await after(0.1, 0)).toEqual(['isUnsent']);
        delete source.totalAudioEnergy;
        await second([]);
        expect(line()).toEqual([]);
        // It is gone
        publication = undefined;
        expect(await after(0.1, 0)).toEqual([]);
      });

      it('and does not guess while only one person is there', async () => {
        const { second } = await world('b');
        expect(await second([{ voice: 0.6, lost: 20 }])).toBeNull();
      });

      it('and knows it a moment later, when the browser measures that the line is full', async () => {
        const { second } = await world('b');
        expect(await second([{ voice: 0.6, lost: 20 }])).toBeNull();
        expect(await second([], 1.4)).toBeCloseTo(0.6);
        const clock = vi.spyOn(performance, 'now').mockReturnValue(performance.now() + 6000);
        expect(await second([], 1.4)).toBeNull();
        clock.mockRestore();
      });

      it('and takes the worst for the own line in a browser that does not measure it', async () => {
        const { second } = await world('b');
        expect(await second([{ voice: 0.6, lost: 20 }], null)).toBeCloseTo(0.6);
      });

      it('nor while the others send almost nothing', async () => {
        const { second } = await world('b', 'c', 'd');
        expect(await second([{ voice: 0.6, lost: 20 }, { packets: 2 }, { packets: 2 }])).toBeNull();
      });
    });
  });

  it.each([true, false])('says if the media server answered before nothing came through (%s)', async (isReached) => {
    const connection = new LiveKitConnection();
    const { last } = client.FalseRoom;
    last.connect = () => {
      if (isReached) {
        last.emit('signalConnected');
      }
      return Promise.resolve().then(() => Promise.reject(ConnectionError.timeout('nothing')));
    };
    await expect(connection.connect({ url: 'wss://rooms.test', token: 'a.b.c' })).rejects.toMatchObject({ why: 'network', isReached });
  });

  it('leaves the client no try of its own', async () => {
    const { room } = await connected();
    expect(room.options.reconnectPolicy.nextRetryDelayInMs()).toBeNull();
  });
});
