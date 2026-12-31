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
import type { ClosedBecause, ConnectedPerson, ConnectionPlace, NoWay, RoomConnection, RoomSource } from './connection';
import { CannotConnect, NotAllowed, WatchedConnection } from './connection';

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

// How long `close` waits for a connection that is on its way
const CLOSES_WITHIN_MS = 5000;

interface ShownPicture {
  cuid: string;
  source: 'camera' | 'screen';
  element: HTMLVideoElement;
  track: Track | null;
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
    try {
      const isKnown = new Promise<void>((done) => this.#room.once(RoomEvent.SignalConnected, done));
      const connecting = this.#room.connect(url, token, { maxRetries: 1, websocketTimeout: 8000, peerConnectionTimeout: 15_000 });
      this.#arriving = Promise.race([connecting.catch(() => undefined), isKnown]);
      await connecting;
    } catch (error) {
      if (!this.#isLeaving) {
        this.set({ status: 'new', people: [] });
      }
      throw new CannotConnect(whyNot(error));
    }
    if (this.#isLeaving) {
      // `close` came at the last moment
      await this.#room.disconnect(false);
      throw new CannotConnect('network');
    }
    this.set({ status: 'open', soundWaits: !this.#room.canPlaybackAudio });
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
    };
  };

  // A new connection brings new tracks for the same people
  #attach(picture: ShownPicture): void {
    const track = this.#person(picture.cuid)?.getTrackPublication(SOURCES[picture.source])?.track ?? null;
    if (track !== picture.track) {
      picture.track?.detach(picture.element);
      picture.track = track;
      track?.attach(picture.element);
    }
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

  #look(): void {
    if (this.#room.state === MediaState.Disconnected || this.#room.state === MediaState.Connecting) {
      return;
    }
    const others = [...this.#room.remoteParticipants.values()].toSorted(
      (a, b) => (a.joinedAt?.getTime() ?? 0) - (b.joinedAt?.getTime() ?? 0),
    );
    this.set({ people: [this.#room.localParticipant, ...others].map(asPerson), mark: this.#room.metadata ?? '' });
    this.#shown.forEach((picture) => this.#attach(picture));
  }
}

function asPerson(one: Participant): ConnectedPerson {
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
    hand: Number(one.attributes[HAND_ATTRIBUTE] ?? '') || null,
  };
}
