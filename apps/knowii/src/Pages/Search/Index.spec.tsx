import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import type { ApiResult, Community, CommunityMember, CommunitySearch, SearchLists, SearchResult } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { SEARCH_WORDS as WORDS } from '@/Components/Search/search-words';
import { rememberFreeLesson } from '@/history-spaces';
import SearchPage from './Index';

interface VisitOptions {
  only?: string[];
  preserveState?: boolean;
  onStart?: () => void;
  onSuccess?: (page: { props: { search: CommunitySearch } }) => void;
  onFinish?: () => void;
  onHttpException?: (response: { status: number }) => boolean | undefined;
}

type LinkVisit = Record<'onStart' | 'onFinish', (() => void) | undefined> & {
  onSuccess: ((page: { props: object }) => void) | undefined;
};
interface LinkProps extends Pick<VisitOptions, 'preserveState'> {
  children: React.ReactNode;
  href: string;
  onStart?: LinkVisit['onStart'];
  onSuccess?: LinkVisit['onSuccess'];
  onFinish?: LinkVisit['onFinish'];
}

const history = vi.hoisted(() => ({ cameFrom: false }));
const linkVisits = vi.hoisted(() => new Map<string, LinkVisit>());
vi.mock('@/history-moves', () => ({ cameFromHistory: () => history.cameFrom }));
vi.mock('@/history-spaces', async () => ({
  ...(await vi.importActual<Record<string, unknown>>('@/history-spaces')),
  rememberFreeLesson: vi.fn(),
}));
vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, preserveState, onStart, onSuccess, onFinish, ...props }: LinkProps) => {
    linkVisits.set(href, { onStart, onSuccess, onFinish });
    return (
      <a href={href} data-visit={preserveState ? 'keeps the page' : ''} {...props}>
        {children}
      </a>
    );
  },
  router: { reload: vi.fn(), visit: vi.fn(), replace: vi.fn(), on: () => () => undefined, clearHistory: vi.fn() },
}));
vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children, browserPageTitle }: { children: React.ReactNode; browserPageTitle: string }) => (
    <main data-tab={browserPageTitle}>{children}</main>
  ),
}));
vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({ children }: { children: React.ReactNode }) => <div>{children}</div>,
}));

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };
const community = { cuid: 'c1', name: 'The Note Garden', slug: 'garden', visibility: 'private', is_member: true } as Community;
const ada = { cuid: 'u1', name: 'Ada', username: 'ada', avatar_url: null, can_open: true };

const post = (number: number, more: Partial<SearchResult> = {}): SearchResult => ({
  cuid: `p${number}`,
  type: 'post',
  slug: `post-${number}`,
  title: `A review ${number}`,
  title_parts: [
    { text: 'A ', match: false },
    { text: 'review', match: true },
    { text: ` ${number}`, match: false },
  ],
  extract: [{ text: `Text of the post ${number}`, match: false }],
  author: ada,
  created_at: new Date('2026-12-28T10:00:00Z'),
  space: { cuid: 's1', name: 'Talk', slug: 'talk', emoji: '💬', type: 'discussion', locked: false },
  item: null,
  ...more,
});
const comment = (more: Partial<NonNullable<SearchResult['item']>> = {}): SearchResult =>
  post(0, {
    cuid: 'k1',
    type: 'comment',
    slug: null,
    title: null,
    title_parts: null,
    extract: [{ text: 'My review too', match: false }],
    item: { type: 'post', cuid: 'p9', slug: 'post-9', title: 'The ninth post', is_deleted: false, ...more },
  });
const lesson = (more: Partial<SearchResult> = {}): SearchResult =>
  post(5, {
    cuid: 'l1',
    type: 'lesson',
    slug: 'one-note',
    space: { cuid: 's2', name: 'Course', slug: 'course', emoji: '🎓', type: 'course', locked: false },
    ...more,
  });
const member: CommunityMember = {
  cuid: 'u2',
  name: 'Review Smith',
  username: 'smith',
  avatar_url: null,
  headline: 'Writes notes',
  role: 'moderator',
  member_since: '2026-01-01T00:00:00Z',
  tags: [],
  in_member_list: true,
};

const list = <T,>(items: T[], total = items.length, isCapped = false) => ({ items, total, isCapped });
const lists = (more: Partial<SearchLists> = {}): SearchLists => ({
  posts: list([]),
  comments: list([]),
  pages: list([]),
  members: list([]),
  ...more,
});
const search = (more: Partial<CommunitySearch> = {}): CommunitySearch => ({
  query: 'review',
  kind: null,
  shown: 20,
  wasCut: false,
  results: lists({
    posts: list([post(1), post(2), post(3)], 12),
    comments: list([comment()]),
    pages: list([lesson()]),
    members: list([member]),
  }),
  refusal: null,
  askIn: null,
  isComplete: true,
  ...more,
});
const start = search({ query: '', results: null });
const page = (one: CommunitySearch) => <SearchPage community={community} spaceGroups={[]} search={one} />;

const field = () => screen.getByRole('searchbox', { name: 'Search this community' });
/** The line with the number, then the one of "Load more" */
const lines = () => screen.getAllByRole('status');
const visits = () => vi.mocked(router.visit).mock.calls as unknown as [string, VisitOptions][];
const touch = (isTouch: boolean) =>
  vi.stubGlobal(
    'matchMedia',
    vi.fn((query: string) => ({
      matches: isTouch && query === '(pointer: coarse)',
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    })),
  );

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, parameters: Record<string, string> = {}) => `/${name}/${Object.values(parameters).join('/')}`,
    writable: true,
  });
  Element.prototype.scrollIntoView = vi.fn();
});
beforeEach(() => {
  history.cameFrom = false;
  touch(false);
});
afterEach(() => {
  vi.unstubAllGlobals();
  vi.clearAllMocks();
  vi.restoreAllMocks();
  vi.mocked(router.replace).mockReset();
});

describe('the search page before a question (#123)', () => {
  it('has the focus in the field, says what it finds, and shows no result and no number', async () => {
    const { container } = render(page(start));

    expect(field()).toHaveFocus();
    expect(screen.getByText(/^Find what the members of/)).toHaveTextContent(
      'Find what the members of The Note Garden wrote, its lessons, and the members themselves.',
    );
    expect(within(screen.getByRole('list')).getAllByRole('listitem')).toHaveLength(3);
    expect(lines().map((line) => line.textContent)).toEqual(['', '']);
    expect(screen.queryByRole('navigation', { name: WORDS.tabs })).toBeNull();
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('starts no search for an empty field, and gives the field the focus', async () => {
    render(page(start));
    await userEvent.type(field(), '   ');
    await userEvent.click(screen.getByRole('button', { name: 'Search' }));

    expect(router.visit).not.toHaveBeenCalled();
    expect(field()).toHaveFocus();
  });
});

describe('a search', () => {
  it('starts with Enter or the button, never at each letter, and asks only for the results', async () => {
    render(page(start));
    await userEvent.type(field(), ' weekly review');
    expect(router.visit).not.toHaveBeenCalled();
    await userEvent.type(field(), '{Enter}');

    expect(visits()).toHaveLength(1);
    expect(visits()[0]).toEqual([
      '/search.index/garden?query=weekly+review',
      expect.objectContaining({ only: ['search'], preserveState: true }),
    ]);
    // No other search until the answer comes
    act(() => visits()[0]?.[1].onStart?.());
    expect(screen.getByRole('button', { name: /Search$/ })).toHaveAttribute('aria-busy', 'true');
    await userEvent.type(field(), '{Enter}');
    expect(visits()).toHaveLength(1);
    act(() => visits()[0]?.[1].onFinish?.());
    await userEvent.click(screen.getByRole('button', { name: 'Search' }));
    expect(visits()).toHaveLength(2);
  });

  it('keeps the open kind for the next question', async () => {
    render(page(search({ kind: 'comments' })));
    await userEvent.clear(field());
    await userEvent.type(field(), 'note{Enter}');

    expect(visits()[0]?.[0]).toBe('/search.index/garden?kind=comments&query=note');
  });

  it('keeps the words of the person when the answer is lost, and the question of the address in the field after another search', async () => {
    const { rerender } = render(page(search()));
    await userEvent.type(field(), ' weekly{Enter}');
    act(() => {
      visits()[0]?.[1].onStart?.();
      visits()[0]?.[1].onFinish?.();
    });
    expect(field()).toHaveValue('review weekly');

    // "Back", or the results of the next question
    rerender(page(search({ query: 'note' })));
    expect(field()).toHaveValue('note');
  });

  it('leaves the focus in the field with a keyboard, and says the number once', async () => {
    const { rerender } = render(page(start));
    await userEvent.type(field(), 'review{Enter}');
    act(() => visits()[0]?.[1].onStart?.());
    rerender(page(search()));
    act(() => {
      visits()[0]?.[1].onSuccess?.({ props: { search: search() } });
      visits()[0]?.[1].onFinish?.();
    });

    expect(field()).toHaveFocus();
    expect(lines()[0]).toHaveTextContent('15 results for “review”');
    expect(lines()[0]).toHaveAttribute('aria-live', 'polite');
    expect(lines()[1]).toBeEmptyDOMElement();
    expect(screen.getAllByText(/results for/)).toHaveLength(1);
  });

  it('gives the focus to the line with the number on a touch screen, and does not say it a second time', async () => {
    touch(true);
    const { rerender } = render(page(start));
    await userEvent.type(field(), 'review{Enter}');
    act(() => visits()[0]?.[1].onStart?.());
    rerender(page(search()));
    act(() => {
      visits()[0]?.[1].onSuccess?.({ props: { search: search() } });
      visits()[0]?.[1].onFinish?.();
    });

    await waitFor(() => expect(lines()[0]).toHaveFocus());
    expect(lines()[0]).toHaveAttribute('aria-live', 'off');
    act(() => lines()[0]?.blur());
    expect(lines()[0]).toHaveAttribute('aria-live', 'polite');
  });

  it('leaves the focus in the field on a touch screen when there is no answer: refused, or lost', async () => {
    touch(true);
    const refused = search({ query: '%%', results: null, refusal: { reason: 'not-read', message: 'Write at least one word to search.' } });
    const { rerender } = render(page(start));
    await userEvent.type(field(), '%%{Enter}');
    act(() => visits()[0]?.[1].onStart?.());
    rerender(page(refused));
    act(() => {
      visits()[0]?.[1].onSuccess?.({ props: { search: refused } });
      visits()[0]?.[1].onFinish?.();
    });
    expect(field()).toHaveFocus();

    await userEvent.type(field(), '{Enter}');
    act(() => {
      visits()[1]?.[1].onStart?.();
      visits()[1]?.[1].onFinish?.();
    });
    expect(field()).toHaveFocus();
    expect(lines()[0]).toHaveAttribute('aria-live', 'polite');
  });
});

describe('a second question while the first one runs', () => {
  it('starts at once and takes its place: the end of the first one changes nothing', async () => {
    render(page(start));
    await userEvent.type(field(), 'note{Enter}');
    act(() => visits()[0]?.[1].onStart?.());
    await userEvent.clear(field());
    await userEvent.type(field(), 'review{Enter}');
    expect(visits().map(([address]) => address)).toEqual(['/search.index/garden?query=note', '/search.index/garden?query=review']);

    act(() => {
      visits()[1]?.[1].onStart?.();
      visits()[0]?.[1].onFinish?.();
    });
    expect(screen.getByRole('button', { name: /Search$/ })).toHaveAttribute('aria-busy', 'true');
    act(() => visits()[1]?.[1].onFinish?.());
    expect(screen.getByRole('button', { name: /Search$/ })).not.toHaveAttribute('aria-busy', 'true');
  });

  it('keeps the words that the person typed since, until the page without a question opens', async () => {
    const { rerender } = render(page(start));
    await userEvent.type(field(), 'note{Enter}');
    act(() => visits()[0]?.[1].onStart?.());
    await userEvent.type(field(), ' garden');
    rerender(page(search({ query: 'note' })));
    act(() => visits()[0]?.[1].onFinish?.());
    expect(field()).toHaveValue('note garden');

    rerender(page(start));
    expect(field()).toHaveValue('');
  });

  it.each([
    ['who goes on typing', () => userEvent.type(field(), ' garden'), () => field()],
    [
      'who is on another control',
      async () => act(() => screen.getByRole('button', { name: /Search$/ }).focus()),
      () => screen.getByRole('button', { name: /Search$/ }),
    ],
  ])('leaves the focus of a person on a touch screen %s', async (_who, goesOn, place) => {
    touch(true);
    const { rerender } = render(page(start));
    await userEvent.type(field(), 'review{Enter}');
    act(() => visits()[0]?.[1].onStart?.());
    await goesOn();
    rerender(page(search()));
    act(() => {
      visits()[0]?.[1].onSuccess?.({ props: { search: search() } });
      visits()[0]?.[1].onFinish?.();
    });
    await act(async () => new Promise((resolve) => setTimeout(resolve, 30)));

    expect(place()).toHaveFocus();
    expect(lines()[0]).toHaveAttribute('aria-live', 'polite');
  });

  it('puts the first 500 signs of a long question in the address, and never half a sign', async () => {
    render(page(start));
    await userEvent.click(field());
    await userEvent.paste('🌱'.repeat(600));
    await userEvent.keyboard('{Enter}');

    expect(new URLSearchParams(visits()[0]?.[0].split('?')[1]).get('query')).toBe('🌱'.repeat(500));
  });
});

describe('the results', () => {
  it('of every kind: a tab, a heading and the first ones for each kind that has some', async () => {
    const { container } = render(
      page(search({ results: lists({ posts: list([post(1), post(2), post(3)], 500, true), members: list([member]) }) })),
    );

    const tabs = within(screen.getByRole('navigation', { name: 'Results by kind' })).getAllByRole('link');
    expect(tabs.map((tab) => [tab.textContent, tab.getAttribute('href'), tab.getAttribute('aria-current')])).toEqual([
      ['All', '/search.index/garden?query=review', 'page'],
      ['Posts 500+', '/search.index/garden?kind=posts&query=review', null],
      ['Members 1', '/search.index/garden?kind=members&query=review', null],
    ]);
    expect(lines()[0]).toHaveTextContent('501+ results for “review”');
    expect(screen.getAllByRole('heading', { level: 2 }).map((title) => title.textContent)).toEqual(['Posts', 'Members']);
    expect(screen.getAllByRole('heading', { level: 3 })).toHaveLength(4);
    expect(screen.getByRole('link', { name: 'Show all 500+ posts' })).toHaveAttribute(
      'href',
      '/search.index/garden?kind=posts&query=review',
    );
    expect(screen.queryByRole('link', { name: /Show all .* members/ })).toBeNull();
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('are one heading with one link to the item, and the words that match are marks of plain text', () => {
    render(
      page(
        search({
          results: lists({
            posts: list([
              post(1, {
                extract: [
                  { text: '<img src=x> ', match: false },
                  { text: '<b>review</b>', match: true },
                ],
              }),
            ]),
          }),
        }),
      ),
    );

    const title = screen.getByRole('heading', { level: 3 });
    expect(within(title).getByRole('link', { name: 'A review 1' })).toHaveAttribute('href', '/posts.show/garden/talk/post-1');
    expect(title.querySelector('mark')).toHaveTextContent('review');
    const extract = screen.getByText('<b>review</b>');
    expect(extract.tagName).toBe('MARK');
    expect(extract.parentElement).toHaveTextContent('<img src=x> <b>review</b>');
    expect(extract.parentElement).toHaveAttribute('dir', 'auto');
    expect(document.querySelector('main img')).toBeNull();
    expect(screen.getByRole('link', { name: 'Ada' })).toHaveAttribute('href', '/members.show/garden/ada');
  });

  it.each([
    ['post', '/posts.show/garden/talk/post-9'],
    ['lesson', '/pages.show/garden/talk/post-9'],
    ['page', '/pages.show/garden/talk/post-9'],
    ['event', '/events.show/garden/talk/post-9'],
    ['resource', '/resources.show/garden/talk/post-9'],
  ] as const)('a comment on a %s opens its item at the comment', (type, address) => {
    render(page(search({ results: lists({ comments: list([comment({ type })]) }) })));

    expect(screen.getByRole('link', { name: 'On The ninth post' })).toHaveAttribute('href', `${address}?comment=k1`);
  });

  it('a comment below a deleted post says so, and a deleted account has no link', () => {
    render(page(search({ results: lists({ comments: list([{ ...comment({ title: '', is_deleted: true }), author: null }]) }) })));

    expect(screen.getByRole('link', { name: 'On a deleted post' })).toHaveAttribute('href', '/posts.show/garden/talk/post-9?comment=k1');
    expect(screen.getByText('Deleted member')).toBeInTheDocument();
  });

  it('a lesson has its space, without the author, and a member has the name, the headline and the role', () => {
    render(page(search({ results: lists({ pages: list([lesson()]), members: list([{ ...member, in_member_list: false }]) }) })));

    expect(screen.getByRole('link', { name: 'A review 5' })).toHaveAttribute('href', '/pages.show/garden/course/one-note');
    expect(screen.getByText('Course')).toBeInTheDocument();
    expect(screen.queryByText('Ada')).toBeNull();
    expect(screen.getByRole('link', { name: 'Review Smith' })).toHaveAttribute('href', '/members.show/garden/smith');
    expect(screen.getByText('Writes notes')).toBeInTheDocument();
    expect(screen.getByText('Moderator')).toBeInTheDocument();
    expect(screen.getByText('Hidden from the list')).toBeInTheDocument();
  });

  it('say "1 post" for one, and that they are the first 500 when there are more', () => {
    render(page(search({ kind: 'posts', results: lists({ posts: list([post(1)], 1) }) })));
    expect(lines()[0]).toHaveTextContent('1 post for “review”');
    expect(screen.queryByText(WORDS.most)).toBeNull();
    cleanup();

    render(page(search({ kind: 'posts', results: lists({ posts: list([post(1)], 500, true) }) })));
    expect(lines()[0]).toHaveTextContent('500+ posts for “review”');
    expect(screen.getByText('These are the first 500. Add a word to find fewer.')).toBeInTheDocument();
  });

  it('say under the field when only the first words count, and when the instance still reads its older texts', () => {
    render(page(search()));
    expect(screen.queryByText(WORDS.cut)).toBeNull();
    expect(screen.queryByText(WORDS.notComplete)).toBeNull();
    cleanup();

    render(page(search({ wasCut: true, isComplete: false })));
    expect(screen.getByText('Only the first words of this question count.')).toBeInTheDocument();
    expect(screen.getByText('The search is still reading older posts. Some results can be missing.')).toBeInTheDocument();
  });

  it('never put the question in the title of the tab', () => {
    render(page(search()));
    expect(screen.getByRole('main')).toHaveAttribute('data-tab', 'Search - The Note Garden');
  });
});

describe('"Show all"', () => {
  const twelve = Array.from({ length: 12 }, (_, index) => post(index + 1));
  const all = search({ results: lists({ posts: list(twelve.slice(0, 3), 12) }) });
  const posts = search({ kind: 'posts', results: lists({ posts: list(twelve) }) });
  const link = () => screen.getByRole('link', { name: 'Show all 12 posts' });
  const visit = () => linkVisits.get('/search.index/garden?kind=posts&query=review');

  it('gives the focus to the line with the number, which says what came', async () => {
    const { rerender } = render(page(all));
    expect(lines()[0]).toHaveTextContent('12 results for “review”');
    link().focus();
    act(() => visit()?.onStart?.());
    rerender(page(posts));
    act(() => {
      visit()?.onSuccess?.({ props: { search: posts } });
      visit()?.onFinish?.();
    });

    await waitFor(() => expect(lines()[0]).toHaveFocus());
    expect(lines()[0]).toHaveTextContent('12 posts for “review”');
    // The focus reads the line: it is not said a second time
    expect(lines()[0]).toHaveAttribute('aria-live', 'off');
  });

  it('leaves the focus of a person who went to the field meanwhile, and on the link when no answer came', () => {
    const { rerender } = render(page(all));
    link().focus();
    act(() => {
      visit()?.onStart?.();
      visit()?.onFinish?.();
    });
    expect(link()).toHaveFocus();
    expect(lines()[0]).toHaveAttribute('aria-live', 'polite');

    act(() => visit()?.onStart?.());
    act(() => field().focus());
    rerender(page(posts));
    act(() => {
      visit()?.onSuccess?.({ props: { search: posts } });
      visit()?.onFinish?.();
    });
    expect(field()).toHaveFocus();
    expect(lines()[0]).toHaveAttribute('aria-live', 'polite');
  });

  it('gives the focus to the field when the search is refused: the line has no number', async () => {
    const refused = search({ kind: 'posts', results: null, refusal: { reason: 'too-many', message: null } });
    const { rerender } = render(page(all));
    link().focus();
    act(() => visit()?.onStart?.());
    rerender(page(refused));
    act(() => {
      visit()?.onSuccess?.({ props: { search: refused } });
      visit()?.onFinish?.();
    });

    await waitFor(() => expect(field()).toHaveFocus());
    expect(lines()[0]).toHaveAttribute('aria-live', 'polite');
  });
});

describe('a question without an answer', () => {
  it('gives two things to try, and the space to ask in', async () => {
    const { container } = render(page(search({ results: lists(), askIn: { name: 'General', slug: 'general' } })));

    expect(lines()[0]).toHaveTextContent('No result for “review”');
    expect(screen.getByText('Try one word in place of two, or only the start of a word.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Ask in General' })).toHaveAttribute('href', '/spaces.show/garden/general');
    // Every tab would be empty
    expect(screen.queryByRole('navigation', { name: WORDS.tabs })).toBeNull();
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('has no button when there is no space to ask in, and the tabs when another kind has an answer', () => {
    render(page(search({ kind: 'pages', results: lists({ posts: list([], 2) }) })));

    expect(lines()[0]).toHaveTextContent('No lesson or page for “review”');
    expect(screen.queryByRole('link', { name: /^Ask in/ })).toBeNull();
    const tabs = within(screen.getByRole('navigation', { name: WORDS.tabs })).getAllByRole('link');
    expect(tabs.map((tab) => tab.textContent)).toEqual(['All', 'Posts 2', 'Lessons and pages 0']);
  });
});

describe('a refused search', () => {
  it.each([
    [{ reason: 'too-many', message: null }, 'Too many searches. Wait a minute, then try again.'],
    [{ reason: 'not-read', message: 'This search takes too long. Add a word.' }, 'This search takes too long. Add a word.'],
  ] as const)('keeps the question in the field, and says why: %#', async (refusal, words) => {
    const { container } = render(page(search({ results: null, refusal })));

    expect(screen.getByRole('alert')).toHaveTextContent(words);
    expect(field()).toHaveValue('review');
    expect(lines().map((line) => line.textContent)).toEqual(['', '']);
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);

    // Enter tries again, and a second refusal is said again
    await userEvent.type(field(), '{Enter}');
    expect(visits()).toHaveLength(1);
    act(() => visits()[0]?.[1].onStart?.());
    expect(screen.queryByRole('alert')).toBeNull();
    act(() => visits()[0]?.[1].onFinish?.());
    expect(screen.getByRole('alert')).toHaveTextContent(words);
  });
});

describe('"Load more"', () => {
  const twenty = Array.from({ length: 20 }, (_, index) => post(index + 1));
  const open = search({ kind: 'posts', results: lists({ posts: list(twenty, 45) }) });
  const ok = <T,>(data: T): ApiResult<T> => ({ ok: true, message: '', data }) as ApiResult<T>;
  const next = (items: unknown[], totalCount: number, isCapped = false) =>
    ok({ items, pagination: { totalCount, nextOffset: 40 }, metadata: { isCapped, isComplete: true } }) as never;
  const button = () => screen.queryByRole('button', { name: 'Load more' });

  /** What the page of the history gets */
  function replaced() {
    const [options] = vi.mocked(router.replace).mock.calls[0] as unknown as [
      { url: string; props: (page: object) => { search: CommunitySearch }; preserveState: boolean; preserveScroll: boolean },
    ];
    return options;
  }

  it('puts the next results in the page and in its address, each one once, and goes on at the first new one', async () => {
    const api = vi.spyOn(knowiiApiClient.communities, 'search').mockResolvedValue(next([post(20), post(21), post(22)], 46));
    const { rerender } = render(page(open));
    // The router shows the page a moment later
    vi.mocked(router.replace).mockImplementationOnce((options) => {
      const { search: after } = (options as { props: (now: object) => object }).props({ search: open }) as { search: CommunitySearch };
      setTimeout(() => rerender(page(after)), 20);
    });
    await userEvent.click(button() as HTMLElement);

    expect(api).toHaveBeenCalledWith('c1', 'posts', 'review', 20, 20);
    expect(replaced()).toMatchObject({
      url: '/search.index/garden?kind=posts&query=review&shown=40',
      preserveState: true,
      preserveScroll: true,
    });
    const after = replaced().props({ community, search: open });
    expect(after).toMatchObject({ community, search: { shown: 40, results: { posts: { total: 46, isCapped: false } } } });
    expect(after.search.results?.posts.items.map(({ cuid }) => cuid)).toEqual([...twenty.map(({ cuid }) => cuid), 'p21', 'p22']);
    await waitFor(() => expect(screen.getByRole('link', { name: 'A review 21' })).toHaveFocus());
    expect(lines()[1]).toHaveTextContent('2 more loaded');
    // The next one starts after what the page asked for
    await userEvent.click(button() as HTMLElement);
    expect(api).toHaveBeenLastCalledWith('c1', 'posts', 'review', 20, 40);
  });

  it('is there while there are more, and never after 500', () => {
    render(page(search({ kind: 'posts', shown: 40, results: lists({ posts: list(twenty, 41) }) })));
    expect(button()).toBeInTheDocument();
    cleanup();
    render(page(search({ kind: 'posts', shown: 40, results: lists({ posts: list(twenty, 40) }) })));
    expect(button()).toBeNull();
    cleanup();
    render(page(search({ kind: 'posts', shown: 500, results: lists({ posts: list(twenty, 500, true) }) })));
    expect(button()).toBeNull();
  });

  it('reads the member list for the members, whose number also stops at 500', async () => {
    const members = vi
      .spyOn(knowiiApiClient.communities.members, 'list')
      .mockResolvedValue(ok({ items: [{ ...member, cuid: 'u3' }], pagination: { totalCount: 730, nextOffset: 40 } }) as never);
    const found = search({ kind: 'members', results: lists({ members: list([member], 500, true) }) });
    render(page(found));
    await userEvent.click(button() as HTMLElement);

    expect(members).toHaveBeenCalledWith('c1', 20, 20, 'review');
    expect(replaced().props({ search: found }).search.results?.members).toMatchObject({ total: 500, isCapped: true });
  });

  it.each([
    [429, 'Too Many Attempts.', 'Too many searches. Wait a minute, then try again.'],
    [422, 'This search takes too long. Add a word.', 'This search takes too long. Add a word.'],
    [0, 'We could not search. Try again.', 'We could not search. Try again.'],
  ])('keeps the list and the button after an answer %i', async (status, message, words) => {
    vi.spyOn(knowiiApiClient.communities, 'search').mockResolvedValue({ ok: false, status, message, errors: {} } as never);
    render(page(open));
    await userEvent.click(button() as HTMLElement);

    expect(await screen.findByRole('alert')).toHaveTextContent(words);
    expect(screen.getAllByRole('heading', { level: 3 })).toHaveLength(20);
    expect(router.replace).not.toHaveBeenCalled();
    expect(field()).toHaveValue('review');
    expect(button()).toHaveFocus();
  });

  it('drops an answer that comes after another search', async () => {
    let send: (answer: never) => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities, 'search').mockReturnValue(new Promise((resolve) => (send = resolve as never)) as never);
    const { rerender } = render(page(open));
    await userEvent.click(button() as HTMLElement);
    rerender(page(search({ query: 'note', kind: 'posts' })));
    await act(async () => send(next([post(21)], 45)));

    expect(router.replace).not.toHaveBeenCalled();
    expect(lines()[1]).toBeEmptyDOMElement();
  });

  it('drops an answer from before a new search with the same words', async () => {
    let send: (answer: never) => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities, 'search').mockReturnValue(new Promise((resolve) => (send = resolve as never)) as never);
    render(page(open));
    await userEvent.click(button() as HTMLElement);
    await userEvent.type(field(), '{Enter}');
    expect(visits()).toHaveLength(1);
    await act(async () => send(next([post(21)], 45)));

    expect(router.replace).not.toHaveBeenCalled();
    expect(lines()[1]).toBeEmptyDOMElement();
  });

  it('leaves the focus of a person who went somewhere else meanwhile', async () => {
    let send: (answer: never) => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities, 'search').mockReturnValue(new Promise((resolve) => (send = resolve as never)) as never);
    const { rerender } = render(page(open));
    await userEvent.click(button() as HTMLElement);
    await userEvent.click(field());
    vi.mocked(router.replace).mockImplementationOnce((options) => {
      const { search: after } = (options as { props: (now: object) => object }).props({ search: open }) as { search: CommunitySearch };
      rerender(page(after));
    });
    await act(async () => send(next([post(21)], 45)));

    expect(screen.getByRole('link', { name: 'A review 21' })).toBeInTheDocument();
    expect(field()).toHaveFocus();
  });

  it('tells the history of the tab about a free lesson of a closed space', async () => {
    const lessons = search({ kind: 'pages', results: lists({ pages: list([lesson()], 45) }) });
    const more = vi.spyOn(knowiiApiClient.communities, 'search').mockResolvedValue(next([lesson({ cuid: 'l2' })], 45));
    render(page(lessons));
    await userEvent.click(button() as HTMLElement);
    expect(rememberFreeLesson).not.toHaveBeenCalled();

    more.mockResolvedValue(next([lesson({ cuid: 'l3', space: { name: 'Desk', slug: 'desk', type: 'pages', locked: false } })], 45));
    await userEvent.click(button() as HTMLElement);
    expect(rememberFreeLesson).toHaveBeenCalledWith('c1');
  });
});

describe('a step back in the history', () => {
  it('shows the results of the history at once, and asks the server for the ones of now', () => {
    history.cameFrom = true;
    render(page(search()));

    expect(router.reload).toHaveBeenCalledTimes(1);
    const [options] = vi.mocked(router.reload).mock.calls[0] as unknown as [VisitOptions];
    expect(options.only).toEqual(['search']);
    // Too many searches: the results stay. Every other refusal counts, first of all the one of a person who left
    expect(options.onHttpException?.({ status: 429 })).toBe(false);
    expect(options.onHttpException?.({ status: 403 })).toBeUndefined();
  });

  it('ends that question when another search or another page opens, and "Load more" waits for its answer', () => {
    history.cameFrom = true;
    const listeners: ((event: { detail: { visit: { async: boolean } } }) => void)[] = [];
    vi.spyOn(router, 'on').mockImplementation(((_event: string, listener: never) => {
      listeners.push(listener);
      return () => undefined;
    }) as never);
    const cancel = vi.fn();
    const { unmount } = render(page(search({ kind: 'posts', results: lists({ posts: list([post(1)], 45) }) })));
    const [options] = vi.mocked(router.reload).mock.calls[0] as unknown as [
      VisitOptions & { onCancelToken: (token: { cancel: () => void }) => void },
    ];
    act(() => {
      options.onCancelToken({ cancel });
      options.onStart?.();
    });
    expect(screen.getByRole('button', { name: /Load more$/ })).toHaveAttribute('aria-busy', 'true');
    listeners.forEach((listener) => listener({ detail: { visit: { async: true } } }));
    expect(cancel).not.toHaveBeenCalled();
    listeners.forEach((listener) => listener({ detail: { visit: { async: false } } }));
    expect(cancel).toHaveBeenCalledTimes(1);
    act(() => options.onFinish?.());
    expect(screen.getByRole('button', { name: /Load more$/ })).not.toHaveAttribute('aria-busy', 'true');
    unmount();
    expect(cancel).toHaveBeenCalledTimes(2);
  });

  it('asks again a minute after too many searches, while the page is open', () => {
    vi.useFakeTimers();
    try {
      history.cameFrom = true;
      const { unmount } = render(page(search()));
      const options = (call: number) => (vi.mocked(router.reload).mock.calls[call] as unknown as [VisitOptions])[0];
      options(0).onHttpException?.({ status: 429 });
      vi.advanceTimersByTime(59_000);
      expect(router.reload).toHaveBeenCalledTimes(1);
      vi.advanceTimersByTime(1_000);
      expect(router.reload).toHaveBeenCalledTimes(2);
      options(1).onHttpException?.({ status: 429 });
      unmount();
      vi.advanceTimersByTime(60_000);
      expect(router.reload).toHaveBeenCalledTimes(2);
    } finally {
      vi.useRealTimers();
    }
  });

  it('does not ask again while "Load more" adds its results', async () => {
    vi.useFakeTimers();
    try {
      history.cameFrom = true;
      let answers: (value: never) => void = () => undefined;
      vi.spyOn(knowiiApiClient.communities, 'search').mockReturnValue(new Promise((done) => (answers = done)) as never);
      render(page(search({ kind: 'posts', results: lists({ posts: list([post(1)], 45) }) })));
      const [options] = vi.mocked(router.reload).mock.calls[0] as unknown as [VisitOptions];
      act(() => void options.onHttpException?.({ status: 429 }));
      act(() => void vi.advanceTimersByTime(59_500));
      act(() => screen.getByRole('button', { name: /Load more$/ }).click());
      act(() => void vi.advanceTimersByTime(3_000));
      expect(router.reload).toHaveBeenCalledTimes(1);
      await act(async () =>
        answers({
          ok: true,
          data: { items: [post(2)], pagination: { totalCount: 45, nextOffset: 40 }, metadata: { isCapped: false, isComplete: true } },
        } as never),
      );
      act(() => void vi.advanceTimersByTime(1_000));
      expect(router.reload).toHaveBeenCalledTimes(2);
    } finally {
      vi.useRealTimers();
    }
  });

  it('asks nothing for a page that the server just gave, and for one without a question', () => {
    render(page(search()));
    cleanup();
    history.cameFrom = true;
    render(page(start));

    expect(router.reload).not.toHaveBeenCalled();
  });
});
