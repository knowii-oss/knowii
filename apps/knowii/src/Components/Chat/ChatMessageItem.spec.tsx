import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import type { ChatMessage } from '@knowii/common';
import { ChatMessageItem } from './ChatMessageItem';
import type { ChatMessageItemProps } from './ChatMessageItem';
import { sentenceText } from '@/test-utils/sentence-text';

vi.mock('@/Components/Reactions/ReactionBar', () => ({ ReactionBar: () => null }));

const message: ChatMessage = {
  cuid: 'm1',
  body: 'Hello',
  body_html: '<p>Hello</p>',
  author: { cuid: 'me', name: 'Ada Lovelace', username: 'ada', avatar_url: null },
  parent_cuid: null,
  reply_count: 0,
  last_reply_at: null,
  edited_at: null,
  deleted_at: null,
  created_at: new Date('2026-11-15T10:00:00Z'),
};

function renderItem(props: Partial<ChatMessageItemProps> = {}) {
  return render(
    <ChatMessageItem
      communitySlug="atlas"
      message={message}
      reactionTargetFor={() => ({}) as ReturnType<ChatMessageItemProps['reactionTargetFor']>}
      currentUserCuid="me"
      canReact
      editing={false}
      onEdit={vi.fn()}
      onDelete={vi.fn()}
      {...props}
    />,
  );
}

// jsdom has no layout: the class is what a test can see
it('breaks a long name of an author', () => {
  renderItem();

  expect(screen.getByText('Ada Lovelace')).toHaveClass('min-w-0', 'wrap-anywhere');
});

it('links the name of the author to the member page when the reader can open it (#1586)', () => {
  vi.stubGlobal(
    'route',
    (_name: string, params: Record<string, string>) => `/community/${params['communitySlug']}/member/${params['username']}`,
  );
  const { unmount } = renderItem({ message: { ...message, author: { ...message.author!, can_open: true } } });
  expect(screen.getByRole('link', { name: 'Ada Lovelace' })).toHaveAttribute('href', '/community/atlas/member/ada');
  unmount();

  renderItem({ message: { ...message, author: { ...message.author!, can_open: false } } });
  expect(screen.queryByRole('link')).toBeNull();
  vi.unstubAllGlobals();
});

it('keeps the space of a comment above a message that a link opens (#1393)', () => {
  renderItem();

  expect(screen.getByRole('article', { name: 'Message by Ada Lovelace' })).toHaveClass('scroll-mt-24');
});

describe('the actions of a member on their own message', () => {
  it('offers the edit and the delete in a chat space', () => {
    renderItem();

    expect(screen.getByRole('button', { name: 'Edit the message by Ada Lovelace' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Delete the message by Ada Lovelace' })).toBeInTheDocument();
  });

  it('offers the delete only in a conversation where the member may no longer write', () => {
    renderItem({ canEditOwn: false });

    expect(screen.queryByRole('button', { name: 'Edit the message by Ada Lovelace' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Delete the message by Ada Lovelace' })).toBeInTheDocument();
  });

  it('offers the delete on the message of another person when the server says so, by the rank of the author (#1394)', () => {
    renderItem({ currentUserCuid: 'someone-else', message: { ...message, can_delete: true } });

    expect(screen.getByRole('button', { name: 'Delete the message by Ada Lovelace' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Edit/ })).not.toBeInTheDocument();
  });

  it('offers nothing on the message of another member', () => {
    renderItem({ currentUserCuid: 'someone-else' });

    expect(screen.queryByRole('button', { name: /^Edit/ })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Delete/ })).not.toBeInTheDocument();
  });
});

it('says "Editing" in words while the member edits it, and keeps its text (#1582)', () => {
  const { rerender } = renderItem({ editing: true });

  const item = screen.getByRole('article', { name: 'Message by Ada Lovelace' });
  expect(item).toHaveTextContent('Editing');
  expect(item).toHaveTextContent('Hello');
  expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
  expect(screen.queryByRole('button', { name: /^(Edit|Delete)/ })).not.toBeInTheDocument();

  rerender(<></>);
  renderItem();
  expect(screen.getByRole('article', { name: 'Message by Ada Lovelace' })).not.toHaveTextContent('Editing');
});

describe('the line that says that a member left a group conversation (ADR 0028)', () => {
  it('names the member who left and offers no action', () => {
    renderItem({ message: { ...message, body: '', body_html: '', notice: 'left' }, currentUserCuid: 'someone-else' });

    expect(screen.getByText(sentenceText('Ada Lovelace left the conversation.'))).toHaveClass('wrap-anywhere');
    expect(screen.queryByRole('button')).not.toBeInTheDocument();
  });

  it('says "Deleted member" when the account is gone', () => {
    renderItem({ message: { ...message, body: '', body_html: '', notice: 'left', author: null } });

    expect(screen.getByText(sentenceText('Deleted member left the conversation.'))).toBeInTheDocument();
  });
});
