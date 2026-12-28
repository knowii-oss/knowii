import { z } from 'zod';
import { removeExpiredKeptTexts, removeKeptTextsOfAccount, storedKeys } from './kept-text.fn';

/**
 * "Go on at 24:10": the place where a person stopped in a film, in the storage of the browser (#1937). This module is the only
 * code that reads and writes these entries. A place never leaves the browser: nothing here sends it, and nothing logs it.
 *
 * One entry for each account, with the places of its films. A failure of the storage (private mode, full, blocked) is silent: the
 * film plays, and the place is not kept.
 */
export const FILM_PLACES_KEY_PREFIX = 'knowii:film-places:';

/**
 * A place is removed when its last change is older than this
 */
export const FILM_PLACE_MAX_AGE_MS = 90 * 24 * 60 * 60 * 1000;

/**
 * The places of so many films, the last ones that the person watched
 */
export const FILM_PLACES_MAX = 100;

/**
 * No place in the first and in the last seconds of a film: the person starts it again
 */
export const FILM_PLACE_MARGIN_SECONDS = 30;

const VERSION = 1;

const storedSchema = z.object({
  version: z.literal(VERSION),
  // For each film: the second, and the time of the change in milliseconds since the epoch
  places: z.record(z.string(), z.tuple([z.number().nonnegative(), z.number()])),
});
type Places = z.infer<typeof storedSchema>['places'];

// The identifiers have letters and digits only: a separator could make the key of another account match
const IDENTIFIER = /^[A-Za-z0-9_-]+$/;

function storage(): Storage | null {
  try {
    return typeof globalThis.localStorage === 'undefined' ? null : globalThis.localStorage;
  } catch {
    return null;
  }
}

const keyOf = (account: string): string | null => (IDENTIFIER.test(account) ? `${FILM_PLACES_KEY_PREFIX}${account}` : null);

function removeKey(store: Storage, key: string): void {
  try {
    store.removeItem(key);
  } catch {
    // The storage is blocked: nothing to do
  }
}

function read(store: Storage, key: string, now: number): Places {
  try {
    const stored = storedSchema.safeParse(JSON.parse(store.getItem(key) ?? 'null'));
    return stored.success
      ? Object.fromEntries(Object.entries(stored.data.places).filter(([, [, changedAt]]) => now - changedAt <= FILM_PLACE_MAX_AGE_MS))
      : {};
  } catch {
    return {};
  }
}

function write(store: Storage, key: string, places: Places): void {
  const last = Object.entries(places)
    .sort(([, [, a]], [, [, b]]) => b - a)
    .slice(0, FILM_PLACES_MAX);
  if (last.length === 0) {
    removeKey(store, key);
    return;
  }
  try {
    store.setItem(key, JSON.stringify({ version: VERSION, places: Object.fromEntries(last) } satisfies z.infer<typeof storedSchema>));
  } catch {
    // The storage is full or blocked: the place is not kept
  }
}

/**
 * The second where the account stopped in the film, or null
 */
export function readFilmPlace(account: string, film: string, now: number = Date.now()): number | null {
  const store = storage();
  const key = keyOf(account);
  if (store === null || key === null) {
    return null;
  }
  const places = read(store, key, now);
  return Object.hasOwn(places, film) ? (places[film]?.[0] ?? null) : null;
}

/**
 * Keeps the place of the account in the film. At the start and at the end of the film, the place goes
 *
 * @param total The length of the film in seconds
 */
export function keepFilmPlace(account: string, film: string, at: number, total: number, now: number = Date.now()): void {
  const store = storage();
  const key = keyOf(account);
  if (store === null || key === null || !IDENTIFIER.test(film)) {
    return;
  }
  const { [film]: before, ...others } = read(store, key, now);
  const isKept = at >= FILM_PLACE_MARGIN_SECONDS && at <= total - FILM_PLACE_MARGIN_SECONDS;
  if (isKept || before !== undefined) {
    write(store, key, isKept ? { ...others, [film]: [Math.floor(at), now] } : others);
  }
}

/**
 * Everything that the browser keeps of an account, when it signs out: the texts that were not sent and the places in films
 */
export function removeWhatIsKeptOfAccount(account: string): void {
  removeKeptTextsOfAccount(account);
  const store = storage();
  const key = keyOf(account);
  if (store !== null && key !== null) {
    removeKey(store, key);
  }
}

/**
 * What is too old or cannot be read, of every account: when the application starts
 */
export function removeExpiredKept(now: number = Date.now()): void {
  removeExpiredKeptTexts(now);
  const store = storage();
  if (store === null) {
    return;
  }
  storedKeys(store, FILM_PLACES_KEY_PREFIX).forEach((key) => write(store, key, read(store, key, now)));
}
