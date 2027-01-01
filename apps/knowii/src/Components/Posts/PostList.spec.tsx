import { describe, expect, it, vi, beforeAll } from 'vitest';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Community, Post, Space } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { PostList } from './PostList';
import { menuEntries } from '@/test-utils/content-menu';
import { VisitorProvider } from '@/Components/Reader/Reader';
import { dropAndReconnect, emitSocketEvent } from '@/test-utils/fake-echo';

vi.mock('@inertiajs/react', () => ({
  // Nobody is signed in: the editors keep no text in the browser (#1622)
  usePage: () => ({ props: { auth: { user: null } } }),
  Link: ({
    children,
    href,
    preserveState: _preserveState,
    ...props
  }: {
    children: React.ReactNode;
    href: string;
    preserveState?: boolean;
  }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));

beforeAll(() => {
  // Ziggy's route() helper is a global in the app
  Object.defineProperty(globalThis, 'route', {
    value: (_name: string, params: Record<string, string> = {}) =>
      params['username']
        ? `/community/${params['communitySlug']}/member/${params['username']}`
        : `/community/${params['communitySlug']}/space/${params['spaceSlug']}/post/${params['postSlug']}`,
    writable: true,
  });
});

const now = new Date();
const community = {
  cuid: 'c1',
  name: 'Tests',
  slug: 'tests',
  description: '',
  visibility: 'public',
  created_at: now,
  updated_at: now,
} as Community;
const space = { cuid: 's1', name: 'General', slug: 'general', type: 'discussion' } as Space;

function post(cuid: string, title: string, pinned = false): Post {
  return {
    cuid,
    title,
    slug: title.toLowerCase(),
    body_html: null,
    excerpt: `${title} body`,
    images_count: 0,
    videos_count: 0,
    thumbnail_url: null,
    comments_count: 0,
    is_pinned: pinned,
    pinned_at: pinned ? now : null,
    edited_at: null,
    deleted_at: null,
    author: { cuid: 'u1', name: 'Ada', username: 'ada' },
    space_cuid: 's1',
    created_at: now,
    updated_at: now,
  };
}

const pagination = (nextOffset: number | null, totalCount: number) => ({
  limit: 20,
  offset: 0,
  previousOffset: null,
  nextOffset,
  currentPage: 1,
  pageCount: 2,
  totalCount,
});

describe('an own reaction in the list (#1584)', () => {
  it('is in the menu of its card at once: it does not come back as a live update', async () => {
    vi.spyOn(knowiiApiClient.communities.reactions, 'toggle').mockResolvedValue({
      ok: true,
      message: '',
      data: [{ emoji: '🎉', count: 1, reacted: true }],
    });
    renderList();
    const card = screen.getByRole('article', { name: 'Second' });
    expect(within(card).queryByRole('button', { name: /^More actions/ })).toBeNull();

    await userEvent.click(within(card).getByTitle('Celebrate'));

    expect(await within(card).findByRole('button', { name: 'More actions for Second' })).toBeInTheDocument();
    expect(await menuEntries('Second')).toEqual(['See who reacted']);
    vi.restoreAllMocks();
  });
});

function renderList(canContribute = true) {
  render(
    <AppDataProvider>
      <PostList
        community={community}
        space={space}
        initialPosts={{ items: [post('p1', 'Pinned', true), post('p2', 'Second')], pagination: pagination(20, 3) }}
        canContribute={canContribute}
        canReact={canContribute}
      />
    </AppDataProvider>,
  );
}

describe('PostList', () => {
  it('shows the posts as articles with links, the pinned one marked', () => {
    renderList();
    const articles = screen.getAllByRole('article');
    expect(articles).toHaveLength(2);
    // The word and its icon, not a color: a post of this list also has the title "Pinned"
    const pinned = within(articles[0] as HTMLElement).getByText('Pinned', { selector: 'p span' });
    expect(pinned.parentElement?.querySelector('[aria-hidden="true"] svg')).not.toBeNull();
    expect(within(articles[1] as HTMLElement).queryByText('Pinned')).toBeNull();
    expect(screen.getByRole('link', { name: 'Second' })).toHaveAttribute('href', '/community/tests/space/general/post/second');
  });

  it('links the name of an author to the member page of this community when the reader can open it (#1586)', () => {
    const mine = { ...post('p1', 'Pinned'), author: { cuid: 'u1', name: 'Ada', username: 'ada', can_open: true } };
    render(
      <AppDataProvider>
        <PostList
          community={community}
          space={space}
          initialPosts={{ items: [mine], pagination: pagination(null, 1) }}
          canContribute
          canReact
        />
      </AppDataProvider>,
    );

    expect(screen.getByRole('link', { name: 'Ada' })).toHaveAttribute('href', '/community/tests/member/ada');
  });

  // jsdom has no layout: the class is what a test can see. At 360 px, the name breaks and the list does not scroll sideways
  it('breaks a long name of an author', () => {
    renderList();

    for (const name of screen.getAllByText('Ada')) {
      expect(name).toHaveClass('wrap-anywhere');
    }
  });

  it('loads the next page without duplicates', async () => {
    const list = vi.spyOn(knowiiApiClient.communities.posts, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: { items: [post('p2', 'Second'), post('p3', 'Third')], pagination: pagination(null, 3) },
    });
    renderList();

    await userEvent.click(screen.getByRole('button', { name: 'Load more posts' }));

    expect(list).toHaveBeenCalledWith('c1', 's1', 20, 20);
    expect(screen.getAllByRole('article')).toHaveLength(3);
    expect(screen.queryByRole('button', { name: 'Load more posts' })).not.toBeInTheDocument();
    // The button is gone: the focus is on the first new post
    await waitFor(() => expect(screen.getAllByRole('article')[2]).toContainElement(document.activeElement as HTMLElement));
  });

  it('offers the composer only to members who can post', async () => {
    renderList(false);
    expect(screen.queryByRole('button', { name: 'New post' })).not.toBeInTheDocument();
  });

  it('opens the composer with the title field focused', async () => {
    renderList();
    await userEvent.click(screen.getByRole('button', { name: 'New post' }));
    const dialog = await screen.findByRole('dialog', { name: 'New post in General' });
    expect(within(dialog).getByRole('textbox', { name: 'Title' })).toHaveFocus();
    expect(within(dialog).getByRole('button', { name: 'Publish' })).toBeDisabled();
  });
});

describe('who reads a new post (#1581)', () => {
  it('is at the field, and follows the space', async () => {
    const list = (visibility: Space['visibility']) => (
      <AppDataProvider>
        <PostList
          community={{ ...community, visibility: 'private' }}
          space={{ ...space, visibility }}
          initialPosts={{ items: [post('p1', 'Pinned')], pagination: pagination(null, 1) }}
          canContribute
          canReact
        />
      </AppDataProvider>
    );
    const { rerender } = render(list('groups'));
    await userEvent.click(screen.getByRole('button', { name: 'New post' }));
    const text = await screen.findByRole('textbox', { name: 'Post' });
    expect(text).toHaveAccessibleDescription('Only members with access to this space can read this.');
    rerender(list('public'));
    expect(text).toHaveAccessibleDescription('Anyone on the internet can read this, with your name.');
  });
});

describe('PostList live updates (#1180)', () => {
  const channel = 'community.c1.space.s1';

  function renderLive() {
    render(
      <AppDataProvider>
        <PostList
          community={community}
          space={space}
          initialPosts={{ items: [post('p1', 'Pinned', true), post('p2', 'Second')], pagination: pagination(null, 2) }}
          canContribute
          canReact
        />
      </AppDataProvider>,
    );
  }

  it('shows a "new posts" button instead of moving the list, and loads them on demand', async () => {
    const list = vi.spyOn(knowiiApiClient.communities.posts, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: { items: [post('p1', 'Pinned', true), post('p9', 'Fresh'), post('p2', 'Second')], pagination: pagination(null, 3) },
    });
    renderLive();

    act(() => emitSocketEvent(channel, 'space.post.created', { space_cuid: 's1', post_cuid: 'p9' }));
    act(() => emitSocketEvent(channel, 'space.post.created', { space_cuid: 's1', post_cuid: 'p9' }));

    expect(screen.getAllByRole('article')).toHaveLength(2);
    await userEvent.click(screen.getByRole('button', { name: '1 new post' }));

    await waitFor(() => expect(screen.getAllByRole('article')).toHaveLength(3));
    expect(list).toHaveBeenCalledWith('c1', 's1', expect.any(Number), 0);
    expect(screen.queryByRole('button', { name: /new post$/ })).not.toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('link', { name: 'Pinned' })).toHaveFocus());
  });

  it('removes a deleted post and loads an edited one again', async () => {
    const get = vi
      .spyOn(knowiiApiClient.communities.posts, 'get')
      .mockResolvedValue({ ok: true, message: '', data: { ...post('p2', 'Second'), title: 'Second, edited' } });
    renderLive();

    act(() => emitSocketEvent(channel, 'space.post.updated', { space_cuid: 's1', post_cuid: 'p2' }));
    expect(await screen.findByRole('link', { name: 'Second, edited' })).toBeInTheDocument();
    expect(get).toHaveBeenCalledWith('c1', 's1', 'p2');

    act(() => emitSocketEvent(channel, 'space.post.deleted', { space_cuid: 's1', post_cuid: 'p1' }));
    expect(screen.getAllByRole('article')).toHaveLength(1);
  });

  it('shows the new beginning, the new media and the number of comments of a post that changed (#1593)', async () => {
    vi.spyOn(knowiiApiClient.communities.posts, 'get').mockResolvedValue({
      ok: true,
      message: '',
      data: { ...post('p2', 'Second'), excerpt: 'Other words', images_count: 1, thumbnail_url: '/files/a-640.webp', comments_count: 4 },
    });
    renderLive();
    const card = screen.getByRole('article', { name: 'Second' });
    const title = within(card).getByRole('link', { name: 'Second' });
    title.focus();

    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 's1', post_cuid: 'p2', comment_cuid: 'k1' }));

    expect(await within(card).findByText('Other words')).toBeInTheDocument();
    expect(within(card).getByText('4 comments · 1 picture')).toBeInTheDocument();
    expect(card.querySelector('img')).toHaveAttribute('src', '/files/a-640.webp');
    // The card stays the same element: a member who reads the list with the keyboard keeps their place
    expect(title).toHaveFocus();
  });

  it('removes a post that became a marker: a marker shows only on its own page (#1565)', async () => {
    vi.spyOn(knowiiApiClient.communities.posts, 'get').mockResolvedValue({
      ok: true,
      message: '',
      data: { ...post('p2', ''), slug: 'deleted-p2', author: null, deleted_at: new Date() },
    });
    renderLive();
    expect(screen.getAllByRole('article')).toHaveLength(2);

    act(() => emitSocketEvent(channel, 'space.post.updated', { space_cuid: 's1', post_cuid: 'p2' }));

    await waitFor(() => expect(screen.getAllByRole('article')).toHaveLength(1));
    expect(screen.queryByRole('link', { name: 'Second' })).not.toBeInTheDocument();
  });

  describe('after a lost connection', () => {
    it('has "Load more" when the space has more than before', async () => {
      const list = vi
        .spyOn(knowiiApiClient.communities.posts, 'list')
        .mockResolvedValue(answers([post('p8', 'New'), post('p1', 'Pinned', true), post('p2', 'Second')], 20));
      renderLive();
      drop();
      await userEvent.click(await screen.findByRole('button', { name: 'Load more posts' }));
      expect(list).toHaveBeenLastCalledWith('c1', 's1', 20, 20);
    });
    const answers = (items: Post[], next: number | null = null) => ({
      ok: true as const,
      message: '',
      data: { items, pagination: pagination(next, items.length) },
    });
    const shown = () => screen.getAllByRole('article').map((card) => within(card).getAllByRole('link')[0]?.textContent);
    const drop = () => act(() => dropAndReconnect(channel));

    it('loads the posts that changed, and the new ones wait behind the button: the list does not move', async () => {
      const list = vi
        .spyOn(knowiiApiClient.communities.posts, 'list')
        .mockResolvedValue(answers([post('p8', 'New'), post('p9', 'Newer'), { ...post('p2', 'Second'), title: 'Second, edited' }]));
      renderLive();
      const link = screen.getByRole('link', { name: 'Second' });
      link.focus();
      await userEvent.click(screen.getByRole('button', { name: /New post/ }));
      await userEvent.type(await screen.findByLabelText(/^Title/), 'My text');

      drop();

      expect(await screen.findByText('2 new posts')).toBeInTheDocument();
      expect(list).toHaveBeenCalledExactlyOnceWith('c1', 's1', 20, 0);
      // The deleted one is out, and the element of the other one is the same
      expect(link).toHaveTextContent('Second, edited');
      expect(link).toBeInTheDocument();
      expect(document.querySelectorAll('article')).toHaveLength(1);
      expect(screen.getByLabelText(/^Title/)).toHaveValue('My text');
      expect(screen.queryByText('Load more posts')).toBeNull();
    });

    it('reads once more when the list changed during the read: the answer can be older', async () => {
      vi.useFakeTimers({ shouldAdvanceTime: true });
      let answer: (result: ReturnType<typeof answers>) => void = () => undefined;
      const list = vi
        .spyOn(knowiiApiClient.communities.posts, 'list')
        .mockImplementationOnce(() => new Promise((resolve) => (answer = resolve)))
        .mockResolvedValue(answers([post('p2', 'Second, now')]));
      renderLive();
      drop();
      act(() => emitSocketEvent(channel, 'space.post.deleted', { space_cuid: 's1', post_cuid: 'p1' }));
      await act(async () => answer(answers([post('p1', 'Pinned', true), post('p2', 'Second')])));
      expect(shown()).toEqual(['Second']);

      // The gap between two reads
      act(() => vi.advanceTimersByTime(9_000));
      expect(list).toHaveBeenCalledOnce();
      act(() => vi.advanceTimersByTime(1_000));
      await waitFor(() => expect(shown()).toEqual(['Second, now']));
      expect(list).toHaveBeenCalledTimes(2);
      vi.useRealTimers();
    });

    it('keeps a new post that came during the read: the answer can be from before it', async () => {
      vi.useFakeTimers({ shouldAdvanceTime: true });
      let answer: (result: ReturnType<typeof answers>) => void = () => undefined;
      const list = vi
        .spyOn(knowiiApiClient.communities.posts, 'list')
        .mockImplementationOnce(() => new Promise((resolve) => (answer = resolve)));
      renderLive();
      drop();
      act(() => emitSocketEvent(channel, 'space.post.created', { space_cuid: 's1', post_cuid: 'p9' }));
      const before = [post('p1', 'Pinned', true), post('p2', 'Second')];
      list.mockResolvedValue(answers([post('p9', 'New'), ...before]));
      await act(async () => answer(answers(before)));
      expect(screen.getByText('1 new post')).toBeInTheDocument();

      act(() => vi.advanceTimersByTime(10_000));
      await waitFor(() => expect(list).toHaveBeenCalledTimes(2));
      expect(screen.getByText('1 new post')).toBeInTheDocument();
      vi.useRealTimers();
    });

    it('reads two more times at most when the answer fails, and again after the next lost connection', async () => {
      vi.useFakeTimers({ shouldAdvanceTime: true });
      const list = vi
        .spyOn(knowiiApiClient.communities.posts, 'list')
        .mockResolvedValue({ ok: false, status: 503, message: 'No', errors: {} });
      const wait = () => act(async () => vi.advanceTimersByTimeAsync(10_000));
      renderLive();
      drop();
      for (let time = 0; time < 5; time++) {
        await wait();
      }
      expect(list).toHaveBeenCalledTimes(3);
      expect(shown()).toEqual(['Pinned', 'Second']);

      list
        .mockResolvedValueOnce({ ok: false, status: 503, message: 'No', errors: {} })
        .mockResolvedValue(answers([post('p2', 'Second, now')]));
      drop();
      await wait();
      await waitFor(() => expect(shown()).toEqual(['Second, now']));
      await wait();
      expect(list).toHaveBeenCalledTimes(5);
      vi.useRealTimers();
    });

    it('shows the posts of an empty list at once', async () => {
      const list = vi.spyOn(knowiiApiClient.communities.posts, 'list').mockResolvedValue(answers([]));
      renderLive();
      drop();
      expect(await screen.findByText('No posts yet')).toBeInTheDocument();
      cleanup();

      render(
        <AppDataProvider>
          <PostList
            community={community}
            space={space}
            initialPosts={{ items: [], pagination: pagination(null, 0) }}
            canContribute
            canReact
          />
        </AppDataProvider>,
      );
      list.mockResolvedValue(answers([post('p8', 'First')]));
      drop();
      expect(await screen.findByRole('link', { name: 'First' })).toBeInTheDocument();
      expect(screen.queryByText('1 new post')).toBeNull();
    });
  });

  it('ignores posts that are not shown and reactions of comments', () => {
    const get = vi.spyOn(knowiiApiClient.communities.posts, 'get');
    renderLive();

    act(() => emitSocketEvent(channel, 'space.post.updated', { space_cuid: 's1', post_cuid: 'elsewhere' }));
    act(() => emitSocketEvent(channel, 'space.reactions.changed', { space_cuid: 's1', post_cuid: 'p2', comment_cuid: 'c1' }));

    expect(get).not.toHaveBeenCalled();
  });
});

describe('the first post (#1575, #1589)', () => {
  const live = 'community.c1.space.s1';
  const emptyList = (props: Partial<React.ComponentProps<typeof PostList>> = {}, visitor = false) => (
    <AppDataProvider>
      <VisitorProvider value={visitor}>
        <PostList
          community={community}
          space={space}
          initialPosts={{ items: [], pagination: pagination(null, 0) }}
          canContribute={false}
          canReact={false}
          {...props}
        />
      </VisitorProvider>
    </AppDataProvider>
  );
  const membersPost = { ...space, posting_policy: 'members' } as Space;

  it('has its button in the box, once, and it opens the composer', async () => {
    render(emptyList({ canContribute: true }));

    expect(screen.getByRole('heading', { level: 2, name: 'No posts yet' })).toBeInTheDocument();
    expect(screen.getAllByRole('button').map((button) => button.textContent)).toEqual(['Write the first post']);
    await userEvent.click(screen.getByRole('button', { name: 'Write the first post' }));
    expect(await screen.findByRole('dialog', { name: 'New post in General' })).toBeInTheDocument();
  });

  it('says who sees it in a personal community', () => {
    render(emptyList({ canContribute: true, community: { ...community, visibility: 'personal' } }));
    expect(screen.getByText('Write the first post. Only you see it.')).toBeInTheDocument();
  });

  it('is no button for a person who cannot post', () => {
    render(emptyList());
    expect(screen.getByText('Posts and their comments will show here.')).toBeInTheDocument();
    expect(screen.queryByRole('button')).toBeNull();
    expect(screen.queryByRole('link')).toBeNull();
  });

  it('is a way to sign in for a visitor, once, where members post', () => {
    const { unmount } = render(emptyList({ space: membersPost }, true));
    expect(screen.getAllByRole('link', { name: 'Sign in to post' })).toHaveLength(1);
    expect(screen.queryByRole('button')).toBeNull();
    unmount();

    render(emptyList({ space: { ...membersPost, posting_policy: 'moderators' } }, true));
    expect(screen.queryByRole('link', { name: 'Sign in to post' })).toBeNull();
  });

  it('leaves the box for the header once there is a post', () => {
    render(emptyList({ canContribute: true, initialPosts: { items: [post('p1', 'Hello')], pagination: pagination(null, 1) } }));
    expect(screen.getByRole('button', { name: 'New post' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Write the first post' })).toBeNull();
  });

  it('does not say "No posts yet" beside the first post of another person, and keeps the focus in the list', async () => {
    render(emptyList({ canContribute: true }));
    screen.getByRole('button', { name: 'Write the first post' }).focus();

    act(() => emitSocketEvent(live, 'space.post.created', { space_cuid: 's1', post_cuid: 'p9' }));

    expect(screen.getByRole('button', { name: '1 new post' })).toBeInTheDocument();
    expect(screen.queryByText('No posts yet')).toBeNull();
    expect(screen.getByRole('button', { name: 'New post' })).toBeInTheDocument();
    expect(screen.getByRole('region', { name: 'Posts in General' })).toHaveFocus();
  });

  it('says where the focus goes after it: to the first item of the list', () => {
    render(emptyList({ canContribute: true, initialPosts: { items: [post('p1', 'Hello')], pagination: pagination(null, 1) } }));
    const list = screen.getByRole('region', { name: 'Posts in General' });
    expect(list).toHaveAttribute('data-focus-place');
    expect(list.querySelector('[data-list-item] a[href]')).toHaveTextContent('Hello');
  });
});

describe('a post that was sent two times (#1981)', () => {
  const publish = async () => {
    await userEvent.click(screen.getByRole('button', { name: 'New post' }));
    await userEvent.type(await screen.findByLabelText('Title'), 'Mine');
    await userEvent.type(screen.getByRole('textbox', { name: 'Post' }), 'Hello');
    await userEvent.click(screen.getByRole('button', { name: 'Publish' }));
  };

  it('shows once when it is there before the answer', async () => {
    vi.spyOn(knowiiApiClient.communities.posts, 'create').mockResolvedValue({ ok: true, message: '', data: post('p9', 'Mine') });
    renderList();
    act(() => emitSocketEvent('community.c1.space.s1', 'space.post.created', { space_cuid: 's1', post_cuid: 'p9' }));
    expect(await screen.findByRole('button', { name: /1 new post/ })).toBeInTheDocument();
    await publish();

    expect(await screen.findAllByRole('article', { name: 'Mine' })).toHaveLength(1);
    expect(screen.queryByRole('button', { name: /new post/ })).toBeNull();
    vi.restoreAllMocks();
  });

  it('waits behind the button when its first words are saved', async () => {
    vi.spyOn(knowiiApiClient.communities.posts, 'create').mockResolvedValue({
      ok: false,
      status: 409,
      message: 'Saved',
      errors: {},
      savedCuid: 'p9',
    });
    renderList();
    await publish();

    expect(await screen.findByRole('button', { name: /1 new post/, hidden: true })).toBeInTheDocument();
    vi.restoreAllMocks();
  });
});
