import { describe, expect, it, vi, afterEach, beforeEach } from 'vitest';
import axe from 'axe-core';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Comment, CommentPage, Community, Space } from '@knowii/common';
import { AppDataProvider, knowiiApiClient, MAX_LENGTH_COMMENT_BODY, REFUSAL_WORDS } from '@knowii/common';
import { startHistoryMoves } from '../../history-moves';
import { forgetTextsOfClosedSpaces, forgetTextsOfCommunity } from '@/typed-texts';
import { readersOf } from '@/Components/Spaces/readers';
import { write as paste } from '@/test-utils/write';
import { CommentSection } from './CommentSection';
import { Toaster } from '@/Components/ui';
import { dropAndReconnect, emitSocketEvent } from '@/test-utils/fake-echo';
import { WithModerationRules } from '@/test-utils/moderation-rules';
import { chooseInMenu, menuButton, menuEntries } from '@/test-utils/content-menu';
import { sentenceText } from '@/test-utils/sentence-text';

const now = new Date();
const ada = { cuid: 'ada', name: 'Ada', username: 'ada' };
const bob = { cuid: 'bob', name: 'Bob', username: 'bob' };

function comment(cuid: string, author: typeof ada, body: string, parent: string | null = null, replies: Comment[] = []): Comment {
  return {
    cuid,
    body,
    body_html: `<p>${body}</p>`,
    edited_at: null,
    deleted_at: null,
    author,
    parent_cuid: parent,
    replies,
    created_at: now,
    updated_at: now,
  };
}

/**
 * One page of comments that holds every comment (ADR 0073)
 */
function onePage(items: Comment[], nextOffset: number | null = null, totalCount?: number, offset = 0): CommentPage {
  const total = totalCount ?? items.reduce((count, item) => count + 1 + (item.replies?.length ?? 0), 0);
  return {
    items,
    pagination: {
      limit: 100,
      offset,
      previousOffset: null,
      nextOffset,
      currentPage: 1,
      pageCount: Math.max(1, Math.ceil(total / 100)),
      totalCount: total,
    },
    unseenNotifications: [],
  };
}

// The reader is a member (#1578: the way in of a person who is not a member is in CommentWayIn.spec.tsx)
const memberView = {
  cuid: 'community',
  name: 'Tests',
  slug: 'tests',
  visibility: 'private',
  join_policy: 'open',
  is_member: true,
} as Community;

const initial = [comment('c1', ada, 'First', null, [comment('r1', bob, 'A reply', 'c1')]), comment('c2', bob, 'Second')];

const garden = { name: 'Balcony Garden', visibility: 'private', join_policy: 'invitation' } as Community;
const readersIn = (visibility: Space['visibility']) => readersOf(garden, { type: 'discussion', visibility });

let view: ReturnType<typeof render>;

function renderSection(overrides: Partial<Parameters<typeof CommentSection>[0]> = {}) {
  const onCountChange = vi.fn();
  view = render(
    <AppDataProvider>
      <CommentSection
        readers={null}
        community={memberView}
        subject={{ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }}
        initialComments={initial}
        currentUserCuid="ada"
        canComment={true}
        canModerate={false}
        onCountChange={onCountChange}
        {...overrides}
      />
      <Toaster />
    </AppDataProvider>,
    { wrapper: WithModerationRules },
  );
  return onCountChange;
}

/**
 * What the status region of the comment field says from now on. The region is in the page before its words: a screen reader
 * does not say the words of a region that comes with them
 */
function watchStatus() {
  const composer = screen.getByRole('form', { name: 'Write a comment' }).parentElement as HTMLElement;
  // Not the one of the field, which says what is missing
  const region = within(composer)
    .getAllByRole('status')
    .find((status) => status.closest('form') === null) as HTMLElement;
  const said: string[] = [];
  new MutationObserver(() => said.push(region.textContent ?? '')).observe(region, { childList: true, characterData: true, subtree: true });
  return () => said;
}

/**
 * "Discard" in the question that "Cancel" and Escape ask
 */
async function discardText() {
  await userEvent.click(within(await screen.findByRole('dialog', { name: 'Discard your text?' })).getByRole('button', { name: 'Discard' }));
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
}

/**
 * The comments as the server sends them to a moderator who ranks above every author
 */
const deletable = (items: Comment[]): Comment[] =>
  items.map((item) => ({ ...item, can_delete: item.deleted_at === null, replies: deletable(item.replies ?? []) }));

/**
 * Chooses "Spam" in the open delete dialog: the rule of a delete of the comment of another person (#1394)
 */
async function chooseSpam(dialog: HTMLElement) {
  await userEvent.click(within(dialog).getByRole('button', { name: /Which rule does it break\?/ }));
  await userEvent.click(await screen.findByRole('option', { name: 'Spam' }));
}

// jsdom has no scrollIntoView: the saved comment and the permalinks scroll into view (#1205, #1624)
beforeEach(() => {
  // The page of a test comes from the server, also after a test with "Back"
  startHistoryMoves();
  Element.prototype.scrollIntoView = vi.fn();
});

describe('CommentSection', () => {
  afterEach(() => vi.restoreAllMocks());

  it('shows the comments with their replies and the total count', () => {
    renderSection();
    expect(screen.getByRole('heading', { name: '3 comments' })).toBeInTheDocument();
    const replies = screen.getByRole('list', { name: 'Replies to the comment by Ada' });
    expect(within(replies).getByText('A reply')).toBeInTheDocument();
  });

  it('lets authors edit and delete their own comments only, unless they moderate', async () => {
    renderSection();
    expect(await menuEntries('the comment by Ada')).toEqual(['Copy the link', 'Edit', 'Delete']);
    for (const cuid of ['r1', 'c2']) {
      expect(await menuEntries('the comment by Bob', within(document.getElementById(`comment-${cuid}`) as HTMLElement))).toEqual([
        'Copy the link',
      ]);
    }
  });

  // jsdom has no layout: the class is what a test can see
  it('breaks a long name of an author, also in a closed thread', async () => {
    renderSection();

    expect(screen.getAllByText('Ada', { selector: 'span' })[0]).toHaveClass('wrap-anywhere');
    await userEvent.click(screen.getByRole('button', { name: 'Collapse the thread of Ada' }));
    expect(screen.getByText('Ada', { selector: 'span' })).toHaveClass('wrap-anywhere');
    // The browser remembers a closed thread: open again for the next test
    await userEvent.click(screen.getByRole('button', { name: 'Expand the thread of Ada' }));
  });

  it('lets moderators delete the comments that the server says, by the rank of the author (#1394)', async () => {
    const [first, second] = deletable(initial);
    renderSection({ canModerate: true, currentUserCuid: 'mod', initialComments: [first!, { ...second!, can_delete: false }] });
    const entries = (cuid: string, name: string) =>
      menuEntries(`the comment by ${name}`, within(document.getElementById(`comment-${cuid}`) as HTMLElement));
    expect(await entries('c1', 'Ada')).toEqual(['Copy the link', 'Delete']);
    expect(await entries('r1', 'Bob')).toEqual(['Copy the link', 'Delete']);
    expect(await entries('c2', 'Bob')).toEqual(['Copy the link']);
  });

  it('replies to a reply in the thread of its top-level comment', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.comments, 'create')
      .mockResolvedValue({ ok: true, message: '', data: comment('r2', ada, 'Me too', 'c1') });
    const onCountChange = renderSection();

    const thread = screen.getByRole('list', { name: 'Replies to the comment by Ada' });
    await userEvent.click(within(thread).getByRole('button', { name: 'Reply to Bob' }));
    const editor = screen.getByRole('textbox', { name: 'Reply to Bob' });
    expect(editor).toHaveFocus();
    await userEvent.type(editor, 'Me too');
    await userEvent.click(screen.getByRole('button', { name: 'Reply' }));

    expect(create).toHaveBeenCalledWith(
      { communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' },
      { body: '@bob Me too', parent_cuid: 'c1' },
      expect.anything(),
    );
    expect(await screen.findByText('Me too', { selector: 'p' })).toBeInTheDocument();
    expect(onCountChange).toHaveBeenLastCalledWith(4);
  });

  it('asks before it deletes a comment, and a comment without replies goes', async () => {
    const remove = vi.spyOn(knowiiApiClient.communities.comments, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    const onCountChange = renderSection({ initialComments: [comment('c1', ada, 'First'), comment('c2', bob, 'Second')] });

    await chooseInMenu('the comment by Ada', 'Delete');
    const dialog = await screen.findByRole('dialog', { name: 'Delete this comment?' });
    expect(dialog).toHaveAccessibleDescription('This cannot be undone.');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenCalledWith({ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }, 'c1', {});
    expect(onCountChange).toHaveBeenLastCalledWith(1);
    expect(screen.getByRole('heading', { name: '1 comment' })).toBeInTheDocument();
  });

  it('shows the marker of a deleted comment with its replies, and nothing of the old comment (#1344)', async () => {
    const marker: Comment = { ...comment('m1', ada, '', null, [comment('r9', bob, 'Still here', 'm1')]), author: null, deleted_at: now };
    renderSection({ initialComments: [marker] });

    expect(screen.getByRole('article', { name: 'Deleted comment' })).toHaveTextContent('This comment was deleted.');
    expect(screen.getByText('Still here')).toBeInTheDocument();
    // No author, no edit, no reactions; the thread stays open to replies
    expect(screen.queryByText('Deleted member')).not.toBeInTheDocument();
    expect(await menuEntries('the deleted comment')).toEqual(['Copy the link']);
    expect(screen.getByRole('button', { name: 'Reply in the thread of the deleted comment' })).toBeInTheDocument();
  });

  it('hides the comment form from people who cannot comment', () => {
    renderSection({ canComment: false });
    expect(screen.queryByRole('form', { name: 'Write a comment' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Reply/ })).not.toBeInTheDocument();
  });

  it('says why nobody can add a comment, in the place of the form, and keeps the comments and the own menu (#1440)', async () => {
    renderSection({ canComment: false, closed: true, closedNote: <p>New comments are off.</p>, emptyText: 'Ask a question.' });
    expect(screen.getByText('New comments are off.')).toBeInTheDocument();
    expect(screen.getByText('Second')).toBeInTheDocument();
    expect(screen.queryByRole('textbox')).toBeNull();
    expect(screen.queryByRole('button', { name: /^Reply/ })).toBeNull();

    // The author still changes and deletes the own comment
    await userEvent.click(screen.getAllByRole('button', { name: /^More/ })[0] as HTMLElement);
    expect(await screen.findByRole('menuitem', { name: 'Edit' })).toBeInTheDocument();
    expect(screen.getByRole('menuitem', { name: 'Delete' })).toBeInTheDocument();
  });

  it('invites only the person who can write the first comment (#1440)', () => {
    renderSection({ initialComments: [], emptyText: 'Ask a question.' });
    expect(screen.getByText('Ask a question.')).toBeInTheDocument();
    cleanup();
    renderSection({ initialComments: [] });
    expect(screen.getByText('Write the first one.')).toBeInTheDocument();
    cleanup();
    renderSection({ initialComments: [], canComment: false });
    expect(screen.queryByText('Write the first one.')).toBeNull();
    cleanup();
    renderSection({ initialComments: [], emptyText: 'Ask a question.', canComment: false });
    expect(screen.queryByText('Ask a question.')).toBeNull();
    expect(screen.getByText('No comments yet')).toBeInTheDocument();
  });

  it('puts the focus back in the field after a comment is sent with the keyboard (#1618)', async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockResolvedValue({
      ok: true,
      message: '',
      data: comment('c3', ada, 'Hello'),
    });
    renderSection();

    const form = screen.getByRole('form', { name: 'Write a comment' });
    const editor = within(form).getByRole('textbox', { name: 'Write a comment' });
    await userEvent.type(editor, 'Hello');
    const send = within(form).getByRole('button', { name: 'Comment' });
    act(() => send.focus());
    await userEvent.keyboard('{Enter}');

    expect(await screen.findByText('Hello', { selector: 'p' })).toBeInTheDocument();
    expect(editor).toHaveValue('');
    expect(editor).toHaveFocus();
    // The focus left the button before it became disabled
    expect(send).toBeDisabled();
  });

  it('says "Comment posted" after each comment that is sent, and nothing when one is refused (#1585)', async () => {
    const create = vi.spyOn(knowiiApiClient.communities.comments, 'create');
    renderSection();
    const said = watchStatus();
    const form = screen.getByRole('form', { name: 'Write a comment' });
    const editor = within(form).getByRole('textbox', { name: 'Write a comment' });
    const send = async (cuid: string, text: string) => {
      // An answer takes time: the page renders during the request
      create.mockImplementationOnce(async () => {
        await new Promise((resolve) => setTimeout(resolve, 20));
        return { ok: true, message: '', data: comment(cuid, ada, text) };
      });
      await userEvent.type(editor, text);
      await userEvent.click(within(form).getByRole('button', { name: 'Comment' }));
      await screen.findByText(text, { selector: 'p' });
    };

    await send('c3', 'Hello');
    await waitFor(() => expect(said()).toEqual(['Comment posted']));
    await send('c4', 'Hello again');
    // The same words again: the region is empty in between, else a screen reader says nothing
    await waitFor(() => expect(said()).toEqual(['Comment posted', '', 'Comment posted']));

    create.mockResolvedValueOnce({ ok: false, status: 500, message: 'Not sent', errors: {} });
    await userEvent.type(editor, 'No');
    await userEvent.click(within(form).getByRole('button', { name: 'Comment' }));
    await within(form).findByText('Not sent');
    expect(said().at(-1)).toBe('');
  });

  it('does not say "Comment posted" after a reply: the focus goes to the reply, which is read (#1624)', async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockResolvedValue({
      ok: true,
      message: '',
      data: comment('r2', ada, 'My reply', 'c1'),
    });
    renderSection();
    const said = watchStatus();

    await userEvent.click(screen.getByRole('button', { name: 'Reply to Ada' }));
    const form = screen.getByRole('form', { name: /^Reply to/ });
    await userEvent.type(within(form).getByRole('textbox'), 'My reply');
    await userEvent.click(within(form).getByRole('button', { name: 'Reply' }));

    await waitFor(() => expect(document.getElementById('comment-r2')).toHaveFocus());
    expect(said()).toEqual([]);
  });

  it('keeps the text and the focus when a comment cannot be sent (#1618)', async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockResolvedValue({
      ok: false,
      status: 422,
      message: 'The comment is not valid',
      errors: { body: ['The comment is too long.'] },
    });
    renderSection();

    const form = screen.getByRole('form', { name: 'Write a comment' });
    const editor = within(form).getByRole('textbox', { name: 'Write a comment' });
    await userEvent.type(editor, 'Hello');
    const send = within(form).getByRole('button', { name: 'Comment' });
    act(() => send.focus());
    await userEvent.keyboard('{Enter}');

    expect(await within(form).findByText('The comment is too long.')).toBeInTheDocument();
    expect(editor).toHaveValue('Hello');
    expect(send).toHaveFocus();
    // jsdom does not always drop the focus of a disabled button, Chrome does: the button must not be disabled
    expect(send).not.toHaveAttribute('disabled');
  });

  it('keeps the words that the person wrote while the comment went out', async () => {
    let answer: () => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockReturnValue(
      new Promise((resolve) => {
        answer = () => resolve({ ok: true, message: '', data: comment('c3', ada, 'One') });
      }),
    );
    renderSection();
    const editor = screen.getByRole('textbox', { name: 'Write a comment' });
    await userEvent.type(editor, 'One');
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));

    await userEvent.type(editor, ' and two');
    await act(async () => answer());

    expect(await screen.findByText('One', { selector: 'p' })).toBeInTheDocument();
    // Without the part that is saved: the next press does not send it a second time
    expect(editor).toHaveValue('and two');
  });

  it.each([
    ['a reply', 'Reply to Ada', 'Reply'],
    ['an edit', 'Edit', 'Save'],
  ])('keeps %s as it was sent until the answer: the form goes away with it (#1595)', async (what, opens, sends) => {
    const answers: ((value: { ok: false; status: number; message: string; errors: object }) => void)[] = [];
    const waits = () => new Promise<never>((resolve) => answers.push(resolve as never));
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockImplementation(waits);
    vi.spyOn(knowiiApiClient.communities.comments, 'update').mockImplementation(waits);
    renderSection();
    if (what === 'an edit') {
      await chooseInMenu('the comment by Ada', opens);
    } else {
      await userEvent.click(screen.getAllByRole('button', { name: opens })[0] as HTMLElement);
    }
    const editor = document.activeElement as HTMLTextAreaElement;
    await userEvent.type(editor, 'One');
    const sent = editor.value;
    const form = within(editor.closest('form') as HTMLElement);
    await userEvent.click(form.getByRole('button', { name: sends }));

    await userEvent.type(editor, ' and two{Escape}');
    await userEvent.click(form.getByRole('button', { name: /^Bold/ }));
    expect(editor).toHaveValue(sent);
    expect(form.getByRole('button', { name: 'Cancel' })).toBeDisabled();

    await act(async () => answers[0]?.({ ok: false, status: 400, message: 'x', errors: { body: ['Use fewer words.'] } }));
    expect(await form.findByText('Use fewer words.')).toBeInTheDocument();
    await userEvent.type(editor, ' and two');
    expect(editor).toHaveValue(`${sent} and two`);
  });

  it('lets the browser ask before a reload loses a comment (#1595)', async () => {
    const reload = () => {
      const event = new Event('beforeunload', { cancelable: true });
      window.dispatchEvent(event);
      return event.defaultPrevented;
    };
    renderSection();
    expect(reload()).toBe(false);

    await userEvent.type(screen.getByRole('textbox', { name: 'Write a comment' }), 'One');
    expect(reload()).toBe(true);

    await userEvent.clear(screen.getByRole('textbox', { name: 'Write a comment' }));
    expect(reload()).toBe(false);

    // On its way to the server: nothing to lose
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockReturnValue(new Promise(() => undefined));
    await userEvent.type(screen.getByRole('textbox', { name: 'Write a comment' }), 'One');
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
    expect(reload()).toBe(false);
  });

  it('keeps the form of an edit without a change until the answer, also on Escape (#1595)', async () => {
    let answer: (value: never) => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.comments, 'update').mockReturnValue(new Promise((resolve) => (answer = resolve)));
    renderSection();
    await chooseInMenu('the comment by Ada', 'Edit');
    const editor = document.activeElement as HTMLTextAreaElement;
    await userEvent.click(within(editor.closest('form') as HTMLElement).getByRole('button', { name: 'Save' }));

    fireEvent.keyDown(editor, { key: 'Escape' });
    expect(editor).toBeInTheDocument();
    await act(async () => answer({ ok: false, status: 500, message: 'We could not save the comment. Try again.', errors: {} } as never));
    expect(await screen.findByText('We could not save the comment. Try again.')).toBeInTheDocument();
  });

  it('lets a person write "@" when the search of the members does not work (#1595)', async () => {
    const search = vi
      .spyOn(knowiiApiClient.communities.members, 'search')
      .mockResolvedValue({ ok: false, status: 0, message: 'Could not reach the server.', errors: {} });
    renderSection();
    const editor = screen.getByRole('textbox', { name: 'Write a comment' });
    await userEvent.type(editor, 'Thanks @ad');
    await waitFor(() => expect(search).toHaveBeenCalled());
    await act(async () => Promise.resolve());

    await userEvent.type(editor, 'a');
    expect(editor).toHaveValue('Thanks @ada');
    expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  it('sends the same words again after a refusal, and says each refusal', async () => {
    const refusal = { ok: false as const, status: 503, message: 'The server is busy', errors: {} };
    let answer: (value: typeof refusal) => void = () => undefined;
    const create = vi
      .spyOn(knowiiApiClient.communities.comments, 'create')
      .mockResolvedValueOnce(refusal)
      .mockReturnValueOnce(new Promise((resolve) => (answer = resolve)))
      .mockResolvedValue({ ok: true, message: '', data: comment('n1', ada, 'Hello') });
    renderSection();
    const form = screen.getByRole('form', { name: 'Write a comment' });
    const editor = within(form).getByRole('textbox', { name: 'Write a comment' });
    const send = within(form).getByRole('button', { name: 'Comment' });
    await userEvent.type(editor, 'Hello');

    await userEvent.click(send);
    const words = (await within(form).findByRole('alert')).textContent ?? '';
    expect(editor).toHaveAccessibleDescription(words);
    expect(send).toBeEnabled();
    expect(send).not.toHaveAttribute('aria-disabled', 'true');

    // The message goes with the next try, and a new one comes: a screen reader says it again
    await userEvent.click(send);
    await waitFor(() => expect(within(form).queryByRole('alert')).toBeNull());
    act(() => answer(refusal));
    expect(await within(form).findByRole('alert')).toHaveTextContent(words);

    await userEvent.click(send);
    await waitFor(() => expect(editor).toHaveValue(''));
    expect(create.mock.calls.map(([, values]) => values.body)).toEqual(['Hello', 'Hello', 'Hello']);
    expect(within(form).queryByRole('alert')).toBeNull();
  });

  it('keeps a refusal until the next change, and never sends an empty or a too long comment', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.comments, 'create')
      .mockResolvedValue({ ok: false, status: 503, message: 'The server is busy', errors: {} });
    renderSection();
    const form = screen.getByRole('form', { name: 'Write a comment' });
    const editor = within(form).getByRole('textbox', { name: 'Write a comment' });
    const send = within(form).getByRole('button', { name: 'Comment' });
    expect(send).toBeDisabled();
    await userEvent.type(editor, 'Hello');
    await userEvent.click(send);
    const refusal = (await within(form).findByRole('alert')).textContent ?? '';

    await userEvent.type(editor, '!');
    await waitFor(() => expect(within(form).queryByText(refusal)).toBeNull());

    await userEvent.clear(editor);
    await waitFor(() => expect(send).toBeDisabled());
    fireEvent.change(editor, { target: { value: 'a'.repeat(MAX_LENGTH_COMMENT_BODY + 1) } });
    expect(await within(form).findByRole('alert')).toBeInTheDocument();
    expect(send).toBeDisabled();
    expect(create).toHaveBeenCalledOnce();
  });

  it('comments a resource through the resource endpoints (#1034)', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.comments, 'create')
      .mockResolvedValue({ ok: true, message: '', data: comment('n1', ada, 'Useful') });
    renderSection({ subject: { communityCuid: 'community', spaceCuid: 'space', resourceCuid: 'resource' } });

    await userEvent.type(screen.getByRole('textbox', { name: 'Write a comment' }), 'Useful');
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));

    expect(create).toHaveBeenCalledWith(
      { communityCuid: 'community', spaceCuid: 'space', resourceCuid: 'resource' },
      { body: 'Useful', parent_cuid: null },
      expect.anything(),
    );
  });
});

describe('CommentSection on an event (#1516)', () => {
  const channel = 'community.community.space.space';
  const subject = { communityCuid: 'community', spaceCuid: 'space', eventCuid: 'event' };
  afterEach(() => vi.restoreAllMocks());

  it('comments an event and replies through the event endpoints', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.comments, 'create')
      .mockResolvedValueOnce({ ok: true, message: '', data: comment('n1', ada, 'See you there') })
      .mockResolvedValueOnce({ ok: true, message: '', data: comment('r2', ada, 'Me too', 'c1') });
    renderSection({ subject });

    await userEvent.type(screen.getByRole('textbox', { name: 'Write a comment' }), 'See you there');
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
    expect(create).toHaveBeenLastCalledWith(subject, { body: 'See you there', parent_cuid: null }, expect.anything());

    await userEvent.click(
      within(document.getElementById('comment-c1') as HTMLElement).getAllByRole('button', { name: 'Reply to Ada' })[0] as HTMLElement,
    );
    await userEvent.type(screen.getByRole('textbox', { name: 'Reply to Ada' }), 'Me too');
    await userEvent.click(screen.getByRole('button', { name: 'Reply' }));
    expect(create).toHaveBeenLastCalledWith(subject, { body: 'Me too', parent_cuid: 'c1' }, expect.anything());
    expect(await screen.findByText('Me too', { selector: 'p' })).toBeInTheDocument();
  });

  it('links the names of the authors who can be opened, also in a comment that arrives live (#1586)', async () => {
    vi.stubGlobal(
      'route',
      (_name: string, params: Record<string, string>) => `/community/${params['communitySlug']}/member/${params['username']}`,
    );
    const cleo = { cuid: 'cleo', name: 'Cleo', username: 'cleo', can_open: true };
    const before = [
      comment('c1', { ...ada, can_open: true } as typeof ada, 'First'),
      comment('c2', { ...bob, can_open: false } as typeof ada, 'Second'),
    ];
    vi.spyOn(knowiiApiClient.communities.comments, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: onePage([...before, comment('c3', cleo, 'Live', null, [comment('r3', bob, 'A reply', 'c3')])]),
    });
    renderSection({ initialComments: before });

    expect(screen.getByRole('link', { name: 'Ada' })).toHaveAttribute('href', '/community/tests/member/ada');
    // Bob left the community
    expect(screen.getByText('Bob')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Bob' })).toBeNull();

    act(() =>
      emitSocketEvent('community.community.space.space', 'space.comment.created', {
        space_cuid: 'space',
        post_cuid: 'post',
        comment_cuid: 'c3',
      }),
    );
    expect(await screen.findByRole('link', { name: 'Cleo' })).toHaveAttribute('href', '/community/tests/member/cleo');

    // A closed thread keeps the link
    await userEvent.click(screen.getByRole('button', { name: 'Collapse the thread of Cleo' }));
    expect(screen.queryByText('Live')).toBeNull();
    expect(screen.getByRole('link', { name: 'Cleo' })).toHaveAttribute('href', '/community/tests/member/cleo');
    await userEvent.click(screen.getByRole('button', { name: 'Expand the thread of Cleo' }));
    vi.unstubAllGlobals();
  });

  it('loads the comments again on a live update of this event, never on one of another event, post or resource', async () => {
    const list = vi
      .spyOn(knowiiApiClient.communities.comments, 'list')
      .mockResolvedValue({ ok: true, message: '', data: onePage([...initial, comment('c3', bob, 'Live one')]) });
    renderSection({ subject });

    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', event_cuid: 'other', comment_cuid: 'x1' }));
    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', post_cuid: 'event', comment_cuid: 'x2' }));
    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', resource_cuid: 'event', comment_cuid: 'x3' }));
    expect(list).not.toHaveBeenCalled();

    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', event_cuid: 'event', comment_cuid: 'c3' }));
    expect(await screen.findByText('Live one')).toBeInTheDocument();
    expect(list).toHaveBeenCalledWith(subject, 0, 100);
  });

  it('loads the comments of a lesson again on a live update of this lesson only (#1440)', async () => {
    const lesson = { communityCuid: 'community', spaceCuid: 'space', pageCuid: 'page' };
    const list = vi
      .spyOn(knowiiApiClient.communities.comments, 'list')
      .mockResolvedValue({ ok: true, message: '', data: onePage([...initial, comment('c3', bob, 'Live one')]) });
    renderSection({ subject: lesson });

    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', page_cuid: 'other', comment_cuid: 'x1' }));
    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', post_cuid: 'page', comment_cuid: 'x2' }));
    expect(list).not.toHaveBeenCalled();

    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', page_cuid: 'page', comment_cuid: 'c3' }));
    expect(await screen.findByText('Live one')).toBeInTheDocument();
    expect(list).toHaveBeenCalledWith(lesson, 0, 100);
  });

  it('has no automated violation (axe)', async () => {
    renderSection({ subject });

    const results = await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
    expect(results.violations).toEqual([]);
  });
});

describe('CommentSection focus after a reply or an edit (#1624)', () => {
  const channel = 'community.community.space.space';
  afterEach(() => vi.restoreAllMocks());

  async function writeReply(opener: HTMLElement, text: string) {
    await userEvent.click(opener);
    const editor = screen.getByRole('textbox', { name: 'Reply to Ada' });
    await userEvent.type(editor, text);
    return editor;
  }

  async function sendWithKeyboard(name: string) {
    const send = screen.getByRole('button', { name });
    act(() => send.focus());
    await userEvent.keyboard('{Enter}');
  }

  it('puts the focus on the new reply once the reply form is gone', async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockResolvedValue({
      ok: true,
      message: '',
      data: comment('r2', ada, 'Me too', 'c1'),
    });
    renderSection();

    await writeReply(screen.getByRole('button', { name: 'Reply to Ada' }), 'Me too');
    await sendWithKeyboard('Reply');

    expect(await screen.findByText('Me too', { selector: 'p' })).toBeInTheDocument();
    const saved = document.getElementById('comment-r2');
    await waitFor(() => expect(saved).toHaveFocus());
    expect(saved).toHaveAttribute('tabindex', '-1');
    expect(saved).toHaveTextContent('Me too');
    expect(screen.queryByRole('form', { name: 'Reply to Ada' })).not.toBeInTheDocument();
    expect(saved?.scrollIntoView).toHaveBeenCalledWith({ block: 'nearest' });
  });

  it('puts the focus on the edited comment once the edit form is gone', async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'update').mockResolvedValue({
      ok: true,
      message: '',
      data: { ...comment('c1', ada, 'First, edited'), edited_at: now },
    });
    renderSection();

    await chooseInMenu('the comment by Ada', 'Edit');
    await userEvent.type(screen.getByRole('textbox', { name: 'Edit your comment' }), ', edited');
    await sendWithKeyboard('Save');

    const edited = document.getElementById('comment-c1');
    await waitFor(() => expect(edited).toHaveFocus());
    expect(edited).toHaveTextContent('First, edited');
    expect(screen.queryByRole('form', { name: 'Edit your comment' })).not.toBeInTheDocument();
  });

  it('puts the focus back on the "Reply" button that opened the form, after Cancel and after Escape', async () => {
    renderSection();
    const thread = screen.getByRole('list', { name: 'Replies to the comment by Ada' });

    await userEvent.click(within(thread).getByRole('button', { name: 'Reply to Bob' }));
    await userEvent.type(screen.getByRole('textbox', { name: 'Reply to Bob' }), 'Never mind');
    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    await discardText();
    await waitFor(() => expect(screen.queryByRole('form', { name: 'Reply to Bob' })).not.toBeInTheDocument());
    await waitFor(() => expect(within(thread).getByRole('button', { name: 'Reply to Bob' })).toHaveFocus());

    // Escape closes a form whose text is not changed
    await userEvent.click(screen.getByRole('button', { name: 'Reply to Ada' }));
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByRole('form', { name: 'Reply to Ada' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Reply to Ada' })).toHaveFocus();
  });

  it('asks before Escape or "Cancel" loses what the person wrote, and "Keep writing" goes back to the text (#1581)', async () => {
    renderSection();

    await writeReply(screen.getByRole('button', { name: 'Reply to Ada' }), 'A long answer');
    const field = screen.getByRole('textbox', { name: 'Reply to Ada' });
    for (const [close, focused] of [
      [() => userEvent.keyboard('{Escape}'), field],
      [() => userEvent.click(screen.getByRole('button', { name: 'Cancel' })), screen.getByRole('button', { name: 'Cancel' })],
    ] as const) {
      await close();
      const question = await screen.findByRole('dialog', { name: 'Discard your text?' });
      expect(question).toHaveAccessibleDescription('You have changes that are not saved. If you close now, they are lost.');
      // Escape is for the question only, and keeps the text
      await userEvent.keyboard('{Escape}');
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      expect(field).toHaveValue('A long answer');
      await waitFor(() => expect(focused).toHaveFocus());
      field.focus();
    }

    await userEvent.keyboard('{Escape}');
    await discardText();
    await waitFor(() => expect(field).not.toBeInTheDocument());
    await waitFor(() => expect(screen.getByRole('button', { name: 'Reply to Ada' })).toHaveFocus());
    // The next one starts empty
    await userEvent.click(screen.getByRole('button', { name: 'Reply to Ada' }));
    expect(screen.getByRole('textbox', { name: 'Reply to Ada' })).toHaveValue('');
  });

  it('puts the focus back on the button of the menu after Cancel and after Escape', async () => {
    renderSection();

    // The menu gives its button the focus back when it closes: a test that goes on before that sees this focus
    const menuIsGone = async () => {
      await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
      await new Promise((done) => setTimeout(done, 100));
      expect(screen.getByRole('textbox', { name: 'Edit your comment' })).toHaveFocus();
    };

    await chooseInMenu('the comment by Ada', 'Edit');
    await menuIsGone();
    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(screen.queryByRole('form', { name: 'Edit your comment' })).not.toBeInTheDocument();
    expect(menuButton('the comment by Ada')).toHaveFocus();

    await chooseInMenu('the comment by Ada', 'Edit');
    await menuIsGone();
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByRole('form', { name: 'Edit your comment' })).not.toBeInTheDocument();
    expect(menuButton('the comment by Ada')).toHaveFocus();
  });

  it('puts the focus on the new reply once when the live update comes before the response, never on the comment of another person', async () => {
    let respond: (value: Awaited<ReturnType<typeof knowiiApiClient.communities.comments.create>>) => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockReturnValue(
      new Promise((resolve) => {
        respond = resolve;
      }),
    );
    const live = [
      comment('c1', ada, 'First', null, [comment('r1', bob, 'A reply', 'c1'), comment('r2', ada, 'Me too', 'c1')]),
      comment('c2', bob, 'Second'),
      comment('c3', bob, 'Live one'),
    ];
    vi.spyOn(knowiiApiClient.communities.comments, 'list').mockResolvedValue({ ok: true, message: '', data: onePage(live) });
    renderSection();

    const editor = await writeReply(screen.getByRole('button', { name: 'Reply to Ada' }), 'Me too');
    await sendWithKeyboard('Reply');
    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', post_cuid: 'post', comment_cuid: 'r2' }));
    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', post_cuid: 'post', comment_cuid: 'c3' }));

    // The live update shows the reply and the comment of Bob; the focus stays in the form until the response
    expect(await screen.findByText('Live one')).toBeInTheDocument();
    expect(document.getElementById('comment-r2')).toBeInTheDocument();
    expect(screen.getByRole('form', { name: 'Reply to Ada' })).toBeInTheDocument();
    expect(editor).toHaveValue('Me too');

    await act(async () => respond({ ok: true, message: '', data: comment('r2', ada, 'Me too', 'c1') }));

    const saved = document.getElementById('comment-r2');
    await waitFor(() => expect(saved).toHaveFocus());
    // One reply in the list, not two
    expect(screen.getAllByText('Me too', { selector: 'p' })).toHaveLength(1);
    expect(screen.getByRole('heading', { name: '5 comments' })).toBeInTheDocument();
  });

  it('keeps the focus on the new reply when the live update comes after the response', async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockResolvedValue({
      ok: true,
      message: '',
      data: comment('r2', ada, 'Me too', 'c1'),
    });
    const list = vi.spyOn(knowiiApiClient.communities.comments, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: onePage([
        comment('c1', ada, 'First', null, [comment('r1', bob, 'A reply', 'c1'), comment('r2', ada, 'Me too', 'c1')]),
        comment('c2', bob, 'Second'),
        comment('c3', bob, 'Live one'),
      ]),
    });
    renderSection();

    await writeReply(screen.getByRole('button', { name: 'Reply to Ada' }), 'Me too');
    await sendWithKeyboard('Reply');
    const saved = document.getElementById('comment-r2');
    await waitFor(() => expect(saved).toHaveFocus());

    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', post_cuid: 'post', comment_cuid: 'c3' }));

    expect(await screen.findByText('Live one')).toBeInTheDocument();
    expect(list).toHaveBeenCalled();
    expect(saved).toHaveFocus();
    expect(screen.getAllByText('Me too', { selector: 'p' })).toHaveLength(1);
  });
});

describe('the person that a reply answers (#1584)', () => {
  const channel = 'community.community.space.space';
  const cleo = { cuid: 'cleo', name: 'Cleo', username: 'cleo' };
  afterEach(() => vi.restoreAllMocks());

  const inComment = (cuid: string) => within(document.getElementById(`comment-${cuid}`) as HTMLElement);
  const reply = (cuid: string) => userEvent.click(inComment(cuid).getByRole('button', { name: /^Reply/ }));
  const field = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: /^Reply to/ });
  const send = () => within(screen.getByRole('form', { name: /^Reply to/ })).getByRole('button', { name: 'Reply' });
  const created = (body: string) =>
    vi
      .spyOn(knowiiApiClient.communities.comments, 'create')
      .mockResolvedValue({ ok: true, message: '', data: comment('r9', ada, body, 'c1') });

  it('is named above the form, and "@username" starts the answer to a reply, with the caret after it', async () => {
    const create = created('@bob Thanks');
    renderSection();

    await reply('r1');
    expect(screen.getByText(sentenceText('Reply to Bob')).closest('label')).not.toHaveClass('sr-only');
    expect(field()).toHaveValue('@bob ');
    expect(field()).toHaveFocus();
    expect(field().selectionStart).toBe(5);

    await userEvent.keyboard('Thanks');
    await userEvent.click(send());
    // The thread has one level: the answer is a reply of its first comment
    expect(create).toHaveBeenCalledWith(expect.anything(), { body: '@bob Thanks', parent_cuid: 'c1' }, expect.anything());
  });

  it('gets no name in the text when it wrote the first comment of the thread, or when it is the reader', async () => {
    renderSection({
      currentUserCuid: 'cleo',
      initialComments: [comment('c1', ada, 'First', null, [comment('r1', cleo, 'Mine', 'c1')])],
    });

    await reply('c1');
    expect(screen.getByText(sentenceText('Reply to Ada'))).toBeInTheDocument();
    expect(field()).toHaveValue('');
    await reply('r1');
    expect(screen.getByText(sentenceText('Reply to Cleo'))).toBeInTheDocument();
    expect(field()).toHaveValue('');
  });

  it.each([
    ['Reply to a deleted comment', { deleted_at: now, author: null, body_html: '' }],
    ['Reply to a deleted member', { author: null }],
  ])('has the words "%s" when there is no name', async (label, values) => {
    renderSection({ initialComments: [{ ...comment('c1', ada, 'First', null, [comment('r1', bob, 'A reply', 'c1')]), ...values }] });

    await reply('c1');
    expect(screen.getByText(sentenceText(label))).toBeInTheDocument();
    expect(field()).toHaveValue('');
  });

  it('gets no name in the text when it left the community, and its name stays above the form', async () => {
    const left = { ...bob, can_open: false };
    renderSection({ initialComments: [comment('c1', ada, 'First', null, [comment('r1', left, 'A reply', 'c1')])] });

    await reply('r1');

    expect(screen.getByText(sentenceText('Reply to Bob'))).toBeInTheDocument();
    expect(field()).toHaveValue('');
  });

  it('is not a reply on its own: the name alone is not sent', async () => {
    const create = created('');
    renderSection();

    await reply('r1');
    expect(send()).toBeDisabled();
    await userEvent.keyboard('{Control>}{Enter}{/Control}');
    expect(create).not.toHaveBeenCalled();
    // The name is not a text of the person: Escape closes the form
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByRole('form', { name: /^Reply to/ })).toBeNull();
    expect(inComment('r1').getByRole('button', { name: 'Reply to Bob' })).toHaveFocus();
  });

  it('changes with another "Reply" while the person wrote nothing', async () => {
    renderSection();

    await reply('r1');
    await reply('c2');
    expect(screen.getAllByRole('form', { name: /^Reply to/ })).toHaveLength(1);
    expect(screen.getByRole('list', { name: 'Replies to the comment by Bob' })).toContainElement(field());
    expect(field()).toHaveValue('');
    expect(field()).toHaveFocus();
  });

  it('gets the focus again in its form at a second "Reply" to it', async () => {
    renderSection();
    await reply('r1');
    act(() => field().blur());

    await reply('r1');

    expect(field()).toHaveFocus();
    expect(field()).toHaveValue('@bob ');
  });

  it('changes in the same thread too, with the name in the text', async () => {
    renderSection();

    await reply('c1');
    expect(field()).toHaveValue('');
    await reply('r1');
    expect(screen.getByText(sentenceText('Reply to Bob'))).toBeInTheDocument();
    expect(field()).toHaveValue('@bob ');
    expect(field()).toHaveFocus();
  });

  it('stays with the text that the person wrote: another "Reply" goes to that form', async () => {
    renderSection();
    await reply('r1');
    await userEvent.keyboard('A long answer');

    await reply('c2');

    expect(screen.getAllByRole('form', { name: /^Reply to/ })).toHaveLength(1);
    expect(screen.getByRole('list', { name: 'Replies to the comment by Ada' })).toContainElement(field());
    expect(field()).toHaveValue('@bob A long answer');
    expect(field()).toHaveFocus();

    // The preview of it is open: the focus goes to its tab
    const preview = within(screen.getByRole('form', { name: /^Reply to/ })).getByRole('tab', { name: 'Preview' });
    await userEvent.click(preview);
    await reply('c2');
    expect(preview).toHaveFocus();
  });

  it('stays, with the text, when live updates come and when its reply is deleted', async () => {
    const list = vi
      .spyOn(knowiiApiClient.communities.comments, 'list')
      .mockResolvedValue({ ok: true, message: '', data: onePage([...initial, comment('c3', cleo, 'Live one')]) });
    renderSection();
    const live = () =>
      act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', post_cuid: 'post', comment_cuid: 'c3' }));
    await reply('r1');
    await userEvent.keyboard('Half');
    const before = field();

    live();
    expect(await screen.findByText('Live one')).toBeInTheDocument();
    await userEvent.keyboard('-written');
    list.mockResolvedValue({ ok: true, message: '', data: onePage([comment('c1', ada, 'First')]) });
    live();
    await waitFor(() => expect(document.getElementById('comment-r1')).toBeNull());

    expect(field()).toBe(before);
    expect(field()).toHaveValue('@bob Half-written');
    expect(field()).toHaveFocus();
    expect(screen.getByText(sentenceText('Reply to Bob'))).toBeInTheDocument();
  });

  it('keeps a reply that is typed when a new comment is sent', async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockResolvedValue({
      ok: true,
      message: '',
      data: comment('c9', ada, 'A new one'),
    });
    renderSection();
    await reply('r1');
    await userEvent.keyboard('Half');

    await userEvent.type(screen.getByRole('textbox', { name: 'Write a comment' }), 'A new one');
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));

    expect(await screen.findByText('A new one', { selector: 'p' })).toBeInTheDocument();
    expect(field()).toHaveValue('@bob Half');
  });

  it('leaves an open menu open when a live comment comes', async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: onePage([...initial, comment('c3', cleo, 'Live one')]),
    });
    renderSection();
    await userEvent.click(menuButton('the comment by Bob'));
    const menu = await screen.findByRole('menu');

    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', post_cuid: 'post', comment_cuid: 'c3' }));

    expect(await screen.findByText('Live one')).toBeInTheDocument();
    expect(screen.getByRole('menu')).toBe(menu);
    expect(within(menu).getByRole('menuitem', { name: 'Copy the link' })).toBeInTheDocument();
  });
});

describe('CommentSection live updates (#1180)', () => {
  const channel = 'community.community.space.space';

  it('loads the comments again when one of this post changes, and keeps the reply being typed', async () => {
    const list = vi
      .spyOn(knowiiApiClient.communities.comments, 'list')
      .mockResolvedValue({ ok: true, message: '', data: onePage([...initial, comment('c3', bob, 'Live one')]) });
    const onCountChange = renderSection();

    await userEvent.click(screen.getByRole('button', { name: 'Reply to Ada' }));
    const reply = screen.getByRole('textbox', { name: 'Reply to Ada' });
    await userEvent.type(reply, 'Half-written');

    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', post_cuid: 'post', comment_cuid: 'c3' }));

    expect(await screen.findByText('Live one')).toBeInTheDocument();
    expect(list).toHaveBeenCalledWith({ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }, 0, 100);
    expect(onCountChange).toHaveBeenLastCalledWith(4);
    expect(screen.getByRole('textbox', { name: 'Reply to Ada' })).toHaveValue('Half-written');
  });

  it('loads the comments again when the connection comes back, and keeps the reply being typed', async () => {
    const list = vi
      .spyOn(knowiiApiClient.communities.comments, 'list')
      .mockResolvedValue({ ok: true, message: '', data: onePage([...initial, comment('c3', bob, 'Written meanwhile')]) });
    renderSection();
    await userEvent.click(screen.getByRole('button', { name: 'Reply to Ada' }));
    await userEvent.type(screen.getByRole('textbox', { name: 'Reply to Ada' }), 'Half-written');

    act(() => dropAndReconnect(channel));

    expect(await screen.findByText('Written meanwhile')).toBeInTheDocument();
    expect(list).toHaveBeenCalledOnce();
    expect(screen.getByRole('textbox', { name: 'Reply to Ada' })).toHaveValue('Half-written');
  });

  it('ignores the comments of other posts and the reactions of the post itself', () => {
    const list = vi.spyOn(knowiiApiClient.communities.comments, 'list');
    renderSection();

    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', post_cuid: 'other', comment_cuid: 'x' }));
    act(() => emitSocketEvent(channel, 'space.reactions.changed', { space_cuid: 'space', post_cuid: 'post' }));

    expect(list).not.toHaveBeenCalled();
  });
});

describe('CommentSection permalinks and collapsed threads (#1205)', () => {
  beforeEach(() => {
    window.localStorage.clear();
    window.history.replaceState(null, '', '/community/c/space/s/post/p');
    Element.prototype.scrollIntoView = vi.fn();
  });
  afterEach(() => vi.restoreAllMocks());

  it('copies the link to a reply, without the comment that the address of an email named', async () => {
    window.history.replaceState(null, '', '/community/c/space/s/post/p?comment=c1');
    const writeText = vi.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
    renderSection();

    const thread = screen.getByRole('list', { name: 'Replies to the comment by Ada' });
    await chooseInMenu('the comment by Bob', 'Copy the link', within(thread));

    expect(writeText).toHaveBeenCalledWith(`${window.location.origin}/community/c/space/s/post/p#comment-r1`);
    expect(document.getElementById('comment-r1')).toHaveAccessibleName('Comment by Bob');
  });

  it('collapses and expands a thread with the keyboard, and keeps it collapsed for the post', async () => {
    const { unmount } = renderSectionWithUnmount();
    const toggle = screen.getByRole('button', { name: 'Collapse the thread of Ada' });
    expect(toggle).toHaveAttribute('aria-expanded', 'true');

    toggle.focus();
    await userEvent.keyboard('{Enter}');

    expect(screen.queryByText('A reply')).not.toBeInTheDocument();
    expect(document.getElementById('thread-c1')).toHaveTextContent(/ago · 1 reply$/);
    const expand = screen.getByRole('button', { name: 'Expand the thread of Ada' });
    expect(expand).toHaveAttribute('aria-expanded', 'false');
    expect(expand).toHaveFocus();
    expect(JSON.parse(window.localStorage.getItem('knowii:collapsed-comments:post') ?? '[]')).toEqual(['c1']);

    unmount();
    renderSection();
    expect(screen.queryByText('A reply')).not.toBeInTheDocument();

    screen.getByRole('button', { name: 'Expand the thread of Ada' }).focus();
    await userEvent.keyboard(' ');
    expect(screen.getByText('A reply')).toBeInTheDocument();
  });

  it('has the button of a thread beside the menu, on a comment with replies only (#1584)', () => {
    renderSection();
    const menuOf = (cuid: string) => document.querySelector(`#comment-${cuid} [data-slot="content-menu"]`);

    expect(menuOf('c1')).toHaveClass('ms-11');
    expect(menuOf('r1')).not.toHaveClass('ms-11');
    expect(menuOf('c2')).not.toHaveClass('ms-11');
    expect(screen.getAllByRole('button', { name: /^Collapse the thread/ })).toHaveLength(1);
  });

  it('opens a closed thread that lost its replies (#1584)', async () => {
    window.localStorage.setItem('knowii:collapsed-comments:post', JSON.stringify(['c2']));
    renderSection();
    expect(screen.queryByText('Second')).not.toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Expand the thread of Bob' }));

    expect(screen.getByText('Second')).toBeInTheDocument();
  });

  it('offers who reacted after an own reaction to a reply, which does not come back as a live update (#1584)', async () => {
    vi.spyOn(knowiiApiClient.communities.reactions, 'toggle').mockResolvedValue({
      ok: true,
      message: '',
      data: [{ emoji: '🎉', count: 1, reacted: true }],
    });
    renderSection();
    const reply = within(document.getElementById('comment-r1') as HTMLElement);

    await userEvent.click(reply.getByTitle('Celebrate'));

    expect(await reply.findByRole('button', { name: '🎉: 1 reaction, including yours' })).toBeInTheDocument();
    expect(await menuEntries('the comment by Bob', reply)).toEqual(['Copy the link', 'See who reacted']);
  });

  it('collapses and expands every thread at once', async () => {
    renderSection();

    const collapseAll = screen.getByRole('button', { name: 'Collapse all' });
    // With large text on a phone, the two buttons stand under each other
    expect(collapseAll.parentElement).toHaveClass('flex-wrap');
    await userEvent.click(collapseAll);
    expect(screen.queryByText('First')).not.toBeInTheDocument();
    // A comment without replies has nothing to close (#1584)
    expect(screen.getByText('Second')).toBeInTheDocument();
    // Nothing more to collapse: the button keeps the focus, with aria-disabled, until the focus leaves it (#1618)
    expect(collapseAll).toHaveFocus();
    expect(collapseAll).toHaveAttribute('aria-disabled', 'true');
    expect(collapseAll).not.toHaveAttribute('disabled');

    await userEvent.click(screen.getByRole('button', { name: 'Expand all' }));
    expect(screen.getByText('First')).toBeInTheDocument();
    expect(screen.getByText('A reply')).toBeInTheDocument();
  });

  it('opens a link to a reply in a collapsed thread: the thread expands and the reply gets the focus', () => {
    window.localStorage.setItem('knowii:collapsed-comments:post', JSON.stringify(['c1', 'c2']));
    window.history.replaceState(null, '', '/community/c/space/s/post/p#comment-r1');

    renderSection();

    const reply = document.getElementById('comment-r1');
    expect(reply).toHaveFocus();
    expect(reply).toHaveAttribute('data-highlighted', 'true');
    expect(Element.prototype.scrollIntoView).toHaveBeenCalled();
    expect(screen.queryByText('Second')).not.toBeInTheDocument();
  });

  it('follows a link on the same page to a collapsed thread', async () => {
    renderSection();
    await userEvent.click(screen.getByRole('button', { name: 'Collapse the thread of Ada' }));

    act(() => {
      window.history.replaceState(null, '', '#comment-r1');
      window.dispatchEvent(new HashChangeEvent('hashchange'));
    });

    expect(screen.getByText('A reply')).toBeInTheDocument();
    expect(document.getElementById('comment-r1')).toHaveFocus();
  });
});

describe('CommentSection pages (ADR 0073)', () => {
  const channel = 'community.community.space.space';
  // The first page ends inside the thread of Ada: the next page has Ada again with her next reply, then Bob
  const first = [comment('c1', ada, 'First', null, [comment('r1', bob, 'A reply', 'c1')])];
  const second = onePage(
    [comment('c1', ada, 'First', null, [comment('r2', ada, 'Another reply', 'c1')]), comment('c2', bob, 'Second')],
    null,
    4,
    2,
  );

  beforeEach(() => {
    window.localStorage.clear();
    window.history.replaceState(null, '', '/community/c/space/s/post/p');
  });
  afterEach(() => vi.restoreAllMocks());

  it('counts every comment, and "Load more comments" adds the next page to the threads', async () => {
    const list = vi.spyOn(knowiiApiClient.communities.comments, 'list').mockResolvedValue({ ok: true, message: '', data: second });
    renderSection({ initialComments: first, initialPagination: onePage(first, 2, 4).pagination });

    expect(screen.getByRole('heading', { name: '4 comments' })).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Load more comments' }));

    expect(list).toHaveBeenCalledWith({ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }, 2);
    const replies = screen.getByRole('list', { name: 'Replies to the comment by Ada' });
    expect(
      within(replies)
        .getAllByRole('article')
        .map((item) => item.id),
    ).toEqual(['comment-r1', 'comment-r2']);
    expect(screen.getAllByRole('article', { name: 'Comment by Ada' })).toHaveLength(2);
    // The focus goes to the first new thread, and every comment is loaded
    await waitFor(() => expect(document.getElementById('comment-c2')).toHaveFocus());
    expect(screen.queryByRole('button', { name: 'Load more comments' })).not.toBeInTheDocument();
    expect(screen.getByRole('heading', { name: '4 comments' })).toBeInTheDocument();
  });

  it('loads the page of the comment of a link, and gives it the focus in its collapsed thread', async () => {
    window.localStorage.setItem('knowii:collapsed-comments:post', JSON.stringify(['c2']));
    window.history.replaceState(null, '', '/community/c/space/s/post/p#comment-c2');
    vi.spyOn(knowiiApiClient.communities.comments, 'pageOf').mockResolvedValue({ ok: true, message: '', data: second });

    renderSection({ initialComments: first, initialPagination: onePage(first, 2, 4).pagination });

    await waitFor(() => expect(document.getElementById('comment-c2')).toHaveFocus());
    expect(screen.getByText('Second')).toBeInTheDocument();
  });

  it('opens the comment that the address of an email names in its query (#1393)', async () => {
    window.localStorage.setItem('knowii:collapsed-comments:post', JSON.stringify(['c2']));
    window.history.replaceState(null, '', '/community/c/space/s/post/p?comment=c2');
    vi.spyOn(knowiiApiClient.communities.comments, 'pageOf').mockResolvedValue({ ok: true, message: '', data: second });

    renderSection({ initialComments: first, initialPagination: onePage(first, 2, 4).pagination });

    await waitFor(() => expect(document.getElementById('comment-c2')).toHaveFocus());
    expect(screen.getByText('Second')).toBeInTheDocument();
  });

  // Inertia moves a new page to the element of the "#", or to the top when there is none, and this can come after the page
  // moved to the comment: an element with that id is in the page from its first render
  it('has one element for the "#" of a comment of a later page, before and after the comment comes', async () => {
    window.history.replaceState(null, '', '/community/c/space/s/post/p#comment-c2');
    let answer: () => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.comments, 'pageOf').mockImplementation(
      () => new Promise((resolve) => (answer = () => resolve({ ok: true, message: '', data: second }))),
    );
    renderSection({ initialComments: first, initialPagination: onePage(first, 2, 4).pagination });

    expect(document.getElementById('comment-c2')).toContainElement(screen.getByRole('button', { name: 'Load more comments' }));

    act(() => answer());

    await waitFor(() => expect(document.getElementById('comment-c2')).toHaveFocus());
    expect(document.getElementById('comment-c2')).toHaveAccessibleName('Comment by Bob');
    expect(document.querySelectorAll('#comment-c2')).toHaveLength(1);
  });

  it('keeps the page of the comment of a link when a live update started before it came', async () => {
    window.history.replaceState(null, '', '/community/c/space/s/post/p#comment-c2');
    const answers = new Map<number, () => void>();
    vi.spyOn(knowiiApiClient.communities.comments, 'list').mockImplementation(
      (_subject, offset = 0) =>
        new Promise((resolve) =>
          answers.set(offset, () => resolve({ ok: true, message: '', data: offset === 0 ? onePage(first, 2, 4) : second })),
        ),
    );
    vi.spyOn(knowiiApiClient.communities.comments, 'pageOf').mockImplementation(
      () => new Promise((resolve) => answers.set(-1, () => resolve({ ok: true, message: '', data: second }))),
    );
    renderSection({ initialComments: first, initialPagination: onePage(first, 2, 4).pagination });
    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', post_cuid: 'post', comment_cuid: 'c2' }));

    // The page of the comment comes first, then the first page of the live update, then its next page
    await act(async () => answers.get(-1)?.());
    await waitFor(() => expect(document.getElementById('comment-c2')).toHaveFocus());
    await act(async () => answers.get(0)?.());
    await act(async () => answers.get(2)?.());

    expect(screen.getByText('Second')).toBeInTheDocument();
    expect(document.getElementById('comment-c2')).toHaveFocus();
    expect(screen.queryByRole('button', { name: 'Load more comments' })).not.toBeInTheDocument();
  });

  it('has the element of a new "#" on the open page before Inertia hears of it', () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'pageOf').mockReturnValue(new Promise(() => undefined));
    startHistoryMoves();
    let found: Element | null = null;
    const asInertia = () => {
      found = document.getElementById('comment-c2');
    };
    window.addEventListener('popstate', asInertia);
    renderSection({ initialComments: first, initialPagination: onePage(first, 2, 4).pagination });
    expect(document.getElementById('comment-c2')).toBeNull();

    window.history.replaceState(null, '', '/community/c/space/s/post/p#comment-c2');
    window.dispatchEvent(new PopStateEvent('popstate'));
    window.removeEventListener('popstate', asInertia);

    expect(found).toContainElement(screen.getByRole('button', { name: 'Load more comments' }));
  });

  it('loads again the pages that it shows on a live update, not more', async () => {
    const list = vi
      .spyOn(knowiiApiClient.communities.comments, 'list')
      .mockResolvedValueOnce({ ok: true, message: '', data: onePage([...first, comment('c3', bob, 'Live one')], 2, 5) });
    renderSection({ initialComments: first, initialPagination: onePage(first, 2, 4).pagination });

    act(() => emitSocketEvent(channel, 'space.comment.created', { space_cuid: 'space', post_cuid: 'post', comment_cuid: 'c3' }));

    expect(await screen.findByText('Live one')).toBeInTheDocument();
    expect(list).toHaveBeenCalledTimes(1);
    expect(list).toHaveBeenCalledWith({ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }, 0, 2);
    expect(screen.getByRole('heading', { name: '5 comments' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Load more comments' })).toBeInTheDocument();
  });
});

function renderSectionWithUnmount() {
  return render(
    <AppDataProvider>
      <CommentSection
        readers={null}
        community={memberView}
        subject={{ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }}
        initialComments={initial}
        currentUserCuid="ada"
        canComment={true}
        canModerate={false}
      />
    </AppDataProvider>,
  );
}

describe('CommentSection delete that keeps the replies of other people (#1565)', () => {
  afterEach(() => vi.restoreAllMocks());

  const mockDelete = () =>
    vi.spyOn(knowiiApiClient.communities.comments, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });

  // "Delete" in the menu of one comment (an author can have a comment and a reply in the same thread)
  async function openDeleteDialog(cuid: string) {
    const element = document.getElementById(`comment-${cuid}`);
    if (!element) {
      throw new Error(`No comment ${cuid}`);
    }
    await userEvent.click(within(element).getByRole('button', { name: /^More actions/ }));
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Delete' }));
    return screen.findByRole('dialog', { name: 'Delete this comment?' });
  }

  it('says that the replies of other people stay and that the own comment becomes a marker', async () => {
    renderSection();

    const dialog = await openDeleteDialog('c1');

    expect(dialog).toHaveAccessibleDescription(
      'The replies of other people stay. Your comment is replaced by "This comment was deleted." This cannot be undone.',
    );
    expect(within(dialog).queryByRole('checkbox')).not.toBeInTheDocument();
  });

  it('says that the own replies go too when there are no replies of other people', async () => {
    renderSection({ initialComments: [comment('c1', ada, 'First', null, [comment('r1', ada, 'Mine', 'c1')])] });

    const dialog = await openDeleteDialog('c1');

    expect(dialog).toHaveAccessibleDescription('Your replies under it are deleted too. This cannot be undone.');
  });

  it('says nothing more for a comment without replies, and shows no box, also to a moderator', async () => {
    renderSection({ canModerate: true, initialComments: deletable(initial) });

    const dialog = await openDeleteDialog('c2');

    expect(dialog).toHaveAccessibleDescription('This cannot be undone.');
    expect(within(dialog).queryByRole('checkbox')).not.toBeInTheDocument();
  });

  it('offers a moderator to delete the replies too, not ticked, and the text follows the box', async () => {
    const remove = mockDelete();
    renderSection({ canModerate: true, currentUserCuid: 'mod', initialComments: deletable(initial) });

    const dialog = await openDeleteDialog('c1');
    const box = within(dialog).getByRole('checkbox', { name: 'Also delete the replies (1)' });
    expect(box).not.toBeChecked();
    expect(dialog).toHaveAccessibleDescription(
      'The replies of other people stay. The comment is replaced by "This comment was deleted." This cannot be undone.',
    );

    await userEvent.click(box);
    expect(dialog).toHaveAccessibleDescription('Its replies are deleted too. This cannot be undone.');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));
    expect(within(dialog).getByRole('alert')).toHaveTextContent('Choose the rule that it breaks.');
    expect(remove).not.toHaveBeenCalled();
    await chooseSpam(dialog);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenCalledWith({ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }, 'c1', {
      delete_replies: true,
      ground: 'policy_spam',
      note: null,
    });
    expect(screen.queryByText('A reply')).not.toBeInTheDocument();
    expect(screen.getByRole('heading', { name: '1 comment' })).toBeInTheDocument();
  });

  it('shows the marker in place after the delete, keeps the replies, and puts the focus on the marker', async () => {
    const remove = mockDelete();
    const onCountChange = renderSection();

    const dialog = await openDeleteDialog('c1');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenCalledWith({ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }, 'c1', {});
    const marker = await screen.findByRole('article', { name: 'Deleted comment' });
    expect(marker).toHaveTextContent('This comment was deleted.');
    expect(screen.queryByText('First')).not.toBeInTheDocument();
    expect(screen.getByText('A reply')).toBeInTheDocument();
    expect(onCountChange).toHaveBeenLastCalledWith(3);
    await waitFor(() => expect(marker).toHaveFocus());
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  });

  it('puts the focus on the next comment after a comment goes, and on the title after the last one', async () => {
    mockDelete();
    renderSection({ initialComments: deletable([comment('c1', ada, 'First'), comment('c2', bob, 'Second')]), canModerate: true });

    await userEvent.click(within(await openDeleteDialog('c1')).getByRole('button', { name: 'Delete' }));
    await waitFor(() => expect(document.getElementById('comment-c2')).toHaveFocus());

    const dialog = await openDeleteDialog('c2');
    await chooseSpam(dialog);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));
    await waitFor(() => expect(screen.getByRole('heading', { name: 'Comments' })).toHaveFocus());
  });

  it('shows the error of the server next to the note, and keeps the comment (#1394)', async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'delete').mockResolvedValue({
      ok: false,
      status: 400,
      message: 'Invalid',
      errors: { note: ['The note is not good.'] },
    });
    renderSection({ initialComments: deletable(initial), canModerate: true });

    const dialog = await openDeleteDialog('c2');
    await chooseSpam(dialog);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(await within(dialog).findByText('The note is not good.')).toBeInTheDocument();
    expect(within(dialog).getByRole('textbox')).toHaveAccessibleDescription(/The note is not good\./);
    expect(document.getElementById('comment-c2')).toBeInTheDocument();
  });

  // Another person deletes a comment: the page loads its comments again
  const goesElsewhere = (left: Comment[]) => {
    vi.spyOn(knowiiApiClient.communities.comments, 'list').mockResolvedValue({ ok: true, message: '', data: onePage(left) });
    return act(async () =>
      emitSocketEvent('community.community.space.space', 'space.comment.deleted', {
        space_cuid: 'space',
        post_cuid: 'post',
        comment_cuid: 'c1',
      }),
    );
  };

  it('closes the question when another person deletes the comment, and puts the focus on the next one', async () => {
    const remove = mockDelete();
    renderSection();
    await openDeleteDialog('c1');

    await goesElsewhere([comment('c2', bob, 'Second')]);

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() => expect(document.getElementById('comment-c2')).toHaveFocus());
    expect(remove).not.toHaveBeenCalled();
  });

  it('closes the question when the comment becomes a marker, and puts the focus on the marker', async () => {
    renderSection();
    await openDeleteDialog('c1');

    await goesElsewhere([
      { ...comment('c1', ada, '', null, [comment('r1', bob, 'A reply', 'c1')]), author: null, deleted_at: now },
      comment('c2', bob, 'Second'),
    ]);

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() => expect(screen.getByRole('article', { name: 'Deleted comment' })).toHaveFocus());
  });

  it('closes the question when the server refuses the delete of a comment that is gone', async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'delete').mockResolvedValue({
      ok: false,
      status: 404,
      message: 'Not found',
      errors: {},
    });
    vi.spyOn(knowiiApiClient.communities.comments, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: onePage([comment('c2', bob, 'Second')]),
    });
    renderSection();

    await userEvent.click(within(await openDeleteDialog('c1')).getByRole('button', { name: 'Delete' }));

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() => expect(document.getElementById('comment-c2')).toHaveFocus());
  });

  it('says that the server gave no answer, and the text stays in the field', async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockResolvedValue({
      ok: false,
      status: 0,
      message: REFUSAL_WORDS.noAnswer,
      errors: {},
    });
    renderSection();
    const field = screen.getByRole('textbox', { name: 'Write a comment' });
    await userEvent.type(field, 'My words');
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));

    expect(await screen.findByText('Could not reach the server. Check your connection, then try again.')).toBeInTheDocument();
    // At the field only: a short message beside it would say it a second time (#1595)
    expect(screen.queryByText('Could not reach the server')).toBeNull();
    expect(screen.queryByText('We could not publish the comment. Try again.')).toBeNull();
    expect(field).toHaveValue('My words');
  });

  it('says that the server gave no answer to an edit, and the text stays in the field', async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'update').mockResolvedValue({
      ok: false,
      status: 0,
      message: REFUSAL_WORDS.noAnswer,
      errors: {},
    });
    renderSection();
    await chooseInMenu('the comment by Ada', 'Edit');
    const field = screen.getByRole('textbox', { name: 'Edit your comment' });
    await userEvent.type(field, ', edited');
    await userEvent.click(screen.getByRole('button', { name: 'Save' }));

    expect(await screen.findByText('Could not reach the server. Check your connection, then try again.')).toBeInTheDocument();
    expect(screen.queryByText('We could not save the comment. Try again.')).toBeNull();
    expect(field).toHaveValue('First, edited');
  });

  it('keeps the question when the server refuses the delete of a comment that is still there', async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'delete').mockResolvedValue({ ok: false, status: 500, message: 'Failed', errors: {} });
    const list = vi
      .spyOn(knowiiApiClient.communities.comments, 'list')
      .mockResolvedValue({ ok: true, message: '', data: onePage(initial) });
    renderSection();

    await userEvent.click(within(await openDeleteDialog('c1')).getByRole('button', { name: 'Delete' }));

    await waitFor(() => expect(list).toHaveBeenCalled());
    await waitFor(() => expect(screen.getByRole('button', { name: 'Delete' })).not.toHaveAttribute('aria-busy', 'true'));
    expect(screen.getByRole('dialog', { name: 'Delete this comment?' })).toBeInTheDocument();
  });

  it('puts the focus on the neighbour from the moment when the question opened (#1585)', async () => {
    const three = ['c1', 'c2', 'c3'].map((cuid) => comment(cuid, ada, `Text ${cuid}`));
    renderSection({ initialComments: three });
    await openDeleteDialog('c2');

    // The list of now does not hold the comment any more: it cannot tell what was next to it
    await goesElsewhere(three.filter((item) => item.cuid !== 'c2'));

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() => expect(document.getElementById('comment-c3')).toHaveFocus());
  });

  // The server refuses the delete of the first comment, and its list has these comments then
  const refuses = async (message: string, left: Comment[]) => {
    vi.spyOn(knowiiApiClient.communities.comments, 'delete').mockResolvedValue({ ok: false, status: 403, message, errors: {} });
    vi.spyOn(knowiiApiClient.communities.comments, 'list').mockResolvedValue({ ok: true, message: '', data: onePage(left) });
    renderSection();
    await userEvent.click(within(await openDeleteDialog('c1')).getByRole('button', { name: 'Delete' }));
  };

  it('shows the words of a refusal when the comment is still there', async () => {
    await refuses('The server refused this', initial);

    expect(await screen.findByText('The server refused this')).toBeInTheDocument();
    expect(screen.queryByText('This comment was deleted already')).not.toBeInTheDocument();
  });

  it('does not show the words of a refusal when the comment is gone: it was deleted already', async () => {
    await refuses('The server refused this', [comment('c2', bob, 'Second')]);

    expect(await screen.findByText('This comment was deleted already')).toBeInTheDocument();
    expect(screen.queryByText('The server refused this')).not.toBeInTheDocument();
  });

  it('puts the focus on the comment that a deleted reply answered', async () => {
    mockDelete();
    renderSection({ initialComments: [comment('c1', bob, 'First', null, [comment('r1', ada, 'Mine', 'c1')])] });

    await userEvent.click(within(await openDeleteDialog('r1')).getByRole('button', { name: 'Delete' }));

    await waitFor(() => expect(document.getElementById('comment-c1')).toHaveFocus());
    expect(screen.queryByText('Mine')).not.toBeInTheDocument();
  });

  it('lets only a moderator delete a marker', async () => {
    const marker: Comment = { ...comment('m1', ada, '', null, [comment('r9', bob, 'Still here', 'm1')]), author: null, deleted_at: now };
    renderSection({ initialComments: [marker] });
    expect(await menuEntries('the deleted comment')).toEqual(['Copy the link']);
  });

  it('deletes a marker with its replies when a moderator asks', async () => {
    const remove = mockDelete();
    const marker: Comment = {
      ...comment('m1', ada, '', null, [comment('r9', bob, 'Still here', 'm1')]),
      author: null,
      deleted_at: now,
      // What the server says of every marker: the right of its moderator is not in it
      can_delete: false,
    };
    renderSection({ initialComments: [marker], canModerate: true });

    const dialog = await openDeleteDialog('m1');
    expect(dialog).toHaveAccessibleDescription('Its replies are deleted too. This cannot be undone.');
    expect(within(dialog).queryByRole('checkbox')).not.toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(remove).toHaveBeenCalledWith({ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }, 'm1', {
      delete_replies: true,
    });
    expect(screen.queryByText('Still here')).not.toBeInTheDocument();
  });
});

describe('a comment that goes while a member writes about it', () => {
  const channel = 'community.community.space.space';
  const cleo = { cuid: 'cleo', name: 'Cleo', username: 'cleo' };
  const comments = knowiiApiClient.communities.comments;
  const three = [
    comment('c1', bob, 'First'),
    comment('c2', ada, 'Mine', null, [comment('r1', ada, 'My reply', 'c2')]),
    comment('c3', cleo, 'Last'),
  ];
  const field = () => screen.getByRole('textbox', { name: /^(Reply to|Edit your comment)/ });
  const newField = () => screen.getByRole('textbox', { name: 'Write a comment' });
  const answer = async (cuid: string, words: string) => {
    const item = within(document.getElementById(`comment-${cuid}`) as HTMLElement);
    await userEvent.click(item.getByRole('button', { name: /^Reply/ }));
    await userEvent.keyboard(words);
  };
  const edit = async (cuid: string, words: string) => {
    await chooseInMenu('the comment by Ada', 'Edit', within(document.getElementById(`comment-${cuid}`) as HTMLElement));
    await userEvent.type(field(), words);
  };
  const become = async (items: Comment[]) => {
    const list = vi.spyOn(comments, 'list').mockResolvedValue({ ok: true, message: '', data: onePage(items) });
    act(() => emitSocketEvent(channel, 'space.comment.deleted', { space_cuid: 'space', post_cuid: 'post', comment_cuid: 'c' }));
    await waitFor(() => expect(list).toHaveBeenCalled());
    await act(async () => undefined);
  };
  const order = () => [...document.querySelectorAll('article')].map((item) => item.id);
  const without = (cuid: string) => three.filter((item) => item.cuid !== cuid);

  beforeEach(() => forgetTextsOfCommunity('tests'));
  afterEach(() => {
    vi.restoreAllMocks();
    forgetTextsOfCommunity('tests');
    window.localStorage.clear();
  });

  it('keeps the field of the answer in its place, with its words and its focus, and says so', async () => {
    renderSection({ initialComments: three });
    await answer('c1', 'Half');
    const before = field();

    await become(without('c1'));
    await userEvent.keyboard('-written');

    expect(field()).toBe(before);
    expect(field()).toHaveValue('Half-written');
    expect(field()).toHaveFocus();
    expect(order()).toEqual(['comment-c1', 'comment-c2', 'comment-r1', 'comment-c3']);
    const place = within(document.getElementById('comment-c1') as HTMLElement);
    expect(place.getByText('This comment was deleted.')).toBeInTheDocument();
    expect(place.queryByRole('button')).toBeNull();
    expect(screen.getByRole('alert')).toHaveTextContent(
      'The comment that you answer is gone. You can send your words as a new comment, or copy them.',
    );
    expect(screen.getByRole('heading', { name: '3 comments' })).toBeInTheDocument();
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);

    // Another change does not take the place away
    await become([...without('c1'), comment('c4', bob, 'Live one')]);
    expect(field()).toBe(before);
  });

  it('sends the words as a new comment, and the place goes', async () => {
    const create = vi.spyOn(comments, 'create').mockResolvedValue({ ok: true, message: '', data: comment('c9', ada, 'Half') });
    renderSection({ initialComments: three });
    await answer('c1', 'Half');
    await become(without('c1'));

    await userEvent.click(within(field().closest('form') as HTMLElement).getByRole('button', { name: 'Comment' }));

    expect(create).toHaveBeenCalledExactlyOnceWith(expect.anything(), { body: 'Half', parent_cuid: null }, expect.anything());
    await waitFor(() => expect(document.getElementById('comment-c9')).toHaveFocus());
    expect(document.getElementById('comment-c1')).toBeNull();
    expect(newField()).toHaveValue('');
  });

  it('copies the words, and "Cancel" takes the place away', async () => {
    const user = userEvent.setup();
    const copy = vi.spyOn(navigator.clipboard, 'writeText').mockResolvedValue();
    renderSection({ initialComments: three });
    await answer('c1', 'Half');
    await become(without('c1'));

    await user.click(screen.getByRole('button', { name: 'Copy the words' }));
    expect(copy).toHaveBeenCalledExactlyOnceWith('Half');

    await user.click(screen.getByRole('button', { name: 'Cancel' }));
    await discardText();
    await waitFor(() => expect(screen.queryByRole('textbox', { name: /^Reply to/ })).toBeNull());
    expect(document.getElementById('comment-c1')).toBeNull();
    await waitFor(() => expect(screen.getByRole('heading', { name: '3 comments' })).toHaveFocus());
  });

  it('lets a person who can comment no more copy the words only', async () => {
    const props = { community: memberView, subject: { communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' } };
    renderSection({ initialComments: three });
    await answer('c1', 'Half');
    view.rerender(
      <AppDataProvider>
        <CommentSection
          {...props}
          readers={null}
          initialComments={three}
          currentUserCuid="ada"
          canComment={false}
          closed
          canModerate={false}
        />
      </AppDataProvider>,
    );
    await become(without('c1'));

    expect(screen.getByRole('alert')).toHaveTextContent('The comment that you answer is gone. You can copy your words.');
    expect(within(field().closest('form') as HTMLElement).queryByRole('button', { name: 'Comment' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Copy the words' })).toBeInTheDocument();
  });

  it('closes a field without words', async () => {
    renderSection({ initialComments: three });
    await answer('c1', '{Shift}');
    await become(without('c1'));

    expect(screen.queryByRole('textbox', { name: /^Reply to/ })).toBeNull();
    expect(order()).toEqual(['comment-c2', 'comment-r1', 'comment-c3']);
  });

  it('opens a closed thread that is gone, with the words', async () => {
    const answered = [comment('c1', bob, 'First', null, [comment('r9', bob, 'More', 'c1')])];
    renderSection({ initialComments: answered });
    await answer('c1', 'Half');
    await userEvent.click(screen.getByRole('button', { name: 'Collapse the thread of Bob' }));
    expect(screen.queryByRole('textbox', { name: /^Reply to/ })).toBeNull();

    await become([]);

    expect(field()).toHaveValue('Half');
    expect(screen.queryByText('No comments yet')).toBeNull();
  });

  it('says that the words still go in the thread when only the answered reply is gone', async () => {
    renderSection({ initialComments: initial });
    await answer('r1', 'Half');
    await become([comment('c1', ada, 'First'), comment('c2', bob, 'Second')]);

    expect(screen.getByRole('alert')).toHaveTextContent('The comment that you answer is gone. Your words still go in this thread.');
    expect(within(field().closest('form') as HTMLElement).getByRole('button', { name: 'Reply' })).toBeInTheDocument();
  });

  it.each([
    ['goes', 'c2', () => without('c2')],
    [
      'becomes a marker',
      'c2',
      () => three.map((item) => (item.cuid === 'c2' ? { ...item, author: null, body: '', body_html: '', deleted_at: now } : item)),
    ],
    ['is a reply that goes', 'r1', () => three.map((item) => ({ ...item, replies: [] }))],
    ['is a reply whose thread goes', 'r1', () => without('c2')],
  ])('keeps the edit of a comment that %s, and sends it as a new comment', async (_what, cuid, then) => {
    const create = vi.spyOn(comments, 'create').mockResolvedValue({ ok: true, message: '', data: comment('c9', ada, 'x') });
    const update = vi.spyOn(comments, 'update');
    renderSection({ initialComments: three });
    await edit(cuid, ', and more');
    const before = field();
    const words = before instanceof HTMLTextAreaElement ? before.value : '';

    await become(then());

    expect(field()).toBe(before);
    expect(field()).toHaveValue(words);
    expect(field()).toHaveFocus();
    expect(screen.getByRole('alert')).toHaveTextContent('Your comment is gone. You can send your words as a new comment, or copy them.');
    await userEvent.click(within(field().closest('form') as HTMLElement).getByRole('button', { name: 'Comment' }));
    expect(create).toHaveBeenCalledExactlyOnceWith(expect.anything(), { body: words, parent_cuid: null }, expect.anything());
    expect(update).not.toHaveBeenCalled();
    await waitFor(() => expect(screen.queryByRole('textbox', { name: 'Edit your comment' })).toBeNull());
  });

  it('finds out from the refusal when no live update came', async () => {
    vi.spyOn(comments, 'create').mockResolvedValue({
      ok: false,
      status: 422,
      message: 'The comment to reply to does not exist here',
      errors: { parent_cuid: ['The comment to reply to does not exist here'] },
    });
    vi.spyOn(comments, 'list').mockResolvedValue({ ok: true, message: '', data: onePage(without('c1')) });
    renderSection({ initialComments: three });
    await answer('c1', 'Half');

    await userEvent.click(within(field().closest('form') as HTMLElement).getByRole('button', { name: 'Reply' }));

    expect(await screen.findByText(/^The comment that you answer is gone\./)).toBeInTheDocument();
    expect(field()).toHaveValue('Half');
  });

  it('puts the words in the field of a new comment when the member comes back later, and says so', async () => {
    renderSection({ initialComments: three });
    await userEvent.type(newField(), 'A draft');
    await answer('c1', 'Half');
    view.unmount();

    renderSection({ initialComments: without('c1') });

    expect(newField()).toHaveValue('A draft\n\nHalf');
    expect(screen.getByText('A comment that you wrote about is gone. Your words are in the field below.')).toBeInTheDocument();
    view.unmount();
    // Once only
    renderSection({ initialComments: without('c1') });
    expect(newField()).toHaveValue('A draft\n\nHalf');
  });

  it('knows a comment that the page saw go, also when the page does not have every comment later', async () => {
    renderSection({ initialComments: three });
    await answer('c1', 'Half');
    await become(without('c1'));
    view.unmount();

    renderSection({ initialComments: without('c1'), initialPagination: onePage(without('c1'), 100, 300).pagination });

    expect(newField()).toHaveValue('Half');
  });

  it('leaves the words of a comment that can be on a later page', async () => {
    renderSection({ initialComments: three });
    await answer('c1', 'Half');
    view.unmount();

    renderSection({ initialComments: without('c1'), initialPagination: onePage(without('c1'), 100, 300).pagination });

    expect(newField()).toHaveValue('');
    expect(screen.queryByText(/^A comment that you wrote about is gone/)).toBeNull();
  });

  // A test before or after can use "Back": the page of a test comes from the server
  beforeEach(() => startHistoryMoves());
  afterEach(() => startHistoryMoves());

  const MOVED = 'A comment that you wrote about is gone. Your words are in the field below.';
  const marker = (cuid: string) =>
    three.map((item) => (item.cuid === cuid ? { ...item, author: null, body: '', body_html: '', deleted_at: now } : item));
  const more = (items: Comment[]) => ({ ok: true as const, message: '', data: onePage(items, 100, 300) });

  it.each([
    ['an answer', () => answer('c1', 'Half'), () => without('c1'), 'Half'],
    ['an edit', () => edit('c2', ', and more'), () => marker('c2'), 'Mine, and more'],
  ])('has the words of %s in the open field only, also when the next comments load', async (_what, write, then, words) => {
    const list = vi.spyOn(comments, 'list').mockResolvedValue(more(then()));
    renderSection({ initialComments: three, initialPagination: more(three).data.pagination });
    await write();
    act(() => emitSocketEvent(channel, 'space.comment.deleted', { space_cuid: 'space', post_cuid: 'post', comment_cuid: 'c' }));
    await screen.findByRole('alert');

    list.mockResolvedValue({ ok: true, message: '', data: onePage([comment('c50', bob, 'Fifty')], 200, 300, 100) });
    await userEvent.click(screen.getByRole('button', { name: 'Load more comments' }));
    await screen.findByText('Fifty');

    expect(field()).toHaveValue(words);
    expect(newField()).toHaveValue('');
  });

  it('knows an edit that the page saw go, also when the page does not have every comment later', async () => {
    renderSection({ initialComments: three });
    await edit('c2', ', and more');
    await become(without('c2'));
    view.unmount();

    renderSection({ initialComments: without('c2'), initialPagination: more(without('c2')).data.pagination });

    expect(newField()).toHaveValue('Mine, and more');
  });

  it('moves the words once the last comments are there, and the note goes when they are sent', async () => {
    renderSection({ initialComments: three });
    await answer('c1', 'Half');
    view.unmount();
    renderSection({ initialComments: without('c1'), initialPagination: onePage(without('c1'), 100, 101).pagination });
    expect(newField()).toHaveValue('');

    vi.spyOn(comments, 'list').mockResolvedValue({ ok: true, message: '', data: onePage([comment('c50', bob, 'Fifty')], null, 101, 100) });
    await userEvent.click(screen.getByRole('button', { name: 'Load more comments' }));
    expect(await screen.findByText(MOVED)).toBeInTheDocument();
    expect(newField()).toHaveValue('Half');

    vi.spyOn(comments, 'create').mockResolvedValue({ ok: true, message: '', data: comment('c9', ada, 'Half') });
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
    await waitFor(() => expect(screen.queryByText(MOVED)).toBeNull());
  });

  it('finds out from the refusal of an edit when no live update came, and "Cancel" gives the focus to the title', async () => {
    vi.spyOn(comments, 'update').mockResolvedValue({ ok: false, status: 404, message: REFUSAL_WORDS.gone, errors: {} });
    vi.spyOn(comments, 'list').mockResolvedValue({ ok: true, message: '', data: onePage(without('c2')) });
    renderSection({ initialComments: three });
    await edit('c2', ', and more');
    await userEvent.click(screen.getByRole('button', { name: 'Save' }));

    expect(await screen.findByText(/^Your comment is gone\./)).toBeInTheDocument();
    expect(field()).toHaveValue('Mine, and more');
    // Never "Reload the page": that would lose the words
    expect(screen.getByText('Not saved. Your comment is gone.')).toBeInTheDocument();
    expect(screen.queryByText(REFUSAL_WORDS.gone)).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    await discardText();
    await waitFor(() => expect(screen.getByRole('heading', { name: '2 comments' })).toHaveFocus());
  });

  it('gives a place to the words of an edit that is refused while the person edits another comment', async () => {
    const own = three.map((item) =>
      item.cuid === 'c3' ? { ...item, author: three.find(({ cuid }) => cuid === 'c2')?.author ?? null } : item,
    );
    const left = own.filter(({ cuid }) => cuid !== 'c2');
    let refuse: (value: never) => void = () => undefined;
    vi.spyOn(comments, 'update').mockReturnValue(new Promise((resolve) => (refuse = resolve)));
    vi.spyOn(comments, 'list').mockResolvedValue({ ok: true, message: '', data: onePage(left) });
    renderSection({ initialComments: own });
    await edit('c2', ', and more');
    await userEvent.click(screen.getByRole('button', { name: 'Save' }));
    await edit('c3', ', too');

    await act(async () => refuse({ ok: false, status: 404, message: REFUSAL_WORDS.gone, errors: {} } as never));

    await waitFor(() => expect(newField()).toHaveValue('Mine, and more'));
    expect(screen.getByText(MOVED)).toBeInTheDocument();
    expect(screen.getByDisplayValue(/, too$/)).toBeInTheDocument();
  });

  it('gives a place to the words about a deleted comment that are refused as a new comment while another edit is open', async () => {
    const own = three.map((item) => (item.cuid === 'c3' ? { ...item, author: ada } : item));
    let refuse: (value: never) => void = () => undefined;
    vi.spyOn(comments, 'create').mockReturnValue(new Promise((resolve) => (refuse = resolve)));
    renderSection({ initialComments: own });
    await edit('c2', ', and more');
    await become(own.filter(({ cuid }) => cuid !== 'c2'));
    await userEvent.click(within(field().closest('form') as HTMLElement).getByRole('button', { name: 'Comment' }));
    await edit('c3', ', too');

    await act(async () => refuse({ ok: false, status: 500, message: 'Not now', errors: {} } as never));

    await waitFor(() => expect(newField()).toHaveValue('Mine, and more'));
    expect(screen.getByText(MOVED)).toBeInTheDocument();
    expect(screen.getByDisplayValue(/, too$/)).toBeInTheDocument();
  });

  it('keeps those words in their own field when it is still open', async () => {
    vi.spyOn(comments, 'create').mockResolvedValue({ ok: false, status: 500, message: 'Not now', errors: {} } as never);
    renderSection({ initialComments: three });
    await edit('c2', ', and more');
    await become(without('c2'));
    await userEvent.click(within(field().closest('form') as HTMLElement).getByRole('button', { name: 'Comment' }));

    expect(await screen.findByText('Not now')).toBeInTheDocument();
    await act(() => new Promise((resolve) => setTimeout(resolve)));
    expect(field()).toHaveValue('Mine, and more');
    expect(newField()).toHaveValue('');
  });

  it.each([
    ['answer', 'create', 'c1', () => answer('c1', 'Half'), 'Reply', { status: 422, errors: { parent_cuid: ['Not here'] } }, 'Half'],
    ['edit', 'update', 'c2', () => edit('c2', ', and more'), 'Save', { status: 404, errors: {} }, 'Mine, and more'],
  ] as const)(
    'gives the words of an %s to the page that is open again when the refusal comes, without the comment',
    async (_what, method, cuid, write, button, refusal, words) => {
      let refuse: (value: never) => void = () => undefined;
      vi.spyOn(comments, method).mockReturnValue(new Promise((resolve) => (refuse = resolve)));
      vi.spyOn(comments, 'list').mockResolvedValue({ ok: true, message: '', data: onePage(without(cuid)) });
      renderSection({ initialComments: three });
      await write();
      await userEvent.click(within(field().closest('form') as HTMLElement).getByRole('button', { name: button }));
      view.unmount();
      renderSection({ initialComments: without(cuid) });
      expect(newField()).toHaveValue('');

      await act(async () => refuse({ ok: false, message: 'Not here', ...refusal } as never));

      await waitFor(() => expect(newField()).toHaveValue(words));
      expect(screen.getByText(MOVED)).toBeInTheDocument();
    },
  );

  it('has the words of a comment that the page saw go at once after "Back", while the comments of now load', async () => {
    renderSection({ initialComments: three });
    await answer('c1', 'Half');
    await become(without('c1'));
    view.unmount();
    vi.spyOn(comments, 'list').mockReturnValue(new Promise(() => undefined));
    window.dispatchEvent(new PopStateEvent('popstate'));

    renderSection({ initialComments: without('c1') });

    expect(newField()).toHaveValue('Half');
    expect(screen.getByText(MOVED)).toBeInTheDocument();
  });

  it('shows the comments of now after "Back": a comment that went meanwhile goes from the page', async () => {
    const list = vi.spyOn(comments, 'list').mockResolvedValue({ ok: true, message: '', data: onePage(without('c1')) });
    renderSection({ initialComments: three });
    expect(document.getElementById('comment-c1')).not.toBeNull();
    // The page came from the server
    expect(list).not.toHaveBeenCalled();
    view.unmount();
    window.dispatchEvent(new PopStateEvent('popstate'));

    renderSection({ initialComments: three });

    await waitFor(() => expect(document.getElementById('comment-c1')).toBeNull());
    expect(list).toHaveBeenCalledOnce();
  });

  it('says nothing of a deleted comment after "Back" when the comments of now do not come', async () => {
    renderSection({ initialComments: without('c1') });
    await become(three);
    await answer('c1', 'Half');
    view.unmount();
    const list = vi.spyOn(comments, 'list').mockResolvedValue({ ok: false, status: 500, message: 'Not now', errors: {} } as never);
    list.mockClear();
    window.dispatchEvent(new PopStateEvent('popstate'));

    renderSection({ initialComments: without('c1') });
    await waitFor(() => expect(list).toHaveBeenCalled());
    await act(async () => undefined);

    expect(newField()).toHaveValue('');
    expect(screen.queryByText(MOVED)).toBeNull();
  });

  it.each([
    ['is there, with its answer', three, 'Half', ''],
    ['is gone', without('c1'), null, 'Half'],
  ])(
    'asks for the comments of now after "Back", when the page of before does not have the comment: it %s',
    async (_what, then, inReply, inNew) => {
      renderSection({ initialComments: without('c1') });
      await become(three);
      await answer('c1', 'Half');
      view.unmount();
      const list = vi.spyOn(comments, 'list').mockResolvedValue({ ok: true, message: '', data: onePage(then) });
      list.mockClear();
      startHistoryMoves();
      window.dispatchEvent(new PopStateEvent('popstate'));

      renderSection({ initialComments: without('c1') });
      expect(screen.queryByText(MOVED)).toBeNull();
      await waitFor(() =>
        expect(screen.queryByRole('textbox', { name: /^Reply to/ })?.getAttribute('id') ?? null).toEqual(
          inReply === null ? null : expect.any(String),
        ),
      );
      await waitFor(() => expect(newField()).toHaveValue(inNew));

      expect(list).toHaveBeenCalledOnce();
      if (inReply !== null) {
        expect(field()).toHaveValue(inReply);
        expect(screen.queryByText(MOVED)).toBeNull();
      }
    },
  );

  describe('with Ctrl+Enter, and who reads the words (#1581)', () => {
    const INTERNET = 'Anyone on the internet can read this, with your name.';
    const MEMBERS = 'Every member of Balcony Garden can read this.';
    const form = () => within(field().closest('form') as HTMLElement);
    const pressKey = () => userEvent.keyboard('{Control>}{Enter}{/Control}');
    // The comment that goes, the comment of the server for the words, and what the person writes
    const WAYS = [
      ['a reply', { gone: 'c1', write: () => answer('c1', 'Half'), words: 'Half' }],
      ['an edit', { gone: 'c2', write: () => edit('c2', ', again'), words: 'Mine, again' }],
    ] as const;

    it.each(WAYS)('sends them as a new comment, and says who reads that one: %s', async (_way, { gone, write, words }) => {
      const create = vi.spyOn(comments, 'create').mockResolvedValue({ ok: true, message: '', data: comment('c9', ada, words) });
      const update = vi.spyOn(comments, 'update');
      renderSection({ initialComments: three, readers: readersIn('members') });
      await write();
      // The field of a new comment says it for the members
      expect(field()).not.toHaveAccessibleDescription();

      await become(without(gone));
      expect(field()).toHaveAccessibleDescription(MEMBERS);
      expect(screen.getAllByRole('status').filter((region) => region.textContent === MEMBERS)).toHaveLength(1);
      expect(form().getByText('Ctrl+Enter sends.')).toBeInTheDocument();
      expect(form().getByRole('button', { name: 'Comment' })).toHaveAttribute('aria-keyshortcuts', 'Control+Enter Meta+Enter');

      await pressKey();
      expect(create).toHaveBeenCalledExactlyOnceWith(expect.anything(), { body: words, parent_cuid: null }, expect.anything());
      expect(update).not.toHaveBeenCalled();
      await waitFor(() => expect(document.getElementById('comment-c9')).toHaveFocus());
      expect(screen.queryByRole('textbox', { name: /^(Reply to|Edit your comment)/ })).toBeNull();
    });

    it('stays in the window with its buttons when the note comes or the readers change, for a person who writes in it', async () => {
      const section = (visibility: Space['visibility']) => (
        <AppDataProvider>
          <CommentSection
            community={memberView}
            subject={{ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }}
            readers={readersIn(visibility)}
            initialComments={three}
            currentUserCuid="ada"
            canComment
            canModerate={false}
          />
        </AppDataProvider>
      );
      const { rerender } = render(section('members'), { wrapper: WithModerationRules });
      await answer('c1', 'Half');
      const shown = vi.spyOn(Element.prototype, 'scrollIntoView').mockClear();
      const whole = [field().closest('form'), field()];
      rerender(section('public'));
      expect(shown.mock.contexts).toEqual(whole);
      shown.mockClear();
      await become(without('c1'));
      expect(shown.mock.contexts).toEqual(whole);

      // Not for a person who is elsewhere in the page
      shown.mockClear();
      act(() => field().blur());
      rerender(section('members'));
      expect(field()).toHaveAccessibleDescription(MEMBERS);
      expect(shown).not.toHaveBeenCalled();
    });

    it('stays a reply of the thread when only the answered reply is gone: the key sends it there', async () => {
      const thread = (replies: Comment[]) => [comment('c1', bob, 'First', null, replies)];
      const create = vi.spyOn(comments, 'create').mockResolvedValue({ ok: true, message: '', data: comment('r9', ada, 'Yes', 'c1') });
      renderSection({ initialComments: thread([comment('r1', cleo, 'More', 'c1')]), readers: readersIn('members') });
      await answer('r1', 'yes');
      await become(thread([]));
      expect(screen.getByRole('alert')).toHaveTextContent('Your words still go in this thread.');
      expect(field()).not.toHaveAccessibleDescription();

      await pressKey();
      expect(create).toHaveBeenCalledExactlyOnceWith(expect.anything(), { body: '@cleo yes', parent_cuid: 'c1' }, expect.anything());
    });

    it.each(WAYS)('does nothing with words that can only be copied, which nobody reads: %s', async (_way, { gone, write, words }) => {
      const create = vi.spyOn(comments, 'create');
      const update = vi.spyOn(comments, 'update');
      renderSection({ initialComments: three, readers: readersIn('public') });
      await write();
      expect(field()).toHaveAccessibleDescription(INTERNET);
      expect(form().getByText(/^Ctrl\+Enter (sends|saves)\.$/)).toBeInTheDocument();

      // The comments close for this person, then the comment goes
      view.rerender(
        <AppDataProvider>
          <CommentSection
            community={memberView}
            subject={{ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }}
            readers={readersIn('public')}
            initialComments={three}
            currentUserCuid="ada"
            canComment={false}
            closed
            canModerate={false}
          />
        </AppDataProvider>,
      );
      await become(without(gone));
      expect(form().getByText(/You can copy your words\.$/)).toBeInTheDocument();
      expect(field()).not.toHaveAccessibleDescription();
      expect(screen.queryByText(INTERNET)).toBeNull();
      expect(screen.queryByText(/Ctrl\+Enter/)).toBeNull();
      expect(document.querySelector('[aria-keyshortcuts*="Enter"]')).toBeNull();

      await userEvent.click(form().getByRole('button', { name: 'Formatting help' }));
      act(() => field().focus());
      await pressKey();
      expect(form().getByRole('button', { name: 'Formatting help' })).toHaveAttribute('aria-expanded', 'true');
      expect(field()).toHaveFocus();
      expect(field()).toHaveValue(words);
      expect(create).not.toHaveBeenCalled();
      expect(update).not.toHaveBeenCalled();
    });

    it.each(['an edit', 'an edit whose comment is gone'])(
      'ends its own form only: the next edit stays open, and the next press sends that one: %s',
      async (way) => {
        const isGone = way.endsWith('gone');
        const two = [comment('c1', ada, 'First'), comment('c2', ada, 'Second')];
        let end: (saved: Comment) => void = () => undefined;
        const request = new Promise<{ ok: true; message: string; data: Comment }>((resolve) => {
          end = (data) => resolve({ ok: true, message: '', data });
        });
        const create = vi.spyOn(comments, 'create').mockReturnValue(request);
        const update = vi.spyOn(comments, 'update');
        if (!isGone) {
          update.mockReturnValueOnce(request);
        }
        update.mockResolvedValue({ ok: true, message: '', data: comment('c2', ada, 'Second, too') });
        renderSection({ initialComments: two });
        await edit('c1', ', again');
        if (isGone) {
          await become(two.slice(1));
        }
        await pressKey();
        await edit('c2', ', too');
        const next = field();

        await act(async () => end(comment(isGone ? 'c9' : 'c1', ada, 'First, again')));
        expect(document.getElementById(`comment-${isGone ? 'c9' : 'c1'}`)).toHaveTextContent('First, again');
        expect(field()).toBe(next);
        expect(next).toHaveValue('Second, too');
        await waitFor(() => expect(next).toHaveFocus());

        await pressKey();
        expect(update).toHaveBeenLastCalledWith(expect.anything(), 'c2', { body: 'Second, too' });
        expect(create).toHaveBeenCalledTimes(isGone ? 1 : 0);
        expect(update).toHaveBeenCalledTimes(isGone ? 1 : 2);
        await waitFor(() => expect(screen.queryByRole('textbox', { name: 'Edit your comment' })).toBeNull());
      },
    );
  });
});

describe('the words that a member did not send (#1589)', () => {
  afterEach(() => vi.restoreAllMocks());

  /** The member goes to another page, and comes back */
  const comeBack = (overrides: Parameters<typeof renderSection>[0] = {}) => {
    view.unmount();
    renderSection(overrides);
  };
  const box = (name: string) => screen.queryByRole('textbox', { name });
  /** A field takes the focus in a timer, after the render */
  const timersRun = () => act(() => new Promise<void>((done) => setTimeout(done, 0)));
  const sendReply = async (cuid: string, words: string) => {
    await userEvent.click(within(document.getElementById(`comment-${cuid}`) as HTMLElement).getByRole('button', { name: 'Reply to Bob' }));
    await paste(box('Reply to Bob') as HTMLElement, words);
    await userEvent.click(within(box('Reply to Bob')?.closest('form') as HTMLElement).getByRole('button', { name: 'Reply' }));
  };
  const REFUSED = { ok: false, status: 500, message: 'We could not publish the comment. Try again.', errors: {} };
  const own = [comment('c1', bob, 'First', null, [comment('r1', bob, 'A reply', 'c1'), comment('r2', ada, 'Mine', 'c1')])];

  it('are in the field of a new comment when they come back, under the same item only and for the same account only', async () => {
    renderSection();
    await paste(box('Write a comment') as HTMLElement, 'I agree');
    comeBack({ subject: { communityCuid: 'community', spaceCuid: 'space', postCuid: 'other' } });
    expect(box('Write a comment')).toHaveValue('');
    comeBack({ currentUserCuid: 'bob' });
    expect(box('Write a comment')).toHaveValue('');

    const onDraft = vi.fn();
    comeBack({ onDraft });
    expect(box('Write a comment')).toHaveValue('I agree');
    expect(onDraft).toHaveBeenLastCalledWith(true);
  });

  it('are in the reply and in the edit, which are open again and take no focus', async () => {
    renderSection({ initialComments: own });
    await userEvent.click(within(document.getElementById('comment-r1') as HTMLElement).getByRole('button', { name: 'Reply to Bob' }));
    await waitFor(() => expect(box('Reply to Bob')).toHaveFocus());
    await userEvent.type(box('Reply to Bob') as HTMLElement, 'Yes');
    await chooseInMenu('the comment by Ada', 'Edit');
    await userEvent.type(box('Edit your comment') as HTMLElement, ' too');

    comeBack({ initialComments: own });
    expect(box('Reply to Bob')).toHaveValue('@bob Yes');
    expect(box('Edit your comment')).toHaveValue('Mine too');
    await timersRun();
    expect(document.body).toHaveFocus();
    // Nobody changed the start of the text: the name alone is no reply
    await userEvent.clear(box('Reply to Bob') as HTMLElement);
    await userEvent.type(box('Reply to Bob') as HTMLElement, '@bob ');
    comeBack({ initialComments: own });
    expect(box('Reply to Bob')).toBeNull();
    expect(box('Edit your comment')).toHaveValue('Mine too');
  });

  it('go with "Cancel", and once they are saved', async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockResolvedValue({
      ok: true,
      message: '',
      data: comment('r3', ada, 'Yes', 'c1'),
    });
    vi.spyOn(knowiiApiClient.communities.comments, 'update').mockResolvedValue({
      ok: true,
      message: '',
      data: comment('r2', ada, 'Mine too', 'c1'),
    });
    const write = async () => {
      await userEvent.click(within(document.getElementById('comment-c1') as HTMLElement).getByRole('button', { name: 'Reply to Bob' }));
      await userEvent.type(box('Reply to Bob') as HTMLElement, 'Yes');
      await chooseInMenu('the comment by Ada', 'Edit', within(document.getElementById('comment-r2') as HTMLElement));
      await userEvent.type(box('Edit your comment') as HTMLElement, ' too');
    };
    for (const [closesReply, closesEdit] of [
      ['Cancel', 'Cancel'],
      ['Reply', 'Save'],
    ] as const) {
      renderSection({ initialComments: own });
      await write();
      const formOf = (name: string) => within(box(name)?.closest('form') as HTMLElement);
      const discards = closesReply === 'Cancel' ? discardText : () => Promise.resolve();
      await userEvent.click(formOf('Reply to Bob').getByRole('button', { name: closesReply }));
      await discards();
      await waitFor(() => expect(box('Reply to Bob')).toBeNull());
      await userEvent.click(formOf('Edit your comment').getByRole('button', { name: closesEdit }));
      await discards();
      await waitFor(() => expect(box('Edit your comment')).toBeNull());
      comeBack({ initialComments: own });
      expect(box('Reply to Bob')).toBeNull();
      expect(box('Edit your comment')).toBeNull();
      view.unmount();
    }
  });

  it.each([
    ['away', false],
    ['back on the page already', true],
  ])('come back in a reply and in an edit that the server refused when the member was %s', async (_where, isBack) => {
    const answers: ((value: never) => void)[] = [];
    const request = () => new Promise<never>((resolve) => answers.push(resolve));
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockImplementation(request);
    vi.spyOn(knowiiApiClient.communities.comments, 'update').mockImplementation(request);
    const refuse = () => act(async () => answers.forEach((answer) => answer(REFUSED as never)));
    renderSection({ initialComments: own });
    await sendReply('c1', 'Yes');
    await chooseInMenu('the comment by Ada', 'Edit');
    await userEvent.type(box('Edit your comment') as HTMLElement, ' too');
    await userEvent.click(within(box('Edit your comment')?.closest('form') as HTMLElement).getByRole('button', { name: 'Save' }));
    view.unmount();
    if (!isBack) {
      await refuse();
    }

    renderSection({ initialComments: own });
    if (isBack) {
      // On their way: they are not offered a second time
      expect(box('Reply to Bob')).toBeNull();
      expect(box('Edit your comment')).toBeNull();
      await refuse();
    }
    expect(box('Reply to Bob')).toHaveValue('Yes');
    expect(box('Edit your comment')).toHaveValue('Mine too');
    await timersRun();
    expect(document.body).toHaveFocus();
  });

  it.each([
    ['a new comment', 'create'],
    ['an edit', 'update'],
  ] as const)('show in the comments when they are saved after the member came back: %s', async (_what, method) => {
    let answer: (value: never) => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.comments, method).mockReturnValue(new Promise((resolve) => (answer = resolve)));
    const saved = method === 'create' ? comment('c9', ada, 'Mine too') : comment('r2', ada, 'Mine too', 'c1');
    const after = method === 'create' ? [...own, saved] : [comment('c1', bob, 'First', null, [comment('r1', bob, 'A reply', 'c1'), saved])];
    const list = vi
      .spyOn(knowiiApiClient.communities.comments, 'list')
      .mockResolvedValue({ ok: true, message: '', data: onePage(after, null, method === 'create' ? 4 : 3) });
    renderSection({ initialComments: own });
    if (method === 'create') {
      await paste(box('Write a comment') as HTMLElement, 'Mine too');
      await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
    } else {
      await chooseInMenu('the comment by Ada', 'Edit');
      await userEvent.type(box('Edit your comment') as HTMLElement, ' too');
      await userEvent.click(screen.getByRole('button', { name: 'Save' }));
    }
    comeBack({ initialComments: own });
    expect(screen.queryByText('Mine too')).toBeNull();
    await act(async () => answer({ ok: true, message: '', data: saved } as never));

    expect(await screen.findByText('Mine too')).toBeInTheDocument();
    expect(list).toHaveBeenCalledOnce();
  });

  it('never take the place of another reply or edit that is open when a refusal comes', async () => {
    const answers: ((value: never) => void)[] = [];
    const request = () => new Promise<never>((resolve) => answers.push(resolve));
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockImplementation(request);
    vi.spyOn(knowiiApiClient.communities.comments, 'update').mockImplementation(request);
    const both = [...own, comment('c2', ada, 'Two')];
    const edit = async (cuid: string, words: string) => {
      await chooseInMenu('the comment by Ada', 'Edit', within(document.getElementById(`comment-${cuid}`) as HTMLElement));
      await paste(box('Edit your comment') as HTMLElement, words);
    };
    renderSection({ initialComments: both });
    await sendReply('c1', 'Yes');
    await edit('r2', ' too');
    await userEvent.click(within(box('Edit your comment')?.closest('form') as HTMLElement).getByRole('button', { name: 'Save' }));

    comeBack({ initialComments: both });
    await userEvent.click(within(document.getElementById('comment-r1') as HTMLElement).getByRole('button', { name: 'Reply to Bob' }));
    await paste(box('Reply to Bob') as HTMLElement, 'Another one');
    await edit('c2', ' and three');
    await act(async () => answers.forEach((answer) => answer(REFUSED as never)));
    expect(answers).toHaveLength(2);
    expect(box('Reply to Bob')).toHaveValue('@bob Another one');
    expect(box('Edit your comment')).toHaveValue('Two and three');
  });

  it('stay when they are a second reply to the same comment, and the first one is saved', async () => {
    let answer: (value: never) => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockReturnValue(new Promise((resolve) => (answer = resolve)));
    renderSection({ initialComments: own });
    await sendReply('c1', 'Yes');
    comeBack({ initialComments: own });
    await userEvent.click(within(document.getElementById('comment-c1') as HTMLElement).getByRole('button', { name: 'Reply to Bob' }));
    await paste(box('Reply to Bob') as HTMLElement, 'One more');
    await act(async () => answer({ ok: true, message: '', data: comment('r3', ada, 'Yes', 'c1') } as never));
    await paste(box('Reply to Bob') as HTMLElement, ' thing');

    comeBack({ initialComments: own });
    expect(box('Reply to Bob')).toHaveValue('One more thing');
  });

  it('are gone after a saved answer to a reply, which starts with a name', async () => {
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockResolvedValue({
      ok: true,
      message: '',
      data: comment('r3', ada, '@bob Yes', 'c1'),
    });
    renderSection({ initialComments: own });
    await sendReply('r1', 'Yes');
    await waitFor(() => expect(box('Reply to Bob')).toBeNull());

    comeBack({ initialComments: own });
    expect(box('Reply to Bob')).toBeNull();
  });

  it('open again under a comment of a later page, when that page loads', async () => {
    renderSection({ initialComments: own });
    await userEvent.click(within(document.getElementById('comment-c1') as HTMLElement).getByRole('button', { name: 'Reply to Bob' }));
    await userEvent.type(box('Reply to Bob') as HTMLElement, 'Yes');
    vi.spyOn(knowiiApiClient.communities.comments, 'list').mockResolvedValue({ ok: true, message: '', data: onePage(own, null, 4, 1) });
    const first = [comment('c0', bob, 'Zero')];
    comeBack({ initialComments: first, initialPagination: onePage(first, 1, 4).pagination });
    expect(box('Reply to Bob')).toBeNull();

    await userEvent.click(screen.getByRole('button', { name: 'Load more comments' }));
    await waitFor(() => expect(box('Reply to Bob')).toHaveValue('Yes'));
  });

  it('are not in a reply of a person who can comment no more', async () => {
    renderSection({ initialComments: own });
    await userEvent.click(within(document.getElementById('comment-c1') as HTMLElement).getByRole('button', { name: 'Reply to Bob' }));
    await userEvent.type(box('Reply to Bob') as HTMLElement, 'Yes');

    comeBack({ initialComments: own, canComment: false });
    expect(box('Reply to Bob')).toBeNull();
  });

  it.each([
    ['the space', () => forgetTextsOfClosedSpaces('community', new Set(['other']))],
    ['the community', () => forgetTextsOfCommunity(memberView.slug)],
  ])('go when the member can open %s no more', async (_what, forget) => {
    renderSection();
    await paste(box('Write a comment') as HTMLElement, 'I agree');
    view.unmount();
    forget();

    renderSection();
    expect(box('Write a comment')).toHaveValue('');
  });

  it('stay in the field, with the note, when the comments closed meanwhile', async () => {
    renderSection();
    await paste(box('Write a comment') as HTMLElement, 'I agree');
    comeBack({ canComment: false, closed: true, closedNote: <p>The comments are off.</p> });

    expect(screen.getByText('The comments are off.')).toBeInTheDocument();
    expect(box('Write a comment')).toHaveValue('I agree');
  });
});

describe('an image that waits in a reply or in an edit (#1581)', () => {
  const addImage = async (form: HTMLElement) => {
    await userEvent.upload(form.querySelector('input[type=file]') as HTMLInputElement, new File(['x'], 'a.png', { type: 'image/png' }));
    // The description gets the focus a moment later: a press before it would lose the focus to it
    await waitFor(() => expect(screen.getByRole('textbox', { name: 'Image description (alt text)' })).toHaveFocus());
  };
  const image = () => screen.queryByRole('button', { name: 'Remove the image' });
  beforeEach(() => {
    // The threads that a person closed
    window.localStorage.clear();
    window.sessionStorage.clear();
    URL.createObjectURL = () => 'blob:a';
    URL.revokeObjectURL = () => undefined;
  });

  it('keeps the reply open, with the focus, when the person presses "Reply" of another comment or closes the thread', async () => {
    renderSection({ initialComments: [...initial, comment('c3', bob, 'Third', null, [comment('r3', bob, 'Another', 'c3')])] });
    await userEvent.click(screen.getByRole('button', { name: 'Reply to Ada' }));
    const field = screen.getByRole('textbox', { name: 'Reply to Ada' });
    await addImage(screen.getByRole('form', { name: 'Reply to Ada' }));

    for (const name of ['Reply to Bob', 'Collapse the thread of Ada', 'Collapse all']) {
      field.blur();
      await userEvent.click(screen.getAllByRole('button', { name })[0] as HTMLElement);
      expect(image()).toBeInTheDocument();
      expect(field).toHaveFocus();
    }
    // "Collapse all" closes the others
    expect(screen.getByRole('button', { name: 'Expand the thread of Bob' })).toBeInTheDocument();

    await userEvent.click(image() as HTMLElement);
    await userEvent.click(screen.getByRole('button', { name: 'Collapse the thread of Ada' }));
    expect(screen.queryByRole('textbox', { name: 'Reply to Ada' })).toBeNull();
  });

  it('keeps the edit open when the person chooses "Edit" of another comment, or closes the thread', async () => {
    renderSection({
      initialComments: [comment('c1', ada, 'First', null, [comment('r1', bob, 'A reply', 'c1')]), comment('c2', ada, 'Second')],
    });
    const edit = async (cuid: string) => {
      await chooseInMenu('the comment by Ada', 'Edit', within(document.getElementById(`comment-${cuid}`) as HTMLElement));
    };
    await edit('c1');
    const field = screen.getByRole('textbox', { name: 'Edit your comment' });
    await addImage(screen.getByRole('form', { name: 'Edit your comment' }));

    await edit('c2');
    expect(screen.getByRole('textbox', { name: 'Edit your comment' })).toBe(field);
    await waitFor(() => expect(field).toHaveFocus());
    await userEvent.click(screen.getByRole('button', { name: 'Collapse the thread of Ada' }));
    expect(image()).toBeInTheDocument();

    await userEvent.click(image() as HTMLElement);
    await edit('c2');
    expect(screen.getByRole('textbox', { name: 'Edit your comment' })).toHaveValue('Second');
  });

  it.each([
    ['the reply', 'Reply to Bob', /^The comment that you answer is gone/, [], null],
    ['the edit', 'Edit your comment', /^Your comment is gone/, [], 'First'],
  ])(
    'keeps %s open, without words, when its comment is deleted, and sends the image as a new comment',
    async (_what, name, note, left, words) => {
      const { comments } = knowiiApiClient.communities;
      vi.spyOn(comments, 'list').mockResolvedValue({ ok: true, message: '', data: onePage(left) });
      vi.spyOn(knowiiApiClient.communities.uploads, 'image').mockResolvedValue({
        ok: true,
        message: '',
        data: { url: '/files/uploads/a.webp' },
      } as never);
      const create = vi.spyOn(comments, 'create').mockResolvedValue({ ok: true, message: '', data: comment('c9', ada, 'New') });
      renderSection({ initialComments: [comment('c1', words === null ? bob : ada, 'First')] });
      const item = within(document.getElementById('comment-c1') as HTMLElement);
      if (words === null) {
        await userEvent.click(item.getByRole('button', { name }));
      } else {
        await chooseInMenu('the comment by Ada', 'Edit', item);
      }
      const field = screen.getByRole('textbox', { name });
      await addImage(screen.getByRole('form', { name }));
      const description = document.activeElement;

      act(() =>
        emitSocketEvent('community.community.space.space', 'space.comment.deleted', {
          space_cuid: 'space',
          post_cuid: 'post',
          comment_cuid: 'c1',
        }),
      );

      expect(await screen.findByText(note)).toBeInTheDocument();
      expect(screen.getByRole('textbox', { name })).toBe(field);
      expect(description).toHaveFocus();
      const form = within(screen.getByRole('form', { name }));
      expect(form.getByRole('button', { name: 'Comment' })).toBeDisabled();

      await userEvent.keyboard('A tree');
      await userEvent.click(form.getByRole('button', { name: /^Insert/ }));
      await waitFor(() => expect(form.getByRole('button', { name: 'Comment' })).toBeEnabled());
      await userEvent.click(form.getByRole('button', { name: 'Comment' }));
      const body = expect.stringContaining('![A tree](/files/uploads/a.webp)');
      await waitFor(() =>
        expect(create).toHaveBeenCalledExactlyOnceWith(expect.anything(), { body, parent_cuid: null }, expect.anything()),
      );
    },
  );

  it('ends its own edit only, when a save comes back: the edit of another comment stays, with its words and the focus', async () => {
    let answer: (saved: Comment) => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.comments, 'update').mockReturnValueOnce(
      new Promise((resolve) => (answer = (data) => resolve({ ok: true, message: '', data }))),
    );
    renderSection({ initialComments: [comment('c1', ada, 'First'), comment('c2', ada, 'Second')] });
    const edit = (cuid: string) =>
      chooseInMenu('the comment by Ada', 'Edit', within(document.getElementById(`comment-${cuid}`) as HTMLElement));
    const box = () => screen.getByRole('textbox', { name: 'Edit your comment' });
    await edit('c1');
    fireEvent.change(box(), { target: { value: 'First, again' } });
    const save = screen.getByRole('button', { name: 'Save' });
    await waitFor(() => expect(save).toBeEnabled());
    await userEvent.click(save);
    await edit('c2');
    const field = box();
    fireEvent.change(field, { target: { value: 'Second, again' } });
    await waitFor(() => expect(field).toHaveFocus());

    await act(async () => answer(comment('c1', ada, 'First, again')));
    expect(document.getElementById('comment-c1')).toHaveTextContent('First, again');
    expect(box()).toBe(field);
    expect(field).toHaveValue('Second, again');
    expect(field).toHaveFocus();
  });

  it.each(['an edit whose comment is gone', 'a reply in a closed thread'])(
    'ends its own form only, when the new comment comes back: the other form stays, with its words and the focus: %s',
    async (what) => {
      const { comments } = knowiiApiClient.communities;
      let answer: (saved: Comment) => void = () => undefined;
      vi.spyOn(comments, 'create').mockReturnValueOnce(
        new Promise((resolve) => (answer = (data) => resolve({ ok: true, message: '', data }))),
      );
      const isEdit = what.startsWith('an edit');
      const second = comment('c2', isEdit ? ada : bob, 'Second');
      renderSection({
        initialComments: [comment('c1', isEdit ? ada : bob, 'First', null, isEdit ? [] : [comment('r1', bob, 'More', 'c1')]), second],
      });
      const open = async (cuid: string, words: string) => {
        const item = within(document.getElementById(`comment-${cuid}`) as HTMLElement);
        if (isEdit) {
          await chooseInMenu('the comment by Ada', 'Edit', item);
        } else {
          await userEvent.click(item.getByRole('button', { name: /^Reply/ }));
        }
        const field = screen.getByRole('textbox', { name: /^(Edit your comment|Reply to)/ });
        await paste(field, words);
        return field;
      };
      const first = await open('c1', ', again');
      if (isEdit) {
        vi.spyOn(comments, 'list').mockResolvedValue({ ok: true, message: '', data: onePage([second]) });
        act(() =>
          emitSocketEvent('community.community.space.space', 'space.comment.deleted', {
            space_cuid: 'space',
            post_cuid: 'post',
            comment_cuid: 'c1',
          }),
        );
        await screen.findByText(/^Your comment is gone/);
      }
      await userEvent.click(within(first.closest('form') as HTMLElement).getByRole('button', { name: isEdit ? 'Comment' : 'Reply' }));
      if (!isEdit) {
        await userEvent.click(screen.getByRole('button', { name: 'Collapse the thread of Bob' }));
      }
      const field = await open('c2', ', too');
      const words = (field as HTMLTextAreaElement).value;

      await act(async () => answer(comment('c9', ada, 'First, again', isEdit ? null : 'c1')));

      expect(screen.getByRole('textbox', { name: /^(Edit your comment|Reply to)/ })).toBe(field);
      expect(field).toHaveValue(words);
      await waitFor(() => expect(field).toHaveFocus());
    },
  );

  it('asks for nothing before a send, and has no words to copy, when the person can comment no more', async () => {
    const { comments } = knowiiApiClient.communities;
    vi.spyOn(comments, 'list').mockResolvedValue({ ok: true, message: '', data: onePage([]) });
    const props = { community: memberView, subject: { communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' } };
    const initialComments = [comment('c1', bob, 'First')];
    renderSection({ initialComments });
    await userEvent.click(screen.getByRole('button', { name: 'Reply to Bob' }));
    await addImage(screen.getByRole('form', { name: 'Reply to Bob' }));
    expect(screen.getByText(/, then send\.$/)).toBeInTheDocument();
    view.rerender(
      <AppDataProvider>
        <CommentSection
          {...props}
          readers={null}
          initialComments={initialComments}
          currentUserCuid="ada"
          canComment={false}
          closed
          canModerate={false}
        />
      </AppDataProvider>,
    );
    act(() =>
      emitSocketEvent('community.community.space.space', 'space.comment.deleted', {
        space_cuid: 'space',
        post_cuid: 'post',
        comment_cuid: 'c1',
      }),
    );

    expect(await screen.findByText(/You can copy your words\.$/)).toBeInTheDocument();
    expect(screen.queryByText(/, then send\.$/)).toBeNull();
    expect(screen.getByRole('button', { name: 'Copy the words' })).toBeDisabled();
  });

  it('leaves the focus in the description of an image that the person chose while the comment was on its way', async () => {
    let answer: (saved: Comment) => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.comments, 'create').mockReturnValueOnce(
      new Promise((resolve) => (answer = (data) => resolve({ ok: true, message: '', data }))),
    );
    renderSection();
    const form = screen.getByRole('form', { name: 'Write a comment' });
    await paste(within(form).getByRole('textbox', { name: 'Write a comment' }), 'Hello');
    await userEvent.click(within(form).getByRole('button', { name: 'Comment' }));
    await addImage(form);
    const description = screen.getByRole('textbox', { name: /^Image description/ });
    await userEvent.keyboard('A tr');

    await act(async () => answer(comment('c9', ada, 'Hello')));
    // The focus of the field comes a moment after the answer
    await userEvent.keyboard('ee');
    expect(description).toHaveValue('A tree');
    expect(within(form).getByRole('textbox', { name: 'Write a comment' })).toHaveValue('');
  });
});

describe('who reads a comment (#1581)', () => {
  const INTERNET = 'Anyone on the internet can read this, with your name.';
  const MEMBERS = 'Every member of Balcony Garden can read this.';
  const props = (visibility: Space['visibility']) => (
    <AppDataProvider>
      <CommentSection
        community={memberView}
        subject={{ communityCuid: 'community', spaceCuid: 'space', postCuid: 'post' }}
        initialComments={initial}
        currentUserCuid="ada"
        canComment
        canModerate={false}
        readers={readersIn(visibility)}
      />
    </AppDataProvider>
  );

  it('is at the field, and at a reply or an edit only where people outside the community read', async () => {
    const { rerender } = render(props('members'), { wrapper: WithModerationRules });
    const field = screen.getByRole('textbox', { name: 'Write a comment' });
    expect(field).toHaveAccessibleDescription(MEMBERS);
    await userEvent.click(screen.getAllByRole('button', { name: /^Reply/ })[1] as HTMLElement);
    const reply = await screen.findByRole('textbox', { name: /^Reply to/ });
    await waitFor(() => expect(reply).toHaveFocus());
    expect(reply).not.toHaveAccessibleDescription();

    // The space becomes public while the person writes the answer: a screen reader says it once, from the reply
    await paste(reply, 'Me too');
    rerender(props('public'));
    expect(reply).toHaveAccessibleDescription(INTERNET);
    expect(field).toHaveAccessibleDescription(INTERNET);
    expect(screen.getAllByRole('status').filter((region) => region.textContent === INTERNET)).toHaveLength(1);
    expect((reply as HTMLTextAreaElement).value).toContain('Me too');
  });

  it('is at the edit of a comment in a public space, and only there', async () => {
    const edit = async (visibility: 'members' | 'public') => {
      const { unmount } = render(props(visibility), { wrapper: WithModerationRules });
      await chooseInMenu('the comment by Ada', 'Edit');
      return { field: await screen.findByRole('textbox', { name: 'Edit your comment' }), unmount };
    };
    const inside = await edit('members');
    expect(inside.field).not.toHaveAccessibleDescription();
    inside.unmount();
    expect((await edit('public')).field).toHaveAccessibleDescription(INTERNET);
  });
});
