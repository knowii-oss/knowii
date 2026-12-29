import { createRef } from 'react';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import { act, render, screen, within } from '@testing-library/react';
import type { Comment, Community, CourseMaterial } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { CommentSection } from '@/Components/Comments/CommentSection';
import { PostComposer } from '@/Components/Posts/PostComposer';
import type { ReactionBarHandle } from '@/Components/Reactions/ReactionBar';
import { ReactionBar } from '@/Components/Reactions/ReactionBar';
import { CourseMaterials } from '@/Components/SpacePages/CourseMaterials';
import { emitSocketEvent } from '@/test-utils/fake-echo';
import { SignInPrompt, VisitorProvider } from './Reader';

vi.mock('@inertiajs/react', () => ({
  // Nobody is signed in: the editors keep no text in the browser (#1622)
  usePage: () => ({ props: { auth: { user: null } } }),
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { reload: vi.fn(), visit: vi.fn() },
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
});

const now = new Date();
const ada = { cuid: 'ada', name: 'Ada', username: 'ada', avatar_url: null };
const comments: Comment[] = [
  {
    cuid: 'c1',
    body: 'First',
    body_html: '<p>First</p>',
    edited_at: null,
    deleted_at: null,
    author: ada,
    parent_cuid: null,
    replies: [],
    created_at: now,
    updated_at: now,
  },
];
const subject = { communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' };
// A community by invitation: a visitor gets "Sign in to reply" (#1578)
const community = {
  cuid: 'community',
  name: 'Tests',
  slug: 'tests',
  description: '',
  visibility: 'public',
  join_policy: 'invitation',
  is_member: false,
} as Community;
const memberView = { ...community, is_member: true } as Community;

function asVisitor(children: React.ReactNode) {
  return render(
    <AppDataProvider>
      <VisitorProvider value={true}>{children}</VisitorProvider>
    </AppDataProvider>,
  );
}

describe('the pages of a visitor (#1387)', () => {
  it('shows a link to the sign-in page in place of the comment composer', () => {
    asVisitor(
      <CommentSection
        readers={null}
        community={community}
        subject={subject}
        initialComments={comments}
        currentUserCuid={null}
        canComment={false}
        canModerate={false}
      />,
    );

    expect(screen.getByRole('link', { name: 'Sign in to reply' })).toHaveAttribute('href', '/login');
    expect(screen.queryByRole('form', { name: 'Write a comment' })).toBeNull();
    expect(screen.queryByRole('button', { name: /^Reply to/ })).toBeNull();
  });

  it('keeps the composer, and no link, for a member', () => {
    render(
      <AppDataProvider>
        <CommentSection
          readers={null}
          community={memberView}
          subject={subject}
          initialComments={comments}
          currentUserCuid="bob"
          canComment={true}
          canModerate={false}
        />
      </AppDataProvider>,
    );

    expect(screen.queryByRole('link', { name: 'Sign in to reply' })).toBeNull();
    expect(screen.getByRole('form', { name: 'Write a comment' })).toBeInTheDocument();
  });

  it('listens to no channel: a comment that arrives does not load anything', () => {
    const list = vi.spyOn(knowiiApiClient.communities.comments, 'list');
    asVisitor(
      <CommentSection
        readers={null}
        community={community}
        subject={subject}
        initialComments={comments}
        currentUserCuid={null}
        canComment={false}
        canModerate={false}
      />,
    );

    emitSocketEvent('community.community.space.space', 'space.comment.created', { space_cuid: 'space', post_cuid: 'post' });

    expect(list).not.toHaveBeenCalled();
  });

  it('shows the reactions as counts: no button, no picker, no list of who reacted', () => {
    asVisitor(
      <ReactionBar
        target={{ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }}
        initialReactions={[{ emoji: '👍', count: 3, reacted: false }]}
        canReact={false}
        itemLabel="this post"
      />,
    );

    const reactions = screen.getByRole('list', { name: 'Reactions to this post' });
    expect(within(reactions).getByText('3')).toBeInTheDocument();
    expect(screen.queryByRole('button')).toBeNull();
  });

  it('keeps who reacted for a signed-in reader', async () => {
    vi.spyOn(knowiiApiClient.communities.reactions, 'whoReacted').mockResolvedValue({ ok: true, message: '', data: [] });
    const bar = createRef<ReactionBarHandle>();
    render(
      <AppDataProvider>
        <ReactionBar
          ref={bar}
          target={{ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }}
          initialReactions={[{ emoji: '👍', count: 3, reacted: false }]}
          canReact={false}
          itemLabel="this post"
        />
      </AppDataProvider>,
    );

    act(() => bar.current?.showWhoReacted());
    expect(await screen.findByRole('dialog', { name: 'Reactions' })).toBeInTheDocument();
  });

  it('lists the materials of a course with "Sign in to download" in place of the download', async () => {
    const file: CourseMaterial = {
      cuid: 'm1',
      kind: 'file',
      title: 'Cheat sheet',
      page_cuid: null,
      position: 0,
      file_name: 'cheat.pdf',
      size_bytes: 2048,
      url: null,
    } as CourseMaterial;
    vi.spyOn(knowiiApiClient.communities.materials, 'list').mockResolvedValue({
      ok: true,
      status: 200,
      data: [file],
      message: '',
    } as never);

    asVisitor(<CourseMaterials communityCuid="community" spaceCuid="space" targets={[{ pageCuid: null }]} canManage={false} />);

    expect(await screen.findByText('Cheat sheet')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Sign in to download' })).toHaveAttribute('href', '/login');
    expect(screen.queryByRole('link', { name: /\(download\)/ })).toBeNull();
  });
});

describe('SignInPrompt', () => {
  it('is a link to the sign-in page', () => {
    render(<SignInPrompt>Sign in to post</SignInPrompt>);

    expect(screen.getByRole('link', { name: 'Sign in to post' })).toHaveAttribute('href', '/login');
  });
});

describe('the composers of a public space (#1493)', () => {
  it('keep their normal button texts', () => {
    render(
      <AppDataProvider>
        <PostComposer
          readers={null}
          open={true}
          communityCuid="c"
          spaceCuid="s"
          spaceName="News"
          onClose={() => undefined}
          onSaved={() => undefined}
        />
        <CommentSection
          readers={null}
          community={memberView}
          subject={subject}
          initialComments={comments}
          currentUserCuid="bob"
          canComment={true}
          canModerate={false}
        />
      </AppDataProvider>,
    );

    expect(screen.getByRole('button', { name: 'Publish' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Comment' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /publicly/ })).toBeNull();
  });
});
