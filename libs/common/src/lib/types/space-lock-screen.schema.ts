import { z } from 'zod';
import { spaceTypeSchema } from './space.schema';

/**
 * Locked spaces (#1421, ADR 0082). WARNING: aligned with LockedSpaceResource and SpaceLockScreenResource (back-end)
 */

/**
 * The locked shape of a space: what a member who sees the space locked learns of it, and nothing else
 */
export const lockedSpaceSchema = z.object({
  cuid: z.string(),
  name: z.string(),
  slug: z.string(),
  emoji: z.string(),
  type: spaceTypeSchema,
  space_group_cuid: z.string(),
  locked: z.literal(true),
});
export type LockedSpace = z.infer<typeof lockedSpaceSchema>;

export const wayInSchema = z.object({
  name: z.string(),
  // Plain text, empty when none
  text: z.string(),
  // An http or https address: put it in an `href` only through safeHttpUrl()
  url: z.string(),
});
export type WayIn = z.infer<typeof wayInSchema>;

/**
 * The lock screen of a space: every reader gets the first fields; the people who write it also get the others
 */
export const spaceLockScreenSchema = z.object({
  space: lockedSpaceSchema,
  // Never empty: the name of the space when no title is written
  title: z.string(),
  // HTML rendered by the server, without mention links and without video players; empty when there is no text
  body_html: z.string(),
  image: z
    .object({
      url: z.string(),
      width: z.number().int(),
      height: z.number().int(),
      // Null when the upload has no smaller version
      srcset: z.string().nullable(),
      // Empty: a decorative image
      alt: z.string(),
    })
    .nullable(),
  ways_in: z.array(wayInSchema),
  // For the people who write the lock screen only
  body: z.string().optional(),
  image_upload_cuid: z.string().nullable().optional(),
  show_locked: z.boolean().optional(),
  updated_at: z.string().nullable().optional(),
});
export type SpaceLockScreen = z.infer<typeof spaceLockScreenSchema>;
