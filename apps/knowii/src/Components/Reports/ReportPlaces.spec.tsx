import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import type { ChatMessage, Comment, Community, CommunityResource, Post } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { ChatMessageItem } from '@/Components/Chat/ChatMessageItem';
import { CommentSection } from '@/Components/Comments/CommentSection';
import { PostCard } from '@/Components/Posts/PostCard';
import { ResourceCard } from '@/Components/Resources/ResourceCard';
import { ResourceDetails } from '@/Components/Resources/ResourceDetails';
import type { ReportActions } from './report-context';
import { ReportContext } from './report-context';
import { menuEntries } from '@/test-utils/content-menu';

/*
 * Where "Report this <kind>" shows, and what it names (#1394, reports design 6.1). Who sees it is a rule of the provider,
 * tested in ReportDialog.spec.tsx.
 */

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href }: { children: ReactNode; href: string }) => <a href={href}>{children}</a>,
  usePage: () => ({ props: { auth: { user: { cuid: 'me' } } }, url: '/' }),
}));
vi.mock('@/Components/Reactions/ReactionBar', () => ({ ReactionBar: () => null }));
vi.mock('@knowii/common', async () => ({
  ...(await vi.importActual<Record<string, unknown>>('@knowii/common')),
  useSocket: () => undefined,
}));

const report = vi.fn<ReportActions['report']>();

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}${params ? `?${new URLSearchParams(params).toString()}` : ''}`,
    writable: true,
  });
});
beforeEach(() => report.mockClear());

const bruno = { cuid: 'u2', name: 'Bruno Author', username: 'bruno', avatar_url: null };
const cleo = { cuid: 'u3', name: 'Cleo Third', username: 'cleo', avatar_url: null };
const me = { cuid: 'me', name: 'Mo', username: 'mo', avatar_url: null };
const dates = { created_at: new Date('2026-12-01T10:00:00Z'), updated_at: new Date('2026-12-01T10:00:00Z') };

function show(children: ReactNode) {
  render(
    <AppDataProvider>
      <ReportContext.Provider value={{ canReport: () => true, report }}>{children}</ReportContext.Provider>
    </AppDataProvider>,
  );
}

async function reportFrom(button: string, entry: string) {
  const user = userEvent.setup();
  await user.click(screen.getByRole('button', { name: button }));
  await user.click(await screen.findByRole('menuitem', { name: entry }));
  expect(report).toHaveBeenCalledOnce();
  return report.mock.calls[0]?.[0];
}

const message: ChatMessage = {
  cuid: 'm1',
  body: 'Hello',
  body_html: '<p>Hello</p>',
  author: bruno,
  parent_cuid: null,
  reply_count: 0,
  last_reply_at: null,
  edited_at: null,
  deleted_at: null,
  created_at: dates.created_at,
};

const messageItem = (props: Partial<Parameters<typeof ChatMessageItem>[0]> = {}) => (
  <ChatMessageItem
    communitySlug="atlas"
    message={message}
    reactionTargetFor={() => ({ communityCuid: 'c1', spaceCuid: 's1', messageCuid: 'm1' })}
    currentUserCuid="me"
    canReact
    editing={false}
    onEdit={vi.fn()}
    onDelete={vi.fn()}
    {...props}
  />
);

const comment = (values: Partial<Comment> = {}): Comment => ({
  cuid: 'k1',
  body: null,
  body_html: '<p>A comment</p>',
  edited_at: null,
  deleted_at: null,
  author: bruno,
  parent_cuid: null,
  replies: [],
  ...dates,
  ...values,
});

const comments = (items: Comment[]) => (
  <CommentSection
    readers={null}
    community={{ cuid: 'c1', name: 'Atlas Garden', slug: 'atlas', is_member: true } as Community}
    subject={{ communityCuid: 'c1', spaceCuid: 's1', postCuid: 'p1' }}
    initialComments={items}
    currentUserCuid="me"
    canComment
    canModerate={false}
  />
);

const post = {
  cuid: 'p1',
  title: 'A loud post',
  excerpt: '',
  author: bruno,
  comments_count: 0,
  deleted_at: null,
  space_cuid: 's1',
  ...dates,
} as Post;

const resource = {
  cuid: 'r1',
  slug: 'a-page',
  name: 'A page',
  description: '',
  level: 'beginner',
  type: 'article',
  capture_status: 'captured',
  curator: { ...bruno, cuid: 'profile-of-bruno' },
  resource: { name: 'A page', description: '', url: 'https://example.com', keywords: [], published_at: null },
  ...dates,
} as unknown as CommunityResource;

describe('where a member reports an item (#1394, design 6.1)', () => {
  it('a chat message', async () => {
    show(messageItem());
    expect(await reportFrom('More actions for the message by Bruno Author', 'Report this chat message')).toEqual({
      kind: 'chat_message',
      cuid: 'm1',
      author: bruno,
    });
  });

  it.each([
    ['two people', [me, bruno], true],
    ['a group', [me, bruno, cleo], false],
    ['a group where the others left, the author too', [me], true],
  ])('a direct message in a conversation of %s', async (_case, participants, onlyTwoPeople) => {
    show(messageItem({ participants }));
    expect(await reportFrom('More actions for the message by Bruno Author', 'Report this direct message')).toEqual({
      kind: 'direct_message',
      cuid: 'm1',
      author: bruno,
      onlyTwoPeople,
    });
  });

  it('a comment and a reply, each with its own menu', async () => {
    show(comments([comment({ replies: [comment({ cuid: 'k2', parent_cuid: 'k1', author: cleo })] })]));
    expect(screen.getByRole('button', { name: 'More actions for the comment by Bruno Author' })).toBeInTheDocument();
    expect(await reportFrom('More actions for the comment by Cleo Third', 'Report this comment')).toMatchObject({
      kind: 'comment',
      cuid: 'k2',
    });
  });

  it('a post of a list', async () => {
    show(<PostCard post={post} href="/post" communityCuid="c1" communitySlug="atlas" canReact />);
    expect(await reportFrom('More actions for A loud post', 'Report this post')).toMatchObject({ kind: 'post', cuid: 'p1' });
  });

  it('a resource of a list', async () => {
    show(<ResourceCard resource={resource} href="/resource" />);
    expect(await reportFrom('More actions for A page', 'Report this resource')).toMatchObject({
      kind: 'resource',
      cuid: 'r1',
      author: { username: 'bruno' },
    });
  });

  it('a resource on its page', async () => {
    show(<ResourceDetails communitySlug="atlas" resource={resource} shareUrl="/resource" />);
    expect(await reportFrom('More actions', 'Report this resource')).toMatchObject({ kind: 'resource', cuid: 'r1' });
  });

  it('not a marker, not the line of a person who left', async () => {
    show(
      <>
        {messageItem({ message: { ...message, deleted_at: dates.created_at, body: null, body_html: null, author: null } })}
        {messageItem({ message: { ...message, notice: 'left' } })}
        {comments([comment({ deleted_at: dates.created_at, author: null, body_html: '' })])}
        <PostCard
          post={{ ...post, deleted_at: dates.created_at, author: null }}
          href="/post"
          communityCuid="c1"
          communitySlug="atlas"
          canReact
        />
      </>,
    );
    // The marker of a comment keeps its link
    expect(screen.getAllByRole('button', { name: /^More actions/ })).toHaveLength(1);
    expect(await menuEntries('the deleted comment')).toEqual(['Copy the link']);
  });
});

describe('the marker of a comment that the team removed (design 7.1 point 3)', () => {
  const marker = comment({ deleted_at: dates.created_at, author: null, body_html: '' });

  it('names the team and links to the decision when the server sends it, to the author only', () => {
    show(comments([{ ...marker, removal_case_cuid: 'case1' }]));
    // `decision` before `view`: the address that the server answers with, so the router keeps the fragment
    expect(screen.getByText(/Removed by the team of Atlas Garden\./)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'See why' })).toHaveAttribute(
      'href',
      '/user-reports.index?decision=case1&view=decisions#decision-case1',
    );
  });

  it('says only that the comment was deleted to everyone else', () => {
    show(comments([marker]));
    expect(screen.getByText('This comment was deleted.')).toBeInTheDocument();
    expect(screen.queryByText(/Removed by the team/)).not.toBeInTheDocument();
  });
});
