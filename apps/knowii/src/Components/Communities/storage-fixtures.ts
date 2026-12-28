import type { CommunityStorage, StorageFile } from '@knowii/common';

export const GB = 1024 * 1024 * 1024;

export const fileOf = (changes: Partial<StorageFile> = {}): StorageFile => ({
  kind: 'images',
  name: null,
  bytes: 6.1 * 1024 * 1024,
  place: { kind: 'post', title: 'After one year', space: 'Introductions', community: null, url: '/posts/after-one-year', others: 0 },
  is_private: false,
  goes_on: null,
  ...changes,
});

export const storageOf = (changes: Partial<CommunityStorage> = {}): CommunityStorage => ({
  scope: 'community',
  used_bytes: 3 * GB,
  limit_bytes: 10 * GB,
  left_bytes: 7 * GB,
  state: 'room',
  community_bytes: 3 * GB,
  kinds: [
    { kind: 'replays', bytes: 0, files: 0 },
    { kind: 'images', bytes: 2 * GB, files: 2814 },
    { kind: 'course_files', bytes: GB, files: 1 },
    { kind: 'article_images', bytes: 0, files: 0 },
  ],
  largest_files: [fileOf()],
  unused_images_days: 7,
  ...changes,
});
