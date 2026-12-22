import { describe, expect, it } from 'vitest';
import { contentRemovalInputSchema, memberRemovalInputSchema } from './removal.schema';
import { MODERATION_GROUNDS } from './report.schema';

describe('the reason of a removal (#1394, reports design decision 19)', () => {
  it('content: the rule is required, and the note with two rules only', () => {
    expect(contentRemovalInputSchema.safeParse({ ground: null }).success).toBe(false);
    for (const ground of MODERATION_GROUNDS) {
      const needsNote = ground === 'policy_illegal' || ground === 'community_rules';
      expect(contentRemovalInputSchema.safeParse({ ground }).success).toBe(!needsNote);
      expect(contentRemovalInputSchema.safeParse({ ground, note: '  ' }).success).toBe(!needsNote);
      expect(contentRemovalInputSchema.safeParse({ ground, note: 'Why' }).success).toBe(true);
    }
  });

  it('a member: the rule and the note are always required', () => {
    expect(memberRemovalInputSchema.safeParse({ ground: null, note: 'Why' }).success).toBe(false);
    for (const ground of MODERATION_GROUNDS) {
      expect(memberRemovalInputSchema.safeParse({ ground }).success).toBe(false);
      expect(memberRemovalInputSchema.safeParse({ ground, note: ' ' }).success).toBe(false);
      expect(memberRemovalInputSchema.safeParse({ ground, note: 'Why' }).success).toBe(true);
    }
  });

  it('a note holds 1,000 characters at most', () => {
    expect(contentRemovalInputSchema.safeParse({ ground: 'policy_spam', note: 'a'.repeat(1000) }).success).toBe(true);
    expect(contentRemovalInputSchema.safeParse({ ground: 'policy_spam', note: 'a'.repeat(1001) }).success).toBe(false);
  });
});
