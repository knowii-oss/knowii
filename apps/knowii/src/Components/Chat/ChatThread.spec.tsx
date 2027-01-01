import { readFileSync } from 'node:fs';
import { StrictMode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ChatMessage, ChatThread } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { dropAndReconnect, emitPresenceHere, emitSocketEvent, emitWhisper, sentWhispers } from '@/test-utils/fake-echo';
import { fakeRouter, goInHistory, visitSamePage } from '@/test-utils/fake-router';
import { stubListLayout } from '@/test-utils/list-layout';
import { stubScreen } from '@/test-utils/pointer';
import { startHistoryMoves } from '@/history-moves';
import { spaceChatBackend } from './chat-backend';
import { ChatRoom } from './ChatRoom';
import type { ChatRoomProps } from './ChatRoom';
import { THREAD_COLUMN_QUERY } from './thread-column';
import { forgetTextsOfClosedSpaces, forgetTextsOfCommunity } from '@/typed-texts';
import { ROOM_HEIGHT } from './use-room-top';
import { chooseInMenu } from '@/test-utils/content-menu';
import { write } from '@/test-utils/write';

/*
 * The thread of a chat (#1582): a column beside the room on a large screen, else a drawer, with the address that follows it
 */

vi.mock('@inertiajs/react', async (original) => ({
  ...(await original<object>()),
  router: (await import('@/test-utils/fake-router')).fakeRouter,
}));

const chat = knowiiApiClient.communities.chat;
const backend = spaceChatBackend('c1', 's1');
const PAGE = '/community/tests/space/general';
const presenceChannel = 'community.c1.space.s1.presence';

const message = (cuid: string, body: string, author = 'ada', extra: Partial<ChatMessage> = {}): ChatMessage =>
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
const reply = (cuid: string, body: string, parent: string, author = 'ada') => message(cuid, body, author, { parent_cuid: parent });

const ok = <T,>(data: T) => ({ ok: true as const, message: '', data });
const refused = (status: number) => ({ ok: false as const, status, message: 'Failed to load the thread.', errors: {} });

const first = message('m1', 'First question', 'me', { reply_count: 1 });
const second = message('m2', 'Second question', 'ada', { reply_count: 1 });
const threads: Record<string, ChatThread> = {
  m1: { message: first, replies: [reply('r11', 'Answer to the first', 'm1', 'me')] },
  m2: { message: second, replies: [reply('r21', 'Answer to the second', 'm2')] },
};

const room = (props: Partial<ChatRoomProps> = {}) => (
  <AppDataProvider>
    <button type="button">Elsewhere</button>
    <ChatRoom
      readers={null}
      communityCuid="c1"
      communitySlug="tests"
      label="Chat of General"
      composerLabel="Message General"
      backend={backend}
      live={{ type: 'space', communityCuid: 'c1', spaceCuid: 's1' }}
      initialMessages={[first, second, message('m3', 'Alone')]}
      hasMore={false}
      firstUnreadCuid={null}
      currentUserCuid="me"
      canWrite
      canReact
      presence={{ channel: null, visible: false, fetchMembers: vi.fn(), showHereNow: false }}
      {...props}
    />
  </AppDataProvider>
);

const column = () => screen.getByRole('region', { name: 'Thread' });
const noColumn = () => expect(screen.queryByRole('region', { name: 'Thread' })).toBeNull();
const drawer = () => screen.getByRole('dialog', { name: 'Thread' });
const roomField = () => screen.getByRole('textbox', { name: 'Message General' });
const replyField = () => screen.getByRole('textbox', { name: 'Reply in the thread' });
const inRoom = (cuid: string) => within(document.getElementById(`message-${cuid}`) as HTMLElement);
const opener = (cuid: string) => inRoom(cuid).getByRole('button', { name: /1 reply/ });
const address = () => `${window.location.pathname}${window.location.search}${window.location.hash}`;

const open = async (cuid: string) => {
  await userEvent.click(opener(cuid));
  await screen.findByRole('log', { name: 'Replies' });
};
// The entry before the page of the room is of another page
const comeFromTheDashboard = () => {
  window.history.pushState({ page: {} }, '', '/dashboard');
  window.history.pushState({ page: {} }, '', PAGE);
};
const goLive = (payload: Record<string, unknown>) =>
  act(async () => emitSocketEvent('community.c1.space.s1', 'space.message.updated', { space_cuid: 's1', ...payload }));
const afterDrawer = () => act(() => new Promise((resolve) => setTimeout(resolve, 50)));
const close = () => userEvent.click(screen.getByRole('button', { name: 'Close the thread' }));

/**
 * The answers of the threads come when the test says so
 */
function slowThreads() {
  const ends: { cuid: string; end: (answer?: ReturnType<typeof refused>) => Promise<void> }[] = [];
  vi.spyOn(chat, 'thread').mockImplementation(
    (_community, _space, cuid) =>
      new Promise((resolve) => ends.push({ cuid, end: (answer) => act(async () => resolve(answer ?? ok(threads[cuid] as ChatThread))) })),
  );
  return ends;
}

// As main.tsx does
startHistoryMoves();

let changeScreen: ReturnType<typeof stubScreen>;

beforeEach(() => {
  changeScreen = stubScreen({ pointer: 'fine', width: 1280 });
  window.history.replaceState({ page: {} }, '', PAGE);
  Element.prototype.scrollIntoView = vi.fn();
  vi.spyOn(chat, 'markAsRead').mockResolvedValue(ok(undefined));
  vi.spyOn(chat, 'thread').mockImplementation((_community, _space, cuid) =>
    Promise.resolve(threads[cuid] ? ok(threads[cuid]) : refused(404)),
  );
});
afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  vi.clearAllMocks();
});

describe('the place of the thread (#1582)', () => {
  it('is a column beside the room from lg up: no dialog, and the room still takes a message', async () => {
    const create = vi.spyOn(chat, 'create').mockResolvedValue(ok(message('m9', 'Hello', 'me')));
    render(room());

    await open('m1');

    expect(screen.queryByRole('dialog')).toBeNull();
    expect(column()).toHaveTextContent('First question');
    expect(column()).toHaveTextContent('Answer to the first');
    expect(screen.getByRole('region', { name: 'Chat of General' })).not.toContainElement(column());
    await write(roomField(), 'Hello');
    await userEvent.keyboard('{Enter}');
    expect(create).toHaveBeenCalledExactlyOnceWith('c1', 's1', { body: 'Hello' }, expect.anything());
    expect(column()).toBeInTheDocument();
  });

  it('is a drawer over the room under lg', async () => {
    changeScreen({ width: 1279 });
    render(room());

    await open('m1');

    expect(drawer()).toHaveTextContent('Answer to the first');
    noColumn();
  });

  it('changes at the breakpoint of the style sheet', () => {
    const styles = readFileSync(`${import.meta.dirname}/../../styles.css`, 'utf8');
    expect(THREAD_COLUMN_QUERY).toBe(`(min-width: ${/--breakpoint-lg: (\d+px);/.exec(styles)?.[1]})`);
  });

  it('keeps the messages at a width that reads well, and the column as wide as it is', async () => {
    render(room());
    await open('m1');

    // jsdom has no layout: the classes are what a test can see
    expect(screen.getByRole('region', { name: 'Chat of General' })).toHaveClass('max-w-3xl', 'min-w-0', 'lg:grow', 'lg:basis-0');
    expect(column()).toHaveClass('w-96', 'shrink-0', ...ROOM_HEIGHT.split(' '));
    expect(column().parentElement).toHaveClass('fill-screen-part', 'lg:flex');
  });

  it('scrolls the first message with the replies, over the reply field', async () => {
    render(room());
    await open('m1');

    const list = within(column()).getByRole('group', { name: 'First message and replies' });
    expect(list).toHaveClass('overflow-y-auto', 'min-h-0', 'grow');
    expect(list).toHaveAttribute('tabindex', '0');
    expect(list).toContainElement(document.getElementById('thread-message-m1'));
    expect(list).toContainElement(document.getElementById('thread-message-r11'));
    expect(list).not.toContainElement(replyField());
    // One row at 320 px
    expect(replyField()).toHaveAttribute('placeholder', 'Reply');
  });

  it('has no accessibility defect as a column', async () => {
    render(room());
    await open('m1');

    const { violations } = await axe.run(document.body, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] });
    expect(violations).toEqual([]);
  });
});

describe('the address follows the open thread (#1582)', () => {
  it('names the thread that opens, then the next one, and none after a close', async () => {
    window.history.replaceState({ page: {} }, '', `${PAGE}#message-m3`);
    render(room());
    const entries = window.history.length;

    await open('m1');
    expect(address()).toBe(`${PAGE}?thread=m1`);
    await open('m2');
    expect(address()).toBe(`${PAGE}?thread=m2`);
    await close();
    expect(address()).toBe(PAGE);
    noColumn();
    await open('m1');
    expect(address()).toBe(`${PAGE}?thread=m1`);

    // One entry for all of them
    expect(window.history.length).toBe(entries + 1);
  });

  it('gives each entry the page of now, for the router', async () => {
    render(room());

    await open('m1');

    expect(fakeRouter.replace).toHaveBeenLastCalledWith({
      url: `${PAGE}?thread=m1`,
      preserveState: true,
      preserveScroll: true,
      preserveFlash: true,
    });
  });

  it('opens the thread of the address at the load of the page, also one that the room does not show', async () => {
    window.history.replaceState({ page: {} }, '', `${PAGE}?thread=m2`);
    render(<StrictMode>{room({ initialMessages: [first] })}</StrictMode>);

    expect(column()).toHaveTextContent('Loading the thread');
    expect(await within(column()).findByText('Answer to the second')).toBeInTheDocument();
    // The page loads: the focus stays where it is
    expect(document.body).toHaveFocus();
    expect(address()).toBe(`${PAGE}?thread=m2`);
  });

  it('"Back" closes the thread and "Forward" opens it again: the page does not start again', async () => {
    render(room());
    const log = screen.getByRole('log', { name: 'Messages' });
    await write(roomField(), 'A draft');
    await open('m1');
    const forOthers = vi.fn();
    window.addEventListener('popstate', forOthers);

    await goInHistory(-1);

    expect(address()).toBe(PAGE);
    noColumn();
    await goInHistory(1);
    expect(address()).toBe(`${PAGE}?thread=m1`);
    expect(await within(column()).findByText('Answer to the first')).toBeInTheDocument();
    // The listener of Inertia starts the page again: it does not hear this one
    expect(forOthers).not.toHaveBeenCalled();
    expect(screen.getByRole('log', { name: 'Messages' })).toBe(log);
    expect(roomField()).toHaveValue('A draft');
    expect(fakeRouter.visit).not.toHaveBeenCalled();
    window.removeEventListener('popstate', forOthers);
  });

  it('adds an entry again for a thread that opens after "Back": the next "Back" does not leave the space', async () => {
    comeFromTheDashboard();
    render(room());
    await open('m1');
    await goInHistory(-1);

    await open('m2');
    await goInHistory(-1);

    expect(address()).toBe(PAGE);
    noColumn();
  });

  it('adds an entry again after a link to the page of the room: "Back" does not open the thread of before the link', async () => {
    comeFromTheDashboard();
    render(room());
    await open('m1');
    await visitSamePage(PAGE);

    await open('m2');
    await goInHistory(-1);

    expect(address()).toBe(PAGE);
    noColumn();
  });

  it('"Back" does not go to the message of the link that the page opened with', async () => {
    window.history.replaceState({ page: {} }, '', `${PAGE}#message-m2`);
    render(room());
    await waitFor(() => expect(document.getElementById('message-m2')).toHaveFocus());
    await open('m1');

    await goInHistory(-1);
    await afterDrawer();

    expect(address()).toBe(`${PAGE}#message-m2`);
    expect(opener('m1')).toHaveFocus();
  });

  it('gives a page to an entry that has none, without a question to the server', async () => {
    window.history.replaceState(null, '', PAGE);
    render(room());
    window.history.pushState({ page: {} }, '', `${PAGE}?thread=m1`);
    fakeRouter.replace.mockClear();

    await goInHistory(-1);

    expect(fakeRouter.replace).toHaveBeenCalledOnce();
    expect(fakeRouter.decryptHistory).not.toHaveBeenCalled();
    expect(fakeRouter.visit).not.toHaveBeenCalled();
  });

  it.each([
    ['readable', () => Promise.resolve({})],
    ['cleared', () => Promise.reject(new Error('Unable to decrypt history'))],
  ])('writes nothing and asks nothing for another page that came while the history was read: %s', async (_case, end) => {
    let finish: () => void = () => undefined;
    fakeRouter.decryptHistory.mockReturnValueOnce(new Promise<void>((resolve) => (finish = resolve)).then(end));
    render(room());
    await open('m1');
    await goInHistory(-1);
    fakeRouter.replace.mockClear();
    window.history.pushState({ page: {} }, '', '/dashboard');

    await act(async () => finish());

    expect(fakeRouter.replace).not.toHaveBeenCalled();
    expect(fakeRouter.visit).not.toHaveBeenCalled();
  });

  it('keeps the thread that the member opened while the server was asked for the page', async () => {
    fakeRouter.decryptHistory.mockRejectedValueOnce(new Error('Unable to decrypt history'));
    render(room());
    await open('m1');
    await goInHistory(-1);
    const visit = fakeRouter.visit.mock.calls[0] as unknown as [string, { onSuccess: () => void }];
    await open('m2');

    // The answer has the address of its request
    window.history.replaceState({ page: {} }, '', PAGE);
    act(() => visit[1].onSuccess());

    expect(address()).toBe(`${PAGE}?thread=m2`);
    expect(column()).toHaveTextContent('Answer to the second');
  });

  it('goes to the message of a link in the page', async () => {
    render(room());
    await act(async () => {
      window.location.hash = 'message-m2';
      await new Promise((resolve) => setTimeout(resolve, 20));
    });

    await waitFor(() => expect(document.getElementById('message-m2')).toHaveFocus());
  });

  it('goes to the message that the address of an email names, and the next address does not name it any more (#1393)', async () => {
    window.history.replaceState({ page: {} }, '', `${PAGE}?message=m2`);
    render(room());

    await waitFor(() => expect(document.getElementById('message-m2')).toHaveFocus());
    await open('m1');
    expect(address()).toBe(`${PAGE}?thread=m1`);
  });

  it('leaves the address alone when the server answers after the room is gone', async () => {
    fakeRouter.decryptHistory.mockRejectedValueOnce(new Error('Unable to decrypt history'));
    const { unmount } = render(room());
    await open('m1');
    await goInHistory(-1);
    const visit = fakeRouter.visit.mock.calls[0] as unknown as [string, { onSuccess: () => void }];
    await open('m2');
    window.history.replaceState({ page: {} }, '', PAGE);
    unmount();

    act(() => visit[1].onSuccess());

    expect(address()).toBe(PAGE);
  });

  it('hears no address any more once the page of the room is gone', async () => {
    const { unmount } = render(room());
    unmount();
    fakeRouter.on.mock.results.forEach(({ value }) => expect(value).toHaveBeenCalledOnce());
    fakeRouter.replace.mockClear();
    vi.mocked(chat.thread).mockClear();

    act(() => {
      window.history.pushState(null, '', `${PAGE}?thread=m1`);
      window.dispatchEvent(new HashChangeEvent('hashchange'));
    });
    await visitSamePage(`${PAGE}?thread=m2`);

    expect(fakeRouter.replace).not.toHaveBeenCalled();
    expect(chat.thread).not.toHaveBeenCalled();
  });

  it('does not load again a thread that shows', async () => {
    render(room());
    await open('m1');

    await visitSamePage(`${PAGE}?thread=m1&from=mail`);

    expect(chat.thread).toHaveBeenCalledOnce();
    expect(column()).toHaveTextContent('Answer to the first');
  });

  it('"Back" to another page is for the router', async () => {
    window.history.replaceState({ page: {} }, '', '/dashboard');
    window.history.pushState({ page: {} }, '', PAGE);
    render(room());
    const forOthers = vi.fn();
    window.addEventListener('popstate', forOthers);

    await goInHistory(-1);

    expect(address()).toBe('/dashboard');
    expect(forOthers).toHaveBeenCalledOnce();
    window.removeEventListener('popstate', forOthers);
  });

  it('asks the server for the page after "Back" when the history of the tab was cleared', async () => {
    fakeRouter.decryptHistory.mockRejectedValueOnce(new Error('Unable to decrypt history'));
    render(room());
    await open('m1');
    fakeRouter.replace.mockClear();

    await goInHistory(-1);

    expect(fakeRouter.visit).toHaveBeenCalledExactlyOnceWith(
      `${window.location.origin}${PAGE}`,
      expect.objectContaining({ preserveState: true, preserveScroll: true, replace: true }),
    );
    expect(fakeRouter.replace).not.toHaveBeenCalled();
  });

  it('stops the visit to another page that "Back" takes back, not the reloads of this page', async () => {
    render(room());
    await open('m1');

    await goInHistory(-1);

    expect(fakeRouter.cancelAll).toHaveBeenCalledExactlyOnceWith({ async: false });
  });

  it('a link to the page of the room closes the thread, and a link to a thread opens it', async () => {
    render(room());
    await open('m1');

    await visitSamePage(PAGE);
    noColumn();
    expect(address()).toBe(PAGE);

    await visitSamePage(`${PAGE}?thread=m2#message-r21`);
    expect(await within(column()).findByText('Answer to the second')).toBeInTheDocument();
    await waitFor(() => expect(document.getElementById('thread-message-r21')).toHaveFocus());
  });

  it('a notification about a message of the room closes the thread, and the message gets the focus', async () => {
    render(room());
    await open('m1');

    // As the notifications panel does
    act(() => {
      window.history.pushState(null, '', `${PAGE}#message-m2`);
      window.dispatchEvent(new HashChangeEvent('hashchange'));
    });

    noColumn();
    await waitFor(() => expect(document.getElementById('message-m2')).toHaveFocus());
    expect(window.history.state).not.toBeNull();
  });

  it('means nothing in a conversation, which has no threads', async () => {
    window.history.replaceState({ page: {} }, '', `${PAGE}?thread=m1`);
    const { thread: _none, ...withoutThreads } = backend;
    render(room({ backend: withoutThreads }));

    noColumn();
    expect(chat.thread).not.toHaveBeenCalled();
    expect(screen.queryByRole('button', { name: /1 reply/ })).toBeNull();
    // A link to a message of it works
    act(() => {
      window.history.pushState(null, '', `${PAGE}#message-m2`);
      window.dispatchEvent(new HashChangeEvent('hashchange'));
    });
    await waitFor(() => expect(document.getElementById('message-m2')).toHaveFocus());
    // It fills the width that its page gives it
    expect(screen.getByRole('region', { name: 'Chat of General' })).not.toHaveClass('max-w-3xl');
  });
});

describe('a thread that cannot show (#1582)', () => {
  it.each([403, 404, 422])('says that it is not available when the server answers %i, with a way back', async (status) => {
    vi.spyOn(chat, 'thread').mockResolvedValue(refused(status));
    window.history.replaceState({ page: {} }, '', `${PAGE}?thread=gone`);
    render(room());

    const alert = await within(column()).findByRole('alert');
    expect(alert).toHaveTextContent('This thread is not available');
    expect(within(column()).queryByRole('textbox')).toBeNull();
    expect(address()).toBe(`${PAGE}?thread=gone`);

    await userEvent.click(within(alert).getByRole('button', { name: 'Back to the chat' }));
    noColumn();
    expect(address()).toBe(PAGE);
  });

  it('hides the first message, also when the room still shows it', async () => {
    vi.spyOn(chat, 'thread').mockResolvedValue(refused(404));
    render(room());
    await userEvent.click(opener('m1'));

    await within(column()).findByText('This thread is not available');
    expect(column()).not.toHaveTextContent('First question');

    // Also when its first message changes
    vi.spyOn(chat, 'get').mockResolvedValue(ok({ ...first, body_html: '<p>Changed question</p>' }));
    await goLive({ message_cuid: 'm1' });
    expect(document.getElementById('message-m1')).toHaveTextContent('Changed question');
    expect(column()).toHaveTextContent('This thread is not available');
    expect(column()).not.toHaveTextContent('Changed question');
  });

  it.each([0, 500])('can load again after a failure (%i)', async (status) => {
    vi.spyOn(chat, 'thread').mockResolvedValueOnce(refused(status));
    render(room());
    await userEvent.click(opener('m1'));
    expect(await within(column()).findByRole('alert')).toHaveTextContent('The thread did not load.');
    expect(column()).not.toHaveTextContent('Loading');
    await write(replyField(), 'A reply');

    await userEvent.click(within(column()).getByRole('button', { name: 'Try again' }));

    expect(await within(column()).findByText('Answer to the first')).toBeInTheDocument();
    expect(within(column()).queryByRole('alert')).toBeNull();
    expect(replyField()).toHaveValue('A reply');
  });

  it('loads again when the member presses its button in the room', async () => {
    vi.spyOn(chat, 'thread').mockResolvedValueOnce(refused(500));
    render(room());
    await userEvent.click(opener('m1'));
    await within(column()).findByRole('alert');

    await userEvent.click(opener('m1'));

    expect(await within(column()).findByText('Answer to the first')).toBeInTheDocument();
  });

  it('shows the reply that was not sent, to read and to copy, when its first message is deleted', async () => {
    render(room());
    await open('m1');
    expect(screen.queryByLabelText(/^Your reply was not sent/)).toBeNull();
    await write(replyField(), 'Long words');
    vi.spyOn(chat, 'get').mockResolvedValue(
      ok({ ...first, body: null, body_html: null, deleted_at: new Date() } as unknown as ChatMessage),
    );

    await goLive({ message_cuid: 'm1' });

    expect(screen.queryByRole('textbox', { name: 'Reply in the thread' })).toBeNull();
    const kept = within(column()).getByLabelText('Your reply was not sent. You can copy it.');
    expect(kept).toHaveValue('Long words');
    expect(kept).toHaveAttribute('readonly');
    expect(within(column()).queryByRole('button', { name: 'Send' })).toBeNull();
    const user = userEvent.setup();
    const copy = vi.spyOn(navigator.clipboard, 'writeText').mockResolvedValueOnce().mockRejectedValueOnce(new Error('refused'));
    const button = within(column()).getByRole('button', { name: 'Copy the reply' });
    await user.click(button);
    expect(copy).toHaveBeenLastCalledWith('Long words');
    // The browser can refuse: the text is there to select
    await user.click(button);
    expect(copy).toHaveBeenCalledTimes(2);
    expect(kept).toHaveValue('Long words');
  });

  it('of a deleted message keeps its replies, and says that nobody can reply', async () => {
    const deleted = { ...first, body: null, body_html: null, author: null, deleted_at: new Date() } as unknown as ChatMessage;
    vi.spyOn(chat, 'thread').mockResolvedValue(ok({ message: deleted, replies: threads['m1']?.replies ?? [] }));
    window.history.replaceState({ page: {} }, '', `${PAGE}?thread=m1`);
    render(room({ initialMessages: [deleted] }));

    expect(await within(column()).findByText('Answer to the first')).toBeInTheDocument();
    expect(column()).toHaveTextContent('This message was deleted.');
    expect(column()).toHaveTextContent('The first message was deleted. Nobody can reply in this thread.');
    expect(within(column()).queryByRole('textbox')).toBeNull();
    expect(within(column()).queryByText(/^Your reply was not sent/)).toBeNull();
  });
});

describe('the text of a reply belongs to its thread, and is never lost (#1582)', () => {
  it('is not in another thread, and is back in its own one', async () => {
    render(room());
    await open('m1');
    await write(replyField(), 'For the first');

    await open('m2');
    expect(replyField()).toHaveValue('');
    await write(replyField(), 'For the second');

    await open('m1');
    expect(replyField()).toHaveValue('For the first');
    await close();
    await open('m2');
    expect(replyField()).toHaveValue('For the second');
  });

  it('stays, with the focus, when the window crosses the width of the column, both ways', async () => {
    render(room());
    await open('m1');
    await write(replyField(), 'A reply');

    changeScreen({ width: 1279 });
    expect(within(drawer()).getByRole('textbox', { name: 'Reply in the thread' })).toHaveValue('A reply');
    await waitFor(() => expect(replyField()).toHaveFocus());
    // The new field has the caret after the text
    await userEvent.keyboard(' goes');

    changeScreen({ width: 1280 });
    expect(within(column()).getByRole('textbox', { name: 'Reply in the thread' })).toHaveValue('A reply goes');
    // The drawer gives the focus back to the button in the room a little after it went away: not here
    await afterDrawer();
    expect(replyField()).toHaveFocus();
    await userEvent.keyboard(' on');
    expect(replyField()).toHaveValue('A reply goes on');
  });

  it('leaves the focus in the thread, on its title, when it was on another part of the drawer', async () => {
    changeScreen({ width: 1279 });
    render(room());
    await open('m1');
    await userEvent.click(within(drawer()).getByText('Answer to the first'));
    act(() => screen.getByRole('button', { name: 'Close the thread' }).focus());

    changeScreen({ width: 1280 });
    await afterDrawer();

    expect(within(column()).getByRole('heading', { name: 'Thread' })).toHaveFocus();
  });

  it('of an edit stays too, when the window changes and when another thread opens', async () => {
    render(room());
    await open('m1');
    const edit = () => screen.getByRole('textbox', { name: 'Edit your message' });
    const start = () => chooseInMenu('the message by Me', 'Edit', within(document.getElementById('thread-message-r11') as HTMLElement));
    await start();
    await write(edit(), ', changed');

    changeScreen({ width: 1279 });
    expect(edit()).toHaveValue('Answer to the first, changed');
    changeScreen({ width: 1280 });
    expect(edit()).toHaveValue('Answer to the first, changed');

    await open('m2');
    expect(screen.queryByRole('textbox', { name: 'Edit your message' })).toBeNull();
    await open('m1');
    await start();
    expect(edit()).toHaveValue('Answer to the first, changed');
  });

  it('of the room, of a thread and of an edit is back when the page comes back', async () => {
    const { unmount } = render(room());
    await write(roomField(), 'A message');
    await open('m1');
    await write(replyField(), 'A reply');
    unmount();

    // The address names the thread still
    const { unmount: leave } = render(room());
    expect(roomField()).toHaveValue('A message');
    await waitFor(() => expect(replyField()).toHaveValue('A reply'));
    leave();

    // Another account, another room
    render(room({ currentUserCuid: 'ada' }));
    expect(roomField()).toHaveValue('');
  });

  it('that is sent goes away also when its thread closed meanwhile, and what came after it stays', async () => {
    let answer: () => void = () => undefined;
    const sent = reply('r12', 'One', 'm1', 'me');
    vi.spyOn(chat, 'create').mockReturnValue(new Promise((resolve) => (answer = () => resolve(ok(sent)))));
    vi.spyOn(chat, 'get').mockResolvedValue(ok(first));
    render(room());
    await open('m1');
    await write(replyField(), 'One');
    await userEvent.keyboard('{Enter}');
    await open('m2');
    await write(replyField(), 'For the second');
    await open('m1');
    await write(replyField(), ' two');

    await act(async () => answer());

    expect(replyField()).toHaveValue('two');
    await open('m2');
    expect(replyField()).toHaveValue('For the second');
  });
});

describe('only the last opened thread shows (#1582)', () => {
  it('a late answer of another thread changes nothing', async () => {
    const answers = slowThreads();
    render(room());
    await userEvent.click(opener('m1'));
    await userEvent.click(opener('m2'));
    await write(replyField(), 'For the second');
    await answers[1]?.end();
    expect(column()).toHaveTextContent('Answer to the second');

    await answers[0]?.end();

    expect(answers.map(({ cuid }) => cuid)).toEqual(['m1', 'm2']);
    expect(column()).toHaveTextContent('Second question');
    expect(column()).not.toHaveTextContent('Answer to the first');
    expect(replyField()).toHaveValue('For the second');
    expect(address()).toBe(`${PAGE}?thread=m2`);
  });

  it.each([undefined, refused(404), refused(500)])('an answer after the close opens nothing', async (answer) => {
    const answers = slowThreads();
    render(room());
    await userEvent.click(opener('m1'));
    await close();

    await answers[0]?.end(answer);

    noColumn();
    expect(address()).toBe(PAGE);
  });

  it('another thread opens at its newest reply, also when the member read older ones in the thread before', async () => {
    const layout = stubListLayout(1000, 400);
    render(room());
    await open('m1');
    const replies = () => screen.getByRole('group', { name: 'First message and replies' });
    replies().scrollTop = 100;
    fireEvent.scroll(replies());

    await open('m2');

    expect(replies().scrollTop).toBe(1000);
    layout.restore();
  });

  it('keeps the replies on the screen while it loads again, and when that fails', async () => {
    render(room());
    await open('m1');
    const answers = slowThreads();

    await visitSamePage(`${PAGE}?thread=m1#message-r11`);
    expect(column()).toHaveTextContent('Answer to the first');

    await answers[0]?.end(refused(500));
    expect(within(column()).getByRole('alert')).toHaveTextContent('The thread did not load.');
    expect(column()).toHaveTextContent('Answer to the first');
  });

  it('loads again after a lost connection, with the replies of that time', async () => {
    vi.spyOn(chat, 'list').mockResolvedValue(ok({ messages: [first, second, message('m3', 'Alone')], hasMore: false }));
    render(room());
    await act(async () => dropAndReconnect('community.c1.space.s1'));
    expect(chat.thread).not.toHaveBeenCalled();
    await open('m1');
    vi.mocked(chat.thread).mockResolvedValue(
      ok({ message: { ...first, reply_count: 2 }, replies: [...(threads['m1']?.replies ?? []), reply('r12', 'Meanwhile', 'm1')] }),
    );

    await act(async () => dropAndReconnect('community.c1.space.s1'));

    expect(column()).toHaveTextContent('Meanwhile');
    expect(within(column()).getByText('2 replies')).toBeInTheDocument();
    // The tab is visible: the member read the missed reply (#1393)
    expect(vi.mocked(chat.markAsRead).mock.calls.at(-1)).toEqual(['c1', 's1', 'r12']);
  });

  it('keeps a reply that comes while it loads: the answer of the server can be older', async () => {
    const answers = slowThreads();
    render(room());
    await userEvent.click(opener('m1'));
    vi.spyOn(chat, 'get').mockImplementation((_community, _space, cuid) =>
      Promise.resolve(ok(cuid === 'm1' ? { ...first, reply_count: 2 } : reply('r12', 'Just now', 'm1'))),
    );
    await goLive({ message_cuid: 'r12', parent_cuid: 'm1' });

    await answers[0]?.end();

    expect(within(column()).getByText('2 replies')).toBeInTheDocument();
    expect(within(screen.getByRole('log', { name: 'Replies' })).getAllByRole('listitem')).toHaveLength(2);
    expect(column()).toHaveTextContent('Just now');
  });

  it('a live reply goes to its own thread', async () => {
    render(room());
    await open('m2');
    vi.spyOn(chat, 'get').mockImplementation((_community, _space, cuid) =>
      Promise.resolve(ok(cuid === 'm1' ? { ...first, reply_count: 2 } : reply('r12', 'News of the first', 'm1'))),
    );

    await act(async () =>
      emitSocketEvent('community.c1.space.s1', 'space.message.created', { space_cuid: 's1', message_cuid: 'r12', parent_cuid: 'm1' }),
    );

    expect(document.getElementById('message-m1')).toHaveTextContent('2 replies');
    expect(column()).not.toHaveTextContent('News of the first');
    expect(within(column()).getByText('1 reply')).toBeInTheDocument();
  });

  it('a reply in an old thread does not put its first message above a gap of the log', async () => {
    const old = message('m0', 'Very old', 'ada', { reply_count: 1 });
    vi.spyOn(chat, 'thread').mockResolvedValue(ok({ message: old, replies: [] }));
    vi.spyOn(chat, 'create').mockResolvedValue(ok(reply('r1', 'Hello', 'm0', 'me')));
    vi.spyOn(chat, 'get').mockResolvedValue(ok({ ...old, reply_count: 2 }));
    window.history.replaceState({ page: {} }, '', `${PAGE}?thread=m0`);
    render(room({ hasMore: true }));
    await screen.findByRole('log', { name: 'Replies' });

    await write(replyField(), 'Hello');
    await userEvent.keyboard('{Enter}');

    expect(await within(column()).findByText('2 replies')).toBeInTheDocument();
    expect(screen.getByRole('log', { name: 'Messages' })).not.toHaveTextContent('Very old');
  });
});

describe('the focus of a thread (#1582)', () => {
  it('goes to the reply field, with the caret at the end of its text', async () => {
    render(room());
    await open('m1');
    expect(replyField()).toHaveFocus();
    await write(replyField(), 'One');
    await userEvent.click(roomField());

    // The button of the open thread leads to it again
    await userEvent.click(opener('m1'));
    expect(replyField()).toHaveFocus();
    await userEvent.keyboard(' two');
    expect(replyField()).toHaveValue('One two');
    expect(chat.thread).toHaveBeenCalledOnce();
  });

  it('goes to the reply field in the drawer too', async () => {
    changeScreen({ width: 1279 });
    render(room());
    await open('m1');
    await waitFor(() => expect(replyField()).toHaveFocus());
  });

  it('goes to the button that closes the column with a finger, so the keyboard of a tablet stays closed', async () => {
    changeScreen({ pointer: 'coarse' });
    render(room());
    await open('m1');

    expect(screen.getByRole('button', { name: 'Close the thread' })).toHaveFocus();
  });

  it('stays out of the reply field of the drawer with a finger, so the keyboard of a phone stays closed', async () => {
    changeScreen({ pointer: 'coarse', width: 360 });
    render(room());
    await open('m1');

    await waitFor(() => expect(drawer()).toContainElement(document.activeElement as HTMLElement));
    expect(replyField()).not.toHaveFocus();
  });

  it.each([
    ['the whole column in view, with its buttons', 700, 'column'],
    ['the field in view in a window that is lower than the column', 500, 'thread-composer'],
  ])('brings %s, with one scroll', async (_case, windowHeight, expected) => {
    vi.stubGlobal('innerHeight', windowHeight);
    vi.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockReturnValue(560);
    const seen: string[] = [];
    Element.prototype.scrollIntoView = vi.fn(function (this: Element) {
      seen.push(this.hasAttribute('data-thread-column') ? 'column' : this.id);
    });
    render(room());
    await open('m1');

    expect(replyField()).toHaveFocus();
    expect(seen).toEqual([expected]);
  });

  it('goes to the title without the right to write', async () => {
    render(room({ canWrite: false }));
    await open('m1');

    expect(within(column()).getByRole('heading', { name: 'Thread' })).toHaveFocus();
  });

  it('does not move when the window crosses the width of the column and it is in the room', async () => {
    changeScreen({ width: 1280 });
    render(room());
    await open('m1');
    await userEvent.click(roomField());
    changeScreen({ width: 1400 });
    expect(roomField()).toHaveFocus();
  });

  it('comes back to the button that opened the thread', async () => {
    render(room());
    await open('m1');
    await close();
    expect(opener('m1')).toHaveFocus();

    const replyInThread = inRoom('m3').getByRole('button', { name: /in a thread$/ });
    await userEvent.click(replyInThread);
    await goInHistory(-1);
    expect(replyInThread).toHaveFocus();
  });

  it('goes to the message of the thread when a link opened it, else to the messages', async () => {
    window.history.replaceState({ page: {} }, '', `${PAGE}?thread=m1`);
    const { unmount } = render(room());
    await screen.findByRole('log', { name: 'Replies' });
    await close();
    expect(document.getElementById('message-m1')).toHaveFocus();
    unmount();

    window.history.replaceState({ page: {} }, '', `${PAGE}?thread=m1`);
    render(room({ initialMessages: [second] }));
    await screen.findByRole('log', { name: 'Replies' });
    await close();
    expect(screen.getByRole('log', { name: 'Messages' })).toHaveFocus();
  });

  it('goes to the messages when the member scrolled away from the message of the thread: the log keeps its place', async () => {
    render(room());
    await open('m1');
    const log = screen.getByRole('log', { name: 'Messages' });
    const rect = (top: number, height: number) => new DOMRect(0, top, 100, height);
    log.getBoundingClientRect = () => rect(100, 400);
    opener('m1').getBoundingClientRect = () => rect(-200, 20);
    (document.getElementById('message-m1') as HTMLElement).getBoundingClientRect = () => rect(-260, 90);

    await close();

    expect(log).toHaveFocus();
  });

  it('leaves a focus in the room where it is when the thread closes with "Back"', async () => {
    render(room());
    await open('m1');
    await userEvent.click(roomField());

    await goInHistory(-1);

    noColumn();
    expect(roomField()).toHaveFocus();
  });

  it('comes back to the message after the drawer of a page that loaded with it', async () => {
    changeScreen({ width: 800 });
    window.history.replaceState({ page: {} }, '', `${PAGE}?thread=m1`);
    render(room());
    await screen.findByRole('log', { name: 'Replies' });

    await userEvent.keyboard('{Escape}');

    await waitFor(() => expect(document.getElementById('message-m1')).toHaveFocus());
  });

  it('stays in the reply field when the save of an edit in the room ends', async () => {
    let answer: () => void = () => undefined;
    vi.spyOn(chat, 'update').mockReturnValue(new Promise((resolve) => (answer = () => resolve(ok({ ...first, body: 'First question!' })))));
    render(room());
    await open('m2');
    await chooseInMenu('the message by Me', 'Edit', inRoom('m1'));
    await userEvent.keyboard('!{Enter}');
    await userEvent.click(replyField());

    await act(async () => answer());

    await waitFor(() => expect(screen.queryByRole('textbox', { name: 'Edit your message' })).toBeNull());
    expect(replyField()).toHaveFocus();
  });
});

describe('Escape and the column (#1582)', () => {
  it('closes it when the focus is in it', async () => {
    render(room());
    await open('m1');

    await userEvent.keyboard('{Escape}');

    noColumn();
    expect(address()).toBe(PAGE);
    expect(opener('m1')).toHaveFocus();
  });

  it('does not close it from the room', async () => {
    render(room());
    await open('m1');
    await userEvent.click(roomField());

    await userEvent.keyboard('{Escape}');

    expect(column()).toBeInTheDocument();
  });

  it('ends an edit in it, and leaves it open', async () => {
    render(room());
    await open('m1');
    await chooseInMenu('the message by Me', 'Edit', within(document.getElementById('thread-message-r11') as HTMLElement));

    await userEvent.keyboard('{Escape}');

    expect(screen.queryByRole('textbox', { name: 'Edit your message' })).toBeNull();
    expect(column()).toBeInTheDocument();
  });

  it('closes an open list of mentions, not the thread', async () => {
    vi.spyOn(knowiiApiClient.communities.members, 'search').mockResolvedValue({
      ok: true,
      message: '',
      data: [{ cuid: 'ada', username: 'ada', name: 'Ada Lovelace' }],
    });
    render(room());
    await open('m1');
    await userEvent.type(replyField(), '@ad');
    await screen.findByRole('option', { name: /ada/ });

    await userEvent.keyboard('{Escape}');

    expect(screen.queryByRole('option')).toBeNull();
    expect(column()).toBeInTheDocument();
  });

  it('closes the emoji picker of a reply, not the thread', async () => {
    render(room());
    await open('m1');
    await userEvent.click(
      within(document.getElementById('thread-message-r11') as HTMLElement).getByRole('button', { name: /^Add a reaction/ }),
    );
    const picker = await screen.findByRole('dialog');

    await userEvent.keyboard('{Escape}');

    await waitFor(() => expect(picker).not.toBeInTheDocument());
    expect(column()).toBeInTheDocument();
  });

  it('is not for the column when it closes a dialog of a reply, which is outside the column in the page', async () => {
    const liked = { ...reply('r11', 'Liked', 'm1'), reactions: [{ emoji: '👍', count: 1, reacted: false }] } as ChatMessage;
    vi.spyOn(chat, 'thread').mockResolvedValue(ok({ message: first, replies: [liked] }));
    vi.spyOn(knowiiApiClient.communities.reactions, 'whoReacted').mockResolvedValue(ok([]));
    render(room());
    await open('m1');
    await chooseInMenu('the message by Ada', 'See who reacted', within(document.getElementById('thread-message-r11') as HTMLElement));
    const dialog = await screen.findByRole('dialog', { name: 'Reactions' });
    await waitFor(() => expect(dialog).toContainElement(document.activeElement as HTMLElement));

    await userEvent.keyboard('{Escape}');

    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Reactions' })).toBeNull());
    // The dialog gives the page behind it back a moment after it is gone
    expect(await screen.findByRole('region', { name: 'Thread' })).toBeInTheDocument();
  });
});

describe('the edit of another reply (#1582)', () => {
  it('takes the focus, with the text of that reply', async () => {
    vi.spyOn(chat, 'thread').mockResolvedValue(
      ok({ message: first, replies: [reply('r11', 'One', 'm1', 'me'), reply('r12', 'Two', 'm1', 'me')] }),
    );
    render(room());
    await open('m1');
    const edit = (cuid: string) =>
      chooseInMenu('the message by Me', 'Edit', within(document.getElementById(`thread-message-${cuid}`) as HTMLElement));
    await edit('r11');

    await edit('r12');

    const field = screen.getByRole('textbox', { name: 'Edit your message' });
    expect(field).toHaveValue('Two');
    expect(field).toHaveFocus();
  });
});

describe('the edit of the first message of a thread (#1582)', () => {
  it('opens one form, in the place where the member pressed "Edit"', async () => {
    render(room());
    await open('m1');

    await chooseInMenu('the message by Me', 'Edit', inRoom('m1'));
    expect(screen.getAllByRole('textbox', { name: 'Edit your message' })).toHaveLength(1);
    expect(screen.getByRole('region', { name: 'Chat of General' })).toContainElement(
      screen.getByRole('textbox', { name: 'Edit your message' }),
    );
    expect(replyField()).toBeInTheDocument();
    await userEvent.type(screen.getByRole('textbox', { name: 'Edit your message' }), '?');

    // The same edit goes on in the thread, with its text
    await chooseInMenu('the message by Me', 'Edit', within(document.getElementById('thread-message-m1') as HTMLElement));
    const form = screen.getByRole('textbox', { name: 'Edit your message' });
    expect(column()).toContainElement(form);
    expect(form).toHaveValue('First question?');
    expect(roomField()).toBeInTheDocument();
  });
});

describe('the room beside a thread (#1582)', () => {
  it('keeps its place when the member replies in the thread, and goes to the bottom for a message of the room', async () => {
    const layout = stubListLayout(1000, 400);
    vi.spyOn(chat, 'create').mockResolvedValue(ok(reply('r12', 'Hello', 'm1', 'me')));
    vi.spyOn(chat, 'get').mockResolvedValue(ok({ ...first, reply_count: 2 }));
    render(room());
    await open('m1');
    const log = screen.getByRole('log', { name: 'Messages' });
    log.scrollTop = 100;
    fireEvent.scroll(log);

    await write(replyField(), 'Hello');
    await userEvent.keyboard('{Enter}');
    await waitFor(() => expect(document.getElementById('message-m1')).toHaveTextContent('2 replies'));
    expect(log.scrollTop).toBe(100);

    vi.spyOn(chat, 'create').mockResolvedValue(ok(message('m9', 'In the room', 'me')));
    await write(roomField(), 'In the room');
    await userEvent.keyboard('{Enter}');
    await waitFor(() => expect(log.scrollTop).toBe(1000));
    layout.restore();
  });

  it('keeps the message of the thread in view when the column makes the log narrower', async () => {
    const layout = stubListLayout(1000, 400);
    render(room());
    const log = screen.getByRole('log', { name: 'Messages' });
    log.scrollTop = 600;
    fireEvent.scroll(log);
    // The messages take more lines in the narrower log: the first one goes over its top edge
    log.getBoundingClientRect = () => new DOMRect(0, 0, 100, 400);
    (document.getElementById('message-m1') as HTMLElement).getBoundingClientRect = () => new DOMRect(0, -150, 100, 90);
    layout.scrollHeight = 1400;

    await open('m1');

    // From the bottom (1400), 150 px up. It stays in view when the browser says the new size
    expect(log.scrollTop).toBe(1250);
    layout.resize();
    expect(log.scrollTop).toBe(1250);
    // The reader was at the bottom: the next message shows
    vi.spyOn(chat, 'get').mockResolvedValue(ok(message('m9', 'News')));
    await act(async () =>
      emitSocketEvent('community.c1.space.s1', 'space.message.created', { space_cuid: 's1', message_cuid: 'm9', parent_cuid: null }),
    );
    expect(log.scrollTop).toBe(1400);
    layout.restore();
  });

  it('does not move under a drawer: its width does not change', async () => {
    changeScreen({ width: 1279 });
    const layout = stubListLayout(1000, 400);
    render(room());
    const log = screen.getByRole('log', { name: 'Messages' });
    // Near the bottom
    log.scrollTop = 550;
    fireEvent.scroll(log);

    await open('m1');

    expect(log.scrollTop).toBe(550);
    layout.restore();
  });

  it('says that the member does not type any more in the thread that they left', async () => {
    const me = { cuid: 'me', name: 'Me', username: 'me', avatar_url: null };
    const ada = { cuid: 'ada', name: 'Ada', username: 'ada', avatar_url: null };
    window.history.replaceState({ page: {} }, '', `${PAGE}?thread=m1`);
    // The room does not hold the first message of the thread
    render(
      room({
        initialMessages: [second],
        hasMore: true,
        presence: { channel: presenceChannel, visible: true, fetchMembers: vi.fn(), showHereNow: false },
      }),
    );
    act(() => emitPresenceHere(presenceChannel, [me, ada]));
    await screen.findByRole('log', { name: 'Replies' });
    act(() => emitWhisper(presenceChannel, 'typing', { scope: 'm1', typing: true }, 'ada'));
    expect(within(column()).getByText('is typing…')).toBeInTheDocument();

    await write(replyField(), 'Hi');
    expect(sentWhispers(presenceChannel)).toEqual([{ event: 'typing', data: { scope: 'm1', typing: true } }]);
    await userEvent.click(opener('m2'));

    expect(sentWhispers(presenceChannel)).toEqual([
      { event: 'typing', data: { scope: 'm1', typing: true } },
      { event: 'typing', data: { scope: 'm1', typing: false } },
    ]);
  });
});

describe('what a screen reader hears (#1582)', () => {
  const older = (count: number, hasMore: boolean) =>
    ok({ messages: Array.from({ length: count }, (_, index) => message(`m${index}`, `Older ${index}`)), hasMore });
  const newest = message('m90', 'Newest');
  const messages = () => screen.getByRole('log', { name: 'Messages' });
  const status = () => screen.getByRole('region', { name: 'Chat of General' }).querySelector(':scope > [role=status]') as HTMLElement;

  it('says how many older messages came, not the messages; then the log says what is new again', async () => {
    vi.spyOn(chat, 'list').mockResolvedValue(older(3, true));
    render(room({ initialMessages: [newest], hasMore: true }));
    expect(messages()).toHaveAttribute('aria-live', 'polite');
    expect(status()).toBeEmptyDOMElement();
    const live: (string | null)[] = [];
    const observer = new MutationObserver((changes) => {
      if (changes.some((change) => [...change.addedNodes].some((node) => node.nodeName === 'LI'))) {
        live.push(messages().getAttribute('aria-live'));
      }
    });
    observer.observe(messages(), { childList: true, subtree: true });

    await userEvent.click(screen.getByRole('button', { name: 'Load older messages' }));

    expect(messages()).toHaveTextContent('Older 2');
    expect(status()).toHaveTextContent(/^3 older messages loaded$/);
    // Off in the same change of the page that brought them
    expect(live).toEqual(['off']);
    observer.disconnect();
    await waitFor(() => expect(messages()).toHaveAttribute('aria-live', 'polite'));
  });

  it('says it again for the next page, also with the same number, and "message" for one', async () => {
    const list = vi.spyOn(chat, 'list').mockResolvedValue(older(1, true));
    render(room({ initialMessages: [newest], hasMore: true }));
    const button = screen.getByRole('button', { name: 'Load older messages' });
    await userEvent.click(button);
    expect(status()).toHaveTextContent(/^1 older message loaded$/);

    let answer: () => void = () => undefined;
    list.mockReturnValue(new Promise((resolve) => (answer = () => resolve(older(1, true)))));
    await userEvent.click(button);
    expect(status()).toBeEmptyDOMElement();
    await act(async () => answer());
    expect(status()).toHaveTextContent(/^1 older message loaded$/);
  });

  it('is quiet too when a link loads older messages, and says their number once', async () => {
    window.history.replaceState({ page: {} }, '', `${PAGE}#message-m1`);
    vi.spyOn(chat, 'list').mockResolvedValue(older(2, false));
    render(room({ initialMessages: [newest], hasMore: true }));

    await waitFor(() => expect(document.getElementById('message-m1')).toHaveFocus());

    expect(messages()).toHaveAttribute('aria-live', 'off');
    expect(status()).toHaveTextContent(/^2 older messages loaded$/);
  });

  it('hears no list of the replies that a thread opens with: the live log comes with them', async () => {
    const answers = slowThreads();
    render(room());
    await userEvent.click(opener('m1'));
    expect(screen.queryByRole('log', { name: 'Replies' })).toBeNull();

    await answers[0]?.end();

    expect(screen.getByRole('log', { name: 'Replies' })).toHaveAttribute('aria-live', 'polite');
    expect(screen.getByRole('log', { name: 'Replies' })).toHaveTextContent('Answer to the first');
  });
});

describe('the texts of a room go with its access (#1582)', () => {
  const typeAndLeave = async (props: Partial<ChatRoomProps> = {}) => {
    const { unmount } = render(room(props));
    await write(roomField(), 'Words');
    unmount();
  };
  const left = (props: Partial<ChatRoomProps> = {}) => {
    const { unmount } = render(room(props));
    const value = (roomField() as HTMLTextAreaElement).value;
    unmount();
    return value;
  };
  const conversation: Partial<ChatRoomProps> = { live: { type: 'conversation', conversationCuid: 'd1' } as never };

  it('when the space closes, not the ones of a conversation', async () => {
    await typeAndLeave();
    await typeAndLeave(conversation);

    forgetTextsOfClosedSpaces('c1', new Set());

    expect(left()).toBe('');
    expect(left(conversation)).toBe('Words');
  });

  it('when the community refuses the reader', async () => {
    await typeAndLeave();

    forgetTextsOfCommunity('tests');

    expect(left()).toBe('');
  });
});

describe('what the member read (#1393)', () => {
  const setVisibility = (state: 'visible' | 'hidden') =>
    act(() => {
      Object.defineProperty(document, 'visibilityState', { value: state, configurable: true });
      document.dispatchEvent(new Event('visibilitychange'));
    });
  const marked = () => vi.mocked(chat.markAsRead).mock.calls.map(([, , cuid]) => cuid);
  afterEach(() => setVisibility('visible'));

  it('marks the newest message of the room, then the newest reply of the thread that opens, and the next one that comes', async () => {
    vi.spyOn(chat, 'get').mockImplementation((_community, _space, cuid) =>
      Promise.resolve(ok(cuid === 'm2' ? second : reply('r22', 'One more answer', 'm2'))),
    );
    render(room());
    expect(marked()).toEqual(['m3']);

    await open('m2');
    expect(marked()).toEqual(['m3', 'r21']);

    await goLive({ message_cuid: 'r22', parent_cuid: 'm2' });
    await waitFor(() => expect(marked()).toEqual(['m3', 'r21', 'r22']));
  });

  it('marks nothing while the tab is hidden, and marks it when the member comes back', async () => {
    setVisibility('hidden');
    window.history.replaceState({ page: {} }, '', `${PAGE}?thread=m2`);
    render(room());
    await screen.findByRole('log', { name: 'Replies' });
    expect(marked()).toEqual([]);

    setVisibility('visible');

    expect(marked()).toEqual(['m3', 'r21']);
  });
});

describe('an image that waits in the thread (#1581)', () => {
  const image = () => screen.queryByRole('button', { name: 'Remove the image' });
  const editField = () => screen.getByRole('textbox', { name: 'Edit your message' });
  const addImage = async (field: HTMLElement) => {
    await userEvent.upload(
      field.closest('.\\@container')?.querySelector('input[type=file]') as HTMLInputElement,
      new File(['x'], 'a.png', { type: 'image/png' }),
    );
    // The description gets the focus a moment later: a press before it would lose the focus to it
    await waitFor(() => expect(screen.getByRole('textbox', { name: 'Image description (alt text)' })).toHaveFocus());
  };
  const edit = (id: string) => chooseInMenu('the message by Me', 'Edit', within(document.getElementById(id) as HTMLElement));
  beforeEach(() => {
    URL.createObjectURL = () => 'blob:a';
    URL.revokeObjectURL = () => undefined;
  });

  it('keeps the thread open when the member presses the button of another thread', async () => {
    render(room());
    await open('m1');
    await addImage(replyField());
    await userEvent.click(opener('m2'));

    expect(column()).toHaveTextContent('Answer to the first');
    expect(image()).toBeInTheDocument();
    await waitFor(() => expect(replyField()).toHaveFocus());
  });

  it('counts the one of an edit in the thread too', async () => {
    render(room());
    await open('m1');
    await edit('thread-message-r11');
    await addImage(editField());
    await userEvent.click(opener('m2'));
    expect(column()).toHaveTextContent('Answer to the first');
    await waitFor(() => expect(editField()).toHaveFocus());

    await close();
    expect(await screen.findByRole('dialog', { name: 'Discard your text?' })).toBeInTheDocument();
    expect(image()).toBeInTheDocument();
  });

  it('asks nothing any more once the image is gone', async () => {
    render(room());
    await open('m1');
    await addImage(replyField());
    await userEvent.click(image() as HTMLElement);
    await close();
    expect(screen.queryByRole('dialog')).toBeNull();
    noColumn();
  });

  it('keeps the edit in the room when the member chooses "Edit" of the same message in the thread', async () => {
    render(room());
    await open('m1');
    await edit('message-m1');
    const field = editField();
    await addImage(field);
    await edit('thread-message-m1');
    expect(editField()).toBe(field);
    expect(image()).toBeInTheDocument();
  });

  it('keeps the thread in its place in a window that gets narrower, until nothing waits', async () => {
    render(room());
    await open('m1');
    await addImage(replyField());
    changeScreen({ width: 900 });
    expect(column()).toBeInTheDocument();
    await userEvent.click(image() as HTMLElement);
    expect(drawer()).toBeInTheDocument();
  });

  it('asks before "Back" closes the thread, and the address keeps its thread', async () => {
    comeFromTheDashboard();
    render(room());
    await open('m1');
    await addImage(replyField());

    // The address changes and comes back: `goInHistory` waits for another one
    act(() => window.history.back());
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Keep writing' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(image()).toBeInTheDocument();
    expect(address()).toBe(`${PAGE}?thread=m1`);

    act(() => window.history.back());
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Discard' }));
    await waitFor(() => noColumn());
    expect(address()).toBe(PAGE);
  });

  it('keeps the thread open for a line of the notifications about another thread', async () => {
    render(room());
    await open('m1');
    await addImage(replyField());

    window.history.pushState({ page: {} }, '', `${PAGE}?thread=m2#message-r21`);
    act(() => void window.dispatchEvent(new HashChangeEvent('hashchange')));
    await waitFor(() => expect(replyField()).toHaveFocus());
    expect(column()).toHaveTextContent('Answer to the first');
    expect(image()).toBeInTheDocument();
    expect(address()).toBe(`${PAGE}?thread=m1`);
  });

  it('leaves the threads free while an image waits in an edit of the room', async () => {
    render(room());
    await open('m1');
    await edit('message-m1');
    await addImage(editField());
    await userEvent.click(opener('m2'));
    expect(await within(column()).findByText('Answer to the second')).toBeInTheDocument();

    await close();
    expect(screen.queryByRole('dialog')).toBeNull();
    noColumn();
    expect(image()).toBeInTheDocument();
  });
});
