import { describe, expect, it } from 'vitest';
import { joinWaitlistRequestSchema } from '../api/waitlist/join-waitlist-request.schema';
import { newCommunitySchema } from './community.schema';
import { newCommunityResourceSchema } from './new-community-resource.schema';

const messagesOf = (result: { success: boolean; error?: { issues: { path: PropertyKey[]; message: string }[] } | undefined }) =>
  Object.fromEntries((result.error?.issues ?? []).map((issue) => [issue.path.join('.'), issue.message]));

/*
 * A message of a form says what to do, in few words, as the messages of the other schemas do
 */
describe('The messages of the community, resource and waitlist forms', () => {
  it('say what to do for a new community', () => {
    expect(messagesOf(newCommunitySchema.safeParse({ name: 'a', description: '', visibility: 'x' }))).toEqual({
      name: 'Use between 3 and 64 characters',
      visibility: 'Choose the visibility of the community',
    });
    expect(messagesOf(newCommunitySchema.safeParse({ name: 'Notes & more', description: '', visibility: 'public' }))).toEqual({
      name: 'Use only letters, numbers, spaces, hyphens, apostrophes and the sign @',
    });
    // The signs that the message names
    expect(newCommunitySchema.safeParse({ name: "Ada's notes-2 @home", description: '', visibility: 'public' }).success).toBe(true);
  });

  it('say what to do for a new resource', () => {
    const resource = { url: 'https://example.com', name: '', level: 'beginner', type: 'article' };
    expect(messagesOf(newCommunityResourceSchema.safeParse({ ...resource, level: 'x' }))).toEqual({
      level: 'Choose the level of the resource',
    });
    const names = ['a', 'Notes & more'].map((name) =>
      JSON.stringify(newCommunityResourceSchema.safeParse({ ...resource, name }).error?.issues),
    );
    expect(names[0]).toMatch(/Use between \d+ and \d+ characters/);
    expect(names[1]).toContain('Use only letters, numbers, spaces, hyphens, commas, apostrophes and the sign @');
    expect(newCommunityResourceSchema.safeParse({ ...resource, name: "Ada's notes-2, @home" }).success).toBe(true);
    expect(JSON.stringify(newCommunityResourceSchema.safeParse({ ...resource, type: 'x' }).error?.issues)).toContain(
      'Choose the type of the resource',
    );
  });

  it('say what to do for the waitlist', () => {
    expect(messagesOf(joinWaitlistRequestSchema.safeParse({ email: 'x', turnstileToken: 't' }))).toEqual({
      email: 'Enter a valid email address.',
    });
  });
});
