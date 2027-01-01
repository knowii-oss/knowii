import { describe, expect, it } from 'vitest';
import type { LineFacts, LineSays } from './line-words';
import { LineWords } from './line-words';

/**
 * What stands on the page, second by second: each change with the second in which it came
 */
function says(facts: (second: number) => LineFacts, seconds: number, words = new LineWords()): [number, LineSays | null][] {
  const seen: [number, LineSays | null][] = [];
  for (let second = 1; second <= seconds; second += 1) {
    const before = words.now;
    const now = words.says(facts(second), second * 1000);
    if (now !== before) {
      seen.push([second, now]);
    }
  }
  return seen;
}

describe('one message about the line at a time (#1934, rooms design 6.1)', () => {
  it.each([
    ['silent', 1, 21],
    ['unsent', 6, 23],
    ['all', 1, 21],
    ['some', 1, 21],
    ['fewer', 6, 25],
    ['unheard', 11, 30],
    ['busy', 11, 30],
  ] as const)('%s comes in second %i, and goes in second %i when it ends after 20', (one, comes, goes) => {
    expect(says((second) => ({ [one]: second <= 20 }), 60)).toEqual([
      [comes, one],
      [goes, null],
    ]);
  });

  it('says what counts more first, and the next one when this is over', () => {
    const facts = (second: number): LineFacts => ({
      busy: true,
      unheard: second < 60,
      fewer: second < 40,
      all: second < 20,
      unsent: second < 10,
      silent: second < 8,
    });
    expect(says(facts, 100)).toEqual([
      [1, 'silent'],
      [8, 'unsent'],
      [12, 'all'],
      [20, 'fewer'],
      [44, 'unheard'],
      [69, 'busy'],
    ]);
  });

  it('does not say the same again within two minutes', () => {
    const facts = (second: number): LineFacts => ({ silent: second % 30 < 5 });
    const comes = says(facts, 300).filter(([, one]) => one === 'silent');
    expect(comes.map(([second]) => second)).toEqual([1, 150, 300]);
  });

  it('says it after the two minutes when it is still true', () => {
    expect(says((second) => ({ all: second !== 10 }), 200)).toEqual([
      [1, 'all'],
      [10, null],
      [130, 'all'],
    ]);
  });

  it('says it again at once for somebody who changed something', () => {
    const words = new LineWords();
    words.says({ all: true }, 0);
    words.says({}, 1000);
    expect(words.says({ all: true }, 2000)).toBeNull();
    words.forgets();
    expect(words.says({ all: true }, 3000)).toBe('all');
  });

  it('goes from "some pictures" to "the pictures" at once, and not back', () => {
    expect(says((second) => (second < 5 ? { some: true } : second < 10 ? { all: true } : second < 15 ? { some: true } : {}), 20)).toEqual([
      [1, 'some'],
      [5, 'all'],
      [15, null],
    ]);
  });

  it('counts a good second between bad ones as bad, and starts anew after a longer end', () => {
    expect(says((second) => ({ busy: second % 3 !== 0 }), 12)).toEqual([[11, 'busy']]);
    expect(says((second) => ({ busy: second % 8 < 4 }), 60)).toEqual([]);
  });
});
