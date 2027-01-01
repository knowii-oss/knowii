import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ApiResult, ChatMessage, ReactionSummary } from '@knowii/common';
import { AppDataProvider, knowiiApiClient, pageAccountAnswered } from '@knowii/common';
import {
  dropAndReconnect,
  emitChannelHeard,
  emitChannelRefused,
  emitConnectionState,
  emitSocketEvent,
  fakeEcho,
  subscribedAgain,
} from '@/test-utils/fake-echo';
import { stubListLayout, stubMessagePlaces } from '@/test-utils/list-layout';
import { stubScreen } from '@/test-utils/pointer';
import { conversationChatBackend, spaceChatBackend } from './chat-backend';
import { ChatRoom } from './ChatRoom';
import type { ChatRoomProps } from './ChatRoom';
import { CATCH_UP_GAP_MS, CHAT_REQUEST_TIMEOUT_MS } from './use-missed-messages';
import { chooseInMenu } from '@/test-utils/content-menu';
import { write } from '@/test-utils/write';

/*
 * What a room does after a lost connection (#1849): it reads what it missed, without a gap, and the reader keeps their place
 */

vi.mock('@inertiajs/react', async (original) => ({
  ...(await original<object>()),
  router: (await import('@/test-utils/fake-router')).fakeRouter,
}));

const chat = knowiiApiClient.communities.chat;
const conversations = knowiiApiClient.communities.conversations;
const CHANNEL = 'community.c1.space.s1';
// The pages of the server are smaller here. The limit of a read is 10 pages, so 50 messages: a test that needs more messages
// than a read holds makes the pages smaller, not the log longer. A long log is slow to draw, and a slow test runs out of time
const PAGE_SIZE = 5;
let pageSize = PAGE_SIZE;

type Page = ApiResult<{ messages: ChatMessage[]; hasMore: boolean }>;

const person = (cuid: string) => ({ cuid, name: cuid === 'me' ? 'Me' : 'Ada', username: cuid, avatar_url: null });
const message = (number: number, extra: Partial<ChatMessage> = {}, author = 'ada'): ChatMessage =>
  ({
    cuid: `m${number}`,
    body: `Text ${number}.`,
    body_html: `<p>Text ${number}.</p>`,
    author: person(author),
    parent_cuid: null,
    reply_count: 0,
    last_reply_at: null,
    edited_at: null,
    deleted_at: null,
    reactions: [],
    created_at: new Date(Date.UTC(2026, 0, 1, 8, number)),
    ...extra,
  }) as ChatMessage;
const range = (from: number, to: number) => Array.from({ length: to - from + 1 }, (_, index) => message(from + index));
const ok = <T,>(data: T) => ({ ok: true as const, message: '', data });
const refused = (status: number) => ({ ok: false as const, status, message: 'The server refused this', errors: {} });

// The messages of the server. Its list answers as ChatMessageApiController::index() does
let server: ChatMessage[];
const pageBefore = (before?: string): Page => {
  const end = before === undefined ? server.length : server.findIndex((item) => item.cuid === before);
  const start = Math.max(0, end - pageSize);
  return ok({ messages: server.slice(start, end), hasMore: start > 0 });
};
const changeOnServer = (number: number, extra: Partial<ChatMessage>) => {
  server = server.map((item) => (item.cuid === `m${number}` ? { ...item, ...extra } : item));
};
const deleted = { body: null, body_html: null, author: null, reactions: [], deleted_at: new Date() };

const room = (props: Partial<ChatRoomProps> = {}) => (
  <AppDataProvider>
    <ChatRoom
      readers={null}
      communityCuid="c1"
      communitySlug="tests"
      label="Chat of General"
      composerLabel="Message General"
      backend={spaceBackend}
      live={{ type: 'space', communityCuid: 'c1', spaceCuid: 's1' }}
      initialMessages={server.slice(-pageSize)}
      hasMore={server.length > pageSize}
      firstUnreadCuid={null}
      currentUserCuid="me"
      canWrite
      canReact
      presence={{ channel: null, visible: false, fetchMembers: vi.fn(), showHereNow: false }}
      {...props}
    />
  </AppDataProvider>
);
const spaceBackend = spaceChatBackend('c1', 's1');
const directBackend = conversationChatBackend('c1', 'k1');

const log = () => screen.getByRole('log', { name: 'Messages' });
const shown = () =>
  [...log().querySelectorAll('article .prose p, article[aria-label="Deleted message"]')].map((item) => item.textContent?.trim());
const texts = (from: number, to: number) => range(from, to).map((item) => item.body);
const line = () => within(log()).queryByRole('separator');
const said = () => screen.getByRole('region', { name: 'Chat of General' }).querySelector(':scope > [role=status]') as HTMLElement;
const field = () => screen.getByRole('textbox', { name: 'Message General' });
const reconnect = (channel = CHANNEL) => act(async () => dropAndReconnect(channel));
const violations = async () =>
  (await axe.run(document.body, { rules: { region: { enabled: false }, 'color-contrast': { enabled: false } } })).violations;

/**
 * The next pages come when the test says so, with what the server held at the time of the question
 */
function slowPages() {
  const ends: (() => Promise<void>)[] = [];
  vi.mocked(chat.list).mockImplementation((_community, _space, before) => {
    const page = pageBefore(before);
    return new Promise((resolve) => ends.push(() => act(async () => resolve(page))));
  });
  return ends;
}

const comes = (next: ChatMessage) => {
  server = server.some((item) => item.cuid === next.cuid)
    ? server.map((item) => (item.cuid === next.cuid ? next : item))
    : [...server, next];
  return act(async () =>
    emitSocketEvent(CHANNEL, 'space.message.created', { space_cuid: 's1', message_cuid: next.cuid, parent_cuid: null }),
  );
};

const setVisibility = (state: 'visible' | 'hidden') =>
  act(async () => {
    Object.defineProperty(document, 'visibilityState', { value: state, configurable: true });
    document.dispatchEvent(new Event('visibilitychange'));
  });

const thumbs = (count: number, reacted: boolean): ReactionSummary => [{ emoji: '👍', count, reacted }];
const toggleGives = (count: number) => vi.spyOn(knowiiApiClient.communities.reactions, 'toggle').mockResolvedValue(ok(thumbs(count, true)));
const inMessage = (id: string) => within(document.getElementById(id) as HTMLElement);
const thumbOf = (id: string) => inMessage(id).getByRole('button', { name: /^👍/ });

beforeEach(() => {
  pageSize = PAGE_SIZE;
  server = range(1, 3);
  Element.prototype.scrollIntoView = vi.fn();
  vi.spyOn(chat, 'markAsRead').mockResolvedValue(ok(undefined));
  vi.spyOn(chat, 'list').mockImplementation((_community, _space, before) => Promise.resolve(pageBefore(before)));
  vi.spyOn(chat, 'get').mockImplementation((_community, _space, cuid) => {
    const found = server.find((item) => item.cuid === cuid);
    return Promise.resolve(found ? ok(found) : refused(404));
  });
});
afterEach(() => {
  vi.restoreAllMocks();
  window.history.replaceState(null, '', '/');
});

describe('the messages of the time without a connection (#1849)', () => {
  it('show when the connection comes back, in a chat space', async () => {
    render(room());
    server = range(1, 5);
    expect(chat.list).not.toHaveBeenCalled();

    await reconnect();

    expect(shown()).toEqual(texts(1, 5));
    expect(chat.list).toHaveBeenCalledOnce();
  });

  it('show in a conversation too', async () => {
    vi.spyOn(conversations, 'markAsRead').mockResolvedValue(ok(undefined));
    vi.spyOn(conversations, 'messages').mockImplementation((_community, _conversation, before) => Promise.resolve(pageBefore(before)));
    render(room({ backend: directBackend, live: { type: 'conversation', conversationCuid: 'k1' } }));
    server = range(1, 5);

    await reconnect('conversation.k1');

    expect(shown()).toEqual(texts(1, 5));
    expect(line()).toHaveTextContent('2 new messages');
  });

  it('show in a room that was empty', async () => {
    server = [];
    render(room());
    expect(screen.getByText('No messages yet')).toBeInTheDocument();
    server = range(1, 2);

    await reconnect();

    expect(shown()).toEqual(texts(1, 2));
  });

  it('are read once the server confirms the channel, not before: a message between the two would be missed', async () => {
    render(room());
    act(() => {
      emitConnectionState('connected', 'unavailable');
      emitConnectionState('unavailable', 'connected');
    });
    expect(chat.list).not.toHaveBeenCalled();
    server = range(1, 4);

    await act(async () => emitChannelHeard(CHANNEL));

    expect(shown()).toEqual(texts(1, 4));
  });

  it('are read in a room that opened while the connection was lost', async () => {
    // Another room saw the connection before
    render(room()).unmount();
    act(() => emitConnectionState('connected', 'unavailable'));
    render(room());
    server = range(1, 4);

    await act(async () => {
      emitConnectionState('unavailable', 'connected');
      emitChannelHeard(CHANNEL);
    });

    expect(shown()).toEqual(texts(1, 4));
  });

  it('are not read at the first connection of the page, or for a channel that opens later', async () => {
    fakeEcho.connector.pusher.connection.state = 'connecting';
    render(room());

    await act(async () => {
      emitConnectionState('connecting', 'connected');
      emitChannelHeard(CHANNEL);
    });
    await act(async () => emitChannelHeard(CHANNEL));

    expect(chat.list).not.toHaveBeenCalled();
  });

  it('are not read for a visitor', async () => {
    render(room({ currentUserCuid: null, canWrite: false, canReact: false }));

    await reconnect();

    expect(chat.list).not.toHaveBeenCalled();
  });

  it('are not read on a channel that the server refuses: the access ended, and the page around the room answers', async () => {
    render(room());
    await write(field(), 'My text');
    server = range(1, 5);

    await act(async () => {
      emitConnectionState('connected', 'unavailable');
      emitConnectionState('unavailable', 'connected');
      emitChannelRefused(CHANNEL);
    });

    expect(chat.list).not.toHaveBeenCalled();
    expect(shown()).toEqual(texts(1, 3));
    expect(screen.queryByRole('alert')).toBeNull();
    expect(field()).toHaveValue('My text');
  });

  it('are read when the account of the page is signed in again: the page asks for its channel then, one time (ADR 0107)', async () => {
    render(room());
    server = range(1, 5);
    await act(async () => {
      emitConnectionState('connected', 'unavailable');
      emitConnectionState('unavailable', 'connected');
      emitChannelRefused(CHANNEL, 401);
    });
    expect(shown()).toEqual(texts(1, 3));
    expect(subscribedAgain).not.toHaveBeenCalled();

    pageAccountAnswered();
    pageAccountAnswered();
    expect(subscribedAgain.mock.calls).toEqual([[CHANNEL]]);
    await act(async () => emitChannelHeard(CHANNEL));
    expect(shown()).toEqual(texts(1, 5));

    // Without a connection there is nothing to ask now
    await act(async () => {
      emitChannelRefused(CHANNEL, 401);
      emitConnectionState('connected', 'unavailable');
    });
    pageAccountAnswered();
    expect(subscribedAgain).toHaveBeenCalledOnce();
  });

  it('are read when the subscription failed for another reason than a refusal', async () => {
    render(room());
    server = range(1, 5);

    await act(async () => {
      emitConnectionState('connected', 'unavailable');
      emitConnectionState('unavailable', 'connected');
      emitChannelRefused(CHANNEL, 500);
    });

    expect(shown()).toEqual(texts(1, 5));
  });
});

describe('the messages that were there are those of the server (#1849)', () => {
  it('with their edits, deletions and reactions, also the older ones that the member loaded', async () => {
    server = range(1, 8);
    render(room());
    await userEvent.click(screen.getByRole('button', { name: 'Load older messages' }));
    expect(shown()).toHaveLength(8);
    changeOnServer(2, { body_html: '<p>Changed</p>', edited_at: new Date() });
    changeOnServer(3, deleted);
    changeOnServer(7, { reactions: [{ emoji: '🎉', count: 4, reacted: false }] });

    await reconnect();

    expect(shown()).toEqual(['Text 1.', 'Changed', 'This message was deleted.', ...texts(4, 8)]);
    expect(within(document.getElementById('message-m7') as HTMLElement).getByRole('button', { name: /^🎉: 4/ })).toBeInTheDocument();
    // Nothing new: no line, and no sentence
    expect(line()).toBeNull();
    expect(said()).toBeEmptyDOMElement();
    // "Load older messages" does not come back
    expect(screen.queryByRole('button', { name: 'Load older messages' })).toBeNull();
  });

  it('leaves no gap when more messages came than one page holds, and shows none of them before it has them all', async () => {
    render(room());
    server = range(1, 12);
    const ends = slowPages();

    await reconnect();
    await ends[0]?.();
    await ends[1]?.();
    expect(shown()).toEqual(texts(1, 3));
    await ends[2]?.();

    expect(shown()).toEqual(texts(1, 12));
    expect(line()).toHaveTextContent('9 new messages');
  });
});

describe('after a very long time without a connection (#1849)', () => {
  // A read holds 10 messages from now on
  const readsHoldTen = () => {
    pageSize = 1;
  };

  it('gives the focus to the field after the delete of a message that left the list, not to the oldest message (#1585)', async () => {
    server = [message(1), message(2), message(3, {}, 'me')];
    vi.spyOn(chat, 'delete').mockResolvedValue(ok(undefined));
    render(room());
    await chooseInMenu('the message by Me', 'Delete', inMessage('message-m3'));
    const dialog = await screen.findByRole('dialog', { name: 'Delete this message?' });
    readsHoldTen();
    server = [...server, ...range(4, 21)];
    await reconnect();
    expect(document.getElementById('message-m3')).toBeNull();

    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() => expect(field()).toHaveFocus());
  });

  it('says "at least" also when the member sent a message before the page knew of the loss', async () => {
    render(room());
    readsHoldTen();
    server = [...range(1, 21), message(22, {}, 'me')];
    vi.spyOn(chat, 'create').mockResolvedValue(ok(message(22, {}, 'me')));
    await write(field(), 'Text 22');
    await userEvent.keyboard('{Enter}');

    await reconnect();

    expect(shown()).toEqual(texts(13, 22));
    expect(line()).toHaveTextContent('At least 9 new messages');
    expect(log()).toHaveTextContent('The older messages are not shown any more.');
  });

  it('leaves no gap under a message that came live after a read that failed', async () => {
    vi.useFakeTimers();
    try {
      render(room());
      readsHoldTen();
      server = range(1, 21);
      vi.mocked(chat.list).mockResolvedValueOnce(refused(500));
      await reconnect();
      await comes(message(22));
      expect(shown()).toEqual([...texts(1, 3), 'Text 22.']);

      await act(() => vi.advanceTimersByTimeAsync(3000));
      await reconnect();

      expect(shown()).toEqual(texts(13, 22));
      expect(log()).toHaveTextContent('The older messages are not shown any more.');
    } finally {
      vi.useRealTimers();
    }
  });

  it('leaves no gap under a message that came live while the read of a second loss waits', async () => {
    vi.useFakeTimers();
    try {
      render(room());
      const ends = slowPages();
      await reconnect();
      readsHoldTen();
      server = range(1, 20);
      await reconnect();
      vi.mocked(chat.list).mockImplementation((_community, _space, before) => Promise.resolve(pageBefore(before)));
      // The first answer is of the time before the second loss
      await ends[0]?.();
      await comes(message(21));
      await act(() => vi.advanceTimersByTimeAsync(3000));

      expect(shown()).toEqual(texts(12, 21));
    } finally {
      vi.useRealTimers();
    }
  });

  it('closes an open edit whose message left the log and was deleted in that time', async () => {
    server = [message(1, {}, 'me'), ...range(2, 3)];
    render(room());
    await chooseInMenu('the message by Me', 'Edit');
    readsHoldTen();
    server = [message(1, deleted), ...range(2, 22)];

    await reconnect();

    expect(screen.queryByRole('textbox', { name: 'Edit your message' })).toBeNull();
  });

  it('holds the messages of the longest read without a gap, says it in words, and "Load older messages" goes on without a gap', async () => {
    render(room());
    readsHoldTen();
    server = range(1, 22);

    await reconnect();

    expect(shown()).toEqual(texts(13, 22));
    expect(line()).toHaveTextContent('At least 10 new messages');
    expect(log()).toHaveTextContent('The older messages are not shown any more.');
    expect(said()).toHaveTextContent(
      /^At least 10 new messages came while you were not connected\. The older messages are not shown any more\.$/,
    );

    pageSize = PAGE_SIZE;
    await userEvent.click(screen.getByRole('button', { name: 'Load older messages' }));

    expect(shown()).toEqual(texts(8, 22));
    expect(log()).not.toHaveTextContent('The older messages are not shown any more.');
  });

  it('does not add a page of older messages that the member asked for before: it would stand above a gap', async () => {
    server = range(1, 8);
    render(room());
    const ends = slowPages();
    await userEvent.click(screen.getByRole('button', { name: 'Load older messages' }));
    vi.mocked(chat.list).mockImplementation((_community, _space, before) => Promise.resolve(pageBefore(before)));
    readsHoldTen();
    server = range(1, 30);
    await reconnect();
    expect(shown()).toEqual(texts(21, 30));

    await ends[0]?.();

    expect(shown()).toEqual(texts(21, 30));
    expect(screen.getByRole('button', { name: 'Load older messages' })).toBeInTheDocument();
  });

  it('keeps an open edit whose message left the log, and closes it when that message is deleted', async () => {
    server = [message(1, {}, 'me'), ...range(2, 3)];
    render(room());
    await chooseInMenu('the message by Me', 'Edit');
    const form = () => screen.queryByRole('textbox', { name: 'Edit your message' });
    await write(form() as HTMLElement, ' and more');
    readsHoldTen();
    server = [...server, ...range(4, 22)];

    await reconnect();

    expect(shown()).toEqual(texts(13, 22));
    expect(form()).toHaveValue('Text 1. and more');

    changeOnServer(1, deleted);
    await act(async () => emitSocketEvent(CHANNEL, 'space.message.deleted', { space_cuid: 's1', message_cuid: 'm1', parent_cuid: null }));
    expect(form()).toBeNull();
    expect(field()).toBeVisible();
  });
});

describe('one loss, one read (#1849)', () => {
  it('also when the channel is confirmed once more', async () => {
    vi.useFakeTimers();
    try {
      render(room());
      await reconnect();

      await act(async () => emitChannelHeard(CHANNEL));
      await act(() => vi.advanceTimersByTimeAsync(10_000));

      expect(chat.list).toHaveBeenCalledOnce();
    } finally {
      vi.useRealTimers();
    }
  });

  it('and two reads start three seconds apart at least', async () => {
    vi.useFakeTimers();
    try {
      render(room());
      await reconnect();
      await reconnect();

      await act(() => vi.advanceTimersByTimeAsync(2900));
      expect(chat.list).toHaveBeenCalledOnce();
      await act(() => vi.advanceTimersByTimeAsync(200));
      expect(chat.list).toHaveBeenCalledTimes(2);
    } finally {
      vi.useRealTimers();
    }
  });
});

describe('the open thread after a lost connection (#1849)', () => {
  const first = message(1, { reply_count: 1, reactions: thumbs(1, false) });
  const edited = { ...first, body_html: '<p>Edited</p>' };
  const reply = message(9, { parent_cuid: 'm1' });
  type Answer = { message: ChatMessage; replies: ChatMessage[] };
  // The next answer comes when the test says so
  const slowThread = (answer: Answer) => {
    let end: () => void = () => undefined;
    vi.mocked(chat.thread).mockReturnValueOnce(new Promise((resolve) => (end = () => resolve(ok(answer)))));
    return () => act(async () => end());
  };
  const openThread = () => userEvent.click(inMessage('message-m1').getByRole('button', { name: /in a thread$/ }));

  beforeEach(() => {
    server = [first, ...range(2, 3)];
    vi.spyOn(chat, 'thread').mockResolvedValue(ok({ message: first, replies: [] }));
  });
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('marks no reply over the missed ones when the thread did not load again (#1393)', async () => {
    vi.mocked(chat.thread).mockResolvedValueOnce(ok({ message: first, replies: [reply] }));
    render(room());
    await openThread();
    vi.mocked(chat.markAsRead).mockClear();
    vi.mocked(chat.thread).mockResolvedValueOnce(refused(500));
    await reconnect();
    const live = message(11, { parent_cuid: 'm1' });
    vi.mocked(chat.get).mockImplementation((_community, _space, cuid) => Promise.resolve(ok(cuid === 'm11' ? live : first)));

    await act(async () => emitSocketEvent(CHANNEL, 'space.message.created', { space_cuid: 's1', message_cuid: 'm11', parent_cuid: 'm1' }));

    expect(screen.getByRole('log', { name: 'Replies' })).toHaveTextContent('Text 11.');
    expect(chat.markAsRead).not.toHaveBeenCalled();
  });

  it('marks no reply over a live one that did not load, or that still loads (#1393)', async () => {
    vi.mocked(chat.thread).mockResolvedValueOnce(ok({ message: first, replies: [reply] }));
    render(room());
    await openThread();
    vi.mocked(chat.markAsRead).mockClear();
    const replies = [10, 11, 12].map((number) => message(number, { parent_cuid: 'm1' }));
    let fails: () => void = () => undefined;
    vi.mocked(chat.get).mockImplementation((_community, _space, cuid) =>
      cuid === 'm10'
        ? new Promise((resolve) => (fails = () => resolve(refused(500))))
        : Promise.resolve(ok(replies.find((item) => item.cuid === cuid) ?? first)),
    );
    const replyComes = (cuid: string) =>
      act(async () => emitSocketEvent(CHANNEL, 'space.message.created', { space_cuid: 's1', message_cuid: cuid, parent_cuid: 'm1' }));
    await replyComes('m10');
    await replyComes('m11');
    expect(screen.getByRole('log', { name: 'Replies' })).toHaveTextContent('Text 11.');
    expect(chat.markAsRead).not.toHaveBeenCalled();

    const end = slowThread({ message: first, replies: [reply, ...replies.slice(0, 2)] });
    await act(async () => fails());
    await replyComes('m12');
    expect(chat.markAsRead).not.toHaveBeenCalled();
    await end();

    expect(screen.getByRole('log', { name: 'Replies' })).toHaveTextContent('Text 10.');
    expect(vi.mocked(chat.markAsRead).mock.calls.map(([, , cuid]) => cuid)).toEqual(['m12']);
    expect(chat.list).not.toHaveBeenCalled();
  });

  it('marks no own reply: it can stand over a missed one (#1393)', async () => {
    vi.mocked(chat.thread).mockResolvedValueOnce(ok({ message: first, replies: [reply] }));
    render(room());
    await openThread();
    const own = message(11, { parent_cuid: 'm1' }, 'me');
    vi.mocked(chat.get).mockImplementation((_community, _space, cuid) => Promise.resolve(ok(cuid === 'm11' ? own : first)));

    await act(async () => emitSocketEvent(CHANNEL, 'space.message.created', { space_cuid: 's1', message_cuid: 'm11', parent_cuid: 'm1' }));

    expect(screen.getByRole('log', { name: 'Replies' })).toHaveTextContent('Text 11.');
    expect(vi.mocked(chat.markAsRead).mock.calls.map(([, , cuid]) => cuid)).toEqual(['m3', 'm9']);
  });

  it('shows an own reaction in the room too, and one from the room in the thread', async () => {
    // The thread is a column: the member reads and writes in both
    stubScreen({ pointer: 'fine', width: 1280 });
    render(room());
    await openThread();
    toggleGives(2);
    await userEvent.click(thumbOf('thread-message-m1'));
    expect(thumbOf('message-m1')).toHaveAccessibleName(/^👍: 2/);

    toggleGives(1);
    await userEvent.click(thumbOf('message-m1'));
    expect(thumbOf('thread-message-m1')).toHaveAccessibleName(/^👍: 1/);
  });

  it('keeps an own reaction to a reply when the column becomes a drawer', async () => {
    const changeScreen = stubScreen({ pointer: 'fine', width: 1280 });
    vi.mocked(chat.thread).mockResolvedValue(ok({ message: first, replies: [{ ...reply, reactions: thumbs(1, false) }] }));
    render(room());
    await openThread();
    toggleGives(2);
    await userEvent.click(thumbOf('thread-message-m9'));

    changeScreen({ width: 360 });

    expect(await screen.findByRole('dialog')).toBeInTheDocument();
    expect(thumbOf('thread-message-m9')).toHaveAccessibleName(/^👍: 2/);
  });

  it('keeps an own reaction of the time when it loads again', async () => {
    render(room());
    await openThread();
    const answer = slowThread({ message: first, replies: [] });
    await reconnect();
    toggleGives(2);
    await userEvent.click(thumbOf('thread-message-m1'));

    await answer();

    expect(thumbOf('thread-message-m1')).toHaveAccessibleName(/^👍: 2/);
  });

  it('keeps an own reaction to a reply too', async () => {
    const reacted = { ...reply, reactions: thumbs(1, false) };
    vi.mocked(chat.thread).mockResolvedValue(ok({ message: first, replies: [reacted] }));
    render(room());
    await openThread();
    const answer = slowThread({ message: first, replies: [reacted] });
    await reconnect();
    toggleGives(2);
    await userEvent.click(thumbOf('thread-message-m9'));

    await answer();

    expect(thumbOf('thread-message-m9')).toHaveAccessibleName(/^👍: 2/);
  });

  it('shows the missed edit of a reply that came live before', async () => {
    render(room());
    await openThread();
    vi.mocked(chat.get).mockResolvedValue(ok(reply));
    await act(async () => emitSocketEvent(CHANNEL, 'space.message.created', { space_cuid: 's1', message_cuid: 'm9', parent_cuid: null }));
    expect(document.getElementById('thread-message-m9')).toHaveTextContent('Text 9.');
    vi.mocked(chat.thread).mockResolvedValue(ok({ message: first, replies: [{ ...reply, body_html: '<p>Edited</p>' }] }));

    await reconnect();

    expect(document.getElementById('thread-message-m9')).toHaveTextContent('Edited');
  });

  it('shows the missed edit, also after an own reaction to the message of before', async () => {
    render(room());
    await openThread();
    server = [edited, ...range(2, 3)];
    const answer = slowThread({ message: edited, replies: [] });
    await reconnect();
    toggleGives(2);
    await userEvent.click(thumbOf('thread-message-m1'));

    await answer();

    expect(document.getElementById('thread-message-m1')).toHaveTextContent('Edited');
    expect(thumbOf('thread-message-m1')).toHaveAccessibleName(/^👍: 2/);
  });

  it('keeps an edit that comes while the server saves an own reaction', async () => {
    render(room());
    await openThread();
    let saved: () => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.reactions, 'toggle').mockReturnValue(
      new Promise((resolve) => (saved = () => resolve(ok(thumbs(2, true))))),
    );
    await userEvent.click(thumbOf('thread-message-m1'));
    await comes(edited);

    await act(async () => saved());

    expect(document.getElementById('message-m1')).toHaveTextContent('Edited');
    expect(document.getElementById('thread-message-m1')).toHaveTextContent('Edited');
    expect(thumbOf('thread-message-m1')).toHaveAccessibleName(/^👍: 2/);
  });

  it('loads again when it was still loading: its answer can be older than the confirmation of the channel', async () => {
    window.history.replaceState(null, '', '/?thread=m1#message-m9');
    const answer = slowThread({ message: first, replies: [] });
    vi.mocked(chat.thread).mockResolvedValue(ok({ message: first, replies: [reply] }));
    render(room());

    await reconnect();
    await answer();

    // The link names the missed reply: it gets the focus
    await waitFor(() => expect(document.getElementById('thread-message-m9')).toHaveFocus());
  });
});

describe('the line of new messages after a lost connection (#1849)', () => {
  it('stands over the first missed message, in place of the line of the page load', async () => {
    render(room({ firstUnreadCuid: 'm3' }));
    expect(line()).toHaveTextContent('New messages');
    server = range(1, 4);

    await reconnect();

    expect(within(log()).getAllByRole('separator')).toHaveLength(1);
    expect(line()).toHaveTextContent(/^1 new message$/);
    expect(line()?.nextElementSibling).toHaveAttribute('id', 'message-m4');
  });

  it("does not count one's own messages of another device", async () => {
    render(room());
    server = [...range(1, 3), message(4, {}, 'me'), message(5), message(6, {}, 'me')];

    await reconnect();

    expect(shown()).toEqual(texts(1, 6));
    expect(line()).toHaveTextContent(/^1 new message$/);
    expect(line()?.nextElementSibling).toHaveAttribute('id', 'message-m5');
  });

  it('does not come when only own messages of another device came', async () => {
    render(room());
    server = [...range(1, 3), message(4, {}, 'me')];

    await reconnect();

    expect(shown()).toEqual(texts(1, 4));
    expect(line()).toBeNull();
    expect(said()).toBeEmptyDOMElement();
  });
});

describe('the place of the reader after a lost connection (#1849)', () => {
  let layout: ReturnType<typeof stubListLayout>;
  // Each message has 100 px, an edited one 300 px, and the log shows 400 px
  const heightOf = (article: Element) => (article.textContent?.includes('Longer') ? 300 : 100);
  const placeOf = (cuid: string) => (document.getElementById(`message-${cuid}`) as HTMLElement).getBoundingClientRect().top;

  beforeEach(() => {
    server = range(1, 10);
    layout = stubListLayout((list) => [...list.querySelectorAll('article')].reduce((sum, item) => sum + heightOf(item), 0), 400);
    stubMessagePlaces(log, heightOf, 400);
  });
  afterEach(() => layout.restore());

  const scrollTo = (top: number) => {
    log().scrollTop = top;
    fireEvent.scroll(log());
  };

  it('stays at the bottom', async () => {
    render(room({ initialMessages: server, hasMore: false }));
    server = range(1, 15);

    await reconnect();

    expect(log().scrollTop).toBe(1500);
  });

  it('stays at the older message that they read, also when a message over it got higher', async () => {
    render(room({ initialMessages: server, hasMore: false }));
    log().scrollTop = 350;
    fireEvent.scroll(log());
    const before = placeOf('m4');
    changeOnServer(1, { body_html: '<p>Longer</p>' });
    server = [...server, ...range(11, 15)];

    await reconnect();

    expect(shown()).toHaveLength(15);
    expect(placeOf('m4')).toBe(before);
    expect(line()).toHaveTextContent('5 new messages');
  });

  it('is counted on by the line at the next time, when they did not go to the bottom', async () => {
    vi.useFakeTimers();
    try {
      render(room({ initialMessages: server, hasMore: false }));
      log().scrollTop = 350;
      fireEvent.scroll(log());
      server = range(1, 12);
      await reconnect();
      server = range(1, 15);
      await reconnect();
      await act(() => vi.advanceTimersByTimeAsync(3000));

      expect(line()).toHaveTextContent('5 new messages');
      expect(line()?.nextElementSibling).toHaveAttribute('id', 'message-m11');
    } finally {
      vi.useRealTimers();
    }
  });

  it('is counted from their last visit of the bottom, also when they went up again', async () => {
    vi.useFakeTimers();
    try {
      render(room({ initialMessages: server, hasMore: false }));
      scrollTo(350);
      server = range(1, 12);
      await reconnect();
      expect(line()).toHaveTextContent('2 new messages');
      scrollTo(800);
      await comes(message(13));
      scrollTo(350);
      server = range(1, 15);
      await reconnect();
      await act(() => vi.advanceTimersByTimeAsync(3000));

      expect(line()).toHaveTextContent('2 new messages');
      expect(line()?.nextElementSibling).toHaveAttribute('id', 'message-m14');
    } finally {
      vi.useRealTimers();
    }
  });

  it.each([
    ['nothing', []],
    ['only an own message of another device', [message(13, {}, 'me')]],
  ])('is counted from that visit also when a loss with %s came in between', async (_between, between) => {
    vi.useFakeTimers();
    try {
      render(room({ initialMessages: server, hasMore: false }));
      scrollTo(350);
      server = range(1, 12);
      await reconnect();
      expect(line()).toHaveTextContent('2 new messages');
      scrollTo(800);
      scrollTo(350);
      server = [...server, ...between];
      await reconnect();
      await act(() => vi.advanceTimersByTimeAsync(3000));
      // The line of before stays: nothing took its place
      expect(line()?.nextElementSibling).toHaveAttribute('id', 'message-m11');
      server = [...server, ...range(14, 15)];
      await reconnect();
      await act(() => vi.advanceTimersByTimeAsync(3000));

      expect(line()).toHaveTextContent('2 new messages');
      expect(line()?.nextElementSibling).toHaveAttribute('id', 'message-m14');
    } finally {
      vi.useRealTimers();
    }
  });

  it.each([
    ['nothing', 15, null],
    ['a few messages', 18, '3 new messages'],
  ])('stays in a log that is longer than the longest read when they missed %s', async (_missed, last, text) => {
    // A read holds 10 messages
    pageSize = 1;
    server = range(1, 15);
    render(room({ initialMessages: server, hasMore: false }));
    scrollTo(150);
    const before = placeOf('m2');
    server = range(1, last);
    changeOnServer(2, { body_html: '<p>Changed too far up</p>' });
    changeOnServer(10, { body_html: '<p>Changed</p>' });

    await reconnect();

    // The older ones stay as they were
    expect(shown()).toEqual([...texts(1, 9), 'Changed', ...texts(11, last)]);
    expect(placeOf('m2')).toBe(before);
    expect(line()?.textContent ?? null).toBe(text);
    expect(log()).not.toHaveTextContent('The older messages are not shown any more.');
    expect(screen.queryByRole('button', { name: 'Load older messages' })).toBeNull();
  });

  it('stays when each loss was short, also when more messages than a read holds came in all', async () => {
    vi.useFakeTimers();
    try {
      // A read holds 10 messages
      pageSize = 1;
      server = range(1, 10);
      render(room({ initialMessages: server, hasMore: false }));
      scrollTo(150);
      const before = placeOf('m2');
      server = range(1, 18);
      await reconnect();
      await act(() => vi.advanceTimersByTimeAsync(3000));
      server = range(1, 26);
      await reconnect();
      expect(shown()).toEqual(texts(1, 26));
      expect(placeOf('m2')).toBe(before);
    } finally {
      vi.useRealTimers();
    }
  });

  it('stays after more live messages than a read holds: nothing is missing under them', async () => {
    vi.useFakeTimers();
    try {
      // A read holds 10 messages
      pageSize = 1;
      server = range(1, 8);
      render(room({ initialMessages: server, hasMore: false }));
      scrollTo(150);
      const before = placeOf('m2');
      await reconnect();
      server = range(1, 19);
      await act(async () =>
        range(9, 19).forEach(({ cuid }) =>
          emitSocketEvent(CHANNEL, 'space.message.created', { space_cuid: 's1', message_cuid: cuid, parent_cuid: null }),
        ),
      );
      expect(shown()).toEqual(texts(1, 19));
      // A change of an older message says nothing about the newest ones
      await comes(message(5, { reactions: thumbs(1, false) }));
      await act(() => vi.advanceTimersByTimeAsync(3000));
      await reconnect();

      expect(shown()).toEqual(texts(1, 19));
      expect(placeOf('m2')).toBe(before);
    } finally {
      vi.useRealTimers();
    }
  });

  it('is the oldest message of the log when the message that they read is not shown any more', async () => {
    render(room({ initialMessages: server, hasMore: false }));
    log().scrollTop = 350;
    fireEvent.scroll(log());
    // A read holds 10 messages
    pageSize = 1;
    server = range(1, 22);

    await reconnect();

    expect(log().scrollTop).toBe(0);
    expect(log()).toHaveTextContent('The older messages are not shown any more.');
  });
});

describe('the place of the reader when older messages load', () => {
  let layout: ReturnType<typeof stubListLayout>;

  beforeEach(() => {
    layout = stubListLayout((list) => 100 * list.querySelectorAll('article').length, 400);
    stubMessagePlaces(log, () => 100, 400);
  });
  afterEach(() => layout.restore());

  it('is right before the browser paints, also at the very top, where no browser corrects it', async () => {
    server = range(1, 20);
    render(room({ initialMessages: range(6, 20), hasMore: true }));
    log().scrollTop = 0;
    fireEvent.scroll(log());
    const place = () => document.getElementById('message-m6')?.getBoundingClientRect().top;
    const before = place();
    // A frame can come before React shows the messages
    vi.spyOn(globalThis, 'requestAnimationFrame').mockImplementation((run) => {
      run(0);
      return 0;
    });

    fireEvent.click(screen.getByRole('button', { name: 'Load older messages' }));
    await act(async () => undefined);

    expect(shown()).toEqual(texts(1, 20));
    expect(place()).toBe(before);
  });

  it('is the place of now in a short log, also after a scroll that ended near the bottom', async () => {
    server = range(1, 10);
    render(room());
    log().scrollTop = 0;
    fireEvent.scroll(log());
    const ends = slowPages();
    fireEvent.click(screen.getByRole('button', { name: 'Load older messages' }));
    log().scrollTop = 50;
    fireEvent.scroll(log());
    const place = () => document.getElementById('message-m6')?.getBoundingClientRect().top;
    const before = place();

    await ends[0]?.();

    expect(shown()).toEqual(texts(1, 10));
    expect(place()).toBe(before);
  });

  it('is the bottom for a reader who went there, when the page does not join the log', async () => {
    server = range(1, 10);
    render(room());
    const ends = slowPages();
    fireEvent.click(screen.getByRole('button', { name: 'Load older messages' }));
    vi.mocked(chat.list).mockImplementation((_community, _space, before) => Promise.resolve(pageBefore(before)));
    log().scrollTop = 100;
    fireEvent.scroll(log());
    // The read holds 10 messages: it cuts the log
    pageSize = 1;
    server = range(1, 30);
    await reconnect();
    expect(shown()).toEqual(texts(21, 30));

    await ends[0]?.();
    await comes(message(31));

    expect(log().scrollTop).toBe(1100);
  });

  it('is right after the last page too, and the messages take the focus of the button', async () => {
    server = range(1, 8);
    render(room());
    log().scrollTop = 0;
    fireEvent.scroll(log());
    const place = () => document.getElementById('message-m4')?.getBoundingClientRect().top;
    const before = place();

    await userEvent.click(screen.getByRole('button', { name: 'Load older messages' }));

    expect(shown()).toEqual(texts(1, 8));
    expect(screen.queryByRole('button', { name: 'Load older messages' })).toBeNull();
    expect(place()).toBe(before);
    expect(log()).toHaveFocus();
  });
});

describe('what came before the read (#1849)', () => {
  it('a live message does not win over an edit of the time without a connection', async () => {
    render(room());
    await comes(message(3, { body_html: '<p>Live</p>' }));
    changeOnServer(3, { body_html: '<p>Changed later</p>' });

    await reconnect();

    expect(shown()).toEqual(['Text 1.', 'Text 2.', 'Changed later']);
  });

  it('an own reaction does not win over the reactions of that time', async () => {
    changeOnServer(3, { reactions: thumbs(1, false) });
    render(room());
    toggleGives(2);
    await userEvent.click(thumbOf('message-m3'));
    changeOnServer(3, { reactions: thumbs(5, true) });

    await reconnect();

    expect(thumbOf('message-m3')).toHaveAccessibleName(/^👍: 5/);
  });
});

describe('what the member does during the read (#1849)', () => {
  it('a live message wins over an own reaction before it', async () => {
    changeOnServer(3, { reactions: thumbs(1, false) });
    render(room());
    const ends = slowPages();
    await reconnect();
    toggleGives(2);
    await userEvent.click(thumbOf('message-m3'));
    await comes(message(3, { reactions: thumbs(3, true) }));

    await ends[0]?.();

    expect(thumbOf('message-m3')).toHaveAccessibleName(/^👍: 3/);
  });

  it('an own reaction stays on a message that also came live', async () => {
    render(room());
    const ends = slowPages();
    await reconnect();
    await comes(message(3, { body_html: '<p>Changed live</p>', reactions: thumbs(1, false) }));
    toggleGives(2);
    await userEvent.click(thumbOf('message-m3'));

    await ends[0]?.();

    expect(shown()).toEqual(['Text 1.', 'Text 2.', 'Changed live']);
    expect(thumbOf('message-m3')).toHaveAccessibleName(/^👍: 2/);
  });

  it('the typed text and an open edit stay', async () => {
    server = [message(1, {}, 'me'), ...range(2, 3)];
    render(room());
    await write(field(), 'My text');
    await chooseInMenu('the message by Me', 'Edit');
    const form = screen.getByRole('textbox', { name: 'Edit your message' });
    await write(form, ' and more');
    changeOnServer(1, { reactions: [{ emoji: '🎉', count: 1, reacted: false }] });
    server = [...server, ...range(4, 5)];

    await reconnect();

    expect(shown()).toEqual(texts(1, 5));
    expect(form).toHaveValue('Text 1. and more');
    expect(form).toHaveFocus();
    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));
    await waitFor(() => expect(form).not.toBeInTheDocument());
    expect(field()).toHaveValue('My text');
  });

  it('a live message, a live change, an own message and an own reaction win over the older answer of the server', async () => {
    changeOnServer(3, { reactions: [{ emoji: '👍', count: 1, reacted: false }] });
    render(room());
    const ends = slowPages();
    server = range(1, 4);
    await reconnect();
    // The answer is on its way
    await comes(message(5));
    await comes(message(2, { body_html: '<p>Changed live</p>', edited_at: new Date() }));
    vi.spyOn(chat, 'create').mockResolvedValue(ok(message(6, {}, 'me')));
    await write(field(), 'Text 6');
    await userEvent.keyboard('{Enter}');
    vi.spyOn(knowiiApiClient.communities.reactions, 'toggle').mockResolvedValue(ok([{ emoji: '👍', count: 2, reacted: true }]));
    const third = () => within(document.getElementById('message-m3') as HTMLElement);
    await userEvent.click(third().getByRole('button', { name: /^👍: 1/ }));

    await ends[0]?.();

    expect(shown()).toEqual(['Text 1.', 'Changed live', ...texts(3, 6)]);
    expect(third().getByRole('button', { name: /^👍: 2/ })).toHaveAttribute('aria-pressed', 'true');
    expect(line()).toHaveTextContent(/^1 new message$/);
  });
});

describe('a read that fails (#1849)', () => {
  // The next read comes after the gap: the test moves the time, it does not wait
  const nextRead = () => act(() => vi.advanceTimersByTimeAsync(CATCH_UP_GAP_MS));
  let user: ReturnType<typeof userEvent.setup>;
  beforeEach(() => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    user = userEvent.setup({ advanceTimers: vi.advanceTimersByTime });
  });
  afterEach(() => {
    vi.useRealTimers();
  });

  it('keeps the log, says it once, and reads again with "Try again" from the keyboard', async () => {
    render(room());
    server = range(1, 5);
    vi.mocked(chat.list).mockResolvedValue(refused(500));

    await reconnect();

    expect(shown()).toEqual(texts(1, 3));
    const alert = screen.getByRole('alert');
    expect(alert).toHaveTextContent(/^The newest messages did not load\.$/);

    // The next failure changes nothing in the alert: a screen reader says it once
    const changes = vi.fn();
    const observer = new MutationObserver(changes);
    observer.observe(alert, { childList: true, characterData: true, subtree: true });
    await reconnect();
    await nextRead();
    expect(chat.list).toHaveBeenCalledTimes(2);
    expect(screen.getByRole('alert')).toBe(alert);
    expect(changes).not.toHaveBeenCalled();
    observer.disconnect();

    vi.mocked(chat.list).mockImplementation((_community, _space, before) => Promise.resolve(pageBefore(before)));
    // Tab goes from the log to the button, then to the message field
    const button = screen.getByRole('button', { name: 'Try again' });
    field().focus();
    for (let step = 0; step < 6 && document.activeElement !== button; step++) {
      await user.tab({ shift: true });
    }
    expect(button).toHaveFocus();
    await user.keyboard('{Enter}');
    await nextRead();

    expect(shown()).toEqual(texts(1, 5));
    expect(screen.queryByRole('alert')).toBeNull();
    expect(log()).toHaveFocus();
  });

  it('is accessible', async () => {
    vi.useRealTimers();
    render(room());
    vi.mocked(chat.list).mockResolvedValue(refused(500));

    await reconnect();

    expect(screen.getByRole('alert')).toBeInTheDocument();
    expect(await violations()).toEqual([]);
  });

  it('is busy and says that it loads after "Try again", and gives the button back after a second failure', async () => {
    render(room());
    vi.mocked(chat.list).mockResolvedValue(refused(500));
    await reconnect();
    const button = () => screen.getByRole('button', { name: /Try again/ });

    await user.click(button());
    expect(screen.getByRole('alert')).toHaveTextContent('Loading the newest messages.');
    expect(button()).toHaveAttribute('aria-busy', 'true');
    await nextRead();

    expect(screen.getByRole('alert')).toHaveTextContent('The newest messages did not load.');
    expect(chat.list).toHaveBeenCalledTimes(2);
    expect(button()).not.toHaveAttribute('aria-busy', 'true');
  });

  it('takes the focus to the messages only from "Try again"', async () => {
    render(room());
    vi.mocked(chat.list).mockResolvedValueOnce(refused(500));
    await reconnect();
    expect(screen.getByRole('alert')).toBeInTheDocument();
    expect(document.body).toHaveFocus();

    await reconnect();
    await nextRead();

    expect(screen.queryByRole('alert')).toBeNull();
    expect(document.body).toHaveFocus();
  });

  it('takes the focus from "Try again" to the message field in a room that is still empty', async () => {
    server = [];
    render(room());
    vi.mocked(chat.list).mockResolvedValueOnce(refused(500));
    await reconnect();
    screen.getByRole('button', { name: 'Try again' }).focus();
    await user.keyboard('{Enter}');
    await nextRead();

    expect(screen.queryByRole('alert')).toBeNull();
    expect(field()).toHaveFocus();
  });

  it.each([403, 404])('says nothing when the server refuses the member (%i)', async (status) => {
    render(room());
    vi.mocked(chat.list).mockResolvedValue(refused(status));

    await reconnect();

    expect(chat.list).toHaveBeenCalledOnce();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(shown()).toEqual(texts(1, 3));
  });
});

describe('what a screen reader hears, and what counts as read (#1849)', () => {
  it('hears one sentence: the log is quiet while the messages come', async () => {
    render(room());
    server = range(1, 5);
    changeOnServer(1, { body_html: '<p>Changed</p>' });
    const live: (string | null)[] = [];
    const observer = new MutationObserver(() => live.push(log().getAttribute('aria-live')));
    observer.observe(log(), { childList: true, characterData: true, subtree: true });

    await reconnect();

    expect(shown()).toHaveLength(5);
    expect(live).not.toHaveLength(0);
    expect(new Set(live)).toEqual(new Set(['off']));
    observer.disconnect();
    expect(said()).toHaveTextContent(/^2 new messages came while you were not connected\.$/);
    await waitFor(() => expect(log()).toHaveAttribute('aria-live', 'polite'));
    expect(await violations()).toEqual([]);
  });

  it('hears the same sentence again the next time', async () => {
    vi.useFakeTimers();
    try {
      render(room());
      server = range(1, 4);
      await reconnect();
      expect(said()).toHaveTextContent(/^1 new message came while you were not connected\.$/);
      await act(() => vi.advanceTimersByTimeAsync(3000));
      server = range(1, 5);
      const ends = slowPages();

      await reconnect();
      expect(said()).toBeEmptyDOMElement();
      await ends[0]?.();
      expect(said()).toHaveTextContent(/^1 new message came while you were not connected\.$/);
    } finally {
      vi.useRealTimers();
    }
  });

  // The read of a message reads the notification lines about it and about the ones before it (MarkChatAsRead)
  it('marks nothing in a hidden tab, also when the missed messages show; the member who comes back marks them (#1393)', async () => {
    render(room());
    vi.mocked(chat.markAsRead).mockClear();
    await setVisibility('hidden');
    server = range(1, 5);

    try {
      await reconnect();
      expect(shown()).toEqual(texts(1, 5));
      expect(chat.markAsRead).not.toHaveBeenCalled();
    } finally {
      await setVisibility('visible');
    }

    expect(vi.mocked(chat.markAsRead).mock.calls).toEqual([['c1', 's1', 'm5']]);
  });

  it('marks the newest message as read, once', async () => {
    render(room());
    vi.mocked(chat.markAsRead).mockClear();
    server = range(1, 9);

    await reconnect();

    expect(vi.mocked(chat.markAsRead).mock.calls).toEqual([['c1', 's1', 'm9']]);
  });
});

// The email about direct messages and the notifications follow the read marker (#1393)
describe.each([
  { name: 'a chat space', isSpace: true },
  { name: 'a conversation', isSpace: false },
])('the read marker of $name (#1393)', ({ isSpace }) => {
  const channel = isSpace ? CHANNEL : 'conversation.k1';
  const open = () =>
    render(isSpace ? room() : room({ backend: directBackend, live: { type: 'conversation', conversationCuid: 'k1' } })).unmount;
  const list = () => (isSpace ? vi.mocked(chat.list) : vi.mocked(conversations.messages));
  const marked = () => vi.mocked(isSpace ? chat.markAsRead : conversations.markAsRead).mock.calls.map(([, , cuid]) => cuid);
  const comesHere = (next: ChatMessage) => {
    server = [...server, next];
    return act(async () =>
      isSpace
        ? emitSocketEvent(channel, 'space.message.created', { space_cuid: 's1', message_cuid: next.cuid, parent_cuid: null })
        : emitSocketEvent(channel, 'conversation.message.created', { conversation_cuid: 'k1', message_cuid: next.cuid }),
    );
  };

  beforeEach(() => {
    vi.spyOn(conversations, 'markAsRead').mockResolvedValue(ok(undefined));
    vi.spyOn(conversations, 'messages').mockImplementation((_community, _conversation, before) => Promise.resolve(pageBefore(before)));
    vi.spyOn(conversations, 'message').mockImplementation((_community, _conversation, cuid) => {
      const found = server.find((item) => item.cuid === cuid);
      return Promise.resolve(found ? ok(found) : refused(404));
    });
  });
  afterEach(() => setVisibility('visible'));

  it('goes to the message that the address of an email names', async () => {
    window.history.replaceState(null, '', '/?message=m2');
    open();

    await waitFor(() => expect(document.getElementById('message-m2')).toHaveFocus());
  });

  it('waits for the member in a hidden tab, for the first messages and for a live one', async () => {
    await setVisibility('hidden');
    open();
    await comesHere(message(4));
    expect(shown()).toEqual(texts(1, 4));
    expect(marked()).toEqual([]);

    await setVisibility('visible');

    expect(marked()).toEqual(['m4']);
  });

  it('waits for the member in a hidden tab after a lost connection too', async () => {
    open();
    await setVisibility('hidden');
    server = range(1, 5);
    await reconnect(channel);
    expect(shown()).toEqual(texts(1, 5));
    expect(marked()).toEqual(['m3']);

    await setVisibility('visible');

    expect(marked()).toEqual(['m3', 'm5']);
  });

  it('stays before the missed messages when their read failed, and moves when the room shows them', async () => {
    vi.useFakeTimers();
    try {
      open();
      server = range(1, 5);
      list().mockResolvedValueOnce(refused(500));
      await reconnect(channel);
      await comesHere(message(6));
      expect(shown()).toEqual([...texts(1, 3), 'Text 6.']);
      expect(marked()).toEqual(['m3']);

      await act(() => vi.advanceTimersByTimeAsync(3000));
      await act(async () => fireEvent.click(screen.getByRole('button', { name: 'Try again' })));

      expect(shown()).toEqual(texts(1, 6));
      expect(marked()).toEqual(['m3', 'm6']);
    } finally {
      vi.useRealTimers();
    }
  });

  it('stays before the missed messages while their read runs', async () => {
    open();
    server = range(1, 5);
    let end: () => void = () => undefined;
    list().mockReturnValueOnce(new Promise((resolve) => (end = () => resolve(pageBefore()))));
    await reconnect(channel);
    await comesHere(message(6));
    expect(marked()).toEqual(['m3']);

    await act(async () => end());

    expect(marked()).toEqual(['m3', 'm6']);
  });

  it('does not move with an own message, which can be sent during a loss that the page did not notice yet', async () => {
    open();
    await comesHere(message(4, {}, 'me'));
    expect(shown()).toEqual(texts(1, 4));
    expect(marked()).toEqual(['m3']);

    await comesHere(message(5));

    expect(marked()).toEqual(['m3', 'm5']);
  });

  const get = () => (isSpace ? vi.mocked(chat.get) : vi.mocked(conversations.message));
  const mark = () => vi.mocked(isSpace ? chat.markAsRead : conversations.markAsRead);
  // The next answer comes when the test says so
  const slowly = <T,>(mock: { mockReturnValueOnce: (value: Promise<T>) => unknown }, answer: () => T) => {
    let end: () => void = () => undefined;
    mock.mockReturnValueOnce(new Promise<T>((resolve) => (end = () => resolve(answer()))));
    return () => act(async () => end());
  };

  const comesBack = async () => {
    await setVisibility('hidden');
    await setVisibility('visible');
  };

  it('stays before a live message that did not load, until the room shows it', async () => {
    open();
    const endRead = slowly(list(), () => pageBefore());
    get().mockResolvedValueOnce(refused(500));
    await comesHere(message(4));
    await comesHere(message(5));
    expect(shown()).toEqual([...texts(1, 3), 'Text 5.']);
    expect(marked()).toEqual(['m3']);

    await endRead();

    expect(shown()).toEqual(texts(1, 5));
    expect(marked()).toEqual(['m3', 'm5']);
    expect(list()).toHaveBeenCalledOnce();
  });

  it('stays before a live message that did not load, also when the next one was there first and the read failed', async () => {
    open();
    const fails = slowly(get(), () => refused(500));
    await comesHere(message(4));
    await comesHere(message(5));
    list().mockResolvedValueOnce(refused(500));

    await fails();

    expect(shown()).toEqual([...texts(1, 3), 'Text 5.']);
    expect(marked()).toEqual(['m3']);
  });

  it('stays before a live message whose request never ends', async () => {
    vi.useFakeTimers();
    try {
      open();
      get().mockReturnValueOnce(new Promise(() => undefined));
      await comesHere(message(4));
      await comesHere(message(5));
      expect(marked()).toEqual(['m3']);

      await act(() => vi.advanceTimersByTimeAsync(CHAT_REQUEST_TIMEOUT_MS));

      expect(shown()).toEqual(texts(1, 5));
      expect(marked()).toEqual(['m3', 'm5']);
    } finally {
      vi.useRealTimers();
    }
  });

  it('stays before a live message that loads, and passes it with the ones after it', async () => {
    open();
    const end = slowly(get(), () => ok(message(4)));
    await comesHere(message(4));
    await comesHere(message(5));
    expect(marked()).toEqual(['m3']);

    await end();

    expect(shown()).toEqual(texts(1, 5));
    expect(marked()).toEqual(['m3', 'm5']);

    // Both are sure: a loss that comes now keeps the marker after them
    await setVisibility('hidden');
    server = range(1, 7);
    list().mockResolvedValueOnce(refused(500));
    await reconnect(channel);
    await comesHere(message(8));
    mark().mockClear();
    await setVisibility('visible');
    expect(marked()).toEqual([]);
  });

  it('passes a live message that this reader does not have', async () => {
    open();
    get().mockResolvedValueOnce(refused(404));
    await comesHere(message(4));
    await comesHere(message(5));

    expect(marked()).toEqual(['m3', 'm5']);
    expect(list()).not.toHaveBeenCalled();
  });

  it.each([
    ['the member who comes back to the tab', () => comesBack(), 'm3'],
    ['the return of the connection', () => reconnect(channel), 'm3'],
    ['an answer of the member', () => comesHere(message(4, {}, 'me')), 'm3'],
    ['the next message', () => comesHere(message(4)), 'm4'],
  ])('is sent again after a failure with %s, and not by itself', async (_occasion, happens, expected) => {
    vi.useFakeTimers();
    try {
      mark().mockResolvedValueOnce(refused(500));
      open();
      await act(() => vi.advanceTimersByTimeAsync(60_000));
      expect(marked()).toEqual(['m3']);

      await happens();
      expect(marked()).toEqual(['m3', expected]);

      // It arrived: no occasion sends it again
      await comesBack();
      expect(marked()).toEqual(['m3', expected]);
    } finally {
      vi.useRealTimers();
    }
  });

  it('moves with the message of a closed account, not with a deleted message, which names nobody either', async () => {
    open();
    await comesHere(message(4, deleted));
    expect(marked()).toEqual(['m3']);

    await comesHere(message(5, { author: null }));

    expect(marked()).toEqual(['m3', 'm5']);
  });

  it('goes to the last message before the gap for a member who comes back after a read that failed', async () => {
    await setVisibility('hidden');
    open();
    server = range(1, 5);
    list().mockResolvedValueOnce(refused(500));
    await reconnect(channel);
    await comesHere(message(6));

    await setVisibility('visible');

    expect(marked()).toEqual(['m3']);
  });
});
