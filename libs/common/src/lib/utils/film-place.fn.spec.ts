// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  FILM_PLACE_MAX_AGE_MS,
  FILM_PLACES_KEY_PREFIX,
  FILM_PLACES_MAX,
  keepFilmPlace,
  readFilmPlace,
  removeExpiredKept,
  removeWhatIsKeptOfAccount,
} from './film-place.fn';
import { readKeptText, writeKeptText } from './kept-text.fn';

const NOW = Date.parse('2026-12-28T10:00:00Z');
const HOUR = 3600;
const text = { fields: { title: 'Draft' }, changedAt: NOW, base: null };

beforeEach(() => window.localStorage.clear());
afterEach(() => vi.restoreAllMocks());

describe('the place in a film (#1937)', () => {
  it('is the last one, in whole seconds, for this account and this film only', () => {
    keepFilmPlace('ada', 'f1', 100.7, HOUR, NOW);
    keepFilmPlace('ada', 'f1', 1450.9, HOUR, NOW);
    keepFilmPlace('ada', 'f2', 60, HOUR, NOW);

    expect(readFilmPlace('ada', 'f1', NOW)).toBe(1450);
    expect(readFilmPlace('ada', 'f2', NOW)).toBe(60);
    expect(readFilmPlace('ben', 'f1', NOW)).toBeNull();
    expect(readFilmPlace('ada', 'f3', NOW)).toBeNull();
    expect(readFilmPlace('ada', 'constructor', NOW)).toBeNull();
  });

  it.each([
    [29.9, false],
    [30, true],
    [HOUR - 30, true],
    [HOUR - 29.9, false],
    [HOUR, false],
  ])('at second %s: kept %s, and the one of before goes at the start and at the end', (at, isKept) => {
    keepFilmPlace('ada', 'f1', 500, HOUR, NOW);
    keepFilmPlace('ada', 'f1', at, HOUR, NOW);

    expect(readFilmPlace('ada', 'f1', NOW)).toBe(isKept ? Math.floor(at) : null);
  });

  it('leaves no entry behind when the last place goes', () => {
    keepFilmPlace('ada', 'f1', 500, HOUR, NOW);
    keepFilmPlace('ada', 'f1', HOUR, HOUR, NOW);

    expect(window.localStorage).toHaveLength(0);
  });

  it('goes 90 days after the person watched', () => {
    keepFilmPlace('ada', 'f1', 500, HOUR, NOW);
    keepFilmPlace('ada', 'f2', 500, HOUR, NOW + 1000);

    expect(readFilmPlace('ada', 'f1', NOW + FILM_PLACE_MAX_AGE_MS)).toBe(500);
    expect(readFilmPlace('ada', 'f1', NOW + FILM_PLACE_MAX_AGE_MS + 1)).toBeNull();

    removeExpiredKept(NOW + FILM_PLACE_MAX_AGE_MS + 1);
    expect(window.localStorage.getItem(`${FILM_PLACES_KEY_PREFIX}ada`)).not.toContain('f1');
    expect(readFilmPlace('ada', 'f2', NOW + FILM_PLACE_MAX_AGE_MS + 1)).toBe(500);
    removeExpiredKept(NOW + FILM_PLACE_MAX_AGE_MS + 1001);
    expect(window.localStorage).toHaveLength(0);
  });

  it('is kept for the last 100 films', () => {
    for (let film = 0; film <= FILM_PLACES_MAX; film++) {
      keepFilmPlace('ada', `f${film}`, 100 + film, HOUR, NOW + film);
    }

    expect(readFilmPlace('ada', 'f0', NOW)).toBeNull();
    expect(readFilmPlace('ada', 'f1', NOW)).toBe(101);
    expect(readFilmPlace('ada', `f${FILM_PLACES_MAX}`, NOW)).toBe(100 + FILM_PLACES_MAX);
  });

  it('goes at the sign-out with the texts that were not sent, for this account only', () => {
    for (const account of ['ada', 'ben']) {
      keepFilmPlace(account, 'f1', 500, HOUR, NOW);
      writeKeptText({ account, kind: 'post', place: 's1' }, text);
    }

    removeWhatIsKeptOfAccount('ada');

    expect(readFilmPlace('ada', 'f1', NOW)).toBeNull();
    expect(readKeptText({ account: 'ada', kind: 'post', place: 's1' }, NOW)).toBeNull();
    expect(readFilmPlace('ben', 'f1', NOW)).toBe(500);
    expect(readKeptText({ account: 'ben', kind: 'post', place: 's1' }, NOW)).not.toBeNull();
  });

  it.each(['not json', '{}', '{"version":2,"places":{"f1":[500,1]}}', '{"version":1,"places":{"f1":["500",1]}}', '[]'])(
    'is not read from %s, and the next one takes its place',
    (stored) => {
      window.localStorage.setItem(`${FILM_PLACES_KEY_PREFIX}ada`, stored);
      expect(readFilmPlace('ada', 'f1', NOW)).toBeNull();

      keepFilmPlace('ada', 'f1', 500, HOUR, NOW);
      expect(readFilmPlace('ada', 'f1', NOW)).toBe(500);
    },
  );

  it('is not kept without an account or a film with a plain name', () => {
    keepFilmPlace('', 'f1', 500, HOUR, NOW);
    keepFilmPlace('ada:x', 'f1', 500, HOUR, NOW);
    keepFilmPlace('ada', '', 500, HOUR, NOW);
    keepFilmPlace('ada', '__proto__.x', 500, HOUR, NOW);

    expect(window.localStorage).toHaveLength(0);
  });

  it('is silent when the storage is blocked or full', () => {
    const refuse = () => {
      throw new DOMException('no', 'QuotaExceededError');
    };
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(refuse);
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(refuse);
    vi.spyOn(Storage.prototype, 'removeItem').mockImplementation(refuse);

    expect(() => keepFilmPlace('ada', 'f1', 500, HOUR, NOW)).not.toThrow();
    expect(readFilmPlace('ada', 'f1', NOW)).toBeNull();
    expect(() => removeWhatIsKeptOfAccount('ada')).not.toThrow();
    expect(() => removeExpiredKept(NOW)).not.toThrow();
  });
});
