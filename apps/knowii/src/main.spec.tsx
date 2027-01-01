import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { HttpNetworkError, HttpResponseError } from '@inertiajs/core';
import { http, router } from '@inertiajs/react';
import type * as ReactDOMClient from 'react-dom/client';
import type { ChatMessage, Post, ProgramStep } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { LOST_CONNECTION } from '@/Components/LostConnection';
import { emitSocketEvent, fakeEcho } from '@/test-utils/fake-echo';
import { stubListLayout } from '@/test-utils/list-layout';
import { spyOnFollowApi } from '@/test-utils/notifications';
import { stubScreen } from '@/test-utils/pointer';
import { programOf, programStepOf, triedOf } from '@/test-utils/programs';
import { startHistoryMoves } from './history-moves';
import { HISTORY_SPACES_KEY } from './history-spaces';
import { pageComponents } from './page-components';
import { chooseInMenu } from '@/test-utils/content-menu';
import { write } from '@/test-utils/write';

/*
 * The application as main.tsx starts it, with the real pages, router and encryption of the history: only the network, the
 * live connection and the layout around the page are replaced.
 */

vi.mock('./bootstrap', () => ({}));
// main.tsx keeps the root for itself, and the end of this file needs it
const roots = vi.hoisted((): { unmount: () => void }[] => []);
vi.mock('react-dom/client', async (original) => {
  const client = await original<typeof ReactDOMClient>();
  const createRoot: typeof client.createRoot = (...args) => {
    const root = client.createRoot(...args);
    roots.push(root);
    return root;
  };
  return { ...client, createRoot };
});
// The addresses of the global `route()` of this file
vi.mock('ziggy-js', () => ({ useRoute: () => (globalThis as unknown as { route: unknown }).route }));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));

const ORIGIN = window.location.origin;
const PERMISSIONS = { canManageSpaces: false, canContribute: true, canModerate: false, canReact: true, canManagePages: false };
const ONE_PAGE = { limit: 20, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: 1 };

const spaceOf = (cuid: string) => ({
  cuid,
  slug: cuid,
  name: `Space ${cuid}`,
  description: '',
  type: 'discussion',
  visibility: 'members',
  posting_policy: 'members',
  emoji: '',
  notification_level: 'all',
});

const postOf = (cuid: string) => ({
  cuid,
  slug: cuid,
  title: `Post ${cuid}`,
  body: '',
  body_html: `<p>Words of ${cuid}</p>`,
  excerpt: '',
  author: { cuid: 'grace', name: 'Grace', username: 'grace', avatar_url: null },
  is_pinned: false,
  comments_count: 0,
  reactions: [],
  deleted_at: null,
  edited_at: null,
  created_at: '2026-12-01T10:00:00Z',
  updated_at: '2026-12-01T10:00:00Z',
});

interface Answer {
  component: string;
  // The address of the page, when the server sends the reader to another one than the address of the visit
  url?: string;
  props: Record<string, unknown>;
  // 200, when it is not there
  status?: number;
}

const sharedProps = (account: string) => ({
  errors: {},
  auth: { user: { cuid: account, name: account, username: account, show_online_status: true } },
  jetstream: { flash: {} },
  instance: { operator: '', contactEmail: '' },
});

/**
 * The props that every page of the community has: `spaces` is what its navigation holds
 */
const communityProps = (spaces: string[], account: string) => ({
  ...sharedProps(account),
  community: { cuid: 'harbour', slug: 'harbour', name: 'Harbour', visibility: 'private', is_member: true },
  spaceGroups: [{ cuid: 'group', name: 'Group', spaces: spaces.map(spaceOf) }],
});

const spacePage = (space: string, spaces = ['plans', 'talk'], account = 'ada'): Answer => ({
  component: 'Spaces/Show',
  props: {
    ...communityProps(spaces, account),
    space: spaceOf(space),
    permissions: PERMISSIONS,
    posts: { items: [postOf(`${space}-post`)], pagination: ONE_PAGE },
    resources: null,
    events: null,
    eventsScope: null,
    pages: null,
    progress: null,
    chat: null,
    program: null,
    inProgram: null,
  },
});

const chatPage = (space: string): Answer => {
  const { component, props } = spacePage(space);
  const messages = [1, 2].map((number) => ({
    cuid: `${space}-message-${number}`,
    body: `Message ${number} of ${space}`,
    body_html: `<p>Message ${number} of ${space}</p>`,
    // The first one is of the reader, who can edit it. The last one is not: an own message marks nothing as read
    author:
      number === 1
        ? { cuid: 'ada', name: 'Ada', username: 'ada', avatar_url: null }
        : { cuid: 'grace', name: 'Grace', username: 'grace', avatar_url: null },
    parent_cuid: null,
    reply_count: 0,
    last_reply_at: null,
    edited_at: null,
    deleted_at: null,
    reactions: [],
    created_at: `2026-12-01T10:0${number}:00Z`,
  }));

  return {
    component,
    props: {
      ...props,
      space: { ...spaceOf(space), type: 'chat', description: `About ${space}` },
      posts: null,
      chat: { messages, has_more: false, first_unread_cuid: null },
    },
  };
};

const postPage = (post: string): Answer => ({
  component: 'Posts/Show',
  props: {
    ...communityProps(['plans', 'talk'], 'ada'),
    space: spaceOf('plans'),
    post: postOf(post),
    comments: [],
    commentsPagination: { ...ONE_PAGE, totalCount: 0 },
    permissions: {
      canUpdatePost: true,
      canDeletePost: false,
      canDeletePostWithComments: false,
      canPinPost: false,
      canComment: true,
      canModerate: false,
      canReact: true,
    },
  },
});

// The page of a space that shows locked, and the answer for each address under it
const lockPage = (space: string): Answer => {
  const locked = {
    cuid: space,
    slug: space,
    name: `Space ${space}`,
    emoji: '',
    type: 'discussion',
    space_group_cuid: 'group',
    locked: true,
  };
  return {
    component: 'Spaces/Locked',
    props: {
      ...communityProps(['talk'], 'ada'),
      space: locked,
      lockScreen: { space: locked, title: `Space ${space} is closed`, body_html: '', image: null, ways_in: [] },
      freePreviews: [],
    },
  };
};

const programUrl = '/community/harbour/program/notes-that-work';
const lessonUrl = (cuid: string) => `${spaceUrl('course')}/page/page-${cuid}`;

// The page of a program that the reader cannot start, and a free lesson of it
const triedProgram = (steps: ProgramStep[]): Answer => ({
  component: 'Programs/Show',
  props: { ...communityProps(['plans', 'talk'], 'ada'), program: triedOf(programOf(steps)) },
});
const freeLesson = (cuid: string, steps: ProgramStep[]): Answer => ({
  component: 'SpacePages/Preview',
  url: `${lessonUrl(cuid)}?program=notes-that-work`,
  props: {
    ...triedProgram(steps).props,
    space: { name: 'Course', slug: 'course', type: 'course', locked: false },
    page: {
      cuid: `page-${cuid}`,
      slug: `page-${cuid}`,
      title: `Lesson ${cuid}`,
      type: 'lesson',
      body_html: `<p>Words of ${cuid}</p>`,
      video: null,
      author: null,
      created_at: '2026-12-01T10:00:00Z',
      updated_at: '2026-12-01T10:00:00Z',
    },
    materials: [],
    hasQuiz: false,
    done: false,
    inProgram: null,
  },
});

const pageAt = (url: string, { component, props }: Answer) => ({
  component,
  url,
  version: 'spec',
  props,
  flash: {},
  rescuedProps: [],
  rememberedState: {},
  encryptHistory: true,
});

// The server of this spec: what it answers for each address, and the addresses that it was asked for
const answers = new Map<string, Answer>();
let asked: string[] = [];
// A clear of the history, and each write in the history of the browser
let order: string[] = [];

const spaceUrl = (space: string) => `/community/harbour/space/${space}`;
const postUrl = (post: string) => `${spaceUrl('plans')}/post/${post}`;

/**
 * A visit until its end: the page shows, and Inertia moved it to its top, or in the next turn to its "#". `router.visit` gives
 * no promise, and the address says nothing about a visit to the page on the screen: its end would fall in the next test
 */
async function visitToItsEnd(url: string, options: { method?: 'post' } = {}): Promise<void> {
  await act(async () => {
    await new Promise<void>((resolve) => router.visit(url, { ...options, onFinish: () => resolve() }));
    await new Promise((resolve) => setTimeout(resolve, 0));
  });
}

async function visit(url: string, answer: Answer): Promise<void> {
  answers.set(url, answer);
  order = [];
  await visitToItsEnd(url);
  await waitFor(() => expect(window.location.pathname).toBe(url));
}

async function back(url: string): Promise<void> {
  asked = [];
  act(() => window.history.back());
  await waitFor(() => expect(window.location.pathname).toBe(url));
}

const title = (name: string) => screen.findByRole('heading', { level: 1, name });

// What listens to "Back" after the start, in the order of the start
let historyListeners: unknown[] = [];

beforeAll(async () => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params: Record<string, string> = {}) => {
      const { communitySlug, spaceSlug, postSlug, pageSlug, programSlug, program } = params;
      if (programSlug) {
        return `${ORIGIN}/community/${communitySlug}/program/${programSlug}`;
      }
      if (pageSlug) {
        return `${ORIGIN}/community/${communitySlug}/space/${spaceSlug}/page/${pageSlug}${program ? `?program=${program}` : ''}`;
      }
      if (postSlug) {
        return `${ORIGIN}/community/${communitySlug}/space/${spaceSlug}/post/${postSlug}`;
      }
      return spaceSlug ? `${ORIGIN}/community/${communitySlug}/space/${spaceSlug}` : `${ORIGIN}/${name}`;
    },
    writable: true,
  });
  vi.spyOn(window, 'scrollTo').mockImplementation(() => undefined);
  vi.spyOn(console, 'log').mockImplementation(() => undefined);

  http.setClient({
    request: (config) => {
      const url = new URL(String(config.url), ORIGIN);
      asked.push(url.pathname);
      const answer = answers.get(url.pathname);
      if (answer === undefined) {
        return Promise.reject(new Error(`no answer for ${url.pathname}`));
      }
      // A partial reload answers the props that it asked for only
      const only = config.headers?.['X-Inertia-Partial-Data'];
      const props = typeof only === 'string' ? Object.fromEntries(only.split(',').map((key) => [key, answer.props[key]])) : answer.props;

      const response = {
        status: answer.status ?? 200,
        headers: { 'x-inertia': 'true' },
        data: JSON.stringify(pageAt(answer.url ?? url.pathname, { ...answer, props })),
      };
      return response.status < 400
        ? Promise.resolve(response)
        : Promise.reject(new HttpResponseError(`Request failed with status ${response.status}`, response, url.href));
    },
  });

  const clearHistory = router.clearHistory.bind(router);
  vi.spyOn(router, 'clearHistory').mockImplementation(() => {
    order.push('clear');
    clearHistory();
  });
  const replaceState = window.history.replaceState.bind(window.history);
  vi.spyOn(window.history, 'replaceState').mockImplementation((...args) => {
    order.push('write');
    replaceState(...args);
  });

  // The tab read the space "vault" before this load of the document
  window.sessionStorage.setItem(HISTORY_SPACES_KEY, JSON.stringify({ harbour: { spaces: ['plans', 'talk', 'vault'], publicChats: [] } }));
  window.history.pushState(null, '', spaceUrl('plans'));
  const first = pageAt(spaceUrl('plans'), spacePage('plans'));
  answers.set(first.url, spacePage('plans'));
  const app = document.createElement('div');
  app.id = 'app';
  const data = document.createElement('script');
  data.type = 'application/json';
  data.dataset['page'] = 'app';
  data.textContent = JSON.stringify(first);
  document.body.append(data, app);
  order = [];
  spyOnFollowApi();
  vi.spyOn(knowiiApiClient.communities, 'onlineMembers').mockReturnValue(new Promise(() => undefined));

  const listen = vi.spyOn(window, 'addEventListener');
  await act(async () => {
    await import('./main');
  });
  // The other pages of this spec: their modules load here, never in the wait of a test
  await Promise.all(
    ['Posts/Show', 'Spaces/Locked', 'Programs/Show', 'SpacePages/Preview'].map((name) => pageComponents[`./Pages/${name}.tsx`]?.()),
  );
  await title('Space plans');
  historyListeners = listen.mock.calls.filter(([type]) => type === 'popstate').map(([, listener]) => listener);
  listen.mockRestore();
}, 30_000);

// The spies above stay for the whole file: the application starts once. It ends here with its timers: one that a toast started would
// run after the document of this file is gone
afterAll(() => {
  act(() => roots.forEach((root) => root.unmount()));
  expect(document.querySelector('section[aria-label="Status messages"]')).toBeNull();
  vi.restoreAllMocks();
});

describe('the start of the application', () => {
  it('compares the first page with what the tab could read, before the page goes in the history', async () => {
    await waitFor(() => expect(order).toContain('write'));
    expect(order[0]).toBe('clear');
  });

  it('hears "Back" before Inertia: a browser calls the listeners of the window in the order in which they came (#1582)', () => {
    const listen = vi.spyOn(window, 'addEventListener').mockImplementation(() => undefined);
    startHistoryMoves();
    const own = listen.mock.calls[0]?.[1];
    listen.mockRestore();

    expect(historyListeners.length).toBeGreaterThan(1);
    expect(historyListeners[0]).toBe(own);
  });

  it('watches the spaces of each page: the history is cleared when one closes', async () => {
    await visit(spaceUrl('talk'), spacePage('talk', ['talk']));
    expect(order).toContain('clear');

    await visit(spaceUrl('talk'), spacePage('talk'));
    expect(order).not.toContain('clear');
  });

  it('watches the account of each page, then its spaces: the spaces of the new account are known', async () => {
    await visit(spaceUrl('plans'), spacePage('plans', ['plans', 'talk'], 'grace'));
    expect(order).toContain('clear');

    await visit(spaceUrl('plans'), spacePage('plans', ['plans'], 'grace'));
    expect(order).toContain('clear');
  });
});

describe('the comment that an email names (#1393)', () => {
  it('has the focus and stays in view after the sign-in: the page does not go back to its top', async () => {
    const { component, props } = postPage('notes');
    const comment = {
      cuid: 'k1',
      parent_cuid: null,
      body: 'The reply',
      body_html: '<p>The reply</p>',
      author: { cuid: 'grace', name: 'Grace', username: 'grace', avatar_url: null },
      reactions: [],
      replies: [],
      deleted_at: null,
      edited_at: null,
      created_at: '2026-12-01T10:00:00Z',
      updated_at: '2026-12-01T10:00:00Z',
    };
    const scrollIntoView = vi.fn();
    Element.prototype.scrollIntoView = scrollIntoView;
    // The sign-in answers with the page of the button. The browser did not send the part after "#"
    answers.set('/login', {
      component,
      url: `${postUrl('notes')}?comment=k1`,
      props: { ...props, comments: [comment], commentsPagination: ONE_PAGE },
    });
    vi.mocked(window.scrollTo).mockClear();

    await visitToItsEnd('/login', { method: 'post' });

    const article = await screen.findByRole('article', { name: 'Comment by Grace' });
    expect(article).toHaveFocus();
    expect(scrollIntoView.mock.contexts).toContain(article);
    expect(window.location.hash).toBe('#comment-k1');
    expect(window.scrollTo).not.toHaveBeenCalled();
  });
});

describe('the focus after a change of page', () => {
  const focus = vi.spyOn(HTMLElement.prototype, 'focus');

  beforeEach(async () => {
    await visit(spaceUrl('plans'), spacePage('plans'));
    await title('Space plans');
    window.localStorage.clear();
    act(() => (document.activeElement as HTMLElement | null)?.blur());
    focus.mockClear();
  });

  it('goes to the title of the new page one time, and the page does not move', async () => {
    await visit(postUrl('focus'), postPage('focus'));

    const heading = await title('Post focus');
    expect(heading).toHaveFocus();
    expect(focus.mock.contexts).toEqual([heading]);
    expect(focus).toHaveBeenCalledExactlyOnceWith({ preventScroll: true });
  });

  it('goes to the title at "Back" too, and at a page of another kind at the same address', async () => {
    await visit(postUrl('focus'), postPage('focus'));
    await back(spaceUrl('plans'));
    expect(await title('Space plans')).toHaveFocus();

    answers.set(spaceUrl('plans'), { ...postPage('here'), url: spaceUrl('plans') });
    await act(async () => {
      await new Promise<void>((resolve) => router.reload({ onFinish: () => resolve() }));
    });
    expect(await title('Post here')).toHaveFocus();
  });

  it('goes to the title of the lock page that takes the place of an open page, from the top of the window', async () => {
    const scrollTo = vi.mocked(window.scrollTo);
    const reload = () => act(async () => void (await new Promise<void>((resolve) => router.reload({ onFinish: () => resolve() }))));
    scrollTo.mockClear();
    answers.set(spaceUrl('plans'), lockPage('plans'));
    await reload();
    const heading = await title('Space plans is closed');
    expect(heading).toHaveFocus();
    expect(scrollTo).toHaveBeenCalledExactlyOnceWith(0, 0);
    expect(scrollTo.mock.invocationCallOrder[0]).toBeLessThan(focus.mock.invocationCallOrder[0] as number);

    // The same page again, and then the access: the reader keeps their place
    await reload();
    answers.set(spaceUrl('plans'), spacePage('plans'));
    await reload();
    expect(await title('Space plans')).toHaveFocus();
    expect(scrollTo).toHaveBeenCalledOnce();

    // It closes a second time
    answers.set(spaceUrl('plans'), lockPage('plans'));
    await reload();
    await title('Space plans is closed');
    expect(scrollTo).toHaveBeenCalledTimes(2);
  });

  it('goes to the title of a free lesson that its space opens now, and the reader keeps their place', async () => {
    const steps = [programStepOf('a', { free_preview: true })];
    await visit(lessonUrl('a'), freeLesson('a', steps));
    await title('Lesson a');
    vi.mocked(window.scrollTo).mockClear();
    focus.mockClear();

    const { page, program, inProgram, ...shared } = freeLesson('a', steps).props;
    answers.set(lessonUrl('a'), {
      component: 'SpacePages/Show',
      url: `${lessonUrl('a')}?program=notes-that-work`,
      props: {
        ...shared,
        page: { ...(page as object), title: 'Lesson a of the course' },
        space: { ...spaceOf('course'), type: 'course' },
        previous: null,
        next: null,
        position: { current: 1, total: 1 },
        section: null,
        progress: null,
        quiz: null,
        comments: null,
        pages: null,
        program,
        inProgram,
        permissions: { canManagePages: false, canManageFreePreview: false, canComment: false, canModerateComments: false },
      },
    });
    await act(async () => {
      await new Promise<void>((resolve) => router.reload({ onFinish: () => resolve() }));
    });
    expect(await title('Lesson a of the course')).toHaveFocus();
    expect(window.scrollTo).not.toHaveBeenCalled();
  });

  it('goes to the title after "Try the first lesson", "Done, next:" and "Previous" of a program (#1881)', async () => {
    const lesson = (cuid: string, done = false) => programStepOf(cuid, { free_preview: true, title: `Lesson ${cuid}`, done });
    const before = [lesson('a'), lesson('b'), lesson('c')];
    const after = [lesson('a', true), lesson('b'), lesson('c')];
    const mark = vi
      .spyOn(knowiiApiClient.communities.programs, 'markStep')
      .mockResolvedValue({ ok: true, message: '', data: triedOf(programOf(after)) });
    await visit(programUrl, triedProgram(before));
    answers.set(lessonUrl('a'), freeLesson('a', before));
    answers.set(lessonUrl('b'), freeLesson('b', after));

    await userEvent.click(await screen.findByRole('link', { name: 'Try the first lesson' }));
    expect(await title('Lesson a')).toHaveFocus();
    await userEvent.click(screen.getByRole('link', { name: /^Done, next: Lesson b/ }));
    expect(await title('Lesson b')).toHaveFocus();
    expect(mark).toHaveBeenCalledOnce();
    await userEvent.click(screen.getByRole('link', { name: 'Previous: Lesson a' }));
    expect(await title('Lesson a')).toHaveFocus();
    mark.mockRestore();
  });

  it('goes to the title of the program when "Next" is refused, and the tab forgets its history', async () => {
    const lesson = (cuid: string, done = false) => programStepOf(cuid, { free_preview: true, title: `Lesson ${cuid}`, done });
    const steps = [lesson('a', true), lesson('b')];
    answers.set(programUrl, triedProgram(steps));
    await visit(lessonUrl('a'), freeLesson('a', steps));
    answers.set(lessonUrl('b'), { ...lockPage('course'), status: 403 });
    expect(order).not.toContain('clear');

    await userEvent.click(await screen.findByRole('link', { name: /^Next: Lesson b/ }));
    await waitFor(() => expect(window.location.pathname).toBe(programUrl));
    expect(await screen.findByRole('heading', { level: 1, name: /Notes that work/ })).toHaveFocus();
    expect(order).toContain('clear');
  });

  it('stays where it is after a partial reload, a change of a filter and a form that stays on its page', async () => {
    const link = screen.getByRole('link', { name: 'Post plans-post' });
    act(() => link.focus());
    focus.mockClear();
    await act(async () => {
      await new Promise<void>((resolve) => router.reload({ only: ['posts'], onFinish: () => resolve() }));
    });
    expect(screen.getByRole('link', { name: 'Post plans-post' })).toHaveFocus();

    await act(async () => {
      await new Promise<void>((resolve) =>
        router.visit(`${spaceUrl('plans')}?scope=past`, { preserveState: true, onFinish: () => resolve() }),
      );
    });
    await visitToItsEnd(spaceUrl('plans'), { method: 'post' });
    expect(focus).not.toHaveBeenCalled();
  });
});

describe('the component of a page follows its space or its item', () => {
  beforeEach(async () => {
    await visit(spaceUrl('plans'), spacePage('plans'));
    await visit(spaceUrl('talk'), spacePage('talk'));
    await title('Space talk');
    // The texts that were not sent, which the composer of a space keeps
    window.localStorage.clear();
    asked = [];
  });

  const writeAPost = async (text: string) => {
    await userEvent.click(screen.getByRole('button', { name: 'New post' }));
    await write(await screen.findByRole('textbox', { name: /Title/ }), text);
  };

  it('shows the posts of the space after a click in the navigation, between two spaces of one type', async () => {
    const navigation = screen.getAllByRole('navigation', { name: 'Spaces' })[0] as HTMLElement;
    await userEvent.click(within(navigation).getByRole('link', { name: 'Space plans' }));

    await title('Space plans');
    expect(screen.getByRole('link', { name: 'Post plans-post' })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Post talk-post' })).toBeNull();
    expect(asked).toEqual([spaceUrl('plans')]);
  });

  it('keeps the shell and the live channels at a click between two spaces, and the focus goes to the title', async () => {
    const joined = [vi.spyOn(fakeEcho, 'private'), vi.spyOn(fakeEcho, 'join')];
    const left = vi.spyOn(fakeEcho, 'leaveChannel');
    const layout = screen.getByRole('main');
    const navigation = screen.getAllByRole('navigation', { name: 'Spaces' })[0] as HTMLElement;
    const link = within(navigation).getByRole('link', { name: 'Space plans' });
    const content = await title('Space talk');

    act(() => link.focus());
    await userEvent.keyboard('{Enter}');
    await title('Space plans');

    expect(await title('Space plans')).toHaveFocus();
    expect(link).toBeInTheDocument();
    expect(link).toHaveAttribute('aria-current', 'page');
    expect(screen.getByRole('main')).toBe(layout);
    expect(navigation).toBeInTheDocument();
    // The content of the space starts again
    expect(content).not.toBeInTheDocument();
    // Only the channels of the two spaces change: the ones of the account and of the community stay
    const channelsOf = (spies: Array<{ mock: { calls: Array<[string]> } }>) => spies.flatMap((spy) => spy.mock.calls.map(([name]) => name));
    expect(channelsOf(joined)).toContain('community.harbour.space.plans');
    expect(channelsOf([left])).toContain('private-community.harbour.space.talk');
    expect(channelsOf([...joined, left]).filter((name) => !name.includes('.space.'))).toEqual([]);
    [...joined, left].forEach((spy) => spy.mockRestore());
  });

  it('gives a new room at a click between two chat spaces: no text, edit or place of the first one (#1582)', async () => {
    const layout = stubListLayout(1000, 400);
    Element.prototype.scrollIntoView = vi.fn();
    const read = vi.spyOn(knowiiApiClient.communities.chat, 'markAsRead').mockResolvedValue({ ok: true, message: '', data: undefined });
    await visit(spaceUrl('talk'), chatPage('talk'));
    answers.set(spaceUrl('plans'), chatPage('plans'));
    const first = await screen.findByRole('log', { name: 'Messages' });
    expect(first).toHaveTextContent('Message 2 of talk');
    const about = screen.getByRole('button', { name: 'About this space' });
    await userEvent.click(about);
    expect(about).toHaveAttribute('aria-expanded', 'true');
    await write(screen.getByRole('textbox', { name: 'Message Space talk' }), 'A draft');
    await chooseInMenu('the message by Ada', 'Edit');
    await write(screen.getByRole('textbox', { name: 'Edit your message' }), ', changed');
    first.scrollTop = 100;
    fireEvent.scroll(first);

    const navigation = screen.getAllByRole('navigation', { name: 'Spaces' })[0] as HTMLElement;
    await userEvent.click(within(navigation).getByRole('link', { name: 'Space plans' }));
    await title('Space plans');

    const log = screen.getByRole('log', { name: 'Messages' });
    expect(log).not.toBe(first);
    expect(log).toHaveTextContent('Message 2 of plans');
    expect(log).not.toHaveTextContent('of talk');
    expect(screen.queryByRole('textbox', { name: 'Edit your message' })).toBeNull();
    expect(screen.getByRole('textbox', { name: 'Message Space plans' })).toHaveValue('');
    expect(screen.getByRole('button', { name: 'About this space' })).toHaveAttribute('aria-expanded', 'false');
    // The new room starts at the bottom, and stays there
    expect(log.scrollTop).toBe(1000);
    layout.scrollHeight = 1400;
    layout.resize();
    expect(log.scrollTop).toBe(1400);
    expect(read).toHaveBeenLastCalledWith('harbour', 'plans', 'plans-message-2');
    // The shell stayed
    expect(navigation).toBeInTheDocument();
    read.mockRestore();
    layout.restore();
  });

  it('keeps the room, its messages and its texts at "Back" from an open thread: only the thread closes (#1582)', async () => {
    stubScreen({ pointer: 'fine', width: 1280 });
    Element.prototype.scrollIntoView = vi.fn();
    const chat = knowiiApiClient.communities.chat;
    const read = vi.spyOn(chat, 'markAsRead').mockResolvedValue({ ok: true, message: '', data: undefined });
    const thread = vi
      .spyOn(chat, 'thread')
      .mockImplementation((_community, _space, cuid) =>
        Promise.resolve({ ok: true, message: '', data: { message: { ...liveMessage, cuid }, replies: [] } }),
      );
    const liveMessage = {
      ...((chatPage('talk').props['chat'] as { messages: Record<string, unknown>[] }).messages[0] as Record<string, unknown>),
      author: { cuid: 'grace', name: 'Grace', username: 'grace', avatar_url: null },
      created_at: new Date('2026-12-01T10:05:00Z'),
    } as unknown as ChatMessage;
    const get = vi.spyOn(chat, 'get').mockResolvedValue({
      ok: true,
      message: '',
      data: { ...liveMessage, cuid: 'live', body: 'Live', body_html: '<p>Live</p>' },
    });
    await visit(spaceUrl('talk'), chatPage('talk'));
    const log = await screen.findByRole('log', { name: 'Messages' });
    await act(async () =>
      emitSocketEvent('community.harbour.space.talk', 'space.message.created', { space_cuid: 'talk', message_cuid: 'live' }),
    );
    expect(log).toHaveTextContent('Live');
    await write(screen.getByRole('textbox', { name: 'Message Space talk' }), 'A message');
    const navigated = vi.fn();
    const stop = router.on('navigate', navigated);
    const column = () => screen.queryByRole('region', { name: 'Thread' });
    const address = (search: string) => waitFor(() => expect(window.location.search).toBe(search));
    // The router writes its page in the entry a little after the address
    const saved = () => act(() => new Promise((resolve) => setTimeout(resolve, 50)));

    await userEvent.click(screen.getAllByRole('button', { name: /in a thread$/ })[0] as HTMLElement);
    expect(window.location.search).toBe('?thread=talk-message-1');
    await write(screen.getByRole('textbox', { name: 'Reply in the thread' }), 'A reply');
    // Escape closes a menu of the thread, not the thread
    await userEvent.click(within(column() as HTMLElement).getByRole('button', { name: /^More actions/ }));
    await screen.findByRole('menu');
    await userEvent.keyboard('{Escape}');
    await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
    expect(column()).toBeInTheDocument();
    await saved();

    await back(spaceUrl('talk'));
    await address('');
    await saved();
    expect(column()).toBeNull();
    expect(screen.getByRole('log', { name: 'Messages' })).toBe(log);
    expect(log).toHaveTextContent('Live');
    expect(screen.getByRole('textbox', { name: 'Message Space talk' })).toHaveValue('A message');
    expect(asked).toEqual([]);
    // The router keeps the page of this entry: a later write of it does not bring the thread back in the address
    act(() => router.remember('seen', 'spec'));
    await saved();
    expect(window.location.search).toBe('');

    act(() => window.history.forward());
    await address('?thread=talk-message-1');
    expect(await screen.findByRole('textbox', { name: 'Reply in the thread' })).toHaveValue('A reply');
    await saved();

    // The history was cleared: the server is asked, and the page still does not start again
    act(() => router.clearHistory());
    await back(spaceUrl('talk'));
    await address('');
    await waitFor(() => expect(asked).toEqual([spaceUrl('talk')]));
    await saved();
    expect(column()).toBeNull();
    expect(screen.getByRole('log', { name: 'Messages' })).toBe(log);
    expect(screen.getByRole('textbox', { name: 'Message Space talk' })).toHaveValue('A message');
    // A thread is not a page view
    expect(navigated).not.toHaveBeenCalled();
    stop();
    vi.unstubAllGlobals();
    [read, thread, get].forEach((spy) => spy.mockRestore());
  });

  it('starts the room again at "Back" from another page, with the text that was not sent', async () => {
    const read = vi.spyOn(knowiiApiClient.communities.chat, 'markAsRead').mockResolvedValue({ ok: true, message: '', data: undefined });
    await visit(spaceUrl('talk'), chatPage('talk'));
    const log = await screen.findByRole('log', { name: 'Messages' });
    await write(screen.getByRole('textbox', { name: 'Message Space talk' }), 'A message');

    await visit(spaceUrl('plans'), chatPage('plans'));
    await back(spaceUrl('talk'));
    await waitFor(() => expect(screen.getByRole('textbox', { name: 'Message Space talk' })).toHaveValue('A message'));
    expect(screen.getByRole('log', { name: 'Messages' })).not.toBe(log);
    read.mockRestore();
  });

  it('closes the report of an item of the space before, after a clear and "Back"', async () => {
    await userEvent.click(screen.getByRole('button', { name: 'More actions for Post talk-post' }));
    await userEvent.click(await screen.findByRole('menuitem', { name: /^Report/ }));
    expect(await screen.findByRole('dialog')).toBeInTheDocument();
    act(() => router.clearHistory());
    await back(spaceUrl('plans'));

    await title('Space plans');
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });

  it('shows the posts of the space after a clear and "Back", with no text of the space before', async () => {
    await writeAPost('For the space talk only');
    act(() => router.clearHistory());
    await back(spaceUrl('plans'));

    await title('Space plans');
    expect(asked).toEqual([spaceUrl('plans')]);
    expect(screen.queryByDisplayValue('For the space talk only')).toBeNull();
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(screen.getByRole('link', { name: 'Post plans-post' })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Post talk-post' })).toBeNull();
  });

  it('shows the post of the address after a clear and "Back"', async () => {
    await visit(postUrl('one'), postPage('one'));
    await visit(postUrl('two'), postPage('two'));
    await title('Post two');
    act(() => router.clearHistory());
    await back(postUrl('one'));

    expect(await title('Post one')).toBeInTheDocument();
    expect(asked).toEqual([postUrl('one')]);
    expect(screen.getByText('Words of one')).toBeInTheDocument();
    expect(screen.queryByText('Words of two')).toBeNull();
  });

  it('shows the notifications of a post as they are now after "Back", not as the tab kept them (#1584)', async () => {
    const { component, props } = postPage('one');
    const kept = { ...postOf('one'), follow_state: null, follow_reason: null };
    await visit(postUrl('one'), { component, props: { ...props, post: kept } });
    await userEvent.click(await screen.findByRole('button', { name: 'Follow' }));
    await screen.findByRole('button', { name: /^Following\./ });
    await visit(spaceUrl('talk'), spacePage('talk'));

    vi.spyOn(knowiiApiClient.communities.posts, 'get').mockResolvedValue({
      ok: true,
      message: '',
      data: { ...postOf('one'), follow_state: 'following', follow_reason: 'manual' } as unknown as Post,
    });
    await back(postUrl('one'));

    expect(await screen.findByRole('button', { name: /^Following\./ })).toBeInTheDocument();

    // On another page, the member mutes the space
    await visit(spaceUrl('talk'), spacePage('talk'));
    const muted = { cuid: 'group', name: 'Group', spaces: [{ ...spaceOf('plans'), notification_level: 'none' }, spaceOf('talk')] };
    answers.set(postUrl('one'), { component, props: { ...props, post: kept, spaceGroups: [muted] } });
    await back(postUrl('one'));

    expect(await screen.findByText(/You muted this space/)).toBeInTheDocument();
  });

  it('says in a chat thread that the space is muted after "Back", also when the member muted it since then (#1584)', async () => {
    stubScreen({ pointer: 'fine', width: 1280 });
    Element.prototype.scrollIntoView = vi.fn();
    const chat = knowiiApiClient.communities.chat;
    vi.spyOn(chat, 'markAsRead').mockResolvedValue({ ok: true, message: '', data: undefined });
    vi.spyOn(chat, 'thread').mockReturnValue(new Promise(() => undefined));
    await visit(spaceUrl('talk'), chatPage('talk'));
    await screen.findByRole('log', { name: 'Messages' });
    await visit(spaceUrl('plans'), spacePage('plans'));

    const { component, props } = chatPage('talk');
    const muted = { cuid: 'group', name: 'Group', spaces: [spaceOf('plans'), { ...spaceOf('talk'), notification_level: 'none' }] };
    answers.set(spaceUrl('talk'), { component, props: { ...props, spaceGroups: [muted] } });
    await back(spaceUrl('talk'));
    await screen.findByRole('log', { name: 'Messages' });
    await userEvent.click(screen.getAllByRole('button', { name: /in a thread$/ })[0] as HTMLElement);

    expect(await screen.findByText(/You muted this space/)).toBeInTheDocument();
  });

  it('keeps the typed text when the same page loads again: a live update, a partial reload, a full reload', async () => {
    await writeAPost('A text that stays');
    const field = screen.getByDisplayValue('A text that stays');

    const renamed = spacePage('talk', ['plans', 'talk', 'news']);
    answers.set(spaceUrl('talk'), { ...renamed, props: { ...renamed.props, space: { ...spaceOf('talk'), name: 'Space talk, renamed' } } });
    act(() => emitSocketEvent('community.harbour', 'community.space_tree.changed', { community_cuid: 'harbour' }));
    await waitFor(() => expect(document.querySelector('h1')).toHaveTextContent('Space talk, renamed'));
    expect(screen.getByDisplayValue('A text that stays')).toBe(field);

    await act(async () => {
      await router.reload({ only: ['spaceGroups'] });
      await router.reload();
    });
    await waitFor(() => expect(asked).toHaveLength(3));
    expect(screen.getByDisplayValue('A text that stays')).toBe(field);
    expect(field).toHaveFocus();
  });
});

describe('a visit without an answer', () => {
  it('says that the server cannot be reached', async () => {
    vi.spyOn(http.getClient(), 'request').mockRejectedValueOnce(new HttpNetworkError('Network error', spaceUrl('plans')));

    await visitToItsEnd(spaceUrl('plans'));

    expect(screen.getByText(LOST_CONNECTION.summary)).toBeInTheDocument();
  });
});
