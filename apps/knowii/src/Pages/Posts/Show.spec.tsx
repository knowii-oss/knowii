import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import type { Comment, Community, Pagination, Post, PostPermissions, Space } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { ReportContext } from '@/Components/Reports/report-context';
import { handleRefusedReload, reloadWorked } from '@/Components/Spaces/refused-reload';
import type { Readers } from '@/Components/Spaces/readers';
import PostPage from './Show';
import { badgeWith } from '@/test-utils/badges';
import { MODERATION_RULES, SPAM_RULE } from '@/test-utils/moderation-rules';
import { dropAndReconnect, emitSocketEvent } from '@/test-utils/fake-echo';
import { sentenceText } from '@/test-utils/sentence-text';
import { chooseInMenu, menuEntries } from '@/test-utils/content-menu';

// The comments of the page fit in one page (ADR 0073)
const ONE_PAGE = (comments: Comment[]): Pagination => ({
  limit: 100,
  offset: 0,
  previousOffset: null,
  nextOffset: null,
  currentPage: 1,
  pageCount: 1,
  totalCount: comments.reduce((count, comment) => count + 1 + (comment.replies?.length ?? 0), 0),
});

// Who reads the page. Null: a visitor
const session = vi.hoisted(() => ({ user: { cuid: 'ada' } as { cuid: string } | null }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router: { reload: vi.fn(), visit: vi.fn(), replace: vi.fn(), clearHistory: vi.fn() },
  usePage: () => ({
    props: { auth: session, jetstream: { flash: {} }, newsletter: { enabled: false, turnstileSiteKey: null } },
    url: '/',
  }),
}));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@/Layouts/AppLayout', () => ({ default: ({ children }: { children: React.ReactNode }) => <div>{children}</div> }));
vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({ children }: { children: React.ReactNode }) => <div>{children}</div>,
}));
vi.mock('@/Components/Posts/PostComposer', async () => {
  const { readersSentence } = await import('@/Components/Spaces/readers-words');
  return {
    PostComposer: ({ open, readers }: { open: boolean; readers: Readers | null }) =>
      open && <p data-testid="readers-of-the-post">{readers && readersSentence(readers)}</p>,
  };
});

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) =>
      params?.['username'] ? `/community/${params['communitySlug']}/member/${params['username']}` : `/${name}`,
    writable: true,
  });
});

// jsdom has no scrollIntoView: the focus after a delete scrolls the title into view
beforeEach(() => {
  Element.prototype.scrollIntoView = vi.fn();
});

const now = new Date();
const ada = { cuid: 'ada', name: 'Ada', username: 'ada' };
const bob = { cuid: 'bob', name: 'Bob', username: 'bob' };

function comment(cuid: string, author: typeof ada, replies: Comment[] = [], parent: string | null = null): Comment {
  return {
    cuid,
    body: cuid,
    body_html: `<p>${cuid}</p>`,
    edited_at: null,
    deleted_at: null,
    author,
    parent_cuid: parent,
    replies,
    created_at: now,
    updated_at: now,
  };
}

const post: Post = {
  cuid: 'p1',
  title: 'My plan',
  slug: 'my-plan',
  body_html: '<p>The plan</p>',
  excerpt: 'The beginning',
  images_count: 0,
  videos_count: 0,
  thumbnail_url: null,
  is_pinned: false,
  pinned_at: null,
  edited_at: null,
  deleted_at: null,
  author: ada,
  comments_count: 0,
  space_cuid: 's1',
  created_at: now,
  updated_at: now,
};

const author: PostPermissions = {
  canManageSpaces: false,
  canContribute: true,
  canModerate: false,
  canUpdatePost: true,
  canDeletePost: true,
  canDeletePostWithComments: false,
  canPinPost: false,
  canComment: true,
};

const moderator: PostPermissions = { ...author, canModerate: true, canDeletePostWithComments: true, canUpdatePost: false };

function renderPage(
  comments: Comment[],
  permissions: PostPermissions = author,
  shown: Post = post,
  pagination: Pagination = ONE_PAGE(comments),
  community: Community = { cuid: 'c1', slug: 'tests', name: 'Tests', visibility: 'private' } as Community,
  visibility: Space['visibility'] = 'members',
) {
  return render(
    <AppDataProvider>
      <PostPage
        community={community}
        space={{ cuid: 's1', slug: 'talk', name: 'Talk', type: 'discussion', emoji: '💬', visibility } as Space}
        spaceGroups={[]}
        post={shown}
        comments={comments}
        commentsPagination={pagination}
        permissions={permissions}
      />
      <Toaster />
    </AppDataProvider>,
  );
}

describe('the post page on a phone (#1873)', () => {
  it('shows the title before "Pinned"', () => {
    renderPage([], author, { ...post, is_pinned: true });

    expect(screen.getByRole('heading', { level: 1 }).closest('header > *')).toHaveClass('max-md:order-first');
    expect(badgeWith('Pinned').closest('header > *')).not.toHaveClass('max-md:order-first');
  });
});

it.each<[Space['visibility'], string]>([
  ['groups', 'Only members with access to this space can read this.'],
  ['public', 'Anyone on the internet can read this, with your name.'],
])('says at a comment and at an edit of the post who reads them: a space of kind "%s" (#1581)', async (visibility, words) => {
  renderPage([], author, { ...post, body: 'The plan' }, undefined, undefined, visibility);
  expect(screen.getByRole('textbox', { name: 'Write a comment' })).toHaveAccessibleDescription(words);

  await userEvent.click(screen.getByRole('button', { name: 'More actions for this post' }));
  await userEvent.click(await screen.findByRole('menuitem', { name: 'Edit' }));
  expect(await screen.findByTestId('readers-of-the-post')).toHaveTextContent(words);
});

async function openDeleteDialog() {
  await userEvent.click(screen.getByRole('button', { name: /^More actions for (this|the deleted) post$/ }));
  await userEvent.click(await screen.findByRole('menuitem', { name: 'Delete' }));
  return screen.findByRole('dialog', { name: 'Delete this post?' });
}

/**
 * Chooses "Spam" in the open delete dialog: the rule of a delete of the post of another person (#1394)
 */
async function chooseSpam(dialog: HTMLElement) {
  await userEvent.click(within(dialog).getByRole('button', { name: /Which rule does it break\?/ }));
  await userEvent.click(await screen.findByRole('option', { name: 'Spam' }));
}

describe('PostPage, the one menu of the post (#1584)', () => {
  afterEach(() => {
    session.user = { cuid: 'ada' };
    vi.restoreAllMocks();
  });

  const reactions = [{ emoji: '👍', count: 1, reacted: false }];

  it.each<[string, PostPermissions, Post, string[]]>([
    ['its author', author, { ...post, reactions }, ['Copy the link', 'See who reacted', 'Edit', 'Delete']],
    ['a moderator', { ...moderator, canPinPost: true }, { ...post, author: bob }, ['Copy the link', 'Pin', 'Delete']],
    [
      'a moderator, on a pinned post',
      { ...moderator, canPinPost: true },
      { ...post, author: bob, is_pinned: true },
      ['Copy the link', 'Unpin', 'Delete'],
    ],
    ['a reader', { ...author, canUpdatePost: false, canDeletePost: false }, { ...post, author: bob }, ['Copy the link']],
  ])('has for %s only what they can do, and the page has no other button for it', async (_case, permissions, shown, entries) => {
    renderPage([], permissions, shown);

    expect(await menuEntries('this post')).toEqual(entries);
    expect(screen.queryByRole('button', { name: /^(Edit|Pin|Unpin|Delete|Copy the link|See who reacted)/ })).toBeNull();
  });

  it('has for a visitor the link only: they see the counts of the reactions (#1387)', async () => {
    session.user = null;
    renderPage([], { ...author, canUpdatePost: false, canDeletePost: false, canComment: false }, { ...post, author: bob, reactions });

    expect(await menuEntries('this post')).toEqual(['Copy the link']);
  });

  it('offers who reacted after the first reaction, which is of the reader', async () => {
    vi.spyOn(knowiiApiClient.communities.reactions, 'toggle').mockResolvedValue({
      ok: true,
      message: '',
      data: [{ emoji: '🎉', count: 1, reacted: true }],
    });
    renderPage([]);
    await userEvent.click(screen.getByTitle('Celebrate'));

    expect(await screen.findByRole('button', { name: '🎉: 1 reaction, including yours' })).toBeInTheDocument();
    expect(await menuEntries('this post')).toContain('See who reacted');
  });

  it('pins the post once when it is asked twice before the answer', async () => {
    const pin = vi.spyOn(knowiiApiClient.communities.posts, 'pin').mockReturnValue(new Promise(() => undefined));
    renderPage([], { ...moderator, canPinPost: true }, { ...post, author: bob });

    await chooseInMenu('this post', 'Pin');
    await chooseInMenu('this post', 'Pin');

    expect(pin).toHaveBeenCalledOnce();
  });

  it('copies the address of the post, without the comment of the link that opened it', async () => {
    window.history.replaceState(null, '', '/community/tests/space/talk/post/my-plan?comment=c1#comment-c1');
    const writeText = vi.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
    renderPage([comment('c1', bob)]);

    await chooseInMenu('this post', 'Copy the link');

    expect(writeText).toHaveBeenCalledWith(`${window.location.origin}/community/tests/space/talk/post/my-plan`);
    window.history.replaceState(null, '', '/');
  });
});

describe('PostPage, the notifications of the post (#1584)', () => {
  afterEach(() => vi.restoreAllMocks());
  const member = { cuid: 'c1', slug: 'tests', name: 'Tests', visibility: 'private', is_member: true } as Community;
  const show = (shown: Partial<Post>, community = member) =>
    renderPage([], author, { ...post, author: bob, ...shown }, ONE_PAGE([]), community);
  const send = async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockResolvedValue({ ok: true, message: '', data: comment('n1', ada) });
    await userEvent.type(screen.getByRole('textbox', { name: 'Write a comment' }), 'n1');
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
    await screen.findByText('n1', { selector: 'p' });
  };

  it('are in the row of the author, with the state that came with the page', () => {
    show({ follow_state: 'following', follow_reason: 'manual' });

    const group = screen.getByRole('group', { name: 'Notifications for this post' });
    expect(within(group).getByRole('button', { name: /^Following\./ })).toBeInTheDocument();
    expect(group.parentElement).toContainElement(screen.getByText('Bob'));
  });

  it('say what the author of the post still gets when they do not follow it', () => {
    show({ author: ada, follow_state: 'stopped', follow_reason: 'manual' });
    expect(screen.getByText('You still get a notification for comments on your post')).toBeInTheDocument();
  });

  it('are for a member only', () => {
    // The server says "no choice" to each person who is signed in
    show({ follow_state: null, follow_reason: null }, { ...member, is_member: false });
    expect(screen.queryByRole('group', { name: 'Notifications for this post' })).toBeNull();
  });

  it('follow the first comment of the member', async () => {
    const get = vi.spyOn(knowiiApiClient.communities.posts, 'get').mockResolvedValue({
      ok: true,
      message: '',
      data: { ...post, title: 'Another title', follow_state: 'following', follow_reason: 'replied' },
    });
    show({ follow_state: null, follow_reason: null });

    await send();

    expect(await screen.findByText('You get a notification for new comments, because you replied')).toBeInTheDocument();
    expect(get).toHaveBeenCalledOnce();
    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('My plan');
  });

  it('keep a choice of the member after a comment', async () => {
    const get = vi.spyOn(knowiiApiClient.communities.posts, 'get');
    show({ follow_state: 'muted', follow_reason: 'manual' });

    await send();

    expect(screen.getByRole('button', { name: /^Muted\./ })).toBeInTheDocument();
    expect(get).not.toHaveBeenCalled();
  });
});

describe('PostPage, the text of the post (#1593)', () => {
  it('shows the full text, not the excerpt of a list', () => {
    renderPage([]);

    expect(screen.getByText('The plan')).toBeInTheDocument();
    expect(screen.queryByText('The beginning')).not.toBeInTheDocument();
  });
});

describe('PostPage, the menu "Report this post" (#1394)', () => {
  const report = vi.fn();
  const inShell = (shown: Post) =>
    render(
      <AppDataProvider>
        <ReportContext.Provider value={{ canReport: () => true, report }}>
          <PostPage
            community={{ cuid: 'c1', slug: 'tests', name: 'Tests', visibility: 'private' } as Community}
            space={{ cuid: 's1', slug: 'talk', name: 'Talk', type: 'discussion', emoji: '💬' } as Space}
            spaceGroups={[]}
            post={shown}
            comments={[]}
            commentsPagination={ONE_PAGE([])}
            permissions={{ ...author, canUpdatePost: false, canDeletePost: false }}
          />
        </ReportContext.Provider>
      </AppDataProvider>,
    );

  it('reports the post', async () => {
    inShell({ ...post, author: bob });

    await chooseInMenu('this post', 'Report this post');

    expect(report).toHaveBeenCalledExactlyOnceWith({ kind: 'post', cuid: 'p1', author: bob }, expect.any(HTMLElement));
  });

  it('is not on a marker', () => {
    inShell({ ...post, author: null, deleted_at: now });
    expect(screen.queryByRole('button', { name: /^More actions/ })).not.toBeInTheDocument();
  });
});

describe('PostPage, the delete that keeps the comments of other people (#1565)', () => {
  afterEach(() => {
    vi.clearAllMocks();
    vi.restoreAllMocks();
  });

  it('says that the comments of other people stay and that the own post becomes a marker', async () => {
    renderPage([comment('c1', bob)]);

    const dialog = await openDeleteDialog();

    expect(dialog).toHaveAccessibleDescription(
      'The comments of other people stay. Your post is replaced by a marker. This cannot be undone.',
    );
    expect(within(dialog).queryByRole('checkbox')).not.toBeInTheDocument();
  });

  it('says that the own comments go too', async () => {
    renderPage([comment('c1', ada)]);
    const dialog = await openDeleteDialog();
    expect(dialog).toHaveAccessibleDescription('Your comments under it are deleted too. This cannot be undone.');
    // One's own post: no rule and no note (#1394)
    expect(within(dialog).queryByRole('textbox')).not.toBeInTheDocument();
    expect(within(dialog).queryByText(/Which rule/)).not.toBeInTheDocument();
  });

  it('says nothing more for a post without comments', async () => {
    renderPage([]);
    expect(await openDeleteDialog()).toHaveAccessibleDescription('This cannot be undone.');
  });

  it('offers a moderator to delete the comments too, with their number, and the text follows the box', async () => {
    const remove = vi.spyOn(knowiiApiClient.communities.posts, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    renderPage([comment('c1', bob, [comment('r1', ada, [], 'c1')])], moderator, { ...post, author: bob });

    const dialog = await openDeleteDialog();
    const box = within(dialog).getByRole('checkbox', { name: 'Also delete the comments (2)' });
    expect(box).not.toBeChecked();
    expect(dialog).toHaveAccessibleDescription(
      'The comments of other people stay. The post is replaced by a marker. This cannot be undone.',
    );

    await userEvent.click(box);
    expect(dialog).toHaveAccessibleDescription('Its comments are deleted too. This cannot be undone.');
    // The author of the post is another person: they read the rule (#1394)
    expect(dialog).toHaveTextContent('Bob will read the rule and your note in their account.');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));
    expect(within(dialog).getByRole('alert')).toHaveTextContent('Choose the rule that it breaks.');
    expect(remove).not.toHaveBeenCalled();
    await chooseSpam(dialog);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenCalledWith('c1', 's1', 'p1', { delete_comments: true, ground: 'policy_spam', note: null });
    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/spaces.show'));
  });

  it('counts every comment of the post while some are not loaded, and does not say that the post goes (ADR 0073)', async () => {
    const remove = vi.spyOn(knowiiApiClient.communities.posts, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    // The post is gone: it had no comment of other people
    const get = vi
      .spyOn(knowiiApiClient.communities.posts, 'get')
      .mockResolvedValue({ ok: false, status: 404, message: 'Not found', errors: {} });
    renderPage([comment('c1', ada)], moderator, post, { ...ONE_PAGE([]), nextOffset: 100, pageCount: 2, totalCount: 150 });

    const dialog = await openDeleteDialog();
    expect(within(dialog).getByRole('checkbox', { name: 'Also delete the comments (150)' })).not.toBeChecked();
    expect(dialog).toHaveAccessibleDescription(
      'Your comments under it are deleted too. If it has comments of other people, they stay and the post is replaced by a marker. This cannot be undone.',
    );

    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));
    expect(remove).toHaveBeenCalledWith('c1', 's1', 'p1', {});
    // The page asks the server whether a marker stayed
    await waitFor(() => expect(get).toHaveBeenCalled());
    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/spaces.show'));
  });

  it('shows a moderator what the author reads about the chosen rule (#1480)', async () => {
    renderPage([], moderator, { ...post, author: bob }, ONE_PAGE([]), {
      cuid: 'c1',
      slug: 'tests',
      name: 'Tests',
      visibility: 'private',
      moderation_rules: MODERATION_RULES,
    } as Community);

    const dialog = await openDeleteDialog();
    await chooseSpam(dialog);

    expect(within(dialog).getByText(sentenceText(`What Bob reads: ${SPAM_RULE}`))).toBeInTheDocument();
  });

  it('shows the error of the server next to the note, and stays on the page (#1394)', async () => {
    vi.spyOn(knowiiApiClient.communities.posts, 'delete').mockResolvedValue({
      ok: false,
      status: 400,
      message: 'Invalid',
      errors: { note: ['The note is not good.'] },
    });
    renderPage([], moderator, { ...post, author: bob });

    const dialog = await openDeleteDialog();
    await chooseSpam(dialog);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(await within(dialog).findByText('The note is not good.')).toBeInTheDocument();
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('shows no box to a moderator for a post without comments', async () => {
    renderPage([], moderator);
    expect(within(await openDeleteDialog()).queryByRole('checkbox')).not.toBeInTheDocument();
  });

  it('links the name of the author to the member page of this community when the reader can open it (#1586)', () => {
    renderPage([], author, { ...post, author: { ...ada, can_open: true } });

    expect(screen.getByRole('link', { name: 'Ada' })).toHaveAttribute('href', '/community/tests/member/ada');
  });

  // jsdom has no layout: the class is what a test can see. At 360 px, the name breaks and the page does not scroll sideways
  it('breaks a long name of an author', () => {
    renderPage([]);

    expect(document.querySelector('header [data-slot="member-identity"]')).toHaveTextContent(/Ada/);
    expect(screen.getByText(/^Ada( Lovelace)?$/, { selector: '[data-slot="member-identity"] *' })).toHaveClass('wrap-anywhere');
  });

  it('keeps the author on the page of the marker, with the discussion, and puts the focus on its title', async () => {
    const remove = vi.spyOn(knowiiApiClient.communities.posts, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    const marker: Post = { ...post, title: '', slug: 'deleted-p1', body_html: '', author: null, deleted_at: now };
    vi.spyOn(knowiiApiClient.communities.posts, 'get').mockResolvedValue({ ok: true, message: '', data: marker });
    renderPage([comment('c1', bob)]);

    await userEvent.click(within(await openDeleteDialog()).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenCalledWith('c1', 's1', 'p1', {});
    const title = await screen.findByRole('heading', { level: 1, name: 'This post was deleted' });
    expect(screen.queryByText('The plan')).not.toBeInTheDocument();
    expect(screen.getByText('c1', { selector: 'p' })).toBeInTheDocument();
    expect(router.visit).not.toHaveBeenCalled();
    // The address follows the new slug, without a request
    expect(router.replace).toHaveBeenCalledWith(expect.objectContaining({ url: '/posts.show', preserveState: true }));
    await waitFor(() => expect(title).toHaveFocus());
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    // Nobody edits, comments or deletes the marker again
    expect(screen.queryByRole('button', { name: /^More actions for (this|the deleted) post$/ })).not.toBeInTheDocument();
    expect(screen.queryByRole('form', { name: 'Write a comment' })).not.toBeInTheDocument();
  });

  it('goes back to the space after a delete that removes the post, as before', async () => {
    vi.spyOn(knowiiApiClient.communities.posts, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    const get = vi.spyOn(knowiiApiClient.communities.posts, 'get');
    renderPage([comment('c1', ada)]);

    await userEvent.click(within(await openDeleteDialog()).getByRole('button', { name: 'Delete' }));

    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/spaces.show'));
    expect(get).not.toHaveBeenCalled();
  });

  it('lets a moderator delete a marker, always with its comments', async () => {
    const remove = vi.spyOn(knowiiApiClient.communities.posts, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    const marker: Post = { ...post, title: '', slug: 'deleted-p1', body_html: '', author: null, deleted_at: now };
    renderPage([comment('c1', bob)], { ...moderator, canDeletePost: false }, marker);

    const dialog = await openDeleteDialog();
    expect(dialog).toHaveAccessibleDescription('Its comments are deleted too. This cannot be undone.');
    expect(within(dialog).queryByRole('checkbox')).not.toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenCalledWith('c1', 's1', 'p1', { delete_comments: true });
  });
});

describe('PostPage, the way to comment of a person who is not a member (#1578)', () => {
  // What the server gives a signed-in person who is not a member: no right on the post
  const outsider: PostPermissions = {
    ...author,
    canContribute: false,
    canUpdatePost: false,
    canDeletePost: false,
    canComment: false,
  };
  const openCommunity = {
    cuid: 'c1',
    slug: 'tests',
    name: 'Tests',
    visibility: 'public',
    join_policy: 'open',
    is_member: false,
  } as Community;

  it('offers "Join to comment" under a post', () => {
    renderPage([comment('c1', bob)], outsider, post, ONE_PAGE([comment('c1', bob)]), openCommunity);

    expect(screen.getByRole('button', { name: 'Join to comment' })).toBeInTheDocument();
  });

  it('offers no way in under a marker: nobody adds a comment there', () => {
    const marker: Post = { ...post, title: '', slug: 'deleted-p1', body_html: '', author: null, deleted_at: now };
    renderPage([comment('c1', bob)], outsider, marker, ONE_PAGE([comment('c1', bob)]), openCommunity);

    expect(screen.getByRole('heading', { level: 1, name: 'This post was deleted' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Join/ })).toBeNull();
    expect(screen.queryByRole('link', { name: /sign/i })).toBeNull();
    expect(screen.queryByText('Members see your name and profile. You can leave at any time.')).toBeNull();
  });
});

describe('the marker of a post that the team removed (#1394, reports design 7.1 point 3)', () => {
  const marker: Post = { ...post, title: '', slug: 'deleted-p1', body_html: '', author: null, deleted_at: now };

  it('links to the decision when the server sends it, to the author only', () => {
    renderPage([comment('c1', bob)], author, { ...marker, removal_case_cuid: 'case1' });

    expect(screen.getByText(/Removed by the team of Tests\./)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'See why' })).toHaveAttribute('href', '/user-reports.index#decision-case1');
  });

  it('says only that the post was deleted to everyone else', () => {
    renderPage([comment('c1', bob)], author, marker);

    expect(screen.queryByText(/Removed by the team/)).not.toBeInTheDocument();
  });
});

describe('PostPage after a lost connection', () => {
  const drop = () => act(() => dropAndReconnect('community.c1.space.s1'));
  beforeEach(() => {
    // The page of the test before never ended its visit
    reloadWorked();
    vi.mocked(router.visit).mockClear();
    vi.spyOn(knowiiApiClient.communities.comments, 'list').mockReturnValue(new Promise(() => undefined));
  });
  afterEach(() => {
    window.history.replaceState(null, '', '/');
    vi.restoreAllMocks();
  });

  it('shows the post as it is now', async () => {
    const get = vi
      .spyOn(knowiiApiClient.communities.posts, 'get')
      .mockResolvedValue({ ok: true, message: '', data: { ...post, title: 'My new plan' } });
    renderPage([]);
    expect(get).not.toHaveBeenCalled();

    drop();

    expect(await screen.findByRole('heading', { level: 1, name: 'My new plan' })).toBeInTheDocument();
    expect(get).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'p1');
  });

  it('does not change the post under a person who edits it', async () => {
    const get = vi.spyOn(knowiiApiClient.communities.posts, 'get').mockReturnValue(new Promise(() => undefined));
    renderPage([]);
    await userEvent.click(screen.getByRole('button', { name: 'More actions for this post' }));
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Edit' }));

    drop();

    expect(get).not.toHaveBeenCalled();
  });

  // The shell does not read again for a page that opened during the drop, or for a delete before the channel hears again
  it('leaves a post that was deleted meanwhile for the home of the community, and stays on it when nobody could say', async () => {
    window.history.replaceState(null, '', '/community/tests/space/general/post/my-plan');
    const get = vi.spyOn(knowiiApiClient.communities.posts, 'get').mockResolvedValue({ ok: false, status: 0, message: 'No', errors: {} });
    const { unmount } = renderPage([]);
    drop();
    await waitFor(() => expect(get).toHaveBeenCalledOnce());
    await act(async () => undefined);
    expect(router.visit).not.toHaveBeenCalled();
    unmount();

    get.mockResolvedValue({ ok: false, status: 404, message: 'Not found', errors: {} });
    renderPage([]);
    drop();
    await waitFor(() =>
      expect(router.visit).toHaveBeenCalledExactlyOnceWith('/communities.show', expect.objectContaining({ replace: true })),
    );
  });

  // The live message of the delete and the refused reload can come one after the other, in both orders, before the page is left
  it.each([
    ['the live message first', '/spaces.show', 'This post was deleted', 'This post is not here any more.'],
    ['the refusal first', '/communities.show', 'This post is not here any more.', 'This post was deleted'],
  ])('leaves a deleted post once, with one message: %s', async (_order, href, words, otherWords) => {
    window.history.replaceState(null, '', '/community/tests/space/general/post/my-plan');
    // As the router does: a new visit ends the one that runs
    let endVisit: (() => void) | undefined;
    vi.mocked(router.visit).mockImplementation((_href, options) => {
      endVisit?.();
      endVisit = () => options?.onFinish?.({} as never);
    });
    vi.spyOn(knowiiApiClient.communities.posts, 'get').mockResolvedValue({ ok: false, status: 404, message: 'No', errors: {} });
    renderPage([]);
    const isDeleted = () =>
      act(() => emitSocketEvent('community.c1.space.s1', 'space.post.deleted', { space_cuid: 's1', post_cuid: 'p1' }));
    const isRefused = async () => {
      drop();
      await act(async () => undefined);
    };

    if (words === 'This post was deleted') {
      isDeleted();
      await isRefused();
    } else {
      await isRefused();
      isDeleted();
    }
    // The shell reads the page again too (CommunityShell, which this test does not have): its answer comes last
    const shellSays = vi.fn();
    act(
      () =>
        void handleRefusedReload(
          { status: 404, data: null },
          { homeHref: '/communities.show', path: window.location.pathname, showToast: shellSays },
        ),
    );

    expect(router.visit).toHaveBeenCalledExactlyOnceWith(href, expect.objectContaining({ replace: true }));
    expect(screen.getAllByText(words)).toHaveLength(1);
    expect(screen.queryByText(otherWords)).toBeNull();
    expect(shellSays).not.toHaveBeenCalled();
    act(() => endVisit?.());
    vi.mocked(router.visit).mockReset();
  });
});
