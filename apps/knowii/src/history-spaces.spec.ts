import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { http, router } from '@inertiajs/react';
import { textsOf } from './typed-texts';
import { startHistoryOfOneAccount } from './history-account';
import {
  forgetFreeLessons,
  forgetHistoryOfOtherCommunities,
  HISTORY_SPACES_KEY,
  isRefusedPage,
  readableSpacesOf,
  rememberFreeLesson,
  startHistoryOfReadableSpaces,
} from './history-spaces';

/*
 * When the access to a space ends, the tab forgets the pages of that space, with the real router of Inertia and its real
 * encryption: only the network is replaced.
 */

const ORIGIN = window.location.origin;

interface Navigation {
  community: string;
  spaces?: Array<string | { locked: string } | { publicChat: string }>;
}

function entryOf(space: string | { locked: string } | { publicChat: string }): Record<string, unknown> {
  if (typeof space === 'string') {
    return { cuid: space, name: `Space ${space}`, type: 'discussion', visibility: 'public' };
  }

  return 'locked' in space ? { cuid: space.locked, locked: true } : { cuid: space.publicChat, type: 'chat', visibility: 'public' };
}

/**
 * The props of a page of a community: its navigation, with one space group per space
 */
function propsOf({ community, spaces }: Navigation, account = 'ada'): Record<string, unknown> {
  return {
    auth: { user: { cuid: account } },
    community: { cuid: community },
    ...(spaces === undefined
      ? {}
      : {
          spaceGroups: spaces.map((space) => ({
            cuid: 'group',
            spaces: [entryOf(space)],
          })),
        }),
  };
}

interface Answer {
  component: string;
  status: number;
  props: Record<string, unknown>;
}

function pageAt(url: string, { component, props }: Answer) {
  return {
    component,
    url,
    version: 'spec',
    props: { errors: {}, ...props },
    flash: {},
    rescuedProps: [],
    rememberedState: {},
    encryptHistory: true,
  };
}

// The server of this spec: what it answers for each address, and the addresses that it was asked for
const answers = new Map<string, Answer>();
let asked: string[] = [];

// What happened, in its order: a clear of the history, and each page that was shown
let order: string[] = [];

let stops: Array<() => void> = [];

async function visit(url: string, props: Record<string, unknown>, { component = 'Spaces/Show', status = 200 } = {}): Promise<void> {
  answers.set(url, { component, status, props });
  order = [];
  asked = [];
  await router.visit(url);
  await vi.waitFor(() => expect(order).toContain(`show ${url}`));
}

/**
 * The button "Back" of the browser, until a page shows
 */
async function back(): Promise<void> {
  order = [];
  asked = [];
  window.history.back();
  await vi.waitFor(() => expect(order.some((step) => step.startsWith('show '))).toBe(true));
}

beforeAll(async () => {
  window.sessionStorage.clear();
  window.history.replaceState(null, '', '/dashboard');
  // jsdom has none: the router scrolls to the top of each page
  vi.spyOn(window, 'scrollTo').mockImplementation(() => undefined);
  const first: Answer = { component: 'Dashboard', status: 200, props: { auth: { user: { cuid: 'ada' } } } };

  http.setClient({
    request: (config) => {
      const url = new URL(String(config.url), ORIGIN);
      asked.push(url.pathname);
      const answer = answers.get(url.pathname) ?? first;
      // A partial reload answers the props that it asked for only
      const only = config.headers?.['X-Inertia-Partial-Data'];
      const props = typeof only === 'string' ? Object.fromEntries(only.split(',').map((key) => [key, answer.props[key]])) : answer.props;

      return Promise.resolve({
        status: answer.status,
        headers: { 'x-inertia': 'true' },
        data: JSON.stringify(pageAt(url.pathname, { ...answer, props })),
      });
    },
  });

  const clearHistory = router.clearHistory.bind(router);
  vi.spyOn(router, 'clearHistory').mockImplementation(() => {
    order.push('clear');
    clearHistory();
  });

  stops = [startHistoryOfOneAccount(first.props), startHistoryOfReadableSpaces(first)];
  router.init({
    initialPage: pageAt('/dashboard', first),
    resolveComponent: (name) => Promise.resolve(name),
    swapComponent: ({ page, preserveState }) => {
      order.push(`show ${page.url}`);
      if (preserveState) {
        order.push('same state');
      }

      return Promise.resolve();
    },
  });
  await vi.waitFor(() => expect(order).toContain('show /dashboard'));
});

beforeEach(async () => {
  // Each test starts from a tab that read two spaces of the harbour and one of the library
  answers.clear();
  forgetHistoryOfOtherCommunities({});
  await visit('/community/library/space/books', propsOf({ community: 'library', spaces: ['books'] }));
  await visit('/community/harbour/space/plans', propsOf({ community: 'harbour', spaces: ['plans', 'talk'] }));
  await visit('/community/harbour/space/talk', propsOf({ community: 'harbour', spaces: ['plans', 'talk'] }));
  vi.mocked(router.clearHistory).mockClear();
  order = [];
  asked = [];
});

afterAll(() => {
  stops.forEach((stop) => stop());
  vi.restoreAllMocks();
});

describe('what the tab knows of the spaces', () => {
  it('reads the community and its open spaces from the navigation of a page', () => {
    expect(readableSpacesOf(propsOf({ community: 'harbour', spaces: ['plans', { locked: 'vault' }, { publicChat: 'lounge' }] }))).toEqual({
      community: 'harbour',
      spaces: ['plans'],
      publicChats: ['lounge'],
    });
    expect(readableSpacesOf(propsOf({ community: 'harbour', spaces: [] }))).toEqual({ community: 'harbour', spaces: [], publicChats: [] });
    expect(readableSpacesOf({ community: { cuid: 'harbour' }, spaceGroups: [{ cuid: 'empty' }, null] })).toEqual({
      community: 'harbour',
      spaces: [],
      publicChats: [],
    });
    expect(readableSpacesOf(propsOf({ community: 'harbour' }))).toBeNull();
    expect(readableSpacesOf({ community: null, spaceGroups: [] })).toBeNull();
    expect(readableSpacesOf({ community: {}, spaceGroups: [] })).toBeNull();
    expect(readableSpacesOf(null)).toBeNull();
  });

  it('knows a refused page', () => {
    expect(isRefusedPage({ component: 'Error', props: { status: 403 } })).toBe(true);
    expect(isRefusedPage({ component: 'Error', props: { status: 404 } })).toBe(true);
    expect(isRefusedPage({ component: 'Communities/NoAccess', props: {} })).toBe(true);
    expect(isRefusedPage({ component: 'Error', props: { status: 503 } })).toBe(false);
    expect(isRefusedPage({ component: 'Spaces/Show', props: { status: 403 } })).toBe(false);
  });

  it('keeps the cuids of the spaces, and nothing else of them', () => {
    expect(JSON.parse(window.sessionStorage.getItem(HISTORY_SPACES_KEY) ?? '')).toEqual({
      library: { spaces: ['books'], publicChats: [] },
      harbour: { spaces: ['plans', 'talk'], publicChats: [] },
    });
  });
});

describe('the pages stay while the access stays', () => {
  it('shows the page of before from the history, without the server', async () => {
    await back();

    expect(order).toContain('show /community/harbour/space/plans');
    expect(asked).toEqual([]);
  });

  it('keeps the history for a new space, a page without a navigation, a partial reload, another community and an error of the server', async () => {
    await visit('/community/harbour/space/talk', propsOf({ community: 'harbour', spaces: ['talk', 'news', 'plans'] }));
    await router.reload({ only: ['errors'] });
    await visit('/dashboard', { auth: { user: { cuid: 'ada' } } }, { component: 'Dashboard' });
    await visit('/community/library/space/books', propsOf({ community: 'library', spaces: ['books'] }));
    await visit('/broken', { status: 500 }, { component: 'Error', status: 500 });

    expect(router.clearHistory).not.toHaveBeenCalled();
  });

  it('keeps the history for the public page of the community, which never names a public chat space', async () => {
    const withChat = propsOf({ community: 'harbour', spaces: ['plans', 'talk', { publicChat: 'lounge' }] });
    await visit('/community/harbour/space/plans', withChat);
    await visit('/community/harbour', propsOf({ community: 'harbour', spaces: ['plans', 'talk'] }), { component: 'Communities/Public' });
    await visit('/community/harbour/space/plans', withChat);

    expect(router.clearHistory).not.toHaveBeenCalled();
  });
});

describe('the pages leave the history when the access ends', () => {
  it.each([
    ['is not in the navigation any more', ['talk']],
    ['is shown locked', [{ locked: 'plans' }, 'talk']],
  ])('at the next page of the community, when a space %s: "Back" asks the server', async (_what, spaces) => {
    await visit('/community/harbour/space/talk', propsOf({ community: 'harbour', spaces }));
    expect(order.slice(0, 2)).toEqual(['clear', 'show /community/harbour/space/talk']);

    // The server refuses the page of the space now
    answers.set('/community/harbour/space/plans', { component: 'Error', status: 404, props: { status: 404 } });
    await back();
    expect(asked).toEqual(['/community/harbour/space/plans']);
  });

  it('at the public page of the community, for another space; the public chat space stays known', async () => {
    await visit('/community/harbour/space/plans', propsOf({ community: 'harbour', spaces: ['plans', 'talk', { publicChat: 'lounge' }] }));
    await visit('/community/harbour', propsOf({ community: 'harbour', spaces: ['plans'] }), { component: 'Communities/Public' });
    expect(order[0]).toBe('clear');

    // The next page of a space has the whole navigation: the chat space closed too
    await visit('/community/harbour/space/plans', propsOf({ community: 'harbour', spaces: ['plans'] }));
    expect(order[0]).toBe('clear');
  });

  it('at a partial reload of the navigation, on the page that is open: the page keeps its state, and no visit starts', async () => {
    answers.set('/community/harbour/space/talk', {
      component: 'Spaces/Show',
      status: 200,
      props: propsOf({ community: 'harbour', spaces: ['talk'] }),
    });
    await router.reload({ only: ['spaceGroups'] });
    await vi.waitFor(() => expect(order).toContain('same state'));

    expect(order).toEqual(['clear', 'show /community/harbour/space/talk', 'same state']);
    // The reload is the only request
    expect(asked).toEqual(['/community/harbour/space/talk']);

    await back();
    expect(asked).toEqual(['/community/harbour/space/plans']);
  });

  it.each([
    ['the error page for a 403', 'Error', 403],
    ['the error page for a 404', 'Error', 404],
    ['the page without access', 'Communities/NoAccess', 403],
  ])('at a page that the server refuses: %s', async (_what, component, status) => {
    await visit('/community/harbour/space/plans/post/one', { status }, { component, status });
    expect(order[0]).toBe('clear');

    // The next navigation says which space closed: the history is cleared again
    await visit('/community/harbour', propsOf({ community: 'harbour', spaces: ['talk'] }));
    expect(order[0]).toBe('clear');
    await visit('/community/harbour/space/talk', propsOf({ community: 'harbour', spaces: ['talk'] }));
    expect(order).not.toContain('clear');
  });

  it('when the live connection starts: the pages of the communities that are not on the screen', async () => {
    expect(forgetHistoryOfOtherCommunities(propsOf({ community: 'harbour', spaces: ['plans', 'talk'] }))).toBe(true);
    expect(order).toEqual(['clear']);
    expect(asked).toEqual([]);

    // The community on the screen stays known: its next navigation is compared
    expect(JSON.parse(window.sessionStorage.getItem(HISTORY_SPACES_KEY) ?? '')).toEqual({
      harbour: { spaces: ['plans', 'talk'], publicChats: [] },
    });
    expect(forgetHistoryOfOtherCommunities(propsOf({ community: 'harbour', spaces: ['plans', 'talk'] }))).toBe(false);
    // On a page of no community, every community is another one
    expect(forgetHistoryOfOtherCommunities({})).toBe(true);
    expect(forgetHistoryOfOtherCommunities({})).toBe(false);
  });
});

// No navigation says that a free lesson closed: the space of it is not in it, or shows locked, before and after (#1881)
describe('the pages of the free lessons leave the history when a mark may be gone', () => {
  const harbour = () => propsOf({ community: 'harbour', spaces: ['plans', 'talk', { locked: 'course' }] });
  const FIRST = '/community/harbour/space/course/page/first';
  const SECOND = '/community/harbour/space/course/page/second';
  const HOME = '/community/harbour';
  const readBoth = async () => {
    await visit(FIRST, harbour(), { component: 'SpacePages/Preview' });
    await visit(SECOND, harbour(), { component: 'SpacePages/Preview' });
  };
  // The two marks are taken away: the server gives the lock page
  const takeMarksAway = () => {
    for (const url of [FIRST, SECOND]) {
      answers.set(url, { component: 'Spaces/Locked', status: 403, props: harbour() });
    }
  };

  it('keeps them while nothing says that a mark is gone', async () => {
    await readBoth();
    await back();
    expect(order).toContain(`show ${FIRST}`);
    expect(asked).toEqual([]);
    expect(router.clearHistory).not.toHaveBeenCalled();
  });

  it('at a change of the spaces of the community, on another page of it: each "Back" asks the server', async () => {
    await readBoth();
    await visit(HOME, harbour());
    takeMarksAway();

    expect(forgetFreeLessons('harbour')).toBe(true);
    await back();
    expect(asked).toEqual([SECOND]);
    await back();
    expect(asked).toEqual([FIRST]);
  });

  it('at each change: the tab goes on knowing that it showed one', async () => {
    await readBoth();
    expect(forgetFreeLessons('harbour')).toBe(true);
    await visit(HOME, harbour());
    expect(forgetFreeLessons('harbour')).toBe(true);
    // Not for a community whose free lessons it never showed
    expect(forgetFreeLessons('library')).toBe(false);
    expect(forgetFreeLessons('nobody')).toBe(false);
  });

  it('when the live connection starts, also for the community on the screen', async () => {
    await readBoth();
    forgetHistoryOfOtherCommunities(harbour());
    vi.mocked(router.clearHistory).mockClear();

    expect(forgetHistoryOfOtherCommunities(harbour())).toBe(true);
    expect(router.clearHistory).toHaveBeenCalledOnce();
  });

  it('at a lock page of the community, and not at one of another community', async () => {
    await readBoth();
    await visit('/community/harbour/space/course', harbour(), { component: 'Spaces/Locked', status: 403 });
    expect(order[0]).toBe('clear');

    await visit('/community/library/space/vault', propsOf({ community: 'library', spaces: ['books', { locked: 'vault' }] }), {
      component: 'Spaces/Locked',
      status: 403,
    });
    expect(order).not.toContain('clear');
  });

  it('at the first page of the community after a page that does not listen to it', async () => {
    await readBoth();
    await visit('/dashboard', { auth: { user: { cuid: 'ada' } } }, { component: 'Dashboard' });
    expect(order).not.toContain('clear');
    await visit(HOME, harbour());
    expect(order[0]).toBe('clear');
    await visit('/community/harbour/space/plans', harbour());
    expect(order).not.toContain('clear');
  });

  it('also when "Back" led to that page', async () => {
    await visit('/dashboard', { auth: { user: { cuid: 'ada' } } }, { component: 'Dashboard' });
    await visit(FIRST, harbour(), { component: 'SpacePages/Preview' });
    await back();
    expect(order).toContain('show /dashboard');
    await visit(HOME, harbour());
    expect(order[0]).toBe('clear');
  });

  it('when "Back" leads from outside to the lesson: only that one shows, and the server gives each other page', async () => {
    await readBoth();
    await visit('/dashboard', { auth: { user: { cuid: 'ada' } } }, { component: 'Dashboard' });
    takeMarksAway();

    // The limit: a page outside the community does not hear of the change
    await back();
    expect(order).toContain(`show ${SECOND}`);
    expect(asked).toEqual([]);

    await visit(HOME, harbour());
    await back();
    expect(asked).toEqual([SECOND]);
    await back();
    expect(asked).toEqual([FIRST]);
  });

  it('at the first page of a new document, from what the tab stored', async () => {
    await readBoth();
    expect(JSON.parse(window.sessionStorage.getItem(HISTORY_SPACES_KEY) ?? '')).toHaveProperty('harbour.freeLesson', true);

    vi.resetModules();
    const afterLoad = await import('./history-spaces');
    const { router: routerOfTheDocument } = await import('@inertiajs/react');
    const clear = vi.spyOn(routerOfTheDocument, 'clearHistory');
    afterLoad.startHistoryOfReadableSpaces({ component: 'Spaces/Show', props: harbour() })();
    expect(clear).toHaveBeenCalledOnce();
  });

  it('keeps the page that a visit from outside opens', async () => {
    await visit('/dashboard', { auth: { user: { cuid: 'ada' } } }, { component: 'Dashboard' });
    await visit(FIRST, harbour(), { component: 'SpacePages/Preview' });
    await visit(HOME, harbour());
    await back();
    expect(order).toContain(`show ${FIRST}`);
    expect(asked).toEqual([]);
  });

  it('also a lock page that lists free lessons', async () => {
    const course = '/community/library/space/vault';
    const library = propsOf({ community: 'library', spaces: ['books', { locked: 'vault' }] });
    await visit(course, { ...library, freePreviews: [] }, { component: 'Spaces/Locked', status: 403 });
    expect(forgetFreeLessons('library')).toBe(false);
    await visit(course, { ...library, freePreviews: [{ cuid: 'first' }] }, { component: 'Spaces/Locked', status: 403 });
    expect(forgetFreeLessons('library')).toBe(true);
  });
});

describe('a search that found a free lesson (#123)', () => {
  const garden = propsOf({ community: 'garden', spaces: ['beds', { locked: 'course' }] });
  const found = (...spaces: object[]) => ({
    ...garden,
    search: { results: { posts: { items: [] }, pages: { items: spaces.map((space) => ({ cuid: 'l1', space })) } } },
  });
  const SEARCH = '/community/garden/search';

  it.each([
    ['a space that shows locked', { cuid: 'course', name: 'Course', locked: true }, true],
    ['a hidden space, which gives no cuid', { name: 'Desk', locked: false }, true],
    ['a space that the member reads', { cuid: 'beds', name: 'Beds', locked: false }, false],
  ])('counts as the page of the lesson for %s', async (_what, space, isFree) => {
    await visit(SEARCH, found({ cuid: 'beds', locked: false }, space), { component: 'Search/Index' });
    expect(forgetFreeLessons('garden')).toBe(isFree);
  });

  it.each([
    ['before a question', { ...garden, search: { results: null } }],
    ['without a lesson', found()],
  ])('does not count %s', async (_what, props) => {
    await visit(SEARCH, props, { component: 'Search/Index' });
    expect(forgetFreeLessons('garden')).toBe(false);
  });

  it('counts for "Load more" too, and the spaces of the community stay known', async () => {
    await visit(SEARCH, found(), { component: 'Search/Index' });
    rememberFreeLesson('garden');
    expect(forgetFreeLessons('garden')).toBe(true);
    expect(JSON.parse(window.sessionStorage.getItem(HISTORY_SPACES_KEY) ?? '')).toMatchObject({
      garden: { spaces: ['beds'], freeLesson: true },
    });
  });
});

describe('the typed texts of a chat and of a comment go with the access (#1582, #1589)', () => {
  const textOf = (cuid: string, communityCuid: string, spaceCuid: string | null = cuid) =>
    textsOf('ada', { communityCuid, communitySlug: communityCuid, cuid, spaceCuid }).field(null);
  const texts = () => ({
    plans: textOf('plans', 'harbour').get(),
    talk: textOf('talk', 'harbour').get(),
    lounge: textOf('lounge', 'harbour').get(),
    grace: textOf('grace', 'harbour', null).get(),
    books: textOf('books', 'library').get(),
  });
  const ALL = { plans: 'a', talk: 'b', lounge: 'c', grace: 'd', books: 'e' };
  const navigation = (...spaces: string[]) => propsOf({ community: 'harbour', spaces: [...spaces, { publicChat: 'lounge' }] });
  // What a person who is not a member gets (CommunityResource)
  const left = { ...navigation('plans', 'talk'), community: { cuid: 'harbour', slug: 'harbour', is_member: false } };

  beforeEach(async () => {
    await visit('/community/harbour/space/talk', navigation('plans', 'talk'));
    textOf('plans', 'harbour').set('a');
    textOf('talk', 'harbour').set('b');
    textOf('lounge', 'harbour').set('c');
    textOf('grace', 'harbour', null).set('d');
    textOf('books', 'library').set('e');
  });

  it('those of a space that is not in the navigation any more', async () => {
    await visit('/community/harbour/space/talk', navigation('talk'));

    expect(texts()).toEqual({ ...ALL, plans: '' });
  });

  it('none at the start of the live connection, and those of a closed space at the next page of its community', async () => {
    forgetHistoryOfOtherCommunities(navigation('plans', 'talk'));
    expect(texts()).toEqual(ALL);

    // The tab does not remember that it could read "books": its text goes all the same
    await visit('/community/library/space/news', propsOf({ community: 'library', spaces: ['news'] }));
    expect(texts()).toEqual({ ...ALL, books: '' });
  });

  it('none while the person is a member, on any page of the community', async () => {
    await visit('/community/harbour/space/plans', { ...left, community: { ...left.community, is_member: true } });

    expect(texts()).toEqual(ALL);
  });

  it('none at a wrong address', async () => {
    await visit('/community/harbour/space/nothing', { status: 404 }, { component: 'Error', status: 404 });

    expect(texts()).toEqual(ALL);
  });

  it.each([
    ['refuses the reader, whose page names nothing', { kind: 'community', community: null }, 'Communities/NoAccess', 403],
    ['shows its public page to a person who is not a member', left, 'Communities/Public', 200],
    ['shows a public space to a person who is not a member', left, 'Spaces/Show', 200],
  ])('those of every room of a community that %s', async (_name, props, component, status) => {
    await visit(component === 'Spaces/Show' ? '/community/harbour/space/plans' : '/community/harbour', props, { component, status });

    expect(texts()).toEqual({ plans: '', talk: '', lounge: '', grace: '', books: 'e' });
  });

  it('all of them at a page for no account or for another one', async () => {
    await visit('/login', { auth: { user: null } }, { component: 'Auth/Login' });
    expect(texts()).toEqual({ plans: '', talk: '', lounge: '', grace: '', books: '' });

    textOf('talk', 'harbour').set('b');
    await visit('/dashboard', { auth: { user: { cuid: 'ada' } } }, { component: 'Dashboard' });
    // A visitor who signs in: no text of another account was there
    expect(textOf('talk', 'harbour').get()).toBe('b');
    await visit('/dashboard', { auth: { user: { cuid: 'grace' } } }, { component: 'Dashboard' });
    expect(textOf('talk', 'harbour').get()).toBe('');
    await visit('/dashboard', { auth: { user: { cuid: 'ada' } } }, { component: 'Dashboard' });
  });
});

describe('the memory of the tab', () => {
  it('compares the first page of a new document with what the tab stored', async () => {
    vi.resetModules();
    const afterLoad = await import('./history-spaces');
    const { router: routerOfTheDocument } = await import('@inertiajs/react');
    const clear = vi.spyOn(routerOfTheDocument, 'clearHistory');

    afterLoad.startHistoryOfReadableSpaces({ component: 'Spaces/Show', props: propsOf({ community: 'harbour', spaces: ['talk'] }) })();

    expect(clear).toHaveBeenCalledOnce();
    expect(JSON.parse(window.sessionStorage.getItem(HISTORY_SPACES_KEY) ?? '')).toEqual({ harbour: { spaces: ['talk'], publicChats: [] } });
  });

  it('starts again with another account', async () => {
    await visit('/dashboard', { auth: { user: { cuid: 'grace' } } }, { component: 'Dashboard' });
    expect(order[0]).toBe('clear');
    expect(window.sessionStorage.getItem(HISTORY_SPACES_KEY)).toBe('{}');

    await visit('/community/harbour/space/talk', propsOf({ community: 'harbour', spaces: ['talk'] }, 'grace'));
    expect(order).not.toContain('clear');
    await visit('/dashboard', { auth: { user: { cuid: 'ada' } } }, { component: 'Dashboard' });
  });

  it('works from its memory in a browser that gives no storage, and ignores a text that it did not write', async () => {
    const closed = { component: 'Spaces/Show', props: propsOf({ community: 'harbour', spaces: ['talk'] }) };
    window.sessionStorage.setItem(HISTORY_SPACES_KEY, 'not json');
    vi.resetModules();
    const withoutText = await import('./history-spaces');
    expect(withoutText.forgetHistoryOfClosedSpaces(closed)).toBe(false);
    window.sessionStorage.setItem(HISTORY_SPACES_KEY, JSON.stringify({ harbour: ['plans'] }));
    vi.resetModules();
    const withoutSpaces = await import('./history-spaces');
    expect(withoutSpaces.forgetHistoryOfClosedSpaces(closed)).toBe(false);

    vi.resetModules();
    const withoutStorage = await import('./history-spaces');
    const refuse = () => {
      throw new Error('no storage');
    };
    const getItem = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(refuse);
    const setItem = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(refuse);
    try {
      expect(
        withoutStorage.forgetHistoryOfClosedSpaces({ ...closed, props: propsOf({ community: 'harbour', spaces: ['plans', 'talk'] }) }),
      ).toBe(false);
      expect(withoutStorage.forgetHistoryOfClosedSpaces(closed)).toBe(true);
      expect(withoutStorage.forgetHistoryOfClosedSpaces(closed)).toBe(false);
    } finally {
      getItem.mockRestore();
      setItem.mockRestore();
    }
  });
});
