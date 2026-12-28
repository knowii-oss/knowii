import { z } from 'zod';
import { STORAGE_FULL_REASON } from '../constants';

/**
 * The storage of a community (#1909, ADR 0089), for its owner and its admins
 */

// WARNING: aligned with KnowiiStorageKind.php
export const STORAGE_KINDS = ['replays', 'images', 'course_files', 'article_images'] as const;
export type StorageKind = (typeof STORAGE_KINDS)[number];

// WARNING: aligned with KnowiiStorageState.php
export const STORAGE_STATES = ['room', 'nearly_full', 'full'] as const;
export type StorageState = (typeof STORAGE_STATES)[number];

// WARNING: aligned with KnowiiStoragePlace.php
export const STORAGE_PLACES = ['post', 'comment', 'page', 'chat_message', 'event', 'lock_screen', 'course', 'article'] as const;
export type StoragePlaceKind = (typeof STORAGE_PLACES)[number];

/**
 * WARNING: aligned with LargestFiles.php
 */
export const storageFileSchema = z.object({
  kind: z.enum(STORAGE_KINDS),
  // Null for an image that a private conversation shows too, and for one that nothing shows
  name: z.string().nullable(),
  bytes: z.number().int(),
  // Where the reader deletes the file. Null: a private conversation, or nothing shows it
  place: z
    .object({
      kind: z.enum(STORAGE_PLACES),
      title: z.string().nullable(),
      space: z.string(),
      // Another personal community of the same account; null for the community of the page
      community: z.string().nullable(),
      url: z.string(),
      // How many more places show the image: never a private one
      others: z.number().int(),
    })
    .nullable(),
  is_private: z.boolean(),
  // An image that nothing shows goes by itself at this moment
  goes_on: z.string().nullable(),
});
export type StorageFile = z.infer<typeof storageFileSchema>;

/**
 * WARNING: aligned with CommunityStorageResource.php
 */
export const communityStorageSchema = z.object({
  // `account`: a personal community. The numbers are of all the personal communities of its owner, which share one limit
  scope: z.enum(['community', 'account']),
  used_bytes: z.number().int(),
  // The three are null on an instance without a limit
  limit_bytes: z.number().int().nullable(),
  left_bytes: z.number().int().nullable(),
  state: z.enum(STORAGE_STATES).nullable(),
  // This community alone
  community_bytes: z.number().int(),
  kinds: z.array(z.object({ kind: z.enum(STORAGE_KINDS), bytes: z.number().int(), files: z.number().int() })),
  largest_files: z.array(storageFileSchema),
  // An image that nothing shows goes in the first night when it is so many days old
  unused_images_days: z.number().int(),
});
export type CommunityStorage = z.infer<typeof communityStorageSchema>;

/**
 * The `metadata` of a file that finds no room. The address of the page "Storage" is for the people who see the storage only.
 * WARNING: aligned with StorageFullException.php
 */
export const storageFullSchema = z.object({ reason: z.literal(STORAGE_FULL_REASON), storage_url: z.string().optional() });
