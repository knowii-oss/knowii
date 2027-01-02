import type { ApiMetadataResult, RoomPlace } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import type { ClosedBecause, MakesConnection, RoomConnection } from './connection';
import type { RoomRecording } from './room-recording';
import type { GroupRef } from './room-groups';
import type { RoomIds } from './room-session';

/*
 * The time between "Connecting again" and the end of it (#1934, rooms design 6.11). A connection that broke is closed. A new one needs a new
 * place of our server, so a person who left, who was removed or who went on with another device does not come back by itself.
 *
 * The clock of the wall counts, from the moment at which the page says "Connecting again": up to 15 seconds everything that was on comes
 * back, up to a minute the person and the camera, and after it nothing. Somebody can set that clock back meanwhile, so the time that the page
 * itself counted holds too: the longer of the two.
 */

const SECOND = 1000;
export const EVERYTHING_MS = 15 * SECOND;
export const COMES_BACK_MS = 60 * SECOND;
// One of them comes just before the 15 seconds are over
const WAITS_MS = [0, 1, 2, 4, 6, 10, 15].map((seconds) => seconds * SECOND);
// Our server gives 10 places a minute at most (ROOM_PLACES_PER_MINUTE), for all the devices of a person. A network that comes and goes takes
// one each time, and this page stays below: a refusal would keep the person out. All the tries of one minute need 8 of them
const MOST_PLACES = 8;
const MINUTE = 60 * SECOND;
const TRY_MS = 8 * SECOND;
// A page that stood still (a laptop that slept, a phone in a pocket) counts from its last sign of life
const STOOD_STILL_MS = 5 * SECOND;
// How long after that it can need to notice that its connection is gone
const NOTICES_WITHIN_MS = 20 * SECOND;

/**
 * A cut between "Join" and the room: how long ago the browser lost its network, by the two clocks. Null: it had one all the time
 */
export class CutAtDoor {
  /**
   * The microphone went off by the 15 seconds
   */
  tookMicrophone = false;
  #from: Pick<Away, 'since' | 'begunAt'> | null = null;

  readonly #begins = (): void => {
    this.#from ??= { since: Date.now(), begunAt: performance.now() };
  };

  constructor() {
    window.addEventListener('offline', this.#begins);
  }

  get ms(): number | null {
    return this.#from === null ? null : msSince(this.#from);
  }

  stops(): void {
    window.removeEventListener('offline', this.#begins);
  }
}

/**
 * Our server gave the last place to another device of this person
 */
export const isElsewhere = ({ status, metadata }: Extract<ApiMetadataResult<unknown>, { ok: false }>): boolean =>
  status === 409 && typeof metadata === 'object' && metadata !== null && 'elsewhere' in metadata && metadata.elsewhere === true;

export interface ReturnWorld {
  ids: RoomIds;
  device: string;
  makes: MakesConnection;
  /**
   * What this person said about the recording: a new place begins with it (#1939)
   */
  recording: Pick<RoomRecording, 'answer' | 'takesPlace'>;
  /**
   * The 15 seconds are over
   */
  isLong: () => void;
  isOver: (because: ClosedBecause) => void;
  /**
   * The clock of the page can have stood still too, and the small groups close by it
   */
  stoodStill: () => void;
  /**
   * A new connection is there, in the small group `group` or in the session (null, #2049). False: it went away again, and the next try comes
   */
  comesIn: (connection: RoomConnection, group: GroupRef | null) => Promise<boolean>;
}

interface Back {
  connection: RoomConnection;
  group: GroupRef | null;
}

interface Away {
  readonly since: number;
  /**
   * The same moment for `performance.now()`, which nobody sets back
   */
  readonly begunAt: number;
  isLong: boolean;
}

const msSince = ({ since, begunAt }: Pick<Away, 'since' | 'begunAt'>): number => Math.max(Date.now() - since, performance.now() - begunAt);

export class RoomReturn {
  readonly #world: ReturnWorld;
  #beat: ReturnType<typeof setInterval> | undefined;
  #alive = 0;
  #stoodStill: { from: number; until: number } | null = null;
  #away: Away | null = null;
  #place: Pick<RoomPlace, 'expires_at'> | null = null;
  #coming: RoomConnection | null = null;
  #wake: (() => void) | null = null;
  #isWoken = false;
  // When the page asked for a place, by its clock. Our server counts the question, also when the answer gets lost
  #asked: number[] = [];

  constructor(world: ReturnWorld) {
    this.#world = world;
  }

  /**
   * The person is in the room: the page gives a sign of life each second
   */
  starts(): void {
    this.#alive = Date.now();
    this.#stoodStill = null;
    clearInterval(this.#beat);
    this.#beat = setInterval(this.#lives, SECOND);
  }

  readonly #lives = (): void => {
    const now = Date.now();
    if (now - this.#alive > STOOD_STILL_MS) {
      this.#stoodStill = { from: this.#alive, until: now };
      this.#world.stoodStill();
    }
    this.#alive = now;
    this.looksAtClock();
  };

  /**
   * The same object as long as the person is away. Null: they are not
   */
  get away(): object | null {
    return this.#away;
  }

  /**
   * The page says "Connecting again" from now on
   */
  begins(): void {
    this.#lives();
    const now = Date.now();
    const still = this.#stoodStill;
    this.#away = {
      since: still !== null && now - still.until < NOTICES_WITHIN_MS ? still.from : now,
      begunAt: performance.now(),
      isLong: false,
    };
    this.#isWoken = false;
    this.looksAtClock();
  }

  /**
   * Also before something is sent: the timers of a page that stood still come late
   */
  looksAtClock(): void {
    const away = this.#away;
    if (away === null) {
      return;
    }
    const ms = msSince(away);
    if (ms > COMES_BACK_MS) {
      this.#world.isOver('lost');
    } else if (ms > EVERYTHING_MS && !away.isLong) {
      away.isLong = true;
      this.#world.isLong();
    }
  }

  /**
   * The network is there again, or the person looks at the page: the next try is now
   */
  readonly wakes = (): void => {
    this.#lives();
    this.#isWoken = true;
    this.#wake?.();
  };

  /**
   * The connection is gone. One try after the other, until one works, our server says no, or the time is over
   */
  async tries(): Promise<void> {
    const away = this.#away;
    // Many people can lose the media server at the same moment: from the second try on they do not ask in the same moment
    const spread = Math.random() * SECOND;
    for (let count = 0; away !== null && this.#away === away; count += 1) {
      // What wakes it brings the next try forward, and the ones after it wait as long as before
      await this.#waits((WAITS_MS[Math.min(count, WAITS_MS.length - 1)] ?? 0) + (count === 1 ? spread : 0));
      if (this.#away === away) {
        await this.#waitsForPlaces(away);
      }
      this.looksAtClock();
      if (this.#away !== away) {
        return;
      }
      const back = await this.#try(away);
      if (back !== null && (await this.#world.comesIn(back.connection, back.group))) {
        return;
      }
    }
  }

  /**
   * Until the time is over, or something wakes it
   */
  #waits(ms: number): Promise<void> {
    return new Promise((done) => {
      const goesOn = () => {
        clearTimeout(timer);
        this.#isWoken = false;
        this.#wake = null;
        done();
      };
      const timer = setTimeout(goesOn, ms);
      this.#wake = goesOn;
      if (this.#isWoken) {
        goesOn();
      }
    });
  }

  /**
   * Nothing brings this one forward, only the end of the time
   */
  async #waitsForPlaces(away: Away): Promise<void> {
    this.#asked = this.#asked.filter((at) => performance.now() - at < MINUTE);
    const oldest = this.#asked.at(-MOST_PLACES);
    const until = oldest === undefined ? 0 : oldest + MINUTE;
    while (this.#away === away && performance.now() < until) {
      await this.#waits(until - performance.now());
    }
  }

  async #try(away: Away): Promise<Back | null> {
    const limit = { isOver: false };
    let timer: ReturnType<typeof setTimeout> | undefined;
    const back = await Promise.race([
      this.#goesIn(away, limit).catch(() => null),
      new Promise<null>((done) => {
        timer = setTimeout(() => {
          limit.isOver = true;
          done(null);
        }, TRY_MS);
      }),
    ]);
    clearTimeout(timer);
    if (back === null) {
      // It is out before the next one comes in: the media server has one connection for each person
      await this.#closes();
    }
    return back;
  }

  async #goesIn(away: Away, limit: { isOver: boolean }): Promise<Back | null> {
    const goesOn = () => this.#away === away && !limit.isOver;
    if (navigator.onLine) {
      // Without a network the question does not leave the browser
      this.#asked.push(performance.now());
    }
    const place = await knowiiApiClient.communities.events.room.join(...this.#world.ids, {
      device: this.#world.device,
      again: true,
      ...this.#world.recording.answer(),
    });
    if (place.ok) {
      this.#gets(place.data, away);
    } else if (goesOn()) {
      this.#isRefused(place);
    }
    if (!place.ok || !goesOn()) {
      return null;
    }
    const connection = await this.#world.makes();
    if (!goesOn()) {
      return null;
    }
    this.#coming = connection;
    void connection.unlockSound();
    await connection.connect(place.data);
    if (!goesOn()) {
      // Who ended it closes it
      return null;
    }
    this.#coming = null;
    this.#place = null;
    return { connection, group: place.data.group ?? null };
  }

  /**
   * The answer can come after the person left, or after the next try
   */
  #gets({ expires_at, id }: RoomPlace, away: Away): void {
    if (this.#away !== away) {
      void knowiiApiClient.communities.events.room.giveBack(...this.#world.ids, { expires_at });
    } else if (this.#place === null || expires_at > this.#place.expires_at) {
      this.#place = { expires_at };
      this.#world.recording.takesPlace(id);
    }
  }

  #isRefused(place: Extract<ApiMetadataResult<RoomPlace>, { ok: false }>): void {
    const { status } = place;
    if (isElsewhere(place)) {
      this.#world.isOver('elsewhere');
    } else if (status === 404) {
      this.#world.isOver('out');
    } else if (status === 401 || status === 403 || status === 422) {
      // The room is closed or full, or the sign-in ended: the page of the event says which
      this.#world.isOver('lost');
    }
    // Else no answer, or one that gets better (409, 429, 503): the next try
  }

  async #closes(): Promise<void> {
    const coming = this.#coming;
    this.#coming = null;
    await coming?.close().catch(() => undefined);
  }

  /**
   * The person is connected again
   */
  isBack(): void {
    this.#away = null;
  }

  /**
   * The session is over: nothing comes back, and a place that nobody used is free. It goes back now, because a page that closes does nothing
   * a moment later, and after the connection that was on its way
   */
  async stops(): Promise<void> {
    clearInterval(this.#beat);
    this.#away = null;
    this.#wake?.();
    const place = this.#place;
    this.#place = null;
    const isComing = this.#coming !== null;
    const givesBack = async () => {
      if (place !== null) {
        await knowiiApiClient.communities.events.room.giveBack(...this.#world.ids, place);
      }
    };
    const isBack = givesBack();
    await this.#closes();
    await isBack;
    if (isComing) {
      await givesBack();
    }
  }
}
