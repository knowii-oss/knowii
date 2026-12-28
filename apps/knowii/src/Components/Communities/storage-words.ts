import type { StorageFile, StorageKind } from '@knowii/common';
import { bytesInWords, isolate } from '@knowii/common';

/**
 * The words of the storage of a community (#1909)
 */
export const KIND_NAMES: Record<StorageKind, string> = {
  replays: 'Films of replays',
  images: 'Images in posts, comments, chats, pages and events',
  course_files: 'Files of courses',
  article_images: 'Images of saved articles',
};

const THINGS: Record<StorageKind, [string, string]> = {
  replays: ['film', 'films'],
  images: ['image', 'images'],
  course_files: ['file', 'files'],
  article_images: ['article', 'articles'],
};

export const countInWords = (kind: StorageKind, count: number): string =>
  `${count.toLocaleString('en')} ${THINGS[kind][count === 1 ? 0 : 1]}`;

export const STORAGE_WORDS = {
  title: 'Storage',
  seeFiles: 'See the files',
  left: (bytes: number) => `${bytesInWords(bytes)} left`,
  nearlyFull: 'Nothing changes until the storage is full. Then nobody can add a file, and everything else goes on.',
  nearlyFullAccount: 'Nothing changes until the storage is full. Then you cannot add a file, and everything else goes on.',
  // One sentence for the state "full": a small file can still go through. WARNING: aligned with StorageMessages.php
  full: 'There is almost no room for new files',
  fullShared: 'When a file finds no room, people still write, comment, learn and join as before. Nothing is deleted.',
  fullAccount: 'When a file finds no room, you still write as before. Nothing is deleted.',
  makeRoom: 'To make room, delete what you do not need: the largest files are below.',
  account: (bytes: number) => `All your personal communities count together. This one takes ${bytesInWords(bytes)}.`,
  notCounted: 'Text, profile pictures and exports do not count.',
  deleteThere: 'Open the place of a file to delete it.',
  atOnce: 'The room of a film, a course file or an article is back at once.',
  nextNight: (days: number) =>
    `The room of an image is back in the next night, once the image is ${days === 1 ? '1 day' : `${days} days`} old.`,
};

/**
 * What a file is. A film and an image have no name: their place says which one it is
 */
export function fileName(file: StorageFile): string {
  if (file.name !== null) {
    return file.name;
  }
  if (file.kind === 'replays') {
    return 'The film of a replay';
  }
  if (file.is_private) {
    return 'An image in a private conversation';
  }
  return file.place === null ? 'An image that nothing shows' : 'An image';
}

/**
 * The words of the link to the place of a file
 */
export function placeName(place: NonNullable<StorageFile['place']>): string {
  switch (place.kind) {
    case 'comment':
      return place.title === null ? 'A comment' : `A comment on "${isolate(place.title)}"`;
    case 'chat_message':
      return 'A message in the chat';
    case 'lock_screen':
      return 'The lock screen';
    case 'course':
      return 'Whole course';
    case 'article':
      return 'Open the article';
    default:
      return isolate(place.title ?? place.space);
  }
}

/**
 * "Introductions, in My notes, and 2 more places"
 */
export function placeDetails({ space, community, others }: NonNullable<StorageFile['place']>): string {
  return [
    isolate(space),
    community === null ? null : `in ${isolate(community)}`,
    others > 0 ? `and ${others} more ${others === 1 ? 'place' : 'places'}` : null,
  ]
    .filter((part) => part !== null)
    .join(', ');
}

/**
 * The night in which an image goes by itself: "2 January", in the zone of the account when it has one
 */
export function nightInWords(at: string, zone: string | null): string {
  const format = (timeZone: string | null) =>
    new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long', ...(timeZone === null ? {} : { timeZone }) }).format(new Date(at));
  try {
    return format(zone);
  } catch {
    return format(null);
  }
}
