import type { ConnectedPerson } from './connection';

/*
 * What is large in the room (#1933, rooms design 6): functions of who is there and of the two choices of this person
 */

export interface RoomChoices {
  /**
   * The person whose picture stays large. Beside a shared screen it has the first place there
   */
  pinned: string | null;
  everybody: boolean;
}

export interface Shown {
  kind: 'alone' | 'equal' | 'large' | 'everybody' | 'screen';
  /**
   * Whose shared screen is large
   */
  screen?: string;
  large: string | null;
  small: string[];
  /**
   * They are there, and their picture is not: "and 6 more"
   */
  more: number;
}

const EQUAL_UP_TO = 4;

/**
 * The first ones, and the person who speaks among them. Nobody else moves for it
 */
function firstOf(cuids: string[], most: number, speaker: string | null): string[] {
  const first = cuids.slice(0, most);
  if (speaker !== null && cuids.includes(speaker) && !first.includes(speaker)) {
    first[most - 1] = speaker;
  }
  return first;
}

export function shownOf(
  people: readonly ConnectedPerson[],
  speaker: string | null,
  { pinned, everybody }: RoomChoices,
  isPhone: boolean,
): Shown {
  const all = people.map((one) => one.cuid);
  const others = people.filter((one) => !one.isMe).map((one) => one.cuid);
  const withLarge = (large: string): Shown => {
    const rest = all.filter((cuid) => cuid !== large);
    const small = firstOf(rest, isPhone ? 3 : 5, speaker);
    return { kind: 'large', large, small, more: rest.length - small.length };
  };

  // A shared screen is large, with the speaker beside it. The person who shares sees a card in its place (`SharedScreen`)
  const sharer = people.find((one) => one.screen)?.cuid;
  if (sharer !== undefined && !everybody) {
    const first = pinned !== null && all.includes(pinned) ? pinned : (speaker ?? others[0] ?? null);
    const row = first === null ? all : [first, ...all.filter((cuid) => cuid !== first)];
    const small = firstOf(row, isPhone ? 3 : 4, speaker);
    return { kind: 'screen', screen: sharer, large: null, small, more: row.length - small.length };
  }
  if (pinned !== null && all.length > 1 && all.includes(pinned)) {
    return withLarge(pinned);
  }
  const [firstOther] = others;
  if (firstOther === undefined) {
    return { kind: 'alone', large: null, small: all, more: 0 };
  }
  if (all.length <= EQUAL_UP_TO) {
    return { kind: 'equal', large: null, small: all, more: 0 };
  }
  if (everybody) {
    const small = firstOf(all, isPhone ? 4 : 12, speaker);
    return { kind: 'everybody', large: null, small, more: all.length - small.length };
  }
  return withLarge(speaker !== null && others.includes(speaker) ? speaker : firstOther);
}

const SPEAKS_FOR_MS = 2000;

/**
 * The large picture changes after two seconds of speech, so a cough moves nothing. The own voice never makes the own picture large
 */
export class SpeakerChoice {
  #speaker: string | null = null;
  #next: { cuid: string; since: number } | null = null;

  now(people: readonly ConnectedPerson[], at: number): string | null {
    const speaking = people.filter((one) => one.speaking && !one.isMe).map((one) => one.cuid);
    if (this.#speaker !== null && !people.some((one) => one.cuid === this.#speaker)) {
      this.#speaker = null;
    }
    const [first] = speaking;
    this.#speaker ??= first ?? null;
    if (first === undefined || (this.#speaker !== null && speaking.includes(this.#speaker))) {
      this.#next = null;
      return this.#speaker;
    }
    if (this.#next === null || !speaking.includes(this.#next.cuid)) {
      this.#next = { cuid: first, since: at };
    }
    if (at - this.#next.since >= SPEAKS_FOR_MS) {
      this.#speaker = this.#next.cuid;
      this.#next = null;
    }
    return this.#speaker;
  }
}

export interface Fit {
  columns: number;
  width: number;
  height: number;
}

/**
 * In px, also with large text: `RoomStage` counts with it and has it in its classes
 */
export const PICTURE_GAP = 8;

/**
 * The largest equal pictures that fit: never wider than a camera (16:9), and never narrower than 3:4, so that a face is not cut
 */
export function fitOf(width: number, height: number, count: number): Fit {
  let best: Fit = { columns: 1, width: 0, height: 0 };
  for (let columns = 1; columns <= Math.max(1, count); columns += 1) {
    const rows = Math.ceil(Math.max(1, count) / columns);
    const roomWidth = (width - PICTURE_GAP * (columns - 1)) / columns;
    const roomHeight = (height - PICTURE_GAP * (rows - 1)) / rows;
    if (roomWidth <= 0 || roomHeight <= 0) {
      continue;
    }
    const pictureWidth = Math.floor(Math.min(roomWidth, (roomHeight * 16) / 9));
    const pictureHeight = Math.floor(Math.min(roomHeight, (pictureWidth * 4) / 3));
    if (pictureWidth * pictureHeight > best.width * best.height) {
      best = { columns, width: pictureWidth, height: pictureHeight };
    }
  }
  return best;
}
