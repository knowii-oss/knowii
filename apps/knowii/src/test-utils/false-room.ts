import type {
  ClosedBecause,
  ConnectedPerson,
  ConnectionPlace,
  LineMeasure,
  RoomConnection,
  RoomSource,
  Stops,
} from '@/Components/Rooms/connection';
import { CannotConnect, GOOD_LINE, NotAllowed, STOPS, WatchedConnection } from '@/Components/Rooms/connection';

interface FalsePlace {
  room: string;
  cuid: string;
  signedAt: number;
  endsAt: number;
  isOurs: boolean;
  hand: number | null;
}

const ASKED = ['camera', 'screen', 'screen-sound'] as const;

// What the real one was measured with (#1934): the browser notices a silent line after 14 to 15 seconds, and closes the connection
const NOTICED_MS = 15_000;

const wait = (ms: number): Promise<void> => new Promise((done) => setTimeout(done, ms));

const seconds = (): number => Math.floor(Date.now() / 1000);

/**
 * A media server in memory, for the tests of the live room. It refuses what the real one refuses: room-contract.ts runs against both
 */
export class FalseMediaServer {
  readonly #rooms = new Set<string>();
  readonly #people = new Map<string, FalseConnection>();
  readonly #rights = new Map<string, readonly RoomSource[]>();
  readonly #goodFrom = new Map<string, number>();
  readonly #marks = new Map<string, string>();
  #count = 0;

  has(room: string): boolean {
    return this.#rooms.has(room);
  }

  openRoom(): string {
    const room = `room-${(this.#count += 1)}`;
    this.#rooms.add(room);
    return room;
  }

  sign(room: string, cuid: string, { isOld = false, isOurs = true, hand = null as number | null } = {}): ConnectionPlace {
    const place: FalsePlace = { room, cuid, signedAt: seconds(), endsAt: seconds() + (isOld ? -300 : 120), isOurs, hand };
    return { url: 'wss://rooms.test', token: JSON.stringify(place) };
  }

  /**
   * The whole of what this person may send beside the microphone. What is not in it ends
   */
  allow(room: string, cuid: string, what: readonly ('camera' | 'screen')[]): void {
    const key = `${room}/${cuid}`;
    this.#rights.set(key, what);
    ASKED.filter((source) => !this.maySend(room, cuid, source)).forEach((source) => this.#people.get(key)?.stopSending(source));
  }

  /**
   * Since when the hand of a person is up. It goes with the connection
   */
  hand(room: string, cuid: string, hand: number | null): void {
    this.#people.get(`${room}/${cuid}`)?.raises(hand);
    this.tell(room);
  }

  /**
   * What everybody in the room reads
   */
  mark(room: string, mark: string): void {
    this.#marks.set(room, mark);
    this.tell(room);
  }

  markOf(room: string): string {
    return this.#marks.get(room) ?? '';
  }

  /**
   * A name for something that a person sends
   */
  newTrackId(): string {
    return `TR_${(this.#count += 1)}`;
  }

  rights(room: string, cuid: string): readonly RoomSource[] {
    return this.#rights.get(`${room}/${cuid}`) ?? [];
  }

  people(room: string): string[] {
    return this.inRoom(room).map((one) => one.cuid ?? '');
  }

  mute(room: string, cuid: string): void {
    this.#people.get(`${room}/${cuid}`)?.stopSending('microphone');
  }

  remove(room: string, cuid: string): void {
    this.#goodFrom.set(`${room}/${cuid}`, seconds() + 1);
    this.#people.get(`${room}/${cuid}`)?.end('out');
  }

  /**
   * It starts again: it knows no room and nobody
   */
  restart(): void {
    this.#rooms.clear();
    [...this.#people.values()].forEach((one) => one.end('lost'));
  }

  /**
   * Nothing gets through for this time
   */
  async cut(ms: number): Promise<void> {
    const all = [...this.#people.values()];
    await wait(Math.min(ms, NOTICED_MS));
    if (ms >= NOTICED_MS) {
      all.filter((one) => one.getState().status !== 'closed').forEach((one) => one.end('lost'));
      await wait(ms - NOTICED_MS);
    }
  }

  endRoom(room: string): void {
    this.#rooms.delete(room);
    this.inRoom(room).forEach((one) => one.end('over'));
  }

  // The rest is for FalseConnection

  enter(token: string, connection: FalseConnection): { room: string; cuid: string; hand: number | null } {
    const place = JSON.parse(token) as FalsePlace;
    const key = `${place.room}/${place.cuid}`;
    if (!place.isOurs || place.endsAt < seconds() || place.signedAt < (this.#goodFrom.get(key) ?? 0) || !this.#rooms.has(place.room)) {
      throw new CannotConnect('place');
    }
    this.#people.get(key)?.end('elsewhere');
    // A place gives a microphone only
    this.#rights.delete(key);
    this.#people.set(key, connection);
    return place;
  }

  goOut(room: string, cuid: string, connection: FalseConnection): void {
    if (this.#people.get(`${room}/${cuid}`) === connection) {
      this.#people.delete(`${room}/${cuid}`);
    }
    this.tell(room);
  }

  maySend(room: string, cuid: string, source: RoomSource): boolean {
    // The sound of a shared screen goes with it
    return source === 'microphone' || this.rights(room, cuid).includes(source === 'screen-sound' ? 'screen' : source);
  }

  inRoom(room: string): FalseConnection[] {
    return [...this.#people].filter(([key]) => key.startsWith(`${room}/`)).map(([, connection]) => connection);
  }

  tell(room: string): void {
    this.inRoom(room).forEach((one) => one.look());
  }
}

export class FalseConnection extends WatchedConnection implements RoomConnection {
  readonly #server: FalseMediaServer;
  #here: { room: string; cuid: string } | null = null;
  #hand: number | null = null;
  readonly #sent = new Map<RoomSource, MediaStreamTrack>();
  readonly #ids = new Map<RoomSource, string>();
  readonly #last = new Map<RoomSource, MediaStreamTrack | null>();
  /**
   * What a test says about this person: that they speak, or that their connection is weak
   */
  #more: Partial<Pick<ConnectedPerson, 'speaking' | 'weak' | 'stopped'>> = {};
  /**
   * The part of the voices that does not arrive in time. Null: the line is full, and nobody speaks
   */
  misses: number | null = 0;
  /**
   * What else a test says about the line of this person
   */
  line: Partial<LineMeasure> = {};
  #stops: Stops = 'nothing';

  constructor(server: FalseMediaServer) {
    super();
    this.#server = server;
  }

  readonly unlockSound = (): Promise<void> => Promise.resolve(this.set({ soundWaits: false }));

  /**
   * A slow network: the connection comes in when this is done
   */
  waits: Promise<void> = Promise.resolve();
  #connecting: Promise<void> = Promise.resolve();

  readonly connect = (place: ConnectionPlace): Promise<void> => {
    const connecting = this.#connect(place);
    this.#connecting = connecting.catch(() => undefined);
    return connecting;
  };

  readonly #connect = async (place: ConnectionPlace): Promise<void> => {
    const isClosed = () => this.getState().status === 'closed';
    if (!isClosed()) {
      this.set({ status: 'connecting' });
      await this.waits;
    }
    if (isClosed()) {
      throw new CannotConnect('network');
    }
    try {
      const { hand, ...here } = this.#server.enter(place.token, this);
      this.#here = here;
      this.#hand = hand;
    } catch (error) {
      this.set({ status: 'new' });
      throw error;
    }
    this.set({ status: 'open' });
    this.#server.tell(this.#here.room);
  };

  readonly send = async (source: RoomSource, track: MediaStreamTrack | null): Promise<void> => {
    this.#last.set(source, track);
    await Promise.resolve();
    if (this.#here === null || this.#last.get(source) !== track) {
      return;
    }
    if (track === null) {
      this.#sent.delete(source);
      this.#ids.delete(source);
    } else if (this.#server.maySend(this.#here.room, this.#here.cuid, source)) {
      this.#sent.set(source, track);
      this.#ids.set(source, this.#ids.get(source) ?? this.#server.newTrackId());
    } else {
      throw new NotAllowed(source);
    }
    this.#server.tell(this.#here.room);
  };

  readonly trackId = (source: RoomSource): string | null => this.#ids.get(source) ?? null;

  readonly #shown = new Set<{ cuid: string; source: 'camera' | 'screen'; element: HTMLVideoElement }>();

  readonly show = (cuid: string, source: 'camera' | 'screen', element: HTMLVideoElement): (() => void) => {
    const picture = { cuid, source, element };
    this.#shown.add(picture);
    this.#attach(picture);
    return () => {
      this.#shown.delete(picture);
      element.srcObject = null;
    };
  };

  #attach({ cuid, source, element }: { cuid: string; source: 'camera' | 'screen'; element: HTMLVideoElement }): void {
    const isStopped = source === 'camera' && cuid !== this.cuid && this.getState().people.find((one) => one.cuid === cuid)?.stopped;
    const all = this.#here === null ? [] : this.#server.inRoom(this.#here.room);
    const track = isStopped ? undefined : all.find((one) => one.cuid === cuid)?.sent(source);
    if (track?.id !== (element.srcObject as MediaStream | null)?.id) {
      element.srcObject = track ? ({ id: track.id } as MediaStream) : null;
    }
  }

  readonly stops = (what: Stops): void => {
    this.#stops = what;
    if (this.#here !== null) {
      this.#server.tell(this.#here.room);
    }
  };

  readonly measures = (): Promise<LineMeasure> =>
    Promise.resolve({ ...GOOD_LINE, invented: this.misses, isFull: this.misses === null, ...this.line });

  /**
   * As the real one: the page has no elements with a size here, so the one who spoke last stays when the small pictures stop
   */
  #hasStopped(one: FalseConnection, others: readonly FalseConnection[]): boolean {
    const large = others.find((other) => other.#more.speaking) ?? others[0];
    return STOPS.indexOf(this.#stops) >= (one === this ? 4 : one === large ? 2 : 1);
  }

  // As the real one: what is on its way comes in, and goes out
  readonly close = async (): Promise<void> => {
    if (this.getState().status === 'connecting') {
      await this.#connecting;
    }
    this.end('left');
  };

  get cuid(): string | null {
    return this.#here?.cuid ?? null;
  }

  sent(source: RoomSource): MediaStreamTrack | undefined {
    return this.#sent.get(source);
  }

  raises(hand: number | null): void {
    this.#hand = hand;
  }

  stopSending(source: RoomSource): void {
    this.#sent.delete(source);
    this.#ids.delete(source);
    if (this.#here !== null) {
      this.#server.tell(this.#here.room);
    }
  }

  is(more: Partial<Pick<ConnectedPerson, 'speaking' | 'weak' | 'stopped'>>): void {
    this.#more = more;
    if (this.#here !== null) {
      this.#server.tell(this.#here.room);
    }
  }

  holdSound(): void {
    this.set({ soundWaits: true });
  }

  end(closed: ClosedBecause): void {
    const here = this.#here;
    this.#here = null;
    this.#sent.clear();
    this.#ids.clear();
    if (this.getState().status === 'open') {
      // As the real one: what this person sends goes out of the list a moment before the connection says that it is closed
      const people = this.getState().people.map((one) => (one.isMe ? { ...one, microphone: false, camera: false, screen: false } : one));
      this.set({ people });
    }
    if (this.getState().status !== 'closed') {
      this.set({ status: 'closed', closed, people: [] });
    }
    if (here !== null) {
      this.#server.goOut(here.room, here.cuid, this);
    }
  }

  look(): void {
    const here = this.#here;
    if (here === null) {
      return;
    }
    const all = this.#server.inRoom(here.room);
    const others = all.filter((one) => one !== this);
    const people = all.map((one) => one.asPerson(one === this, this.#hasStopped(one, others)));
    this.set({ people: people.toSorted((a, b) => Number(b.isMe) - Number(a.isMe)), mark: this.#server.markOf(here.room) });
    this.#shown.forEach((picture) => this.#attach(picture));
  }

  asPerson(isMe: boolean, isStopped = false): ConnectedPerson {
    // The others read that the camera is off when the page of this person stopped it
    const has = (source: RoomSource): boolean => this.#sent.has(source) && (isMe || source !== 'camera' || this.#stops !== 'own');
    return {
      cuid: this.cuid ?? '',
      isMe,
      microphone: has('microphone'),
      camera: has('camera'),
      screen: has('screen'),
      speaking: this.#more.speaking ?? false,
      weak: this.#more.weak ?? false,
      stopped: (isStopped || this.#more.stopped === true) && has('camera'),
      hand: this.#hand,
    };
  }
}
