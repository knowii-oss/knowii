import { router } from '@inertiajs/react';
import { forgetTextsOfClosedSpaces, forgetTextsOfCommunity } from './typed-texts';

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
 * A free lesson is a page of a space that the member cannot read (#1881, ADR 0086), so no navigation says that it closed. The tab
 * remembers that it showed one, a lock page that lists some, or a search that found one (#123), by community, and forgets its history at each sign of a change: a change of the spaces of this
 * community (forgetFreeLessons, called by CommunityShell), a new live connection, a refusal, a lock page of this community, and
 * the first page of this community after a page that does not listen to it.
 *
 * To forget the key changes nothing on the screen: no visit starts, and an open form keeps its text. The key is one for the
 * whole history of the tab, so the pages of the other spaces are asked again too.
 *
 * What the member typed in a chat space, or as a comment in a space, and did not send goes too (typed-texts.ts): at a navigation without the space, and
 * for the whole community, its conversations too, at each page that says that the reader is not a member of it. Not at the
 * other refusals, which can be a wrong address, and not at case 3, which says nothing of an access.
 *
 * The tab keeps only the cuids of the spaces that it could read and whether it showed a free lesson, by community, in memory and in its `sessionStorage`, which
 * also lives through a full load of the page.
 *
 * The limits:
 *
 * - a tab that is offline, or that makes no request and has no live connection, keeps its pages until its next page or its
 *   next connection;
 * - a tab that never got a navigation (only the dashboard, the notifications or "Your events") knows no space, so it clears
 *   nothing;
 * - a page that opens while the connection is down does not load its navigation again when the connection comes back: its
 *   own community is compared at the next page;
 * - a page outside the community (the dashboard, another community) does not hear that a free lesson of it closed: "Back" from
 *   there to the lesson shows this one page, until the next page. The server gives every other page.
 */

export const HISTORY_SPACES_KEY = 'knowii:history-spaces';

const NO_ACCESS_PAGE = 'Communities/NoAccess';
const LOCK_PAGE = 'Spaces/Locked';
const FREE_LESSON_PAGE = 'SpacePages/Preview';
const SEARCH_PAGE = 'Search/Index';

/**
 * The cuids of the spaces that the reader can open. The public chat spaces are apart: the public page of a community never
 * names them (App\Support\PublicCommunity::tree)
 */
export interface ReadableSpaces {
  spaces: string[];
  publicChats: string[];
}

/**
 * What the tab knows of a community. `freeLesson`: it showed a free lesson of a space that the reader cannot open (#1881)
 */
interface KnownSpaces extends ReadableSpaces {
  freeLesson?: true;
}

export interface ShownPage {
  component: string;
  props: unknown;
  url?: string;
}

// The spaces that this document could read last, by community: undefined before the first look at the storage of the tab
let lastSpaces: Record<string, KnownSpaces> | undefined;
// The community of the page on the screen: null for a page of no community, and in a new document
let onScreen: string | null = null;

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

const communityOf = ({ props }: ShownPage): string | null => readableSpacesOf(props)?.community ?? null;

/**
 * Whether the page is a lock page with the titles of free lessons (LockedSpaceException.php)
 */
const listsFreeLessons = ({ component, props }: ShownPage): boolean =>
  component === LOCK_PAGE && isRecord(props) && Array.isArray(props['freePreviews']) && props['freePreviews'].length > 0;

/**
 * Whether the results of a search hold a free lesson of a space that the reader cannot open: the space is locked, or has no cuid (#123)
 */
export const holdsFreeLesson = (results: readonly unknown[]): boolean =>
  results.some((result) => {
    const space = isRecord(result) ? result['space'] : null;
    return isRecord(space) && (space['locked'] === true || space['cuid'] === undefined);
  });

const findsFreeLessons = ({ component, props }: ShownPage): boolean => {
  const search = component === SEARCH_PAGE && isRecord(props) ? props['search'] : null;
  const results = isRecord(search) ? search['results'] : null;
  const pages = isRecord(results) ? results['pages'] : null;
  return isRecord(pages) && Array.isArray(pages['items']) && holdsFreeLesson(pages['items']);
};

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

const isKnownSpaces = (value: unknown): value is KnownSpaces =>
  isRecord(value) && Array.isArray(value['spaces']) && Array.isArray(value['publicChats']);

function remembered(): Record<string, KnownSpaces> {
  if (lastSpaces === undefined) {
    lastSpaces = {};
    try {
      const stored: unknown = JSON.parse(window.sessionStorage.getItem(HISTORY_SPACES_KEY) ?? '{}');
      if (isRecord(stored)) {
        lastSpaces = Object.fromEntries(Object.entries(stored).filter((entry): entry is [string, KnownSpaces] => isKnownSpaces(entry[1])));
      }
    } catch {
      // A browser that gives no storage: the memory of the document is all there is
    }
  }

  return lastSpaces;
}

function remember(spaces: Record<string, KnownSpaces>): void {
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
 * Call it when the open page of a community gets a free lesson without a visit: "Load more" of its search
 */
export function rememberFreeLesson(community: string): void {
  const known = remembered();
  remember({ ...known, [community]: { ...(known[community] ?? { spaces: [], publicChats: [] }), freeLesson: true } });
}

/**
 * Call it when the spaces of a community, or their free lessons, may have changed: no event says which lesson closed. Returns
 * whether the history was cleared
 */
export function forgetFreeLessons(community: string): boolean {
  const showed = remembered()[community]?.freeLesson === true;
  if (showed) {
    router.clearHistory();
  }

  return showed;
}

/**
 * Call it with each page before the page is shown. The history is cleared when the page is a refusal, or when its navigation
 * no longer holds a space of the community that the tab could read. After a free lesson, also at a lock page of its community
 * and when the tab comes back to it. Returns whether it was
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
  const before: KnownSpaces = known[shown.community] ?? { spaces: [], publicChats: [] };
  // The public page of a community says nothing about its public chat spaces: they stay as the tab knew them
  const publicChats = page.component === 'Communities/Public' ? before.publicChats : shown.publicChats;
  const open = new Set([...shown.spaces, ...publicChats]);
  const mayBeClosed = before.freeLesson === true && (page.component === LOCK_PAGE || onScreen !== shown.community);
  const closed = mayBeClosed || [...before.spaces, ...before.publicChats].some((space) => !open.has(space));
  if (closed) {
    forgetHistory();
  }
  forgetTextsOfClosedSpaces(shown.community, open);
  const showsFreeLesson =
    before.freeLesson === true || page.component === FREE_LESSON_PAGE || listsFreeLessons(page) || findsFreeLessons(page);
  remember({
    ...remembered(),
    [shown.community]: { spaces: shown.spaces, publicChats, ...(showsFreeLesson ? { freeLesson: true } : {}) },
  });

  return closed;
}

/**
 * Call it with the props of the page on the screen when the live connection starts. The history is cleared when the tab
 * could read the spaces of a community that is not the one on the screen, or showed a free lesson of that one. Returns whether
 * it was
 */
export function forgetHistoryOfOtherCommunities(props: unknown): boolean {
  const known = remembered();
  const shown = readableSpacesOf(props)?.community;
  const own = shown === undefined ? undefined : known[shown];
  const mayBeClosed = Object.keys(known).some((community) => community !== shown) || own?.freeLesson === true;
  if (mayBeClosed) {
    forgetHistory();
    // The next navigation of the community on the screen is still compared with what the tab could read
    remember(shown === undefined || own === undefined ? {} : { [shown]: own });
  }

  return mayBeClosed;
}

/**
 * Watch each page: the first page of the document now, then every page that a visit or a partial reload brings, through the
 * event `beforeUpdate` of Inertia, which fires before the page goes in the history and on the screen. Call it once, with the
 * first page, before the application starts. It returns the stop
 */
export function startHistoryOfReadableSpaces(initialPage: ShownPage): () => void {
  onScreen = null;
  forgetHistoryOfClosedSpaces(initialPage);
  onScreen = communityOf(initialPage);

  const stops = [
    router.on('beforeUpdate', (event) => {
      forgetHistoryOfClosedSpaces(event.detail.page);
      onScreen = communityOf(event.detail.page);
    }),
    // "Back" brings a page of the history without `beforeUpdate`. From a page outside the community, it can be a free lesson that
    // closed meanwhile: this one shows, and the server gives every other page
    router.on('navigate', (event) => {
      const community = communityOf(event.detail.page);
      if (community !== null && community !== onScreen) {
        forgetFreeLessons(community);
      }
      onScreen = community;
    }),
  ];

  return () => stops.forEach((stop) => stop());
}
