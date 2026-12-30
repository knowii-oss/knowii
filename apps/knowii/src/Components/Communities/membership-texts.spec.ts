import { describe, expect, it } from 'vitest';
import { comeBackSentence } from './membership-texts';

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
});
