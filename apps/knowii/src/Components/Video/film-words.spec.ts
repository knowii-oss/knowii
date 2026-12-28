import { describe, expect, it } from 'vitest';
import { clock, FILM_WORDS, filmLength, spoken } from './film-words';

describe('the times of a film (#1937)', () => {
  it.each([
    [0, '0:00', 'the start'],
    [61.9, '1:01', '1 minute 1 second'],
    [1450, '24:10', '24 minutes 10 seconds'],
    [3600, '1:00:00', '1 hour'],
    [3725, '1:02:05', '1 hour 2 minutes 5 seconds'],
    [-3, '0:00', 'the start'],
  ])('%s seconds is %s, and a screen reader says %s', (seconds, shown, said) => {
    expect(clock(seconds)).toBe(shown);
    expect(spoken(seconds)).toBe(said);
  });

  it.each([
    [10_000, '1 min'],
    [2_700_000, '45 min'],
    [3_600_000, '1 h'],
    [3_720_000, '1 h 2 min'],
    [3_599_000, '1 h'],
  ])('%s ms is %s', (ms, words) => expect(filmLength(ms)).toBe(words));

  it('says the place and the length together', () => {
    expect(FILM_WORDS.placeOf(1450, 3720)).toBe('24 minutes 10 seconds of 1 hour 2 minutes');
  });
});
