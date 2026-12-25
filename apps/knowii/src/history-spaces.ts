import { router } from '@inertiajs/react';
import { forgetTextsOfClosedSpaces, forgetTextsOfCommunity } from './Components/Chat/typed-texts';

/*
 * When the access to a space ends, the tab forgets the pages of that space. Inertia keeps each page in the history of the
 * browser, encrypted with a key that stays in the storage of the tab (App\Support\BrowserHistory). A tab learns that an
 * access ended in three ways, and forgets that key at each one: "Back" then asks the server for the page.
 *
 * 1. A page brings the navigation of a community, and a space that the tab could read is not in it any more, or is shown
 *    locked (forgetHistoryOfClosedSpaces). A reload of the shell after a live event brings the navigation too.
 * 2. The server refuses a page (forgetHistoryOfClosedSpaces), or the reload of the open page (CommunityShell).
 * 3. The live connection starts, for the first time or again: the server ends the connections of an account whose access
 *    shrinks (ADR 0075). The shell loads the navigation of its own community again. The tab does not ask about the other
 *    communities, so it forgets their pages (forgetHistoryOfOtherCommunities, called by NotificationsProvider).
 *
 * To forget the key changes nothing on the screen: no visit starts, and an open form keeps its text. The key is one for the
 * whole history of the tab, so the pages of the other spaces are asked again too.
 *
 * What the member typed in a chat space and did not send goes too (typed-texts.ts): at a navigation without the space, and
 * for the whole community, its conversations too, at each page that says that the reader is not a member of it. Not at the
 * other refusals, which can be a wrong address, and not at case 3, which says nothing of an access.
 *
 * The tab keeps only the cuids of the spaces that it could read, by community, in memory and in its `sessionStorage`, which
 * also lives through a full load of the page.
 *
 * The limits:
 *
 * - a tab that is offline, or that makes no request and has no live connection, keeps its pages until its next page or its
 *   next connection;
 * - a tab that never got a navigation (only the dashboard, the notifications or "My events") knows no space, so it clears
 *   nothing;
 * - a page that opens while the connection is down does not load its navigation again when the connection comes back: its
 *   own community is compared at the next page.
 */

export const HISTORY_SPACES_KEY = 'knowii:history-spaces';

const NO_ACCESS_PAGE = 'Communities/NoAccess';

/**
 * The cuids of the spaces that the reader can open. The public chat spaces are apart: the public page of a community never
 * names them (App\Support\PublicCommunity::tree)
 */
export interface ReadableSpaces {
  spaces: string[];
  publicChats: string[];
}

export interface ShownPage {
  component: string;
  props: unknown;
  url?: string;
}

// The spaces that this document could read last, by community: undefined before the first look at the storage of the tab
let lastSpaces: Record<string, ReadableSpaces> | undefined;

const isRecord = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value);

/**
 * The community of a page, and the spaces of its navigation that the reader can open: null for a page without a navigation
 */
export function readableSpacesOf(props: unknown): ({ community: string } & ReadableSpaces) | null {
  if (!isRecord(props) || !isRecord(props['community']) || !Array.isArray(props['spaceGroups'])) {
    return null;
  }
  const community = props['community']['cuid'];
  if (typeof community !== 'string') {
    return null;
  }

  const readable: ReadableSpaces = { spaces: [], publicChats: [] };
  for (const group of props['spaceGroups'] as unknown[]) {
    for (const space of isRecord(group) && Array.isArray(group['spaces']) ? (group['spaces'] as unknown[]) : []) {
      if (isRecord(space) && space['locked'] !== true && typeof space['cuid'] === 'string') {
        const isPublicChat = space['type'] === 'chat' && space['visibility'] === 'public';
        (isPublicChat ? readable.publicChats : readable.spaces).push(space['cuid']);
      }
    }
  }

  return { community, ...readable };
}

/**
 * Whether the page says that the server refused the address: the error page for a 403 or a 404 (bootstrap/app.php), or the
 * page without access of a community
 */
export function isRefusedPage({ component, props }: ShownPage): boolean {
  if (component === NO_ACCESS_PAGE) {
    return true;
  }

  return component === 'Error' && isRecord(props) && (props['status'] === 403 || props['status'] === 404);
}

/**
 * The address (slug) of the community of a page whose reader is not a member of it: the page without access, the public page
 * and every page of a public space. Null for the other pages
 */
function communityWithoutReader({ component, props, url }: ShownPage): string | null {
  if (component === NO_ACCESS_PAGE) {
    // The page can name nothing of the community: its address does
    const [, area, slug] = new URL(url ?? '', window.location.origin).pathname.split('/');
    return area === 'community' && slug ? decodeURIComponent(slug) : null;
  }
  // WARNING: aligned with CommunityResource, which says it on each page of a community
  const community = isRecord(props) ? props['community'] : null;
  return isRecord(community) && community['is_member'] === false && typeof community['slug'] === 'string' ? community['slug'] : null;
}

const isReadableSpaces = (value: unknown): value is ReadableSpaces =>
  isRecord(value) && Array.isArray(value['spaces']) && Array.isArray(value['publicChats']);

function remembered(): Record<string, ReadableSpaces> {
  if (lastSpaces === undefined) {
    lastSpaces = {};
    try {
      const stored: unknown = JSON.parse(window.sessionStorage.getItem(HISTORY_SPACES_KEY) ?? '{}');
      if (isRecord(stored)) {
        lastSpaces = Object.fromEntries(
          Object.entries(stored).filter((entry): entry is [string, ReadableSpaces] => isReadableSpaces(entry[1])),
        );
      }
    } catch {
      // A browser that gives no storage: the memory of the document is all there is
    }
  }

  return lastSpaces;
}

function remember(spaces: Record<string, ReadableSpaces>): void {
  lastSpaces = spaces;
  try {
    window.sessionStorage.setItem(HISTORY_SPACES_KEY, JSON.stringify(spaces));
  } catch {
    // See remembered()
  }
}

/**
 * Forget every page of the history of the tab, and the spaces that go with them
 */
export function forgetHistory(): void {
  router.clearHistory();
  remember({});
}

/**
 * Call it with each page before the page is shown. The history is cleared when the page is a refusal, or when its navigation
 * no longer holds a space of the community that the tab could read. Returns whether it was
 */
export function forgetHistoryOfClosedSpaces(page: ShownPage): boolean {
  const known = remembered();
  const left = communityWithoutReader(page);
  if (left !== null) {
    forgetTextsOfCommunity(left);
  }
  if (isRefusedPage(page)) {
    // The spaces stay known: the next navigation of the community says which one closed
    const reads = Object.keys(known).length > 0;
    if (reads) {
      router.clearHistory();
    }

    return reads;
  }

  const shown = readableSpacesOf(page.props);
  if (shown === null) {
    return false;
  }
  const before = known[shown.community] ?? { spaces: [], publicChats: [] };
  // The public page of a community says nothing about its public chat spaces: they stay as the tab knew them
  const publicChats = page.component === 'Communities/Public' ? before.publicChats : shown.publicChats;
  const open = new Set([...shown.spaces, ...publicChats]);
  const closed = [...before.spaces, ...before.publicChats].some((space) => !open.has(space));
  if (closed) {
    forgetHistory();
  }
  forgetTextsOfClosedSpaces(shown.community, open);
  remember({ ...remembered(), [shown.community]: { spaces: shown.spaces, publicChats } });

  return closed;
}

/**
 * Call it with the props of the page on the screen when the live connection starts. The history is cleared when the tab
 * could read the spaces of a community that is not the one on the screen. Returns whether it was
 */
export function forgetHistoryOfOtherCommunities(props: unknown): boolean {
  const known = remembered();
  const shown = readableSpacesOf(props)?.community;
  const others = Object.keys(known).some((community) => community !== shown);
  if (others) {
    const own = shown === undefined ? undefined : known[shown];
    forgetHistory();
    // The next navigation of the community on the screen is still compared with what the tab could read
    remember(shown === undefined || own === undefined ? {} : { [shown]: own });
  }

  return others;
}

/**
 * Watch each page: the first page of the document now, then every page that a visit or a partial reload brings, through the
 * event `beforeUpdate` of Inertia, which fires before the page goes in the history and on the screen. Call it once, with the
 * first page, before the application starts. It returns the stop
 */
export function startHistoryOfReadableSpaces(initialPage: ShownPage): () => void {
  forgetHistoryOfClosedSpaces(initialPage);

  return router.on('beforeUpdate', (event) => {
    forgetHistoryOfClosedSpaces(event.detail.page);
  });
}
