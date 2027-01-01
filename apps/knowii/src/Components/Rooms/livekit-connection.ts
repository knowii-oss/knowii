import type { LocalTrackPublication, Participant, RemoteTrack, TrackPublishOptions } from 'livekit-client';
import {
  AudioPresets,
  ConnectionError,
  ConnectionErrorReason,
  ConnectionQuality,
  DisconnectReason,
  LocalTrack,
  LogLevel,
  ConnectionState as MediaState,
  Room as MediaRoom,
  RoomEvent,
  ScreenSharePresets,
  Track,
  VideoPresets,
  setLogLevel,
} from 'livekit-client';
import type { ClosedBecause, ConnectedPerson, ConnectionPlace, LineMeasure, NoWay, RoomConnection, RoomSource, Stops } from './connection';
import { CannotConnect, GOOD_LINE, NotAllowed, STOPS, WatchedConnection } from './connection';
import { BROKEN, Motion } from './room-line';
import { SpeakerChoice } from './view';

// It writes errors about each connection that closes as it must, and who is there. The page says what a person needs to know
setLogLevel(LogLevel.silent);

const SOURCES: Record<RoomSource, Track.Source> = {
  microphone: Track.Source.Microphone,
  camera: Track.Source.Camera,
  screen: Track.Source.ScreenShare,
  'screen-sound': Track.Source.ScreenShareAudio,
};

// The numbers of the protocol of the media server (TrackSource)
const SOURCE_NUMBERS: Record<RoomSource, number> = { camera: 1, microphone: 2, screen: 3, 'screen-sound': 4 };

// A shared screen goes out in one full size, so that small text stays sharp: on a weak line, fewer pictures come before smaller ones
// (rooms design 6.5). Its sound can be music
const OPTIONS: Partial<Record<RoomSource, TrackPublishOptions>> = {
  screen: { simulcast: false, screenShareEncoding: ScreenSharePresets.h1080fps15.encoding, degradationPreference: 'maintain-resolution' },
  'screen-sound': { audioPreset: AudioPresets.musicStereo, dtx: false },
};

const CLOSED_BECAUSE: Partial<Record<DisconnectReason, ClosedBecause>> = {
  [DisconnectReason.DUPLICATE_IDENTITY]: 'elsewhere',
  [DisconnectReason.PARTICIPANT_REMOVED]: 'out',
  [DisconnectReason.ROOM_DELETED]: 'over',
  [DisconnectReason.ROOM_CLOSED]: 'over',
};

// Our server writes it on the person. WARNING: aligned with LiveKitMediaServer::HAND
const HAND_ATTRIBUTE = 'hand';

// The media server tells the browser about a new right a moment after our server gave it (61 to 84 ms measured), and some seconds after it on
// a slow line
const RIGHT_WITHIN_MS = 10_000;

const CHANGES = [
  RoomEvent.ParticipantConnected,
  RoomEvent.ParticipantDisconnected,
  RoomEvent.TrackMuted,
  RoomEvent.TrackUnmuted,
  RoomEvent.TrackPublished,
  RoomEvent.TrackUnpublished,
  RoomEvent.LocalTrackPublished,
  RoomEvent.LocalTrackUnpublished,
  RoomEvent.ActiveSpeakersChanged,
  RoomEvent.ConnectionQualityChanged,
  RoomEvent.ParticipantPermissionsChanged,
  RoomEvent.ParticipantAttributesChanged,
  RoomEvent.RoomMetadataChanged,
] as const;

function whyNot(error: unknown): NoWay {
  if (!(error instanceof ConnectionError)) {
    return 'browser';
  }
  const isRefused = error.reason === ConnectionErrorReason.NotAllowed || error.reason === ConnectionErrorReason.ServiceNotFound;
  return isRefused || error.status === 404 ? 'place' : 'network';
}

// How often the page looks if the pictures move, and stops the ones that must not come
const LOOKS_EVERY_MS = 1000;

// A packet waits in a full line: so much longer than it did at its best, in seconds
const FULL_LINE = 0.2;
// Nothing at all comes for so long. Also where nobody speaks and no picture comes, the browser hears of the media server each 2.5 seconds
const DEAD_LINE_MS = 4000;
// The browser measures it each 2.5 seconds, Firefox each 5, and the answer waits in the full line too: a voice that broke so short a time
// before broke for the same reason
const MEASURES_WITHIN_MS = 6000;
// Fewer packets of a person in a second say nothing about their line
const ENOUGH_PACKETS = 10;
// Good lines lose one now and then, and no voice breaks by it
const LOSES_NOTHING = 0.02;

// How long `close` waits for a connection that is on its way
const CLOSES_WITHIN_MS = 5000;

const NO_PACKETS = { came: 0, lost: 0 };
const isWhole = ({ came, lost }: { came: number; lost: number }): boolean => lost <= LOSES_NOTHING * (came + lost);

interface ShownPicture {
  cuid: string;
  source: 'camera' | 'screen';
  element: HTMLVideoElement;
  track: Track | null;
  /**
   * The pictures that this page counted itself, and the call that counts the next one. Undefined: the browser counts them
   */
  counted?: { frames: number; next: number };
}

/**
 * How many pictures this element showed until now. Firefox counts only the ones of a film, and says 0 for a person in a call: the page
 * counts them then. Null: nobody can say it, and the picture never counts as one that stands still
 */
function framesOf(picture: ShownPicture): number | null {
  const { element } = picture;
  const { totalVideoFrames } = element.getVideoPlaybackQuality();
  if (totalVideoFrames > 0) {
    return totalVideoFrames;
  }
  if (!('requestVideoFrameCallback' in element)) {
    return null;
  }
  if (picture.counted === undefined) {
    const counts = (): number =>
      element.requestVideoFrameCallback(() => {
        counted.frames += 1;
        counted.next = counts();
      });
    const counted = { frames: 0, next: 0 };
    counted.next = counts();
    picture.counted = counted;
  }
  return picture.counted.frames;
}

/**
 * The real connection (#1933, ADR 0092). Only this file knows the client of the media server, and only an `import()` after "Join" loads
 * it. It does not read `isRecording` of the client: the mark about a recording follows our server (documentation/architecture/recorder.md)
 */
export class LiveKitConnection extends WatchedConnection implements RoomConnection {
  readonly #room = new MediaRoom({
    // Only the pictures that are shown come, in the size in which they are shown
    adaptiveStream: true,
    dynacast: true,
    // The session leaves when the page goes. The client would close already when the browser asks "Leave the page?"
    disconnectOnPageLeave: false,
    // RoomDevices owns the tracks
    stopLocalTrackOnUnpublish: false,
    // A connection that broke is closed. By itself the client would take the session of before again: what this person sends would go out
    // before the page says so (rooms design 6.11), and in the place of another device of this person
    reconnectPolicy: { nextRetryDelayInMs: () => null },
    publishDefaults: {
      videoCodec: 'vp8',
      simulcast: true,
      videoEncoding: VideoPresets.h360.encoding,
      videoSimulcastLayers: [VideoPresets.h180],
      dtx: true,
      red: true,
    },
  });
  // The voices belong to the connection, not to a view: a change of the view never stops them
  readonly #voices = document.createElement('div');
  readonly #shown = new Set<ShownPicture>();
  readonly #sounds = new Map<RemoteTrack, HTMLMediaElement>();
  // One change of each source at a time, in the order of the calls. A microphone never waits for a camera
  readonly #sending: Partial<Record<RoomSource, Promise<void>>> = {};
  // The last call for each source. The client turns a track on again when it changes or unmutes one: never one that is not the last
  readonly #last: Partial<Record<RoomSource, MediaStreamTrack | null>> = {};
  // A number of STOPS
  #stops = 0;
  readonly #speaker = new SpeakerChoice();
  #largest: string | null = null;
  readonly #motions = new Map<string, Motion>();
  // The pictures without an element of which the client knows that nobody sees them
  readonly #unseen = new WeakSet<RemoteTrack>();
  // The own camera, while this page holds it back. The client pauses one by itself when another program takes the camera
  #paused: LocalTrack | null = null;
  // What came of each voice and picture until the last question
  readonly #heard = new WeakMap<Track, { all: number; invented: number; came: number; lost: number }>();
  // The own voice at the last question: what the microphone gave until then, and the packets that went out
  #own: { track: Track; given: number; sent: number } | null = null;
  // The way to the media server: what came over it until the last question, and the shortest time for a packet there and back
  #way: { id: string; came: number; cameAt: number; least: number } | null = null;
  // How many packets of each person come in a second, by the last ones
  #usual = new Map<string, number>();
  // A voice that broke, and nobody could say whose line it is
  #unsure = { part: 0, at: -Infinity };
  #timer: ReturnType<typeof setInterval> | undefined;
  #isLeaving = false;
  // Until the media server knows this person, or the connection failed
  #arriving: Promise<unknown> = Promise.resolve();

  constructor() {
    super();
    this.#voices.hidden = true;
    const look = () => this.#look();
    CHANGES.forEach((event) => this.#room.on(event, look));
    this.#room
      .on(RoomEvent.TrackSubscribed, (track: RemoteTrack) => {
        if (track.kind === Track.Kind.Audio && !this.#isLeaving) {
          const sound = track.attach();
          this.#sounds.set(track, sound);
          this.#voices.append(sound);
        }
        this.#look();
      })
      .on(RoomEvent.TrackUnsubscribed, (track: RemoteTrack) => {
        if (track.kind === Track.Kind.Audio) {
          // The client can have taken the track out of its element already
          track.detach();
          this.#sounds.get(track)?.remove();
          this.#sounds.delete(track);
        }
        this.#look();
      })
      .on(RoomEvent.AudioPlaybackStatusChanged, () => this.set({ soundWaits: !this.#room.canPlaybackAudio }))
      .on(RoomEvent.ConnectionStateChanged, (state) => {
        if (state === MediaState.Connected) {
          this.set({ status: 'open' });
          this.#look();
        } else if (state === MediaState.Reconnecting || state === MediaState.SignalReconnecting) {
          // The browser says that its network is gone, or there again: the client asks nobody for a delay then
          void this.#room.disconnect(false);
        }
      })
      .on(RoomEvent.Disconnected, (reason) => {
        clearInterval(this.#timer);
        this.#voices.replaceChildren();
        this.#sounds.clear();
        const { status } = this.getState();
        if (status === 'open') {
          // The client also closes by itself, for example when a phone puts the page away: nobody left then
          const closed = this.#isLeaving ? 'left' : (reason !== undefined && CLOSED_BECAUSE[reason]) || 'lost';
          this.set({ status: 'closed', closed, people: [], soundWaits: false });
        }
      });
  }

  // `soundWaits` says when it did not work
  readonly unlockSound = (): Promise<void> => this.#room.startAudio().catch(() => undefined);

  readonly connect = async ({ url, token }: ConnectionPlace): Promise<void> => {
    if (this.#isLeaving) {
      throw new CannotConnect('network');
    }
    this.set({ status: 'connecting' });
    document.body.append(this.#voices);
    let isReached = false;
    try {
      const isKnown = new Promise<void>((done) => this.#room.once(RoomEvent.SignalConnected, done));
      void isKnown.then(() => (isReached = true));
      const connecting = this.#room.connect(url, token, { maxRetries: 1, websocketTimeout: 8000, peerConnectionTimeout: 15_000 });
      this.#arriving = Promise.race([connecting.catch(() => undefined), isKnown]);
      await connecting;
    } catch (error) {
      if (!this.#isLeaving) {
        this.set({ status: 'new', people: [] });
      }
      throw new CannotConnect(whyNot(error), isReached);
    }
    if (this.#isLeaving) {
      // `close` came at the last moment
      await this.#room.disconnect(false);
      throw new CannotConnect('network');
    }
    this.set({ status: 'open', soundWaits: !this.#room.canPlaybackAudio });
    clearInterval(this.#timer);
    this.#timer = setInterval(() => this.#watch(), LOOKS_EVERY_MS);
    this.#look();
  };

  readonly send = (source: RoomSource, track: MediaStreamTrack | null): Promise<void> => {
    this.#last[source] = track;
    if (track === null && source === 'microphone') {
      // Now, and not behind a change that is on its way. The row below does it too, and says when it does not work
      this.#room.localParticipant
        .getTrackPublication(SOURCES.microphone)
        ?.mute()
        .catch(() => undefined);
    }
    const done = (this.#sending[source] ?? Promise.resolve()).then(() => this.#send(source, track));
    this.#sending[source] = done.catch(() => undefined);
    return done;
  };

  async #send(source: RoomSource, track: MediaStreamTrack | null): Promise<void> {
    if (this.#room.state === MediaState.Disconnected) {
      return;
    }
    const me = this.#room.localParticipant;
    const publication: LocalTrackPublication | undefined = me.getTrackPublication(SOURCES[source]);
    const sent = publication?.track;
    if (track === null) {
      // A microphone stays there and sends nothing: the next word goes out at once. The others go away, and their place is free
      if (source === 'microphone') {
        await publication?.mute();
      } else if (sent) {
        await me.unpublishTrack(sent.mediaStreamTrack, false);
      }
    } else if (publication && sent instanceof LocalTrack) {
      if (sent.mediaStreamTrack !== track) {
        await sent.replaceTrack(track, true);
      }
      if (this.#last[source] === track) {
        await publication.unmute();
      }
    } else if (await this.#mayWithin(source, RIGHT_WITHIN_MS)) {
      if (this.#last[source] === track) {
        await me.publishTrack(track, { ...OPTIONS[source], source: SOURCES[source] });
      }
    } else {
      throw new NotAllowed(source);
    }
    this.#look();
  }

  readonly trackId = (source: RoomSource): string | null =>
    this.#room.localParticipant.getTrackPublication(SOURCES[source])?.trackSid ?? null;

  #may(source: RoomSource): boolean {
    const rights = this.#room.localParticipant.permissions;
    return (
      rights?.canPublish === true && (rights.canPublishSources.length === 0 || rights.canPublishSources.includes(SOURCE_NUMBERS[source]))
    );
  }

  #mayWithin(source: RoomSource, ms: number): Promise<boolean> {
    if (this.#may(source)) {
      return Promise.resolve(true);
    }
    return new Promise((done) => {
      const stop = (may: boolean) => {
        clearTimeout(timer);
        this.#room.off(RoomEvent.ParticipantPermissionsChanged, look).off(RoomEvent.Disconnected, over);
        done(may);
      };
      const look = () => this.#may(source) && stop(true);
      const over = () => stop(false);
      const timer = setTimeout(over, ms);
      this.#room.on(RoomEvent.ParticipantPermissionsChanged, look).on(RoomEvent.Disconnected, over);
    });
  }

  readonly show = (cuid: string, source: 'camera' | 'screen', element: HTMLVideoElement): (() => void) => {
    const picture: ShownPicture = { cuid, source, element, track: null };
    this.#shown.add(picture);
    this.#attach(picture);
    return () => {
      this.#shown.delete(picture);
      picture.track?.detach(element);
      if (picture.counted !== undefined) {
        element.cancelVideoFrameCallback(picture.counted.next);
      }
    };
  };

  /**
   * A picture without an element does not come: the client asks the media server for the ones that are shown only (`adaptiveStream`).
   * WARNING: never `setEnabled` of the client. A picture that it turned on once comes for ever, also when nobody sees it
   */
  #comes(one: Participant, source: 'camera' | 'screen'): boolean {
    if (one.isLocal) {
      return true;
    }
    return this.#stops < (source === 'screen' ? 3 : one.identity === this.#largest ? 2 : 1);
  }

  // A new connection brings new tracks for the same people
  #attach(picture: ShownPicture): void {
    const one = this.#person(picture.cuid);
    const track = (one && this.#comes(one, picture.source) && one.getTrackPublication(SOURCES[picture.source])?.track) || null;
    if (track !== picture.track) {
      picture.track?.detach(picture.element);
      picture.track = track;
      track?.attach(picture.element);
    }
  }

  readonly stops = (what: Stops): void => {
    this.#stops = STOPS.indexOf(what);
    // Fewer pictures come from now on, and that says nothing about the line
    this.#usual.clear();
    this.#largest = this.#largestOf(this.getState().people);
    this.#look();
  };

  readonly measures = async (): Promise<LineMeasure> => {
    const all = [...this.#room.remoteParticipants.values()].flatMap((one) =>
      [...one.trackPublications.values()].flatMap(({ track }) => (track === undefined ? [] : [{ who: one.identity, track }])),
    );
    const [own, ...reports] = await Promise.all([
      this.#ownVoice(),
      ...all.map(({ track }) => track.getRTCStatsReport().catch(() => undefined)),
    ]);
    const worst = { part: 0, who: '' };
    const packets = new Map<string, { came: number; lost: number }>();
    let way: RTCIceCandidatePairStats | undefined;
    all.forEach(({ who, track }, at) => {
      reports[at]?.forEach((one: (RTCInboundRtpStreamStats | RTCIceCandidatePairStats) & { type: string }) => {
        if (one.type === 'candidate-pair' && 'nominated' in one && one.nominated === true) {
          way = one;
        } else if (one.type === 'inbound-rtp') {
          const came = this.#cameOf(track, one as RTCInboundRtpStreamStats);
          const before = packets.get(who) ?? NO_PACKETS;
          packets.set(who, { came: before.came + came.came, lost: before.lost + came.lost });
          if (track.kind === Track.Kind.Audio && came.part > worst.part) {
            Object.assign(worst, { part: came.part, who });
          }
        }
      });
    });
    const usual = new Map([...packets].map(([who, { came, lost }]) => [who, Math.max(came + lost, 0.8 * (this.#usual.get(who) ?? 0))]));
    this.#usual = usual;
    const line = { ...GOOD_LINE, ...this.#lineOf(way), ...own };
    const now = performance.now();
    if (worst.part <= BROKEN) {
      const isSure = line.isFull && now - this.#unsure.at < MEASURES_WITHIN_MS;
      return { ...line, invented: isSure ? this.#unsure.part : line.isFull ? null : worst.part };
    }
    if (line.isFull) {
      return { ...line, invented: worst.part };
    }
    const isBusy =
      isWhole(packets.get(worst.who) ?? NO_PACKETS) && this.getState().people.every((one) => one.cuid !== worst.who || !one.weak);
    // Whose line is it? When it is the one of the person who speaks, what the others send is all here. On the own one, it is not
    const others = [...packets].filter(([who]) => who !== worst.who && (usual.get(who) ?? 0) >= ENOUGH_PACKETS);
    if (others.length > 0) {
      const whole = others.filter(([who, one]) => isWhole(one) && one.came >= (usual.get(who) ?? 0) / 4);
      return whole.length >= others.length / 2 ? { ...line, invented: 0, isBusy } : { ...line, invented: worst.part };
    }
    this.#unsure = { part: worst.part, at: now };
    // A browser that does not measure the line never knows it: the sound comes first then
    return way?.currentRoundTripTime === undefined ? { ...line, invented: worst.part } : { ...line, invented: null, isBusy };
  };

  /**
   * The media server says how much of the own voice it misses, and the browser if any of it goes out. Also while nobody speaks some packets
   * go out each second
   */
  async #ownVoice(): Promise<Pick<LineMeasure, 'isUnheard' | 'isUnsent'>> {
    const voice = this.#room.localParticipant.getTrackPublication(SOURCES.microphone);
    const track = voice?.isMuted === false ? voice.track : undefined;
    let part = 0;
    let given: number | undefined;
    let sent = 0;
    (await track?.getRTCStatsReport().catch(() => undefined))?.forEach(
      (one: { type: string; fractionLost?: number; totalAudioEnergy?: number; packetsSent?: number }) => {
        if (one.type === 'remote-inbound-rtp') {
          part = Math.max(part, one.fractionLost ?? 0);
        } else if (one.type === 'media-source') {
          given = one.totalAudioEnergy;
        } else if (one.type === 'outbound-rtp') {
          sent += one.packetsSent ?? 0;
        }
      },
    );
    const before = this.#own;
    this.#own = track === undefined || given === undefined ? null : { track, given, sent };
    const isUnsent =
      before !== null && this.#own !== null && before.track === track && this.#own.given > before.given && sent === before.sent;
    return { isUnheard: part > BROKEN, isUnsent };
  }

  /**
   * What came of this track since the last question
   */
  #cameOf(track: Track, one: RTCInboundRtpStreamStats): { part: number; came: number; lost: number } {
    const now = {
      all: one.totalSamplesReceived ?? 0,
      // What the browser invents while nobody speaks is silence, and nobody misses it
      invented: (one.concealedSamples ?? 0) - (one.silentConcealedSamples ?? 0),
      came: one.packetsReceived ?? 0,
      lost: one.packetsLost ?? 0,
    };
    const before = this.#heard.get(track) ?? now;
    this.#heard.set(track, now);
    return {
      part: Math.max(0, now.invented - before.invented) / Math.max(1, now.all - before.all),
      came: now.came - before.came,
      lost: Math.max(0, now.lost - before.lost),
    };
  }

  /**
   * The line between this person and the media server brings nothing, or each packet waits in it: fewer pictures make it free
   */
  #lineOf(way: RTCIceCandidatePairStats | undefined): Pick<LineMeasure, 'isFull' | 'isSilent'> {
    if (way === undefined) {
      return GOOD_LINE;
    }
    const before = this.#way?.id === way.id ? this.#way : null;
    // In a quiet room a small packet comes each three seconds, and an answer to the browser between them. One of them can get lost
    const came = (way.bytesReceived ?? 0) + (way.responsesReceived ?? 0);
    const takes = way.currentRoundTripTime ?? 0;
    const least = Math.min(before?.least ?? takes, takes);
    const now = performance.now();
    const cameAt = before?.came === came ? before.cameAt : now;
    this.#way = { id: way.id, came, cameAt, least };
    const isSilent = now - cameAt >= DEAD_LINE_MS;
    return { isSilent, isFull: isSilent || takes - least > FULL_LINE };
  }

  /**
   * A picture of somebody whose line is weak stands still, and the media server says nothing about it: the page counts what the elements
   * show. In a page that nobody sees they show nothing
   */
  #watch(): void {
    this.#pausesOwn();
    this.#refuses();
    if (document.visibilityState !== 'visible') {
      return;
    }
    const frames = new Map<string, number>();
    this.#shown.forEach((picture) => {
      const { cuid, source, track } = picture;
      const count = source === 'camera' && track !== null && !this.#person(cuid)?.isLocal ? framesOf(picture) : null;
      if (count !== null) {
        frames.set(cuid, (frames.get(cuid) ?? 0) + count);
      }
    });
    const still = () => [...this.#motions].flatMap(([cuid, { isStill }]) => (isStill ? [cuid] : [])).join();
    const before = still();
    [...this.#motions.keys()].filter((cuid) => !frames.has(cuid)).forEach((cuid) => this.#motions.delete(cuid));
    frames.forEach((count, cuid) => {
      const motion = this.#motions.get(cuid) ?? new Motion();
      this.#motions.set(cuid, motion);
      motion.shows(count);
    });
    const largest = this.#largestOf(this.getState().people);
    // Most of the time nothing changed, and the page has nothing to draw
    if (still() !== before || largest !== this.#largest) {
      this.#largest = largest;
      this.#look();
    }
  }

  /**
   * The client says that nobody sees a picture when it leaves its element. One that never had an element comes all the time: a new
   * connection, or a new person, while the pictures are stopped. So it gets one for a moment
   */
  #refuses(): void {
    this.#room.remoteParticipants.forEach((one) =>
      one.videoTrackPublications.forEach(({ track }) => {
        if (track !== undefined && track.attachedElements.length === 0 && !this.#unseen.has(track)) {
          this.#unseen.add(track);
          track.detach(track.attach(document.createElement('video')));
        }
      }),
    );
  }

  // The others read that the camera is off. Also for a camera that came on since
  #pausesOwn(): void {
    const mine = this.#room.localParticipant.getTrackPublication(SOURCES.camera)?.track ?? null;
    if (this.#stops >= STOPS.indexOf('own')) {
      if (mine !== null && !mine.isUpstreamPaused) {
        this.#paused = mine;
        void mine.pauseUpstream().catch(() => undefined);
      }
    } else if (this.#paused !== null) {
      // The client sends a camera again by itself when the other program gives it back
      if (mine === this.#paused && !mine.mediaStreamTrack.muted) {
        void mine.resumeUpstream().catch(() => undefined);
      }
      this.#paused = null;
    }
  }

  /**
   * Who stays when the small pictures stop: the largest one, which is the speaker or the person who is kept large. Between equal ones, who
   * spoke last
   */
  #largestOf(people: readonly ConnectedPerson[]): string | null {
    const speaker = this.#speaker.now(people, performance.now());
    let largest = { cuid: speaker, size: 0 };
    this.#shown.forEach(({ cuid, source, element }) => {
      const size = element.clientWidth * element.clientHeight * (cuid === speaker ? 1.1 : 1);
      if (source === 'camera' && size > largest.size && !this.#person(cuid)?.isLocal) {
        largest = { cuid, size };
      }
    });
    return largest.cuid;
  }

  /**
   * A connection that is on its way arrives first, and then says that it leaves: the media server can keep the name of a person whose
   * connection broke off half way. Nothing is sent or heard meanwhile
   */
  readonly close = async (): Promise<void> => {
    this.#isLeaving = true;
    this.#voices.remove();
    let timer: ReturnType<typeof setTimeout> | undefined;
    await Promise.race([this.#arriving, new Promise((done) => (timer = setTimeout(done, CLOSES_WITHIN_MS)))]);
    clearTimeout(timer);
    await this.#room.disconnect(false);
    if (this.getState().status !== 'closed') {
      this.set({ status: 'closed', closed: 'left', people: [] });
    }
  };

  #person(cuid: string): Participant | undefined {
    const { localParticipant, remoteParticipants } = this.#room;
    return localParticipant.identity === cuid ? localParticipant : remoteParticipants.get(cuid);
  }

  #isStopped(one: Participant): boolean {
    return one.isLocal ? this.#stops >= 4 : !this.#comes(one, 'camera') || this.#motions.get(one.identity)?.isStill === true;
  }

  #look(): void {
    if (this.#room.state === MediaState.Disconnected || this.#room.state === MediaState.Connecting) {
      return;
    }
    const others = [...this.#room.remoteParticipants.values()].toSorted(
      (a, b) => (a.joinedAt?.getTime() ?? 0) - (b.joinedAt?.getTime() ?? 0),
    );
    const all = [this.#room.localParticipant, ...others];
    this.set({ people: all.map((one) => asPerson(one, this.#isStopped(one))), mark: this.#room.metadata ?? '' });
    this.#pausesOwn();
    this.#shown.forEach((picture) => this.#attach(picture));
  }
}

function asPerson(one: Participant, isStopped: boolean): ConnectedPerson {
  const sends = (source: RoomSource): boolean => {
    const publication = one.getTrackPublication(SOURCES[source]);
    // A picture counts when it is here. A microphone counts at once
    return publication !== undefined && !publication.isMuted && (source === 'microphone' || publication.track !== undefined);
  };
  return {
    cuid: one.identity,
    isMe: one.isLocal,
    microphone: sends('microphone'),
    camera: sends('camera'),
    screen: sends('screen'),
    speaking: one.isSpeaking,
    weak: one.connectionQuality === ConnectionQuality.Poor || one.connectionQuality === ConnectionQuality.Lost,
    stopped: isStopped && sends('camera'),
    hand: Number(one.attributes[HAND_ATTRIBUTE] ?? '') || null,
  };
}
