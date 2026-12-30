import type { ClosedBecause, ConnectedPerson, ConnectionPlace, RoomConnection, RoomSource } from '@/Components/Rooms/connection';
import { CannotConnect, NotAllowed, WatchedConnection } from '@/Components/Rooms/connection';

interface FalsePlace {
  room: string;
  cuid: string;
  signedAt: number;
  endsAt: number;
  isOurs: boolean;
}

const ASKED = ['camera', 'screen', 'screen-sound'] as const;

// What the real one was measured with (#1934): the browser notices a cut after about 15 seconds, the media server lets the person go
// after about 21, and the client gives up a little later
const NOTICED_MS = 15_000;
const LET_GO_MS = 21_000;
const GIVEN_UP_MS = 25_000;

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
  #count = 0;

  has(room: string): boolean {
    return this.#rooms.has(room);
  }

  openRoom(): string {
    const room = `room-${(this.#count += 1)}`;
    this.#rooms.add(room);
    return room;
  }

  sign(room: string, cuid: string, { isOld = false, isOurs = true } = {}): ConnectionPlace {
    const place: FalsePlace = { room, cuid, signedAt: seconds(), endsAt: seconds() + (isOld ? -300 : 120), isOurs };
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
    const goesOn = async (until: number, then: (one: FalseConnection) => void) => {
      await wait(until);
      all.filter((one) => one.getState().status !== 'closed').forEach(then);
    };
    if (ms < NOTICED_MS) {
      await wait(ms);
      return;
    }
    await goesOn(NOTICED_MS, (one) => one.breaks(true));
    if (ms >= LET_GO_MS) {
      await goesOn(LET_GO_MS - NOTICED_MS, (one) => one.isLetGo());
      await goesOn(GIVEN_UP_MS - LET_GO_MS, (one) => one.end('lost'));
      await wait(Math.max(0, ms - GIVEN_UP_MS));
    } else {
      await goesOn(ms - NOTICED_MS, (one) => one.breaks(false));
    }
  }

  endRoom(room: string): void {
    this.#rooms.delete(room);
    this.inRoom(room).forEach((one) => one.end('over'));
  }

  // The rest is for FalseConnection

  enter(token: string, connection: FalseConnection): { room: string; cuid: string } {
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
  readonly #sent = new Map<RoomSource, MediaStreamTrack>();
  readonly #last = new Map<RoomSource, MediaStreamTrack | null>();
  /**
   * What a test says about this person: that they speak, or that their connection is weak
   */
  #more: Partial<Pick<ConnectedPerson, 'speaking' | 'weak'>> = {};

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
      this.#here = this.#server.enter(place.token, this);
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
    } else if (this.#server.maySend(this.#here.room, this.#here.cuid, source)) {
      this.#sent.set(source, track);
    } else {
      throw new NotAllowed(source);
    }
    this.#server.tell(this.#here.room);
  };

  readonly show = (cuid: string, source: 'camera' | 'screen', element: HTMLVideoElement): (() => void) => {
    const track =
      this.#here === null
        ? undefined
        : this.#server
            .inRoom(this.#here.room)
            .find((one) => one.cuid === cuid)
            ?.sent(source);
    element.srcObject = track ? ({ id: track.id } as MediaStream) : null;
    return () => {
      element.srcObject = null;
    };
  };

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

  stopSending(source: RoomSource): void {
    this.#sent.delete(source);
    if (this.#here !== null) {
      this.#server.tell(this.#here.room);
    }
  }

  is(more: Partial<Pick<ConnectedPerson, 'speaking' | 'weak'>>): void {
    this.#more = more;
    if (this.#here !== null) {
      this.#server.tell(this.#here.room);
    }
  }

  holdSound(): void {
    this.set({ soundWaits: true });
  }

  /**
   * The connection breaks, or the same one goes on
   */
  breaks(isBroken: boolean): void {
    this.set({ status: isBroken ? 'again' : 'open' });
    this.look();
  }

  /**
   * The media server let this person go, and their browser does not know it
   */
  isLetGo(): void {
    if (this.#here !== null) {
      this.#server.goOut(this.#here.room, this.#here.cuid, this);
    }
  }

  end(closed: ClosedBecause): void {
    const here = this.#here;
    this.#here = null;
    this.#sent.clear();
    if (this.getState().status !== 'closed') {
      this.set({ status: 'closed', closed, people: [] });
    }
    if (here !== null) {
      this.#server.goOut(here.room, here.cuid, this);
    }
  }

  look(): void {
    const here = this.#here;
    if (here === null || this.getState().status === 'again') {
      return;
    }
    const people = this.#server.inRoom(here.room).map((one) => one.asPerson(one === this));
    this.set({ people: people.toSorted((a, b) => Number(b.isMe) - Number(a.isMe)) });
  }

  asPerson(isMe: boolean): ConnectedPerson {
    const has = (source: RoomSource): boolean => this.#sent.has(source);
    return {
      cuid: this.cuid ?? '',
      isMe,
      microphone: has('microphone'),
      camera: has('camera'),
      screen: has('screen'),
      speaking: this.#more.speaking ?? false,
      weak: this.#more.weak ?? false,
    };
  }
}
