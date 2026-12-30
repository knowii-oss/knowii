import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Comment, Community } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { VisitorProvider } from '@/Components/Reader/Reader';
import { CommentSection } from './CommentSection';

const page = vi.hoisted(() => ({ user: null as { cuid: string } | null }));
const router = vi.hoisted(() => ({ reload: vi.fn(), visit: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  // The editors keep no text in the browser without an account (#1622)
  usePage: () => ({ props: { auth: { user: page.user } } }),
  router,
}));

vi.mock('@knowii/common', async () => ({
  ...(await vi.importActual<Record<string, unknown>>('@knowii/common')),
  useTypedPage: () => ({ props: { auth: { user: page.user } } }),
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
});

beforeEach(() => {
  vi.restoreAllMocks();
  router.reload.mockClear();
  Element.prototype.scrollIntoView = vi.fn();
});

const subject = { communityCuid: 'c1', spaceCuid: 'space', postCuid: 'post' };
const community = (changes: Partial<Community> = {}) =>
  ({
    cuid: 'c1',
    name: 'Atlas Garden',
    slug: 'atlas-garden',
    description: '',
    visibility: 'public',
    join_policy: 'open',
    is_member: false,
    ...changes,
  }) as Community;

const BY_INVITATION = 'This community is by invitation. Ask the team for an invitation.';

function renderSection(options: { visitor: boolean; community: Community; canComment?: boolean; closed?: boolean; comments?: Comment[] }) {
  page.user = options.visitor ? null : { cuid: 'u9' };
  return render(
    <AppDataProvider>
      <VisitorProvider value={options.visitor}>
        <CommentSection
          readers={null}
          community={options.community}
          subject={subject}
          initialComments={options.comments ?? []}
          currentUserCuid={options.visitor ? null : 'u9'}
          canComment={options.canComment ?? false}
          canModerate={false}
          closed={options.closed ?? false}
        />
      </VisitorProvider>
    </AppDataProvider>,
  );
}

describe('the way to comment of a person who is not a member (#1578)', () => {
  it('a visitor of an open community: "Sign in or sign up to reply", with a link to each page', () => {
    renderSection({ visitor: true, community: community() });

    const signIn = screen.getByRole('link', { name: 'Sign in' });
    expect(signIn).toHaveAttribute('href', '/login');
    expect(screen.getByRole('link', { name: 'sign up' })).toHaveAttribute('href', '/register');
    expect(signIn.closest('p')).toHaveTextContent(/^Sign in or sign up to reply$/);
    expect(screen.queryByRole('link', { name: 'Sign in to reply' })).toBeNull();
    expect(screen.queryByRole('button', { name: /^Join/ })).toBeNull();
  });

  it('a signed-in person who is not a member of an open community: "Join to comment", with what joining does', () => {
    renderSection({ visitor: false, community: community() });

    expect(screen.getByText('No comments yet')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Join to comment' })).toHaveAccessibleDescription(
      'Members see your name and profile. You can leave at any time.',
    );
    expect(screen.queryByRole('form', { name: 'Write a comment' })).toBeNull();
    expect(screen.queryByRole('link', { name: /Sign/ })).toBeNull();
  });

  it('a community without a free place (#1910): a visitor reads why and can sign in as a member, and a signed-in person has no button', () => {
    const full = 'Atlas Garden is full at the moment. You can join when there is a place.';
    const { unmount } = renderSection({ visitor: true, community: community({ is_full: true }) });
    expect(screen.getByText(full)).toBeInTheDocument();
    expect(screen.getAllByRole('link').map((link) => link.textContent)).toEqual(['Sign in to reply']);
    unmount();

    renderSection({ visitor: false, community: community({ is_full: true }) });
    expect(screen.getByText(full)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Join/ })).toBeNull();
  });

  it('during a pause of the joins (#1910): a visitor reads until when and can sign in as a member, and a signed-in person has no button', () => {
    const paused = /^Nobody new can join Atlas Garden until Mon 6 Jan 2031, /;
    const { unmount } = renderSection({ visitor: true, community: community({ joins_paused_until: '2031-01-06T13:05:27Z' }) });
    expect(screen.getByText(paused)).toBeInTheDocument();
    expect(screen.getAllByRole('link').map((link) => link.textContent)).toEqual(['Sign in to reply']);
    unmount();

    renderSection({ visitor: false, community: community({ joins_paused_until: '2031-01-06T13:05:27Z' }) });
    expect(screen.getByText(paused)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Join/ })).toBeNull();
  });

  it('after the join, the focus goes to the comment field of the page that loads again', async () => {
    vi.spyOn(knowiiApiClient.communities.members, 'join').mockResolvedValue({
      ok: true,
      message: '',
      // The server answers the page of the person: the post, which the member now reads (#1398)
      data: { community: community(), metadata: { hidden_from_member_list: false, landing: window.location.pathname } },
    });
    const view = renderSection({ visitor: false, community: community() });

    await userEvent.click(screen.getByRole('button', { name: 'Join to comment' }));
    await waitFor(() => expect(router.reload).toHaveBeenCalled());

    // The server answers the page of a member: the comment form takes the place of the button
    view.rerender(
      <AppDataProvider>
        <VisitorProvider value={false}>
          <CommentSection
            readers={null}
            community={community({ is_member: true })}
            subject={subject}
            initialComments={[]}
            currentUserCuid="u9"
            canComment={true}
            canModerate={false}
          />
        </VisitorProvider>
      </AppDataProvider>,
    );
    const options = (router.reload.mock.calls.at(-1) as [{ onSuccess?: () => void }])[0];
    act(() => options.onSuccess?.());

    expect(screen.getByRole('textbox', { name: 'Write a comment' })).toHaveFocus();
  });

  it('a visitor of a community by invitation: the invitation text and "Sign in to reply", no sign-up link', () => {
    renderSection({ visitor: true, community: community({ join_policy: 'invitation' }) });

    expect(screen.getByText(BY_INVITATION)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Sign in to reply' })).toHaveAttribute('href', '/login');
    expect(screen.queryByRole('link', { name: /sign up/i })).toBeNull();
  });

  it('a signed-in person who is not a member of a community by invitation: the invitation text, no button', () => {
    renderSection({ visitor: false, community: community({ join_policy: 'invitation' }) });

    expect(screen.getByText(BY_INVITATION)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Join/ })).toBeNull();
    expect(screen.queryByRole('link')).toBeNull();
  });

  it('a member: the comment form, and no way in', () => {
    renderSection({ visitor: false, community: community({ is_member: true }), canComment: true });

    expect(screen.getByRole('form', { name: 'Write a comment' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Join/ })).toBeNull();
    expect(screen.queryByText(BY_INVITATION)).toBeNull();
  });

  it.each([
    ['a signed-in person who is not a member of an open community', false, 'open'],
    ['a signed-in person who is not a member of a community by invitation', false, 'invitation'],
    ['a visitor of an open community', true, 'open'],
    ['a visitor of a community by invitation', true, 'invitation'],
  ] as const)('comments that take no new comment (a post marker): %s gets no way in', (_who, visitor, joinPolicy) => {
    const comments = [
      {
        cuid: 'k1',
        body: 'Kept',
        body_html: '<p>Kept</p>',
        edited_at: null,
        deleted_at: null,
        author: { cuid: 'ada', name: 'Ada', username: 'ada' },
        parent_cuid: null,
        replies: [],
        created_at: new Date(),
        updated_at: new Date(),
      },
    ] as Comment[];
    renderSection({ visitor, community: community({ join_policy: joinPolicy }), closed: true, comments });

    expect(screen.getByText('Kept')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Join/ })).toBeNull();
    expect(screen.queryByRole('link', { name: /sign/i })).toBeNull();
    expect(screen.queryByText(BY_INVITATION)).toBeNull();
    expect(screen.queryByText('Members see your name and profile. You can leave at any time.')).toBeNull();
  });

  it('a member who cannot comment here (a deleted post): no way in either', () => {
    renderSection({ visitor: false, community: community({ is_member: true }), canComment: false });

    expect(screen.queryByRole('form', { name: 'Write a comment' })).toBeNull();
    expect(screen.queryByRole('button', { name: /^Join/ })).toBeNull();
    expect(screen.queryByRole('link')).toBeNull();
  });
});
