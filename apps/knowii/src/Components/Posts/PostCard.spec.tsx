import { beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import type { ReactNode } from 'react';
import type { Post } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { VisitorProvider } from '@/Components/Reader/Reader';
import { ReportContext } from '@/Components/Reports/report-context';
import { PostCard } from './PostCard';
import { menuEntries } from '@/test-utils/content-menu';

vi.mock('@inertiajs/react', () => ({
  usePage: () => ({ props: { auth: { user: null } }, url: '/' }),
  Link: ({ children, href, preserveState: _preserveState, ...props }: { children: ReactNode; href: string; preserveState?: boolean }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (_name: string, params: Record<string, string>) => `/community/${params['communitySlug']}/member/${params['username']}`,
    writable: true,
  });
});

const now = new Date();

function postOf(values: Partial<Post> = {}): Post {
  return {
    cuid: 'p1',
    title: 'The garden in April',
    slug: 'the-garden-in-april',
    body_html: '<h2>Light</h2><p>A <a href="https://example.com">hidden link</a></p>',
    excerpt: 'Light Plants need light.',
    images_count: 0,
    videos_count: 0,
    thumbnail_url: null,
    is_pinned: false,
    pinned_at: null,
    edited_at: null,
    deleted_at: null,
    author: { cuid: 'u1', name: 'Ada', username: 'ada' },
    comments_count: 3,
    reactions: [{ emoji: '👍', count: 2, reacted: true }],
    space_cuid: 's1',
    created_at: now,
    updated_at: now,
    ...values,
  };
}

function show(values: Partial<Post> = {}, { visitor = false } = {}) {
  const { container } = render(
    <AppDataProvider>
      <VisitorProvider value={visitor}>
        <ReportContext.Provider value={{ canReport: () => !visitor, report: vi.fn() }}>
          <PostCard post={postOf(values)} href="/post" communityCuid="c1" communitySlug="atlas" canReact={!visitor} />
        </ReportContext.Provider>
      </VisitorProvider>
    </AppDataProvider>,
  );
  return { container, card: screen.getByRole('article', { name: values.title ?? 'The garden in April' }) };
}

describe('PostCard (#1593)', () => {
  it('has one heading, of level 2: the title of the post, which is the only link when the author cannot be opened', () => {
    const { card } = show();

    expect(within(card).getByRole('heading', { level: 2, name: 'The garden in April' })).toBeInTheDocument();

    expect(
      within(card)
        .getAllByRole('heading')
        .map((heading) => heading.textContent),
    ).toEqual(['The garden in April']);
    expect(
      within(card)
        .getAllByRole('link')
        .map((link) => link.getAttribute('href')),
    ).toEqual(['/post']);
  });

  it('has the title, then the name of the author, as its links when the author can be opened (#1586)', () => {
    const { card } = show({ author: { cuid: 'u1', name: 'Ada', username: 'ada', can_open: true } });

    expect(
      within(card)
        .getAllByRole('link')
        .map((link) => link.getAttribute('href')),
    ).toEqual(['/post', '/community/atlas/member/ada']);
  });

  it('shows the excerpt as text, also when it looks like HTML', () => {
    const { card } = show({ excerpt: 'Use <strong>bold</strong> & <img src=x>' });

    expect(within(card).getByText('Use <strong>bold</strong> & <img src=x>')).toBeInTheDocument();
    expect(card.querySelector('strong, img')).toBeNull();
  });

  it('shows a small picture that says nothing, loads late and takes its place at once', () => {
    const { card } = show({ images_count: 4, thumbnail_url: '/storage/a-640.webp' });
    const picture = card.querySelector('img');

    expect(picture).toHaveAttribute('src', '/storage/a-640.webp');
    expect(picture).toHaveAttribute('alt', '');
    expect(picture).toHaveAttribute('loading', 'lazy');
    expect(picture?.closest('a')).toBeNull();
    // jsdom has no layout: the fixed sizes and the crop are what a test can see
    expect(picture).toHaveClass('size-16', 'sm:h-20', 'sm:w-30', 'shrink-0', 'object-cover');
  });

  it('shows no picture and no empty box when the first picture is not an upload: the count says it', () => {
    const { card } = show({ excerpt: '', images_count: 1, thumbnail_url: null });

    expect(card.querySelector('img')).toBeNull();
    expect(card.querySelector('[data-slot="post-preview"]')).toBeNull();
    expect(within(card).getByText('3 comments · 1 picture')).toBeInTheDocument();
  });

  it.each([
    [{ comments_count: 0 }, '0 comments'],
    [{ comments_count: 1, images_count: 1, videos_count: 1 }, '1 comment · 1 picture · 1 video'],
    [{ comments_count: 2, images_count: 4, videos_count: 2 }, '2 comments · 4 pictures · 2 videos'],
    [{ videos_count: 1 }, '3 comments · 1 video'],
  ])('says the number of comments, pictures and videos on one line: %o', (values, line) => {
    const { card } = show(values);

    expect(within(card).getByText(line)).toBeInTheDocument();
  });

  it.each([
    ['a picture', { images_count: 1, thumbnail_url: '/storage/a.webp' }, '3 comments · 1 picture', ['/storage/a.webp']],
    ['a video', { videos_count: 1 }, '3 comments · 1 video', []],
  ])('is still readable for a post with only %s: the title, the author and the count', (_case, values, line, pictures) => {
    const { card } = show({ excerpt: '', ...values });

    expect(within(card).getByRole('heading', { name: 'The garden in April' })).toBeInTheDocument();
    expect(within(card).getByText('Ada')).toBeInTheDocument();
    expect(within(card).getByText(line)).toBeInTheDocument();
    expect(Array.from(card.querySelectorAll('img')).map((picture) => picture.getAttribute('src'))).toEqual(pictures);
    // No empty paragraph
    expect(Array.from(card.querySelectorAll('p')).filter((paragraph) => paragraph.textContent === '')).toEqual([]);
  });

  it('shows a pinned post with the same card and its marker', () => {
    const { card } = show({ is_pinned: true, pinned_at: now });

    expect(within(card).getByText('Pinned')).toBeInTheDocument();
    expect(within(card).getByText('Light Plants need light.')).toBeInTheDocument();
    expect(within(card).getAllByRole('heading')).toHaveLength(1);
  });

  it('keeps the actions of a member: react, and the menu with who reacted', async () => {
    const { card } = show();

    expect(within(card).getByRole('button', { name: '👍: 2 reactions, including yours' })).toBeEnabled();
    expect(within(card).getByRole('button', { name: 'Add a reaction to The garden in April' })).toBeInTheDocument();
    expect(await menuEntries('The garden in April', within(card))).toContain('See who reacted');
    // The quick reactions show while the pointer is on the card
    expect(card).toHaveClass('group/item');
  });

  it('shows the reactions before the counts: the emoji picker opens under its button and needs the room on its right', () => {
    const { card } = show();
    const reactions = within(card).getByRole('group', { name: 'Reactions to The garden in April' });

    expect(reactions.compareDocumentPosition(within(card).getByText('3 comments'))).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
  });

  it('shows three lines of the excerpt at most', () => {
    const { card } = show();

    // jsdom has no layout: the class is what a test can see
    expect(within(card).getByText('Light Plants need light.')).toHaveClass('line-clamp-3');
  });

  it('shows the counts only to a visitor', () => {
    const { card } = show({ images_count: 2 }, { visitor: true });

    expect(within(card).queryAllByRole('button')).toEqual([]);
    expect(within(card).getByRole('listitem', { name: '👍: 2 reactions' })).toBeInTheDocument();
    expect(within(card).getByText('3 comments · 2 pictures')).toBeInTheDocument();
  });

  // jsdom has no layout: the classes are what a test can see. At 320 px, a long word breaks and the page does not scroll sideways
  it('breaks a long word of the title, of the name and of the excerpt', () => {
    const word = 'a'.repeat(200);
    const { card } = show({ title: word, excerpt: word, author: { cuid: 'u1', name: 'b'.repeat(80), username: 'b' } });

    expect(within(card).getByRole('heading')).toHaveClass('min-w-0', 'wrap-anywhere');
    expect(within(card).getByText(word, { selector: 'p' })).toHaveClass('min-w-0', 'wrap-anywhere');
    expect(within(card).getByText(/^b+$/)).toHaveClass('wrap-anywhere');
  });

  it('has no automated violation (axe)', async () => {
    const { container } = show({ is_pinned: true, pinned_at: now, images_count: 2, videos_count: 1, thumbnail_url: '/storage/a-640.webp' });

    expect((await axe.run(container)).violations.map((violation) => violation.id)).toEqual([]);
  });
});
