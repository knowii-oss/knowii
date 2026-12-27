import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import type { Comment } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { UNDER_NAME } from '@/Components/Members/MemberIdentity';
import { VisitorProvider } from '@/Components/Reader/Reader';
import { ReportContext } from '@/Components/Reports/report-context';
import { chooseInMenu, menuEntries } from '@/test-utils/content-menu';
import type { CommentItemProps } from './CommentItem';
import { CommentItem } from './CommentItem';

vi.mock('@inertiajs/react', () => ({ Link: ({ children, href }: { children: ReactNode; href: string }) => <a href={href}>{children}</a> }));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
});
afterEach(() => vi.restoreAllMocks());

const date = new Date('2026-12-01T10:00:00Z');
const comment: Comment = {
  cuid: 'k1',
  body: 'Hello',
  body_html: '<p>Hello</p>',
  edited_at: null,
  deleted_at: null,
  author: { cuid: 'bob', name: 'Bob', username: 'bob' },
  parent_cuid: null,
  replies: [],
  reactions: [],
  created_at: date,
  updated_at: date,
};
const marker: Comment = { ...comment, author: null, body: '', body_html: '', deleted_at: date };
const liked: Comment = { ...comment, reactions: [{ emoji: '👍', count: 1, reacted: false }] };

function element(props: Partial<CommentItemProps> = {}, visitor = false) {
  return (
    <AppDataProvider>
      <VisitorProvider value={visitor}>
        <CommentItem
          id="comment-k1"
          comment={comment}
          community={{ name: 'Atlas', slug: 'atlas' }}
          subject={{ communityCuid: 'c1', spaceCuid: 's1', postCuid: 'p1' }}
          isAuthor={false}
          canComment
          canDelete={false}
          editForm={null}
          onReply={vi.fn()}
          onCopyLink={vi.fn()}
          onEdit={vi.fn()}
          onDelete={vi.fn()}
          onReacted={vi.fn()}
          {...props}
        />
      </VisitorProvider>
    </AppDataProvider>
  );
}

function show(props: Partial<CommentItemProps> = {}, visitor = false) {
  render(element(props, visitor));
  return screen.getByRole('article');
}

describe('a comment (#1584)', () => {
  it('has one row under the text: "Reply", then the button that adds a reaction, then the reactions', () => {
    const article = show({ comment: liked });

    const names = within(article)
      .getAllByRole('button')
      .map((button) => button.getAttribute('aria-label'));
    expect(names).toEqual([
      'More actions for the comment by Bob',
      'Reply to Bob',
      'Add a reaction to the comment by Bob',
      '👍: 1 reaction',
    ]);
  });

  // jsdom has no layout: the one class is what a test can see. The chat messages have the same test
  it('starts its text, its row and its edit form under the name of the author', () => {
    const under = show().querySelector('[data-slot="under-name"]') as HTMLElement;
    expect(under).toHaveClass(UNDER_NAME);
    expect(under).toContainElement(screen.getByText('Hello'));
    expect(under).toContainElement(screen.getByRole('button', { name: 'Reply to Bob' }));
  });

  // The quick reactions of the row show while the pointer is on the element with this class
  it('shows its quick reactions while the pointer is on it', () => {
    expect(show()).toHaveClass('group/item');
  });

  it.each<[string, Partial<CommentItemProps>, string[]]>([
    ['a reader', {}, ['Copy the link']],
    ['a reader, with reactions', { comment: liked }, ['Copy the link', 'See who reacted']],
    ['its author', { comment: liked, isAuthor: true, canDelete: true }, ['Copy the link', 'See who reacted', 'Edit', 'Delete']],
    ['its author, who edits it', { comment: liked, isAuthor: true, canDelete: true, editForm: <form /> }, ['Copy the link', 'Delete']],
    ['a moderator', { canDelete: true }, ['Copy the link', 'Delete']],
  ])('offers %s only what they can do', async (_case, props, entries) => {
    show(props);
    expect(await menuEntries('the comment by Bob')).toEqual(entries);
  });

  it.each([
    [false, ['Copy the link']],
    [true, ['Copy the link', 'Delete']],
  ])('is a marker without an author and reactions after a delete (can delete it: %s)', async (canDelete, entries) => {
    const article = show({ comment: { ...marker, reactions: liked.reactions }, canDelete, isAuthor: true });

    expect(article).toHaveAccessibleName('Deleted comment');
    expect(within(article).getByText('This comment was deleted.')).toHaveClass(UNDER_NAME);
    expect(within(article).queryByRole('group')).toBeNull();
    expect(within(article).getByRole('button', { name: 'Reply in the thread of the deleted comment' })).toBeInTheDocument();
    expect(await menuEntries('the deleted comment')).toEqual(entries);
  });

  it('is reported by a member, and not once it is a marker', async () => {
    const entriesOf = async (shown: Comment, item: string) => {
      const { unmount } = render(
        <ReportContext.Provider value={{ canReport: () => true, report: vi.fn() }}>{element({ comment: shown })}</ReportContext.Provider>,
      );
      const entries = await menuEntries(item);
      unmount();
      return entries;
    };

    expect(await entriesOf(comment, 'the comment by Bob')).toEqual(['Copy the link', 'Report this comment']);
    expect(await entriesOf(marker, 'the deleted comment')).toEqual(['Copy the link']);
  });

  it('shows a visitor the counts and the link of the comment', async () => {
    const article = show({ comment: liked, canComment: false }, true);

    expect(within(article).getByRole('listitem', { name: '👍: 1 reaction' })).toBeInTheDocument();
    expect(await menuEntries('the comment by Bob')).toEqual(['Copy the link']);
  });

  it('opens the list of who reacted from the menu, and the focus comes back to the menu', async () => {
    vi.spyOn(knowiiApiClient.communities.reactions, 'whoReacted').mockResolvedValue({
      ok: true,
      message: '',
      data: [{ emoji: '👍', members: [{ cuid: 'a', name: 'Ada', username: 'ada' }] }],
    });
    show({ comment: liked });

    await chooseInMenu('the comment by Bob', 'See who reacted');

    const dialog = within(await screen.findByRole('dialog', { name: 'Reactions' }));
    expect(await dialog.findByText('Ada')).toBeInTheDocument();
    // The menu gives its button the focus back when it closes: the dialog keeps the focus
    await new Promise((done) => setTimeout(done, 100));
    expect(dialog.getByRole('button', { name: 'Close' })).toHaveFocus();
    await userEvent.keyboard('{Escape}');
    await vi.waitFor(() => expect(screen.getByRole('button', { name: 'More actions for the comment by Bob' })).toHaveFocus());
  });

  it('leaves the button of its thread its room beside the menu', () => {
    const slot = () => document.querySelector('[data-slot="content-menu"]');
    show({ hasToggle: true });
    expect(slot()).toHaveClass('ms-11', 'md:ms-8');
  });
});
