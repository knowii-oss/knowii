import { z } from 'zod';
import {
  MAX_LENGTH_LOCK_SCREEN_BODY,
  MAX_LENGTH_LOCK_SCREEN_IMAGE_ALT,
  MAX_LENGTH_LOCK_SCREEN_TITLE,
  MAX_LENGTH_SPACE_URL,
  MAX_LENGTH_WAY_IN_NAME,
  MAX_LENGTH_WAY_IN_TEXT,
  MAX_LOCK_SCREEN_WAYS_IN,
} from '../constants';
import { safeHttpUrl } from '../utils/safe-url.fn';
import { lockedSpaceSchema } from './space.schema';

/**
 * Lock screens (#1421, ADR 0082). WARNING: aligned with SpaceLockScreenResource (back-end). The locked shape of a space
 * (`lockedSpaceSchema`) is in space.schema.ts, beside the shape of a space that the reader reads.
 */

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
      // The width that the image takes on the page (StoredImage::SIZES_SINGLE): null without `srcset`
      sizes: z.string().nullable(),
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

/**
 * The message of a link of a way in that is not an http or https address (design 6.5, point 4)
 */
export const WAY_IN_URL_MESSAGE = 'Use an address that starts with http:// or https://';

/**
 * The rule of the server for a link (`url:http,https`, the pattern of `Str::isUrl()`), for http and https only: the editor
 * refuses what the server refuses, with the same words. An IPv6 host is checked loosely. WARNING: aligned with
 * Str::isUrl() of the framework; way-in-urls.json holds the cases that the client and the server tests both read
 */
const SERVER_URL_PATTERN = new RegExp(
  [
    '^https?://',
    // Basic auth (optional)
    '(?:(?:(?:[_.\\p{L}\\p{N}-]|%[0-9A-Fa-f]{2})+:)?(?:(?:[_.\\p{L}\\p{N}-]|%[0-9A-Fa-f]{2})+)@)?',
    // A domain name with its levels, a single-level name, an IPv4 address or an IPv6 address
    '(?:(?:(?:[\\p{L}\\p{N}\\p{S}\\p{M}\\-_]+\\.)+(?:xn--[a-z0-9-]+|[\\p{L}\\p{N}\\p{M}]+)|[a-z0-9\\-_]+)\\.?|\\d{1,3}\\.\\d{1,3}\\.\\d{1,3}\\.\\d{1,3}|\\[[0-9a-f:.]+\\])',
    // A port (optional)
    '(?::[0-9]+)?',
    // A path
    "(?:/(?:[\\p{L}\\p{N}\\-._~!$&'()*+,;=:@]|%[0-9A-Fa-f]{2})*)*",
    // A query (optional)
    "(?:\\?(?:[\\p{L}\\p{N}\\-._~!$&'\\[\\]()*+,;=:@/?]|%[0-9A-Fa-f]{2})*)?",
    // A fragment (optional)
    "(?:#(?:[\\p{L}\\p{N}\\-._~!$&'()*+,;=:@/?]|%[0-9A-Fa-f]{2})*)?$",
  ].join(''),
  'iu',
);

/**
 * Whether the server takes this text as the link of a way in: a full http or https address
 */
export function wayInUrlAccepted(value: string): boolean {
  return safeHttpUrl(value) !== null && SERVER_URL_PATTERN.test(value);
}

/**
 * The number of characters of a text as the server counts them (a character, not a UTF-16 unit: an emoji counts one)
 */
export function characterCount(value: string): number {
  return [...value].length;
}

/**
 * A text of `max` characters at most, counted as the server counts them
 */
const textOf = (max: number, error: string) => z.string().refine((value) => characterCount(value) <= max, { error });

/**
 * One way in of the form of the editor. WARNING: aligned with UpdateSpaceLockScreen.php
 */
export const wayInFormSchema = z.object({
  name: z
    .string()
    .trim()
    .min(1, { error: 'Enter the name of the way in' })
    .pipe(textOf(MAX_LENGTH_WAY_IN_NAME, `The name is too long (maximum ${MAX_LENGTH_WAY_IN_NAME} characters)`)),
  text: z
    .string()
    .trim()
    .pipe(textOf(MAX_LENGTH_WAY_IN_TEXT, `The short text is too long (maximum ${MAX_LENGTH_WAY_IN_TEXT} characters)`)),
  url: z
    .string()
    .trim()
    .max(MAX_LENGTH_SPACE_URL, { error: `The link is too long (maximum ${MAX_LENGTH_SPACE_URL} characters)` })
    .refine(wayInUrlAccepted, { error: WAY_IN_URL_MESSAGE }),
});
export type WayInForm = z.infer<typeof wayInFormSchema>;

/**
 * The form of the lock screen editor (#1421, design 6.4). An empty title, text or image description is "none". WARNING:
 * aligned with UpdateSpaceLockScreen.php
 */
export const lockScreenFormSchema = z.object({
  show_locked: z.boolean(),
  title: z
    .string()
    .trim()
    .pipe(textOf(MAX_LENGTH_LOCK_SCREEN_TITLE, `The title is too long (maximum ${MAX_LENGTH_LOCK_SCREEN_TITLE} characters)`)),
  body: textOf(MAX_LENGTH_LOCK_SCREEN_BODY, `The text is too long (maximum ${MAX_LENGTH_LOCK_SCREEN_BODY} characters)`),
  image_upload_cuid: z.string().nullable(),
  image_alt: z
    .string()
    .trim()
    .pipe(
      textOf(
        MAX_LENGTH_LOCK_SCREEN_IMAGE_ALT,
        `The image description is too long (maximum ${MAX_LENGTH_LOCK_SCREEN_IMAGE_ALT} characters)`,
      ),
    ),
  ways_in: z.array(wayInFormSchema).max(MAX_LOCK_SCREEN_WAYS_IN, { error: `Add ${MAX_LOCK_SCREEN_WAYS_IN} ways in at most` }),
});
export type LockScreenForm = z.infer<typeof lockScreenFormSchema>;

/**
 * The body of `PUT .../spaces/{lockedSpace}/lock-screen`: the whole lock screen and the switch, in one write
 */
export interface LockScreenUpdateInput {
  show_locked: boolean;
  title: string | null;
  body: string | null;
  image_upload_cuid: string | null;
  image_alt: string | null;
  ways_in: WayIn[];
}

/**
 * The body of the write from the values of the form: an empty field is null, and the ways in keep their order
 */
export function lockScreenUpdateInput(form: LockScreenForm): LockScreenUpdateInput {
  const orNull = (value: string) => (value.trim() === '' ? null : value);
  return {
    show_locked: form.show_locked,
    title: orNull(form.title),
    body: orNull(form.body),
    image_upload_cuid: form.image_upload_cuid,
    image_alt: form.image_upload_cuid === null ? null : orNull(form.image_alt),
    ways_in: form.ways_in.map((wayIn) => ({ name: wayIn.name, text: wayIn.text, url: wayIn.url })),
  };
}

/**
 * The values of the form for a lock screen as its writers read it. The server fills an empty title with the name of the
 * space: the field shows it empty (the name stays its placeholder), and an empty field is saved as "no title"
 */
export function lockScreenFormValues(lockScreen: SpaceLockScreen, showLocked: boolean): LockScreenForm {
  return {
    show_locked: lockScreen.show_locked ?? showLocked,
    title: lockScreen.title === lockScreen.space.name ? '' : lockScreen.title,
    body: lockScreen.body ?? '',
    image_upload_cuid: lockScreen.image_upload_cuid ?? null,
    image_alt: lockScreen.image?.alt ?? '',
    ways_in: lockScreen.ways_in.map((wayIn) => ({ name: wayIn.name, text: wayIn.text, url: wayIn.url })),
  };
}
