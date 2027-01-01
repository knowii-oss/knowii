import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ChatMessage } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { emitSocketEvent } from '@/test-utils/fake-echo';
import type { ListLayout } from '@/test-utils/list-layout';
import { stubListLayout, stubMessagePlaces } from '@/test-utils/list-layout';
import { stubPointer } from '@/test-utils/pointer';
import { spaceChatBackend } from './chat-backend';
import { ROOM_HEIGHT } from './use-room-top';
import { ChatRoom } from './ChatRoom';
import type { ChatRoomProps } from './ChatRoom';
import { chooseInMenu, menuButton } from '@/test-utils/content-menu';
import { write } from '@/test-utils/write';

// The room writes the open thread in the address (use-thread-address.ts)
vi.mock('@inertiajs/react', async (original) => ({
  ...(await original<object>()),
  router: (await import('@/test-utils/fake-router')).fakeRouter,
}));

const chat = knowiiApiClient.communities.chat;
const backend = spaceChatBackend('c1', 's1');

const message = (cuid: string, body: string, author = 'me', extra: Partial<ChatMessage> = {}): ChatMessage =>
  ({
    cuid,
    body,
    body_html: `<p>${body}</p>`,
    author: { cuid: author, name: author === 'me' ? 'Me' : 'Ada', username: author, avatar_url: null },
    parent_cuid: null,
    reply_count: 0,
    last_reply_at: null,
    edited_at: null,
    deleted_at: null,
    reactions: [],
    created_at: new Date(Date.UTC(2026, 0, 1, 8, Number(cuid.replace(/\D/g, '')))),
    ...extra,
  }) as ChatMessage;

const ok = <T,>(data: T) => ({ ok: true as const, message: '', data });
const refused = { ok: false as const, status: 500, message: 'The server refused this', errors: {} };

const room = (props: Partial<ChatRoomProps> = {}) => (
  <AppDataProvider>
    <button type="button">Elsewhere</button>
    <ChatRoom
      readers={null}
      communityCuid="c1"
      communitySlug="tests"
      label="The room"
      composerLabel="Message Ada"
      backend={backend}
      live={{ type: 'space', communityCuid: 'c1', spaceCuid: 's1' }}
      initialMessages={[message('m1', 'Mine'), message('m2', 'Mine too')]}
      hasMore={false}
      firstUnreadCuid={null}
      currentUserCuid="me"
      canWrite
      canReact
      presence={{ channel: null, visible: false, fetchMembers: vi.fn(), showHereNow: false }}
      {...props}
    />
    <Toaster />
  </AppDataProvider>
);
// The member may no longer write: they blocked the other person
const readOnly: Partial<ChatRoomProps> = { canWrite: false, canEditOwn: false, readOnlyReason: 'You cannot write here.' };

const log = (name = 'Messages') => screen.getByRole('log', { name });
const messageField = () => screen.getByRole('textbox', { name: 'Message Ada' });
const editField = () => screen.getByRole('textbox', { name: 'Edit your message' });
const item = (id: string) => within(document.getElementById(id) as HTMLElement);
const startEdit = async (id: string) => {
  await chooseInMenu('the message by Me', 'Edit', item(id));
  return editField();
};

/**
 * A request that ends when the test says so
 */
function pending<T>() {
  let end: (value: T) => void = () => undefined;
  const promise = new Promise<T>((resolve) => (end = resolve));
  return { promise, end: (value: T) => act(async () => end(value)) };
}

// Another person writes, changes or deletes a message
const comes = async (next: ChatMessage) => {
  vi.spyOn(chat, 'get').mockResolvedValue(ok(next));
  await act(async () =>
    emitSocketEvent('community.c1.space.s1', 'space.message.created', { space_cuid: 's1', message_cuid: next.cuid, parent_cuid: null }),
  );
};

const openThread = async (replies: ChatMessage[]) => {
  vi.spyOn(chat, 'thread').mockResolvedValue(ok({ message: message('m1', 'Question?', 'ada', { reply_count: 1 }), replies }));
  await userEvent.click(screen.getByRole('button', { name: /1 reply/ }));
  const panel = await screen.findByRole('dialog', { name: 'Thread' });
  await within(panel).findAllByRole('article', { name: /Message by/ });
  await waitFor(() => expect(within(panel).getByRole('log', { name: 'Replies' })).not.toHaveTextContent('Loading'));
  return panel;
};
const withThread = { initialMessages: [message('m1', 'Question?', 'ada', { reply_count: 1 })] };
const reply = (cuid: string, body: string, author = 'me') => message(cuid, body, author, { parent_cuid: 'm1' });

beforeEach(() => {
  Element.prototype.scrollIntoView = vi.fn();
  vi.spyOn(chat, 'markAsRead').mockResolvedValue(ok(undefined));
});
afterEach(() => {
  vi.restoreAllMocks();
  window.history.replaceState(null, '', '/');
});

describe('the room on a small screen (#1582)', () => {
  // jsdom has no layout: the classes are what a test can see
  it('takes the height that the page leaves, with a minimum, larger in a low window and never more than the window', () => {
    render(room());

    const section = screen.getByRole('region', { name: 'The room' });
    expect(section).toHaveClass('max-md:h-auto', 'max-md:grow', 'max-md:basis-0', 'max-md:min-h-68', 'max-md:chat-end:min-h-48');
    expect(section).toHaveClass('max-md:[@media(height<30rem)]:min-h-[min(20rem,100dvh)]');
  });
});

describe('the room from md (#1598)', () => {
  it('has the rest of the window under it, so that the message field shows when the page opens', () => {
    render(room());

    const section = screen.getByRole('region', { name: 'The room' });
    expect(section).toHaveClass(...ROOM_HEIGHT.split(' '));
    // The room and the column of a thread read the measure from the element around them
    expect(section.parentElement?.style.getPropertyValue('--room-top')).toMatch(/^\d+px$/);
  });
});

describe('the right to write ends while the page is open (#1582)', () => {
  it('ends the edit, says why, and gives the focus of the form to the messages', async () => {
    const { rerender } = render(room());
    await startEdit('message-m1');

    rerender(room(readOnly));

    expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
    // The reason can hold the name of a person: a long one breaks
    expect(screen.getByText('You cannot write here.')).toHaveClass('wrap-anywhere');
    expect(document.getElementById('message-m1')).not.toHaveTextContent('Editing');
    expect(log()).toHaveFocus();
  });

  it('gives the focus of the message field to the messages', async () => {
    const { rerender } = render(room());
    await userEvent.click(messageField());

    rerender(room(readOnly));

    expect(log()).toHaveFocus();
  });

  it('does not move a focus that is somewhere else, or nowhere', async () => {
    const { rerender } = render(room());
    await startEdit('message-m1');
    const elsewhere = screen.getByRole('button', { name: 'Elsewhere' });
    act(() => elsewhere.focus());
    rerender(room(readOnly));
    expect(elsewhere).toHaveFocus();

    rerender(room());
    await startEdit('message-m1');
    act(() => editField().blur());
    rerender(room(readOnly));
    expect(document.body).toHaveFocus();
  });

  it('keeps the text of the message field and of the edit for when the right comes back', async () => {
    const { rerender } = render(room());
    await write(messageField(), 'A draft');
    await write(await startEdit('message-m1'), ', and more');

    rerender(room(readOnly));
    rerender(room());

    expect(messageField()).toHaveValue('A draft');
    expect(await startEdit('message-m1')).toHaveValue('Mine, and more');
  });

  it('has no message field in the page for a person who never had the right to write', () => {
    const { rerender } = render(room(readOnly));
    expect(document.getElementById('chat-composer')).toBeNull();

    rerender(room());
    expect(messageField()).toBeInTheDocument();
  });

  it('gives the focus to the messages when the message in edit is deleted and the room has no message field', async () => {
    render(room({ canWrite: false }));
    await startEdit('message-m1');

    await comes(message('m1', '', 'me', { deleted_at: new Date() }));

    expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
    expect(log()).toHaveFocus();
  });

  it('in a thread, gives the focus to the replies, and keeps the text of the reply field', async () => {
    const { rerender } = render(room(withThread));
    const panel = await openThread([reply('r1', 'An answer')]);
    const field = within(panel).getByRole('textbox', { name: 'Reply in the thread' });
    await write(field, 'A reply');

    rerender(room({ ...withThread, ...readOnly }));
    expect(within(panel).queryByRole('textbox')).not.toBeInTheDocument();
    expect(within(panel).getByRole('group', { name: 'First message and replies' })).toHaveFocus();

    rerender(room(withThread));
    expect(within(panel).getByRole('textbox', { name: 'Reply in the thread' })).toHaveValue('A reply');
  });
});

describe('the text of an edit is never lost (#1582)', () => {
  it('is there again when the member comes back from the edit of another message', async () => {
    render(room());
    await write(await startEdit('message-m1'), ', and more');
    expect(await startEdit('message-m2')).toHaveValue('Mine too');

    expect(await startEdit('message-m1')).toHaveValue('Mine, and more');
  });

  it('is gone after "Cancel"', async () => {
    render(room());
    await write(await startEdit('message-m1'), ', and more');

    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));
    await waitFor(() => expect(screen.queryByRole('textbox', { name: 'Edit your message' })).toBeNull());
    expect(await startEdit('message-m1')).toHaveValue('Mine');
  });

  it('is there again when the save is refused after the member went on to another message', async () => {
    const save = pending<typeof refused>();
    vi.spyOn(chat, 'update').mockReturnValue(save.promise);
    render(room());
    await userEvent.type(await startEdit('message-m1'), ', and more{Enter}');
    await startEdit('message-m2');

    await save.end(refused);

    expect(await screen.findByText('The server refused this')).toBeInTheDocument();
    expect(editField()).toHaveValue('Mine too');
    expect(await startEdit('message-m1')).toHaveValue('Mine, and more');
  });

  it('stays in the form with what the member types during the save; the next save sends it all', async () => {
    const first = pending<ReturnType<typeof ok<ChatMessage>>>();
    const update = vi.spyOn(chat, 'update').mockReturnValueOnce(first.promise);
    render(room());
    const field = await startEdit('message-m1');
    await userEvent.type(field, ' one{Enter}');
    await userEvent.type(field, ' two');

    await first.end(ok(message('m1', 'Mine one')));
    expect(document.getElementById('message-m1')).toHaveTextContent('Mine one');
    expect(editField()).toHaveValue('Mine one two');
    expect(editField()).toHaveFocus();

    update.mockResolvedValue(ok(message('m1', 'Mine one two')));
    await userEvent.keyboard('{Enter}');
    expect(update).toHaveBeenLastCalledWith('c1', 's1', 'm1', { body: 'Mine one two' });
    await waitFor(() => expect(screen.queryByRole('textbox', { name: 'Edit your message' })).not.toBeInTheDocument());
    expect(await startEdit('message-m1')).toHaveValue('Mine one two');
  });

  it('in a thread, belongs to its reply: the edit of another reply starts with the text of that reply', async () => {
    const update = vi.spyOn(chat, 'update').mockResolvedValue(ok(reply('r2', 'Second!')));
    render(room(withThread));
    const panel = await openThread([reply('r1', 'First'), reply('r2', 'Second')]);
    await write(await startEdit('thread-message-r1'), ' changed');

    const field = await startEdit('thread-message-r2');
    expect(field).toHaveValue('Second');
    await userEvent.type(field, '!{Enter}');

    expect(update).toHaveBeenCalledExactlyOnceWith('c1', 's1', 'r2', { body: 'Second!' });
    await waitFor(() => expect(within(panel).queryByRole('textbox', { name: 'Edit your message' })).not.toBeInTheDocument());
    expect(await startEdit('thread-message-r1')).toHaveValue('First changed');
  });

  it('in a thread, stays with the panel when Escape ends the composition of a word', async () => {
    render(room(withThread));
    await openThread([reply('r1', 'First')]);
    await startEdit('thread-message-r1');

    fireEvent.keyDown(editField(), { key: 'Escape', isComposing: true });

    expect(screen.getByRole('dialog', { name: 'Thread' })).toBeInTheDocument();
    expect(editField()).toHaveValue('First');
  });
});

describe('an image that waits in a thread or in an edit (#1581)', () => {
  const addImage = async (field: HTMLElement) => {
    // The box of the field has the button for files
    let box = field.parentElement;
    while (box && !box.querySelector('input[type=file]')) {
      box = box.parentElement;
    }
    await userEvent.upload(box?.querySelector('input[type=file]') as HTMLInputElement, new File(['x'], 'a.png', { type: 'image/png' }));
    // The description gets the focus a moment later: a press before it would lose the focus to it
    await waitFor(() => expect(screen.getByRole('textbox', { name: 'Image description (alt text)' })).toHaveFocus());
  };
  const image = () => screen.queryByRole('button', { name: 'Remove the image' });
  const question = () => screen.findByRole('dialog', { name: 'Discard your text?' });
  beforeEach(() => {
    URL.createObjectURL = () => 'blob:a';
    URL.revokeObjectURL = () => undefined;
  });

  it.each(['Escape', 'the button'])('asks before the thread closes with it: %s', async (way) => {
    render(room(withThread));
    await openThread([reply('r1', 'First')]);
    const field = screen.getByRole('textbox', { name: 'Reply in the thread' });
    await addImage(field);
    const close = async () => {
      if (way === 'Escape') {
        field.focus();
        await userEvent.keyboard('{Escape}');
      } else {
        await userEvent.click(screen.getByRole('button', { name: 'Close the thread' }));
      }
    };
    await close();
    await userEvent.click(within(await question()).getByRole('button', { name: 'Keep writing' }));
    await waitFor(() => expect(document.querySelectorAll('[role=dialog]')).toHaveLength(1));
    expect(image()).toBeInTheDocument();

    await close();
    await userEvent.click(within(await question()).getByRole('button', { name: 'Discard' }));
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Thread' })).toBeNull());
  });

  it('closes a thread without a question once nothing waits in it: its text stays', async () => {
    render(room(withThread));
    await openThread([reply('r1', 'First')]);
    const field = screen.getByRole('textbox', { name: 'Reply in the thread' });
    await write(field, 'Hello');
    await addImage(field);
    await userEvent.click(image() as HTMLElement);
    await userEvent.click(screen.getByRole('button', { name: 'Close the thread' }));
    // No question either: it would hide the thread behind it
    await waitFor(() => expect(document.querySelectorAll('[role=dialog]')).toHaveLength(0));
  });

  it('keeps the edit open when the member chooses "Edit" of another message', async () => {
    render(room());
    const field = await startEdit('message-m1');
    await addImage(field);
    await chooseInMenu('the message by Me', 'Edit', item('message-m2'));
    expect(editField()).toBe(field);
    await waitFor(() => expect(field).toHaveFocus());
    expect(image()).toBeInTheDocument();
  });

  it.each(['the room', 'a thread'])(
    'keeps the edit open when the message is deleted, until the image is in the words to copy: %s',
    async (place) => {
      vi.spyOn(knowiiApiClient.communities.uploads, 'image').mockResolvedValue({
        ok: true,
        message: '',
        data: { url: '/files/uploads/a.webp' },
      } as never);
      render(place === 'a thread' ? room(withThread) : room());
      if (place === 'a thread') {
        await openThread([reply('r1', 'Mine')]);
      }
      const field = await startEdit(place === 'a thread' ? 'thread-message-r1' : 'message-m1');
      await write(field, ', and more');
      await addImage(field);
      const description = document.activeElement;

      const gone = { deleted_at: new Date() };
      await comes(place === 'a thread' ? message('r1', '', 'me', { ...gone, parent_cuid: 'm1' }) : message('m1', '', 'me', gone));

      expect(editField()).toBe(field);
      expect(description).toHaveFocus();
      expect(screen.getByRole('alert')).toHaveTextContent(
        'Your message was deleted. Insert the image or the video in your words, then copy them.',
      );
      expect(screen.queryByRole('button', { name: 'Copy the words' })).toBeNull();

      await userEvent.keyboard('A tree');
      await userEvent.click(screen.getByRole('button', { name: /^Insert/ }));
      const words = await screen.findByRole('textbox', { name: 'Your message was deleted. You can copy your words.' });
      expect(words).toHaveDisplayValue(/!\[A tree\]\(\/files\/uploads\/a\.webp\)/);
      expect(screen.queryByRole('textbox', { name: 'Edit your message' })).toBeNull();
      await userEvent.click(screen.getByRole('button', { name: 'Discard' }));
    },
  );

  it('keeps the reply of a thread when its first message is deleted, until the image is in the words to copy', async () => {
    vi.spyOn(knowiiApiClient.communities.uploads, 'image').mockResolvedValue({
      ok: true,
      message: '',
      data: { url: '/storage/uploads/a.webp' },
    } as never);
    render(room(withThread));
    await openThread([reply('r1', 'First')]);
    const field = screen.getByRole('textbox', { name: 'Reply in the thread' });
    await write(field, 'Hello');
    await addImage(field);

    await comes(message('m1', '', 'me', { deleted_at: new Date() }));

    expect(screen.getByRole('textbox', { name: 'Reply in the thread' })).toBe(field);
    expect(image()).toBeInTheDocument();
    expect(
      screen.getByText(/Nobody can reply in this thread\. Insert the image or the video in your words, then copy them\./),
    ).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Copy the reply' })).toBeNull();
    // Nothing sends it any more
    expect(within(screen.getByRole('dialog', { name: 'Thread' })).queryByRole('button', { name: 'Send' })).toBeNull();

    await userEvent.keyboard('A tree');
    await userEvent.click(screen.getByRole('button', { name: /^Insert/ }));
    const words = await screen.findByRole('textbox', { name: 'Your reply was not sent. You can copy it.' });
    expect(words).toHaveDisplayValue(/Hello[\s\S]*!\[A tree\]\(\/storage\/uploads\/a\.webp\)/);
    expect(screen.queryByRole('textbox', { name: 'Reply in the thread' })).toBeNull();
  });

  it('says who reads the edit until its message is deleted: its words can only be copied then, and no key sends them', async () => {
    const update = vi.spyOn(chat, 'update');
    render(room({ readers: { who: 'accounts', community: 'Tests', anyoneCanJoin: false, free: null } }));
    const field = await startEdit('message-m1');
    await write(field, ', and more');
    await addImage(field);
    expect(field).toHaveAccessibleDescription(/^Anyone with an account can read this/);
    expect(screen.getByText(/, then save\.$/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled();

    await comes(message('m1', '', 'me', { deleted_at: new Date() }));
    // Nor a hint of the key, nor a button: the note says what to do
    expect(field).not.toHaveAccessibleDescription();
    expect(screen.queryByText(/, then save\.$/)).toBeNull();
    expect(screen.queryByText(/Enter saves/)).toBeNull();
    expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Cancel' })).toBeEnabled();
    await userEvent.type(field, '{Control>}{Enter}{/Control}{Enter}');
    expect(update).not.toHaveBeenCalled();
    expect(editField()).toBe(field);
  });

  it('closes the edit of a deleted message once nothing waits in it and no word changed', async () => {
    render(room());
    await addImage(await startEdit('message-m1'));
    await comes(message('m1', '', 'me', { deleted_at: new Date() }));
    await userEvent.click(image() as HTMLElement);
    await waitFor(() => expect(screen.queryByRole('textbox', { name: 'Edit your message' })).toBeNull());
    expect(screen.queryByRole('button', { name: 'Copy the words' })).toBeNull();
  });
});

describe('a message that is deleted while its author edits it', () => {
  const LABEL = 'Your message was deleted. You can copy your words.';
  const deletedMessage = (cuid: string, extra: Partial<ChatMessage> = {}) => message(cuid, '', 'me', { deleted_at: new Date(), ...extra });

  it('keeps the words, to read and to copy, until the member discards them', async () => {
    const user = userEvent.setup();
    const copy = vi.spyOn(navigator.clipboard, 'writeText').mockResolvedValue();
    render(room());
    await write(await startEdit('message-m1'), ', and more');

    await comes(deletedMessage('m1'));

    expect(screen.getByRole('textbox', { name: LABEL })).toHaveValue('Mine, and more');
    expect(screen.getByRole('alert')).toHaveTextContent(LABEL);
    expect(messageField()).toHaveFocus();
    await user.click(screen.getByRole('button', { name: 'Copy the words' }));
    expect(copy).toHaveBeenCalledExactlyOnceWith('Mine, and more');
    await user.click(screen.getByRole('button', { name: 'Discard' }));
    expect(screen.queryByRole('textbox', { name: LABEL })).toBeNull();
    expect(messageField()).toHaveFocus();
  });

  it('says nothing about an edit without a change', async () => {
    render(room());
    await startEdit('message-m1');
    await comes(deletedMessage('m1'));
    expect(screen.queryByRole('textbox', { name: LABEL })).toBeNull();
  });

  it('keeps them for a member who was on another page', async () => {
    const { unmount } = render(room());
    await write(await startEdit('message-m1'), ', and more');
    unmount();

    render(room({ initialMessages: [deletedMessage('m1'), message('m2', 'Mine too')] }));

    expect(screen.getByRole('textbox', { name: LABEL })).toHaveValue('Mine, and more');
    await userEvent.click(screen.getByRole('button', { name: 'Discard' }));
  });

  it('keeps them in the thread of the message', async () => {
    render(room(withThread));
    const panel = await openThread([reply('r1', 'First')]);
    await write(await startEdit('thread-message-r1'), ' changed');

    await comes(deletedMessage('r1', { parent_cuid: 'm1' }));

    expect(within(panel).getByRole('textbox', { name: LABEL })).toHaveValue('First changed');
  });

  it('shows them one time when the message starts the open thread', async () => {
    render(room({ initialMessages: [message('m1', 'Mine', 'me', { reply_count: 1 })] }));
    await write(await startEdit('message-m1'), ', and more');
    const panel = await openThread([reply('r1', 'First')]);

    await comes(deletedMessage('m1', { reply_count: 1 }));

    // The room is under the thread, hidden for the roles
    expect(document.querySelectorAll('#unsent-edit-m1')).toHaveLength(1);
    expect(within(panel).getByRole('textbox', { name: LABEL })).toHaveValue('Mine, and more');
  });
});

describe('the place in the messages (#1582)', () => {
  let layout: ListLayout;
  const perMessage = (height: number) => (list: HTMLElement) => height * list.querySelectorAll('article').length;
  const five = [1, 2, 3, 4, 5].map((n) => message(`m${n + 10}`, `Message ${n}`, 'ada'));
  const older = [1, 2, 3, 4].map((n) => message(`m${n}`, `Older ${n}`, 'ada'));

  beforeEach(() => {
    layout = stubListLayout(perMessage(200), 400);
  });
  afterEach(() => {
    layout.restore();
    window.history.replaceState(null, '', '/');
  });

  const scrollTo = (list: HTMLElement, top: number) => {
    list.scrollTop = top;
    fireEvent.scroll(list);
  };
  const nextFrame = () => act(() => new Promise((resolve) => requestAnimationFrame(() => resolve(undefined))));

  it('"Load older messages" keeps the messages that the member reads when the answer comes', async () => {
    stubMessagePlaces(log, () => 200, 400);
    const page = pending<ReturnType<typeof ok<{ messages: ChatMessage[]; hasMore: boolean }>>>();
    vi.spyOn(chat, 'list').mockReturnValue(page.promise);
    render(room({ initialMessages: five, hasMore: true }));
    scrollTo(log(), 0);
    await userEvent.click(screen.getByRole('button', { name: 'Load older messages' }));
    // The member scrolls while the messages load
    scrollTo(log(), 50);

    await page.end(ok({ messages: older, hasMore: false }));
    await nextFrame();

    // Four messages of 200 px came above
    expect(log().scrollTop).toBe(850);
  });

  it('"Load older messages" keeps the place when almost the whole log was in view', async () => {
    layout.scrollHeight = perMessage(90);
    stubMessagePlaces(log, () => 90, 400);
    vi.spyOn(chat, 'list').mockResolvedValue(ok({ messages: older, hasMore: false }));
    render(room({ initialMessages: five, hasMore: true }));
    scrollTo(log(), 0);
    await userEvent.click(screen.getByRole('button', { name: 'Load older messages' }));
    await nextFrame();
    expect(log().scrollTop).toBe(360);

    // The log is higher now: it does not go to the bottom for it
    layout.resize();

    expect(log().scrollTop).toBe(360);
  });

  it("shows one's own message, wherever the member was reading", async () => {
    vi.spyOn(chat, 'create').mockResolvedValue(ok(message('m20', 'Hello')));
    render(room({ initialMessages: five }));
    scrollTo(log(), 100);

    await userEvent.type(messageField(), 'Hello{Enter}');

    await screen.findByText('Hello');
    expect(log().scrollTop).toBe(1200);
  });

  it('keeps the message of a link in view when another one comes before the first scroll event', async () => {
    window.history.replaceState(null, '', '/#message-m11');
    Element.prototype.scrollIntoView = vi.fn(() => {
      log().scrollTop = 0;
    });
    render(room({ initialMessages: five }));
    await waitFor(() => expect(document.getElementById('message-m11')).toHaveFocus());

    await comes(message('m20', 'News', 'ada'));

    expect(log()).toHaveTextContent('News');
    expect(log().scrollTop).toBe(0);
  });

  it("in a thread, keeps the place of a reader of older replies, and shows one's own reply", async () => {
    render(room(withThread));
    await openThread([1, 2, 3, 4, 5].map((n) => reply(`r${n}`, `Reply ${n}`, 'ada')));
    // The first message scrolls with its replies
    const replies = screen.getByRole('group', { name: 'First message and replies' });
    expect(replies.scrollTop).toBe(1200);
    scrollTo(replies, 100);

    await comes(reply('r6', 'News', 'ada'));
    expect(replies).toHaveTextContent('News');
    expect(replies.scrollTop).toBe(100);

    vi.spyOn(chat, 'create').mockResolvedValue(ok(reply('r7', 'Hello')));
    await userEvent.type(screen.getByRole('textbox', { name: 'Reply in the thread' }), 'Hello{Enter}');
    await waitFor(() => expect(replies).toHaveTextContent('Hello'));
    expect(replies.scrollTop).toBe(1600);
  });
});

describe('the focus after the delete of a message (#1585)', () => {
  const gone = (cuid: string, parent: string | null = null) =>
    ({
      ...message(cuid, '', 'me', { deleted_at: new Date(), parent_cuid: parent }),
      body: null,
      body_html: null,
      author: null,
    }) as ChatMessage;
  // The server answers with the marker of the deleted message
  const deletes = async (id: string) => {
    vi.spyOn(chat, 'delete').mockResolvedValue(ok(undefined));
    vi.spyOn(chat, 'get').mockImplementation(async (_community, _space, cuid) => {
      const isReply = cuid.startsWith('r');
      // The first message of the thread loads again after the delete of a reply
      return ok(!isReply && id.startsWith('thread') ? (withThread.initialMessages[0] as ChatMessage) : gone(cuid, isReply ? 'm1' : null));
    });
    await chooseInMenu('the message by Me', 'Delete', item(id));
    const dialog = await screen.findByRole('dialog', { name: 'Delete this message?' });
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Delete this message?' })).not.toBeInTheDocument());
  };

  it('goes to the next message, then to the one before, and "Message deleted" is said', async () => {
    render(room({ initialMessages: [message('m1', 'One'), message('m2', 'Two'), message('m3', 'Three')] }));

    await deletes('message-m2');
    await waitFor(() => expect(document.getElementById('message-m3')).toHaveFocus());
    await waitFor(() => expect(screen.getByText('Message deleted').closest('[role="status"]')).toBeInTheDocument());

    // The next one is a marker, and the marker of the message in the middle is not a target
    await deletes('message-m3');
    await waitFor(() => expect(document.getElementById('message-m1')).toHaveFocus());
  });

  it('goes to the message field after the last message, or to the messages when there is no field', async () => {
    const { rerender } = render(room({ initialMessages: [message('m1', 'One')] }));
    await deletes('message-m1');
    await waitFor(() => expect(messageField()).toHaveFocus());

    rerender(<div />);
    render(room({ ...readOnly, initialMessages: [message('m1', 'One')] }));
    await deletes('message-m1');
    await waitFor(() => expect(log()).toHaveFocus());
  });

  it('stays in the thread for a reply', async () => {
    render(room(withThread));
    await openThread([reply('r1', 'First answer'), reply('r2', 'Second answer')]);

    await deletes('thread-message-r1');
    await waitFor(() => expect(document.getElementById('thread-message-r2')).toHaveFocus());

    await deletes('thread-message-r2');
    await waitFor(() => expect(document.getElementById('thread-message-m1')).toHaveFocus());
  });

  it('goes back to the button of the menu after "Cancel", and says nothing', async () => {
    render(room());
    const button = menuButton('the message by Me', item('message-m1'));
    await chooseInMenu('the message by Me', 'Delete', item('message-m1'));
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Cancel' }));

    await waitFor(() => expect(button).toHaveFocus());
    expect(screen.queryByText('Message deleted')).not.toBeInTheDocument();
  });

  it('goes to the messages with a finger: the keyboard of a phone stays closed (#1582)', async () => {
    stubPointer('coarse');
    render(room({ initialMessages: [message('m1', 'One')] }));

    await deletes('message-m1');

    await waitFor(() => expect(log()).toHaveFocus());
    vi.unstubAllGlobals();
  });

  const asks = async (id: string) => {
    await chooseInMenu('the message by Me', 'Delete', item(id));
    return screen.findByRole('dialog', { name: 'Delete this message?' });
  };
  const three = { initialMessages: [message('m1', 'One'), message('m2', 'Two'), message('m3', 'Three')] };

  it('says why the server refused, never "Message deleted", and keeps the question', async () => {
    vi.spyOn(chat, 'delete').mockResolvedValue(refused);
    vi.spyOn(chat, 'get').mockResolvedValue(ok(message('m2', 'Two')));
    render(room(three));

    const dialog = await asks('message-m2');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(await screen.findByText('The server refused this')).toBeInTheDocument();
    expect(screen.queryByText('Message deleted')).not.toBeInTheDocument();
    expect(screen.getByRole('dialog', { name: 'Delete this message?' })).toBeInTheDocument();
  });

  it('closes the question when another person deletes the message, and goes to the next message', async () => {
    const remove = vi.spyOn(chat, 'delete');
    render(room(three));
    await asks('message-m2');

    await comes(gone('m2'));

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() => expect(document.getElementById('message-m3')).toHaveFocus());
    expect(await screen.findByText('This message was deleted already')).toBeInTheDocument();
    expect(remove).not.toHaveBeenCalled();
  });

  it('does the same when the server refuses the delete of a message that is gone', async () => {
    vi.spyOn(chat, 'delete').mockResolvedValue({ ok: false, status: 403, message: 'This action is unauthorized.', errors: {} });
    vi.spyOn(chat, 'get').mockResolvedValue(ok(gone('m2')));
    render(room(three));

    const dialog = await asks('message-m2');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() => expect(document.getElementById('message-m3')).toHaveFocus());
    expect(await screen.findByText('This message was deleted already')).toBeInTheDocument();
    expect(screen.queryByText('This action is unauthorized.')).not.toBeInTheDocument();
  });
});

describe('the authors who can be opened (#1586)', () => {
  it('links their names to the member page of the community, also in a message that arrives live', async () => {
    vi.stubGlobal(
      'route',
      (_name: string, params: Record<string, string>) => `/community/${params['communitySlug']}/member/${params['username']}`,
    );
    const by = (name: string, can_open: boolean) => ({
      author: { cuid: name, name, username: name.toLowerCase(), avatar_url: null, can_open },
    });
    vi.spyOn(chat, 'markAsRead').mockResolvedValue(ok(undefined));
    vi.spyOn(chat, 'get').mockResolvedValue(ok(message('m3', 'Live', 'cleo', by('Cleo', true))));
    render(room({ initialMessages: [message('m1', 'Here', 'ada', by('Ada', true)), message('m2', 'Gone', 'bob', by('Bob', false))] }));

    expect(screen.getByRole('link', { name: 'Ada' })).toHaveAttribute('href', '/community/tests/member/ada');
    expect(screen.getByText('Bob')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Bob' })).toBeNull();

    await act(async () =>
      emitSocketEvent('community.c1.space.s1', 'space.message.created', { space_cuid: 's1', message_cuid: 'm3', parent_cuid: null }),
    );
    expect(await screen.findByRole('link', { name: 'Cleo' })).toHaveAttribute('href', '/community/tests/member/cleo');
    vi.unstubAllGlobals();
  });
});
