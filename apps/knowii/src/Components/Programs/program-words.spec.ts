import { describe, expect, it } from 'vitest';
import { dayText, hourText, PROGRAM_WORDS, roundTimeText, timeText } from './program-words';

const NO_BREAK = '\u00a0';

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
    expect([1, 2].map(PROGRAM_WORDS.goneSteps)).toEqual(['1 step lost what it points at.', '2 steps lost what they point at.']);
  });
});

describe('the progress of a person (#1864)', () => {
  it('says a day without its year in this year, and with it in another one', () => {
    const today = new Date(2026, 11, 26);
    expect(dayText(new Date(2026, 2, 3, 12), null, today).replaceAll(NO_BREAK, ' ')).toBe('3 March');
    // A prop of a page is a text
    expect(dayText(new Date(2025, 2, 3, 12).toISOString(), null, today).replaceAll(NO_BREAK, ' ')).toBe('3 March 2025');
  });

  it('says no year for a day to come in the next six months, and the day of the clock of the reader (#1865)', () => {
    const today = new Date(2026, 11, 26);
    const say = (at: Date | string, zone?: string) => dayText(at, zone, today).replaceAll(NO_BREAK, ' ');
    expect(say(new Date(2027, 0, 14, 12))).toBe('14 January');
    expect(say(new Date(2027, 7, 14, 12))).toBe('14 August 2027');
    expect(say('2027-01-14T23:30:00Z', 'UTC')).toBe('14 January');
    expect(say('2027-01-14T23:30:00Z', 'Asia/Tokyo')).toBe('15 January');
    expect(hourText('2027-01-14T23:30:00Z', 'Asia/Tokyo')).toBe('08:30');
  });

  it('says the year by the clock of the reader around New Year (#1865)', () => {
    // Already 2027 in Tokyo, still 2026 in Los Angeles
    const today = new Date('2026-12-31T20:00:00Z');
    const say = (zone: string) => dayText('2026-12-31T10:00:00Z', zone, today).replaceAll(NO_BREAK, ' ');
    expect(say('America/Los_Angeles')).toBe('31 December');
    expect(say('Asia/Tokyo')).toBe('31 December 2026');
  });

  it('counts one and several', () => {
    expect([PROGRAM_WORDS.stepsDone(0, 1), PROGRAM_WORDS.stepsDone(3, 7)]).toEqual(['0 of 1 step done', '3 of 7 steps done']);
    expect([1, 2].map(PROGRAM_WORDS.newSteps)).toEqual(['1 step is new since then.', '2 steps are new since then.']);
    expect([1, 2].map(PROGRAM_WORDS.markedAsDone)).toEqual(['1 step marked as done.', '2 steps marked as done.']);
  });

  it('says that the day goes with a leave after the end', () => {
    expect(PROGRAM_WORDS.leaveText(new Date(new Date().getFullYear(), 2, 3, 12)).replaceAll(NO_BREAK, ' ')).toBe(
      'What you marked as done stays. The day you completed it, 3 March, goes.',
    );
  });
});
