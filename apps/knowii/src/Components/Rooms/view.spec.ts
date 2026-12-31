import { describe, expect, it } from 'vitest';
import type { ConnectedPerson } from './connection';
import { SpeakerChoice, fitOf, shownOf } from './view';

const person = (cuid: string, more: Partial<ConnectedPerson> = {}): ConnectedPerson => ({
  cuid,
  isMe: cuid === 'me',
  microphone: true,
  camera: true,
  screen: false,
  speaking: false,
  weak: false,
  stopped: false,
  hand: null,
  ...more,
});
const people = (count: number) => ['me', ...'abcdefghijklmno'].slice(0, count).map((cuid) => person(cuid));
const NOTHING = { pinned: null, everybody: false };

describe('what is large in a live room (#1933)', () => {
  it('shows a person alone, and up to four as equals', () => {
    expect(shownOf(people(1), null, NOTHING, false)).toEqual({ kind: 'alone', large: null, small: ['me'], more: 0 });
    expect(shownOf(people(4), 'b', { pinned: null, everybody: true }, true)).toEqual({
      kind: 'equal',
      large: null,
      small: ['me', 'a', 'b', 'c'],
      more: 0,
    });
  });

  it('shows the speaker large from five on, never this person', () => {
    expect(shownOf(people(5), 'c', NOTHING, false)).toEqual({ kind: 'large', large: 'c', small: ['me', 'a', 'b', 'd'], more: 0 });
    expect(shownOf(people(5), null, NOTHING, false).large).toBe('a');
    expect(shownOf(people(5), 'me', NOTHING, false).large).toBe('a');
  });

  it('counts the ones without a picture', () => {
    expect(shownOf(people(12), 'c', NOTHING, false)).toMatchObject({ small: ['me', 'a', 'b', 'd', 'e'], more: 6 });
    expect(shownOf(people(12), 'c', NOTHING, true)).toMatchObject({ small: ['me', 'a', 'b'], more: 8 });
  });

  it('shows everybody: 12, or 4 on a phone, and always the one who speaks', () => {
    const everybody = { pinned: null, everybody: true };
    expect(shownOf(people(12), null, everybody, false)).toMatchObject({ kind: 'everybody', more: 0 });
    expect(shownOf(people(14), 'm', everybody, false)).toMatchObject({ more: 2 });
    expect(shownOf(people(14), 'm', everybody, false).small.at(-1)).toBe('m');
    expect(shownOf(people(6), 'e', everybody, true)).toMatchObject({ small: ['me', 'a', 'b', 'e'], more: 2 });
  });

  it('shows a shared screen large, with the speaker first beside it, and the kept person before the speaker (#1934)', () => {
    const shares = (count: number, who: string) => people(count).map((one) => ({ ...one, screen: one.cuid === who }));
    expect(shownOf(shares(2, 'a'), null, NOTHING, false)).toEqual({
      kind: 'screen',
      screen: 'a',
      large: null,
      small: ['a', 'me'],
      more: 0,
    });
    expect(shownOf(shares(12, 'a'), 'c', NOTHING, false)).toMatchObject({ screen: 'a', small: ['c', 'me', 'a', 'b'], more: 8 });
    expect(shownOf(shares(12, 'a'), 'c', NOTHING, true)).toMatchObject({ small: ['c', 'me', 'a'], more: 9 });
    expect(shownOf(shares(12, 'a'), 'c', { pinned: 'h', everybody: false }, true)).toMatchObject({ small: ['h', 'me', 'c'], more: 9 });
    // The own one too, also alone
    expect(shownOf(shares(1, 'me'), null, NOTHING, false)).toMatchObject({ kind: 'screen', screen: 'me', small: ['me'] });
    expect(shownOf(shares(6, 'a'), null, { pinned: null, everybody: true }, false).kind).toBe('everybody');
  });

  it('keeps the chosen picture large whoever speaks, with two people too, until the person goes', () => {
    const pinned = { pinned: 'b', everybody: false };
    expect(shownOf(people(6), 'c', pinned, false).large).toBe('b');
    expect(shownOf(people(3), null, pinned, false)).toMatchObject({ kind: 'large', large: 'b', small: ['me', 'a'] });
    expect(shownOf(people(2), null, pinned, false).kind).toBe('equal');
    expect(shownOf(people(1), null, { pinned: 'me', everybody: false }, false).kind).toBe('alone');
  });
});

describe('who speaks', () => {
  const speaking = (...cuids: string[]) => people(5).map((one) => ({ ...one, speaking: cuids.includes(one.cuid) }));

  it('changes after two seconds of speech, and not for a cough', () => {
    const choice = new SpeakerChoice();
    expect(choice.now(speaking(), 0)).toBeNull();
    expect(choice.now(speaking('a'), 100)).toBe('a');
    expect(choice.now(speaking(), 5000)).toBe('a');
    // 1.9 seconds
    expect(choice.now(speaking('b'), 6000)).toBe('a');
    expect(choice.now(speaking('b'), 7900)).toBe('a');
    expect(choice.now(speaking(), 7950)).toBe('a');
    // The count starts again
    expect(choice.now(speaking('b'), 8000)).toBe('a');
    expect(choice.now(speaking('b'), 9999)).toBe('a');
    expect(choice.now(speaking('b'), 10_000)).toBe('b');
  });

  it('stays while the speaker speaks too, and never chooses this person', () => {
    const choice = new SpeakerChoice();
    choice.now(speaking('a'), 0);
    expect(choice.now(speaking('a', 'b'), 5000)).toBe('a');
    expect(choice.now(speaking('me'), 9000)).toBe('a');
    expect(new SpeakerChoice().now(speaking('me'), 0)).toBeNull();
  });

  it('forgets a speaker who left', () => {
    const choice = new SpeakerChoice();
    choice.now(speaking('a'), 0);
    expect(choice.now([person('me'), person('b')], 100)).toBeNull();
    expect(choice.now([person('me'), person('b', { speaking: true })], 200)).toBe('b');
  });
});

describe('the size of the pictures', () => {
  it.each([
    ['one on a wide screen', 1280, 560, 1, 1],
    ['two on a wide screen', 1280, 560, 2, 2],
    ['four on a wide screen', 1280, 560, 4, 2],
    ['two on a phone', 344, 560, 2, 1],
    ['four on a phone', 344, 560, 4, 2],
  ])('%s', (_name, width, height, count, columns) => {
    const fit = fitOf(width, height, count);
    expect(fit.columns).toBe(columns);
    const rows = Math.ceil(count / columns);
    expect(fit.width * columns + 8 * (columns - 1)).toBeLessThanOrEqual(width);
    expect(fit.height * rows + 8 * (rows - 1)).toBeLessThanOrEqual(height);
    // Between 3:4 and 16:9
    expect(fit.width / fit.height).toBeGreaterThan(0.74);
    expect(fit.width / fit.height).toBeLessThan(1.79);
  });

  it('gives no size for no place', () => {
    expect(fitOf(10, 0, 3)).toEqual({ columns: 1, width: 0, height: 0 });
  });
});
