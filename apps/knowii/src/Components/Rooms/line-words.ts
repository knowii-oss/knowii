/*
 * What the page says about the line of this person, one message at a time (#1934, rooms design 6.1). What stops and comes back is in
 * room-line.ts
 */

/**
 * In the order of what counts more. `silent`: nothing comes at all. `unsent`: nothing of the voice of this person goes out. `all` and `some`: the page stopped the pictures of the others, or some of
 * them. `fewer`: the line takes some away by itself. `unheard`: the voice of this person does not go out whole. `busy`: the sound breaks, and
 * the line is good
 */
const LINE_SAYS = ['silent', 'unsent', 'all', 'some', 'fewer', 'unheard', 'busy'] as const;
export type LineSays = (typeof LINE_SAYS)[number];

/**
 * What is true in this second
 */
export type LineFacts = Partial<Record<LineSays, boolean>>;

const SECOND = 1000;
// A good second between the bad ones is no end
const GAP_MS = 3 * SECOND;
// Nobody reads the same message again so soon
const AGAIN_MS = 2 * 60 * SECOND;
// How long it is true until the page says it, and how long it is over until the message goes. The ones with 0 come from what waited already
const TIMES: Record<LineSays, readonly [comes: number, goes: number]> = {
  silent: [0, 0],
  unsent: [5 * SECOND, 3 * SECOND],
  all: [0, 0],
  some: [0, 0],
  fewer: [5 * SECOND, 5 * SECOND],
  unheard: [10 * SECOND, 10 * SECOND],
  busy: [10 * SECOND, 10 * SECOND],
};

class Lasts {
  isOn = false;
  #since = 0;
  #last = -Infinity;

  constructor(readonly times: readonly [comes: number, goes: number]) {}

  says(isTrue: boolean, now: number): void {
    if (isTrue) {
      this.#since = now - this.#last > GAP_MS ? now : this.#since;
      this.#last = now;
      this.isOn ||= now - this.#since >= this.times[0];
    } else {
      this.isOn &&= now - this.#last < this.times[1];
    }
  }
}

// "Some pictures" and "the pictures" are one message, which becomes more
const kindOf = (one: LineSays): LineSays => (one === 'some' ? 'all' : one);

/**
 * Which message stands on the page. It has no clock: each call says the time, in milliseconds
 */
export class LineWords {
  now: LineSays | null = null;
  readonly #lasts = new Map(LINE_SAYS.map((one) => [one, new Lasts(TIMES[one])]));
  readonly #endedAt = new Map<LineSays, number>();

  says(facts: LineFacts, now: number): LineSays | null {
    this.#lasts.forEach((lasts, one) => lasts.says(facts[one] === true, now));
    const kind = this.now && kindOf(this.now);
    const isFree = (one: LineSays) => kindOf(one) === kind || now - (this.#endedAt.get(kindOf(one)) ?? -Infinity) >= AGAIN_MS;
    const next = LINE_SAYS.find((one) => this.#lasts.get(one)?.isOn && isFree(one)) ?? null;
    if (kind !== null && (next === null || kindOf(next) !== kind)) {
      this.#endedAt.set(kind, now);
    }
    // What came back is no news: "some" never follows "all"
    this.now = this.now === 'all' && next === 'some' ? 'all' : next;
    return this.now;
  }

  /**
   * This person did something about it, and the page answers, also when it said the same a moment before
   */
  forgets(): void {
    this.#endedAt.clear();
  }
}
