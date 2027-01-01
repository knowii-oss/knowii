import type { ConnectedPerson, RoomConnection, Stops } from './connection';
import { STOPS } from './connection';
import type { LineFacts, LineSays } from './line-words';
import { LineWords } from './line-words';
import { ROOM_WORDS } from './room-words';
import { Watched } from './watched';

/*
 * A weak line (#1934, rooms design 6.10): the sound comes first. The browser and the media server make the pictures smaller by themselves,
 * and never stop them for the sound. This page does: what stops, in which order, and when it is back
 */

// In a second. A person who moves once in it looks frozen
const STILL_BELOW = 2;
const MOVES_FROM = 5;
const STILL_AFTER = 3;
const MOVES_AFTER = 2;

/**
 * Does the picture of a person move? It is asked each second, with the number of pictures that were shown until now
 */
export class Motion {
  isStill = false;
  #count = 0;
  #still = 0;
  #moving = 0;

  shows(count: number): void {
    const came = count - this.#count;
    this.#count = count;
    this.#still = came < (this.isStill ? MOVES_FROM : STILL_BELOW) ? this.#still + 1 : 0;
    this.#moving = this.#still === 0 ? this.#moving + 1 : 0;
    this.isStill = this.isStill ? this.#moving < MOVES_AFTER : this.#still >= STILL_AFTER;
  }
}

const SECOND = 1000;
// Less than this is a click that nobody notices
export const BROKEN = 0.05;
// The first sound of a new connection is never whole, also on a good line
const STARTS_MS = 5 * SECOND;
// The line needs a moment to get empty after a picture stopped: what is heard meanwhile says nothing about the pictures of now
const SETTLES_MS = 2 * SECOND;
// Good for so long, and one thing comes back. After each return that broke the sound again, twice as long for this one
const FIRST_WAIT_MS = 10 * SECOND;
const LONGEST_WAIT_MS = 2 * 60 * SECOND;
// A return that breaks the sound within this time came too early
const TOO_EARLY_MS = 60 * SECOND;
// So did one that fills the line for so many seconds, also when nobody speaks: the connection breaks off on a full line
const FULL_FOR = 5;
// Everything is back for so long, and the page says so. Longer for a line that goes up and down, so that nobody reads it again and again
const SAYS_GOOD_MS = 20 * SECOND;
// Good for so long, and the next weak moment is a new one
const FORGETS_MS = 5 * 60 * SECOND;

/**
 * What one step has to stop: nothing is said, and no time is lost, for a step that changes nothing
 */
export function canStop(stops: Stops, people: readonly ConnectedPerson[]): boolean {
  const cameras = people.filter((one) => one.camera && !one.isMe).length;
  switch (stops) {
    case 'nothing':
      return true;
    case 'small':
      return cameras > 1;
    case 'people':
      return cameras > 0;
    case 'screen':
      return people.some((one) => one.screen && !one.isMe);
    case 'own':
      return people.some((one) => one.camera && one.isMe);
  }
}

/**
 * What stops now. It has no clock: each call says the time, in milliseconds
 */
export class WeakLine {
  #at = 0;
  // The last three seconds. One of them alone says nothing: a computer that is busy for a moment does that too
  #broken: boolean[] = [];
  // For how many seconds the line is full, and no voice says more about it
  #full = 0;
  #startsUntil = 0;
  #changedAt = -Infinity;
  #goodSince = 0;
  #cameBackAt = -Infinity;
  // For each of STOPS: how long until the page goes back to it
  #waits = STOPS.map(() => FIRST_WAIT_MS);

  get stops(): Stops {
    return STOPS[this.#at] ?? 'nothing';
  }

  /**
   * Everything is back, and the sound stayed whole
   */
  isGood(now: number): boolean {
    return this.#at === 0 && now - Math.max(this.#cameBackAt, this.#goodSince) >= Math.max(SAYS_GOOD_MS, this.#waitFor(0));
  }

  /**
   * A new connection: what was stopped stays so
   */
  connects(now: number): void {
    this.#broken = [];
    this.#full = 0;
    this.#startsUntil = now + STARTS_MS;
    this.#goodSince = now;
  }

  hears(invented: number | null, people: readonly ConnectedPerson[], now: number): Stops {
    const breaks = invented !== null && invented > BROKEN;
    this.#full = invented === null ? this.#full + 1 : 0;
    if (invented === null) {
      this.#goodSince = now;
    }
    if (now < this.#startsUntil || now - this.#changedAt <= SETTLES_MS) {
      this.#goodSince = breaks ? now : this.#goodSince;
      return this.stops;
    }
    this.#broken = [...this.#broken.slice(-2), breaks];
    const isFull = this.#full >= FULL_FOR && now - this.#cameBackAt < TOO_EARLY_MS;
    if (isFull || this.#broken.filter(Boolean).length > 1) {
      this.#goodSince = now;
      const next = STOPS.findIndex((stops, at) => at > this.#at && canStop(stops, people));
      if (now - this.#cameBackAt < TOO_EARLY_MS) {
        this.#waits[this.#at] = Math.min(LONGEST_WAIT_MS, 2 * this.#waitFor(this.#at));
        this.#cameBackAt = -Infinity;
      }
      if (next > 0) {
        this.#moves(next, now);
      }
      return this.stops;
    }
    const back = STOPS.findLastIndex((stops, at) => at < this.#at && canStop(stops, people));
    if (back >= 0 && now - Math.max(this.#goodSince, this.#changedAt) >= this.#waitFor(back)) {
      this.#moves(back, now);
      this.#cameBackAt = now;
    } else if (now - this.#goodSince >= FORGETS_MS) {
      this.#waits = STOPS.map(() => FIRST_WAIT_MS);
    }
    return this.stops;
  }

  #waitFor(at: number): number {
    return this.#waits[at] ?? FIRST_WAIT_MS;
  }

  #moves(at: number, now: number): void {
    this.#at = at;
    this.#changedAt = now;
    this.#broken = [];
    this.#full = 0;
  }
}

export interface RoomLineState {
  /**
   * What the page stopped, because of the line or because this person wants it
   */
  stops: Stops;
  /**
   * The one message about the line that stands on the page
   */
  says: LineSays | null;
  /**
   * "Stop the pictures": this person sees no picture and sends none, until they turn it off
   */
  isOff: boolean;
}

/**
 * The line of this person in a session. It holds for each connection that comes after the one of now
 */
export class RoomLine extends Watched<RoomLineState> {
  #line = new WeakLine();
  #words = new LineWords();
  // Something stopped. It stays until everything is back for sure, so a line that goes up and down says it once
  #isWeak = false;
  // Other pictures of the others still come. What comes and goes later says nothing about it
  #isPart = false;
  // This person read that it stopped
  #isTold = false;
  #connection: RoomConnection | null = null;
  #timer: ReturnType<typeof setTimeout> | undefined;
  #offSince = 0;
  #lookedAt = -Infinity;
  readonly #says: (words: string) => void;

  constructor(says: (words: string) => void) {
    super({ stops: 'nothing', says: null, isOff: false });
    this.#says = says;
  }

  readonly connected = (connection: RoomConnection): void => {
    this.#connection = connection;
    const now = performance.now();
    this.#line.connects(now);
    this.#applies();
    // What the line of before did is over
    this.#tells({}, now);
    this.#looksLater(connection);
  };

  /**
   * The session is over, for this person or for everybody
   */
  readonly ends = (): void => {
    clearTimeout(this.#timer);
    this.#connection = null;
    this.#line = new WeakLine();
    this.#words = new LineWords();
    this.#isWeak = false;
    this.#isTold = false;
    this.set({ stops: 'nothing', says: null, isOff: false });
  };

  readonly turnOff = (isOff: boolean): void => {
    const now = performance.now();
    if (isOff) {
      this.#offSince = now;
    } else {
      // Without pictures, the line did not say if it has room for them: what it stopped before comes back one at a time
      if (now - this.#offSince >= FORGETS_MS) {
        this.#line = new WeakLine();
        this.#isWeak = false;
      }
      this.#line.connects(now);
      this.#words.forgets();
    }
    this.set({ isOff });
    this.#applies();
    this.#tells({}, now);
  };

  #applies(): void {
    const stops = this.getState().isOff ? 'own' : this.#line.stops;
    this.set({ stops });
    this.#connection?.stops(stops);
  }

  /**
   * What the page stopped is known here, and the rest comes from the connection
   */
  #tells(facts: LineFacts, now: number): void {
    const isStopped = this.#isWeak && !this.getState().isOff;
    const says = this.#words.says({ ...facts, all: isStopped && !this.#isPart, some: isStopped && this.#isPart }, now);
    this.#isTold ||= says === 'all' || says === 'some';
    this.set({ says });
  }

  #looksLater(connection: RoomConnection): void {
    clearTimeout(this.#timer);
    this.#timer = setTimeout(() => {
      void this.#looks(connection).then(() => this.#connection === connection && this.#looksLater(connection));
    }, SECOND);
  }

  async #looks(connection: RoomConnection): Promise<void> {
    const { invented, isFull, isSilent, isUnheard, isUnsent, isBusy } = await connection.measures();
    if (this.#connection !== connection) {
      return;
    }
    const now = performance.now();
    const { people } = connection.getState();
    const facts = { silent: isSilent, unsent: isUnsent, unheard: isUnheard, busy: isBusy };
    if (this.getState().isOff) {
      this.#tells(facts, now);
      return;
    }
    const before = this.#line.stops;
    if (this.#line.hears(invented, people, now) !== before) {
      this.#applies();
      const more = STOPS.slice(STOPS.indexOf(this.#line.stops) + 1, STOPS.indexOf('own'));
      this.#isPart = more.some((stops) => canStop(stops, people));
    }
    const isBack = this.#line.stops === 'nothing' && this.#isWeak && this.#line.isGood(now);
    this.#isWeak = this.#line.stops !== 'nothing' || (this.#isWeak && !isBack);
    // A computer that is too busy measures a full line too, and its pictures stand still: it looks late then
    const isInTime = now - this.#lookedAt < 2 * SECOND;
    this.#lookedAt = now;
    // One that is weak itself stands still because of their own line
    const isFewer = isFull && isInTime && !this.#isWeak && people.some((one) => !one.isMe && one.stopped && !one.weak);
    this.#tells({ ...facts, fewer: isFewer }, now);
    if (isBack && this.#isTold) {
      this.#isTold = false;
      this.#says(ROOM_WORDS.lineIsGood);
    }
  }
}
