import { describe, expect, it } from 'vitest';
import type { InertiaSharedProps } from '@knowii/common';
import { opensMemberPages } from './member-account';

const props = (user: object | null, hasEmailVerification = true) =>
  ({ auth: { user }, jetstream: { hasEmailVerification } }) as unknown as InertiaSharedProps;

describe('who opens the pages of a member (#1580)', () => {
  it.each([
    ['a person with a verified address', props({ email_verified_at: '2026-01-01' }), true],
    ['a person who did not verify it', props({ email_verified_at: null }), false],
    ['the same person, on an instance that does not check the addresses', props({ email_verified_at: null }, false), true],
    ['a visitor', props(null), false],
    ['an answer without the shared props', {}, false],
  ])('%s: %s', (_who, shared, opens) => {
    expect(opensMemberPages(shared)).toBe(opens);
  });
});
