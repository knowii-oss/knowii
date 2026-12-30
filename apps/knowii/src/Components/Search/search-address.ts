import type { SearchKind, SearchResult } from '@knowii/common';
import {
  EVENT_URL,
  PAGE_URL,
  POST_URL,
  RESOURCE_URL,
  SEARCH_KIND_QUERY_PARAM,
  SEARCH_PAGE_SIZE,
  SEARCH_SHOWN_QUERY_PARAM,
  SEARCH_URL,
} from '@knowii/common';
import { COMMENT_QUERY_PARAM } from '@/Components/Notifications/notification-link';

interface AskedSearch {
  query: string;
  kind: SearchKind | null;
  /** How many results of the kind show, when "Load more" added some */
  shown?: number;
}

/**
 * The address of a search. It says all that the page needs to show the same results again. Its query is in alphabetical order, as the server
 * writes it, so the page keeps one address
 */
export function searchAddress(communitySlug: string, { query, kind, shown = 0 }: AskedSearch): string {
  const parameters = new URLSearchParams({
    ...(kind === null ? {} : { [SEARCH_KIND_QUERY_PARAM]: kind }),
    query,
    ...(kind !== null && shown > SEARCH_PAGE_SIZE ? { [SEARCH_SHOWN_QUERY_PARAM]: String(shown) } : {}),
  });

  return `${route(SEARCH_URL, { communitySlug })}?${parameters}`;
}

/**
 * The page of a result. A comment opens the page of its item, at the comment: `withItemHash` gives the address its "#" when the page opens
 */
export function resultAddress(communitySlug: string, result: SearchResult): string {
  const base = { communitySlug, spaceSlug: result.space.slug };
  const { type, slug } = result.item ?? { type: result.type, slug: result.slug ?? '' };
  const address = {
    post: () => route(POST_URL, { ...base, postSlug: slug }),
    lesson: () => route(PAGE_URL, { ...base, pageSlug: slug }),
    page: () => route(PAGE_URL, { ...base, pageSlug: slug }),
    event: () => route(EVENT_URL, { ...base, eventSlug: slug }),
    resource: () => route(RESOURCE_URL, { ...base, resourceSlug: slug }),
    // A comment always has its item
    comment: () => route(SEARCH_URL, { communitySlug }),
  }[type]();

  return result.item === null ? address : `${address}?${COMMENT_QUERY_PARAM}=${encodeURIComponent(result.cuid)}`;
}
