import { beforeEach, describe, expect, it, vi } from 'vitest';
import axe from 'axe-core';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ApiResult, Comment, Community, Page, Space } from '@knowii/common';
import { AppDataProvider, isolate, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import type { LessonCommentsData } from './LessonComments';
import { LessonComments } from './LessonComments';

const reader = vi.hoisted(() => ({ user: null as { cuid: string } | null }));
vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { on: () => () => undefined },
  usePage: () => ({ props: { auth: { user: reader.user }, jetstream: { flash: {} } }, url: '/' }),
}));

const community = {
  cuid: 'c1',
  slug: 'writers',
  name: 'Writers Club',
  visibility: 'private',
  join_policy: 'open',
  is_member: true,
} as Community;
const course = { cuid: 's1', slug: 'writing', name: 'Writing course', type: 'course' } as Space;
const lesson = { cuid: 'p1', slug: 'first', title: 'What a note is for' } as Page;
const now = new Date();
const question: Comment = {
  cuid: 'k1',
  body: 'Does this work for a short note?',
  body_html: '<p>Does this work for a short note?</p>',
  edited_at: null,
  deleted_at: null,
  author: { cuid: 'ben', name: 'Ben', username: 'ben' },
  parent_cuid: null,
  replies: [],
  created_at: now,
  updated_at: now,
};
const pagination = { limit: 100, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: 1 };
const empty: LessonCommentsData = { state: 'open', off_by: null, count: 0, items: [], pagination: { ...pagination, totalCount: 0 } };
const one: LessonCommentsData = { state: 'open', off_by: null, count: 1, items: [question], pagination };

const member = { canManagePages: false, canComment: true, canModerateComments: false };
const team = { canManagePages: true, canComment: true, canModerateComments: true };
const setClosed = vi.spyOn(knowiiApiClient.communities.pages, 'setCommentsClosed');
const good: ApiResult<Page> = { ok: true, message: '', data: lesson };
const onGoToQuiz = vi.fn();
const onChanged = vi.fn();

type Props = React.ComponentProps<typeof LessonComments>;
const section = (props: Partial<Props>) => (
  <AppDataProvider>
    <main>
      <LessonComments
        {...{ community, space: course, page: lesson, comments: one, hasGradedQuiz: false, permissions: member, onGoToQuiz, onChanged }}
        {...props}
      />
    </main>
    <Toaster />
  </AppDataProvider>
);
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;

beforeEach(() => {
  reader.user = { cuid: 'ada' };
  setClosed.mockReset().mockResolvedValue(good);
  onGoToQuiz.mockReset();
  onChanged.mockReset();
});

describe('who reads the comments (#1581)', () => {
  const described = (visibility: Space['visibility'], hasGradedQuiz: boolean) => {
    render(section({ space: { ...course, visibility } as Space, page: { ...lesson, free_preview: true } as Page, hasGradedQuiz }));
    return expect(screen.getByRole('textbox', { name: 'Write a comment' }));
  };

  it('is the space, also for a free lesson: only its text is for every member', () => {
    described('groups', false).toHaveAccessibleDescription('Only members with access to this space can read this.');
  });

  it('follows the space', () => {
    const at = (visibility: Space['visibility']) => section({ space: { ...course, visibility } as Space });
    const { rerender } = render(at('members'));
    rerender(at('public'));
    expect(screen.getByRole('textbox', { name: 'Write a comment' })).toHaveAccessibleDescription(
      'Anyone on the internet can read this, with your name.',
    );
  });

  it.each(['members', 'public'] as const)(
    'is the people who answered a quiz that gives a grade, also in a public course: %s',
    (visibility) => {
      described(visibility, true).toHaveAccessibleDescription('Only the team and members who answered the quiz can read this.');
    },
  );
});

describe('open comments', () => {
  it('invites a member to write the first one, and sends it to the lesson', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.comments, 'create')
      .mockResolvedValue({ ok: true, message: '', data: { ...question, body: 'Mine' } });
    render(section({ comments: empty }));

    expect(screen.getByText('No comments yet')).toBeInTheDocument();
    expect(screen.getByText('Ask a question, or say what helped you.')).toBeInTheDocument();
    await userEvent.type(screen.getByRole('textbox', { name: 'Write a comment' }), 'Mine');
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));

    await waitFor(() =>
      expect(create).toHaveBeenCalledWith(
        { communityCuid: 'c1', spaceCuid: 's1', pageCuid: 'p1' },
        expect.objectContaining({ body: 'Mine' }),
        expect.anything(),
      ),
    );
    expect(await violations()).toEqual([]);
  });

  it('gives a person who cannot comment the plain words and the way to comment', () => {
    render(section({ comments: empty, permissions: { ...member, canComment: false }, community: { ...community, is_member: false } }));

    expect(screen.getByText('No comments yet')).toBeInTheDocument();
    expect(screen.queryByRole('textbox')).toBeNull();
    expect(screen.queryByText(/off/)).toBeNull();
  });

  it('lets the right on the comments of others decide, not the one on the lessons', async () => {
    // The marker of a deleted comment: only a person with this right takes it away
    const marker = { ...one, items: [{ ...question, deleted_at: now, body: null, body_html: '', author: null }] };
    const { unmount } = render(section({ comments: marker, permissions: { ...team, canModerateComments: false } }));
    await userEvent.click(screen.getByRole('button', { name: /^More/ }));
    expect(await screen.findByRole('menuitem', { name: 'Copy the link' })).toBeInTheDocument();
    expect(screen.queryByRole('menuitem', { name: 'Delete' })).toBeNull();
    unmount();

    render(section({ comments: marker, permissions: { ...member, canModerateComments: true } }));
    await userEvent.click(screen.getByRole('button', { name: /^More/ }));
    expect(await screen.findByRole('menuitem', { name: 'Delete' })).toBeInTheDocument();
  });
});

describe('before the quiz', () => {
  it.each([
    [0, 'Comments'],
    [1, '1 comment'],
    [4, '4 comments'],
  ])('says why, with the number %i, and goes to the quiz', async (count, title) => {
    render(
      section({
        comments: { state: 'after_quiz', off_by: null, count, items: [], pagination: null },
        permissions: { ...member, canComment: false },
      }),
    );

    expect(screen.getByRole('heading', { level: 2, name: title })).toBeInTheDocument();
    expect(screen.getByText('The comments open after you answer the quiz, because they can give its answers away.')).toBeInTheDocument();
    expect(screen.queryByRole('textbox')).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Go to the quiz' }));
    expect(onGoToQuiz).toHaveBeenCalledOnce();
    expect(await violations()).toEqual([]);
  });
});

describe('comments that are off', () => {
  const off = (by: 'space' | 'lesson', data = one): LessonCommentsData => ({ ...data, off_by: by });
  const closed = (permissions: Props['permissions']) => ({ ...permissions, canComment: false });

  it.each<[string, Partial<Props>, string]>([
    ['a member, on a lesson', { comments: off('lesson'), permissions: closed(member) }, 'New comments are off for this lesson.'],
    ['a member, in the whole course', { comments: off('space'), permissions: closed(member) }, 'New comments are off for this lesson.'],
    [
      'a member, on a page',
      { comments: off('lesson'), permissions: closed(member), space: { ...course, type: 'pages' } },
      'New comments are off for this page.',
    ],
    [
      'the team, on a lesson',
      { comments: off('lesson'), permissions: closed(team) },
      'Comments are off for this lesson. Members still read the ones that are here.',
    ],
    [
      'the team, on a lesson without comments',
      { comments: off('lesson', empty), permissions: closed(team) },
      'Comments are off for this lesson. Members do not see this part.',
    ],
    [
      'the team, in the whole course',
      { comments: off('space'), permissions: closed(team) },
      `Comments are off in ${isolate('Writing course')}. Members still read the ones that are here.`,
    ],
    [
      'the team, in a course without comments',
      { comments: off('space', empty), permissions: closed(team) },
      `Comments are off in ${isolate('Writing course')}. Members do not see this part.`,
    ],
  ])('say so to %s, and leave the comments there', (_who, props, words) => {
    const { container } = render(section(props));

    expect(container.textContent).toContain(words);
    expect(screen.queryByRole('textbox')).toBeNull();
    expect(screen.queryByRole('button', { name: /^Reply/ })).toBeNull();
    // The words of the switch say enough
    expect(screen.queryByText(/^No comments yet/)).toBeNull();
    expect(screen.queryAllByText('Does this work for a short note?')).toHaveLength(props.comments?.items.length ?? 0);
  });

  it('are turned on again by the team, on the lesson only, and the focus goes to the title', async () => {
    const { rerender } = render(section({ comments: off('lesson'), permissions: closed(team) }));
    await userEvent.click(screen.getByRole('button', { name: 'Turn the comments on' }));

    expect(setClosed).toHaveBeenCalledWith('c1', 's1', 'p1', false);
    await waitFor(() => expect(onChanged).toHaveBeenCalledOnce());
    rerender(section({ comments: one, permissions: team }));
    await waitFor(() => expect(screen.getByRole('heading', { level: 2, name: '1 comment' })).toHaveFocus());

    rerender(section({ comments: off('space'), permissions: closed(team) }));
    expect(screen.queryByRole('button', { name: 'Turn the comments on' })).toBeNull();
  });

  it('stay off after a refusal, which is said', async () => {
    setClosed.mockResolvedValue({ ok: false, status: 500, message: 'We could not change the comments. Try again.', errors: {} });
    render(section({ comments: off('lesson'), permissions: closed(team) }));
    await userEvent.click(screen.getByRole('button', { name: 'Turn the comments on' }));

    expect(await screen.findByText('We could not change the comments. Try again.')).toBeInTheDocument();
    expect(onChanged).not.toHaveBeenCalled();
  });

  it('are nothing to turn on for a member', () => {
    render(section({ comments: off('lesson'), permissions: closed(member) }));
    expect(screen.queryByRole('button', { name: 'Turn the comments on' })).toBeNull();
  });
});
