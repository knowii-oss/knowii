import type { ApiResult, Paginated } from '@knowii/common';
import { answerInTime } from '@/Components/Chat/use-missed-messages';

// The most items that the server gives in one answer. WARNING: aligned with App\Support\Pagination
const MAX_LIMIT = 100;
/**
 * The requests that one read of a list makes at most
 */
export const MAX_SHOWN_REQUESTS = 10;

export type ListRequest<T> = (limit: number, offset: number) => Promise<ApiResult<Paginated<T>>>;

export interface ShownList<T> {
  items: T[];
  /**
   * "Load more" goes on from here, null when the list shows everything
   */
  nextOffset: number | null;
}

export interface LoadedAgain<T> extends ShownList<T> {
  totalCount: number;
}

/**
 * Reads a list again, as far as the page shows it: the first page, and the ones that "Load more" added. The items that were deleted
 * are out, the new ones are at their place, and "Load more" goes on after the last item that the page had.
 *
 * @param isNew An item that came after the page read the list: it moves the others down, so the read goes on after it
 * @returns Null when an answer failed: the page keeps what it shows
 */
export async function loadShownAgain<T extends { cuid: string }>(
  list: ListRequest<T>,
  shown: ShownList<T>,
  pageSize: number,
  isNew: (item: T) => boolean = () => false,
): Promise<LoadedAgain<T> | null> {
  const known = new Set(shown.items.map((item) => item.cuid));
  const items = new Map<string, T>();
  let missing = known.size;
  let offset: number | null = 0;
  let totalCount = 0;
  for (let request = 0; request < MAX_SHOWN_REQUESTS && offset !== null; request++) {
    const limit = Math.min(MAX_LIMIT, Math.max(pageSize, known.size - offset));
    const answer: ApiResult<Paginated<T>> = await answerInTime(list(limit, offset));
    if (!answer.ok) {
      return null;
    }
    const before = missing;
    let hasNew = false;
    for (const item of answer.data.items) {
      if (!items.has(item.cuid)) {
        items.set(item.cuid, item);
        missing -= known.has(item.cuid) ? 1 : 0;
        hasNew ||= !known.has(item.cuid) && isNew(item);
      }
    }
    offset = answer.data.pagination.nextOffset;
    totalCount = answer.data.pagination.totalCount;
    // An item that is missing now was deleted, or it is in another list
    if (items.size >= known.size && (missing === 0 || (missing === before && !hasNew))) {
      break;
    }
  }
  const loaded = [...items.values()];
  if (shown.nextOffset === null) {
    return { items: loaded, nextOffset: offset, totalCount };
  }
  // The page showed a part of the list: what is after this part stays for "Load more"
  const end = Math.max(loaded.findLastIndex((item) => known.has(item.cuid)) + 1, Math.min(pageSize, loaded.length));
  return end < loaded.length
    ? { items: loaded.slice(0, end), nextOffset: end, totalCount }
    : { items: loaded, nextOffset: offset, totalCount };
}
