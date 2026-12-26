import { describe, expect, it } from 'vitest';
import { PROGRAM_WORDS, roundTimeText, timeText } from './program-words';

// A number stays with its unit on one line
const joined = (text: string) => text.replace(/(\d+) (h|min)\b/g, '$1\u00A0$2');

describe('the time of a step and of a program (#1862)', () => {
  it.each([
    [1, '1 min', '1 min'],
    [9, '9 min', '9 min'],
    [12, '12 min', '10 min'],
    [13, '13 min', '15 min'],
    [57, '57 min', '55 min'],
    [58, '58 min', '1 h'],
    [60, '1 h', '1 h'],
    [74, '1 h 14 min', '1 h'],
    [75, '1 h 15 min', '1 h 30 min'],
    [285, '4 h 45 min', '5 h'],
    [299, '4 h 59 min', '5 h'],
    [329, '5 h 29 min', '5 h'],
    [330, '5 h 30 min', '6 h'],
    [1440, '24 h', '24 h'],
  ])('%i minutes: "%s" for a step, "about %s" for a program', (minutes, exact, round) => {
    expect(timeText(minutes)).toBe(joined(exact));
    expect(roundTimeText(minutes)).toBe(joined(round));
  });
});

describe('the facts of a program (#1862)', () => {
  it.each([
    [{ stages: 1, steps: 7, minutes: 85 }, '7 steps, about 1 h 30 min', '7 steps, about 1 h 30 min'],
    [{ stages: 1, steps: 1, minutes: null }, '1 step', '1 step'],
    [{ stages: 3, steps: 12, minutes: 350 }, '3 stages, 12 steps, about 6 h', '3 stages, about 6 h'],
    [{ stages: 2, steps: 5, minutes: null }, '2 stages, 5 steps', '2 stages'],
    [{ stages: 0, steps: 0, minutes: null }, 'No steps yet', 'No steps yet'],
    [{ stages: 2, steps: 0, minutes: null }, 'No steps yet', 'No steps yet'],
  ])('%j', (counts, facts, short) => {
    expect(PROGRAM_WORDS.facts(counts)).toBe(joined(facts));
    expect(PROGRAM_WORDS.shortFacts(counts)).toBe(joined(short));
  });

  it('counts one and several', () => {
    expect([1, 2].map(PROGRAM_WORDS.closedSteps)).toEqual(['1 step is not open for you yet', '2 steps are not open for you yet']);
    expect([1, 2].map(PROGRAM_WORDS.goneSteps)).toEqual(['1 step lost its page.', '2 steps lost their page.']);
  });
});
