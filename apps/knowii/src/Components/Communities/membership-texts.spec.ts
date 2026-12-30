import { describe, expect, it } from 'vitest';
import { closedDoorWords, comeBackSentence } from './membership-texts';

const UNTIL = '2031-01-06T13:05:27Z';
const END = 'Mon 6 Jan 2031, 14:05 Central European Standard Time';

describe('comeBackSentence (#1910)', () => {
  it.each([
    ['open', false, 'You can join again at any time.'],
    ['open', true, 'You can join again when there is a place.'],
    // An invitation comes first, whatever the places are
    ['invitation', false, 'To come back, you need a new invitation.'],
    ['invitation', true, 'To come back, you need a new invitation.'],
    [undefined, false, null],
    [undefined, true, null],
  ] as const)('says how a person comes back: %s, full: %s', (joinPolicy, isFull, words) => {
    expect(comeBackSentence(joinPolicy, isFull)).toBe(words);
  });

  it.each([
    ['open', false, `Nobody new can join until ${END}. To come back before then, you need an invitation.`],
    // An invitation gives no place in a full community
    ['open', true, `You can join again when there is a place, but not before ${END}.`],
    ['invitation', false, 'To come back, you need a new invitation.'],
    ['invitation', true, 'To come back, you need a new invitation.'],
    [undefined, false, null],
  ] as const)('during a pause: %s, full: %s', (joinPolicy, isFull, words) => {
    expect(comeBackSentence(joinPolicy, isFull, END)).toBe(words);
  });
});

describe('closedDoorWords (#1910)', () => {
  it.each([
    ['nothing', {}, null],
    [
      'no free place',
      { is_full: true },
      '\u2068חורש\u2069 is full at the moment. You can join when there is a place. Ask the person who sent you this link.',
    ],
    ['a pause', { joins_paused_until: UNTIL }, `Nobody new can join \u2068חורש\u2069 until ${END}.`],
    ['both: the pause only', { is_full: true, joins_paused_until: UNTIL }, `Nobody new can join \u2068חורש\u2069 until ${END}.`],
  ] as const)('the words in the place of "Join": %s', (_, places, words) => {
    expect(closedDoorWords({ name: 'חורש', ...places }, 'Europe/Brussels', true)).toBe(words);
  });

  it('without a link there is nobody to ask, and an account without a time zone reads the one of the browser', () => {
    expect(closedDoorWords({ name: 'Atlas', is_full: true }, null)).toBe(
      'Atlas is full at the moment. You can join when there is a place.',
    );
    expect(closedDoorWords({ name: 'Atlas', joins_paused_until: UNTIL }, null)).toMatch(
      /^Nobody new can join Atlas until \w{3} 6 Jan 2031, \d\d:\d\d \D+\.$/,
    );
  });
});
