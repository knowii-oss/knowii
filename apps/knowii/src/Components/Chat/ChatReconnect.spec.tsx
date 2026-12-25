import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ApiResult, ChatMessage } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import {
  dropAndReconnect,
  emitChannelHeard,
  emitChannelRefused,
  emitConnectionState,
  emitSocketEvent,
  fakeEcho,
} from '@/test-utils/fake-echo';
import { stubListLayout } from '@/test-utils/list-layout';
import { conversationChatBackend, spaceChatBackend } from './chat-backend';
import { ChatRoom } from './ChatRoom';
import type { ChatRoomProps } from './ChatRoom';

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
// The pages of the server are smaller here: the limit of a read is 10 pages, so 50 messages
const PAGE_SIZE = 5;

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
  const start = Math.max(0, end - PAGE_SIZE);
  return ok({ messages: server.slice(start, end), hasMore: start > 0 });
};
const changeOnServer = (number: number, extra: Partial<ChatMessage>) => {
  server = server.map((item) => (item.cuid === `m${number}` ? { ...item, ...extra } : item));
};
const deleted = { body: null, body_html: null, author: null, reactions: [], deleted_at: new Date() };

const room = (props: Partial<ChatRoomProps> = {}) => (
  <AppDataProvider>
    <ChatRoom
      communityCuid="c1"
      communitySlug="tests"
      label="Chat of General"
      composerLabel="Message General"
      backend={spaceBackend}
      live={{ type: 'space', communityCuid: 'c1', spaceCuid: 's1' }}
      initialMessages={server.slice(-PAGE_SIZE)}
      hasMore={server.length > PAGE_SIZE}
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

beforeEach(() => {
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
    await userEvent.type(field(), 'My text');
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
  it('holds the messages of the longest read without a gap, says it in words, and "Load older messages" goes on without a gap', async () => {
    render(room());
    server = range(1, 62);

    await reconnect();

    expect(shown()).toEqual(texts(13, 62));
    expect(line()).toHaveTextContent('At least 50 new messages');
    expect(log()).toHaveTextContent('The older messages are not shown any more.');
    expect(said()).toHaveTextContent(
      /^At least 50 new messages came while you were not connected\. The older messages are not shown any more\.$/,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Load older messages' }));

    expect(shown()).toEqual(texts(8, 62));
    expect(log()).not.toHaveTextContent('The older messages are not shown any more.');
  });

  it('does not add a page of older messages that the member asked for before: it would stand above a gap', async () => {
    server = range(1, 8);
    render(room());
    const ends = slowPages();
    await userEvent.click(screen.getByRole('button', { name: 'Load older messages' }));
    vi.mocked(chat.list).mockImplementation((_community, _space, before) => Promise.resolve(pageBefore(before)));
    server = range(1, 70);
    await reconnect();
    expect(shown()).toEqual(texts(21, 70));

    await ends[0]?.();

    expect(shown()).toEqual(texts(21, 70));
    expect(screen.getByRole('button', { name: 'Load older messages' })).toBeInTheDocument();
  });

  it('keeps an open edit whose message left the log, and closes it when that message is deleted', async () => {
    server = [message(1, {}, 'me'), ...range(2, 3)];
    render(room());
    await userEvent.click(screen.getByRole('button', { name: 'Edit the message by Me' }));
    const form = () => screen.queryByRole('textbox', { name: 'Edit your message' });
    await userEvent.type(form() as HTMLElement, ' and more');
    server = [...server, ...range(4, 62)];

    await reconnect();

    expect(shown()).toEqual(texts(13, 62));
    expect(form()).toHaveValue('Text 1. and more');

    changeOnServer(1, deleted);
    await act(async () => emitSocketEvent(CHANNEL, 'space.message.deleted', { space_cuid: 's1', message_cuid: 'm1', parent_cuid: null }));
    expect(form()).toBeNull();
    expect(field()).toBeVisible();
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
  const heightBefore = (article: Element) => {
    const articles = [...log().querySelectorAll('article')];
    return articles.slice(0, articles.indexOf(article as HTMLElement)).reduce((sum, item) => sum + heightOf(item), 0);
  };
  const placeOf = (cuid: string) => (document.getElementById(`message-${cuid}`) as HTMLElement).getBoundingClientRect().top;

  beforeEach(() => {
    server = range(1, 10);
    layout = stubListLayout((list) => [...list.querySelectorAll('article')].reduce((sum, item) => sum + heightOf(item), 0), 400);
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
      const isMessage = this.tagName === 'ARTICLE';
      const top = isMessage ? heightBefore(this) - log().scrollTop : 0;
      return { top, bottom: top + (isMessage ? heightOf(this) : 400) } as DOMRect;
    });
  });
  afterEach(() => layout.restore());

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

  it('is the oldest message of the log when the message that they read is not shown any more', async () => {
    render(room({ initialMessages: server, hasMore: false }));
    log().scrollTop = 350;
    fireEvent.scroll(log());
    server = range(1, 62);

    await reconnect();

    expect(log().scrollTop).toBe(0);
    expect(log()).toHaveTextContent('The older messages are not shown any more.');
  });
});

describe('what the member does during the read (#1849)', () => {
  it('the typed text and an open edit stay', async () => {
    server = [message(1, {}, 'me'), ...range(2, 3)];
    render(room());
    await userEvent.type(field(), 'My text');
    await userEvent.click(screen.getByRole('button', { name: 'Edit the message by Me' }));
    const form = screen.getByRole('textbox', { name: 'Edit your message' });
    await userEvent.type(form, ' and more');
    changeOnServer(1, { reactions: [{ emoji: '🎉', count: 1, reacted: false }] });
    server = [...server, ...range(4, 5)];

    await reconnect();

    expect(shown()).toEqual(texts(1, 5));
    expect(form).toHaveValue('Text 1. and more');
    expect(form).toHaveFocus();
    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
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
    await userEvent.type(field(), 'Text 6{Enter}');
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
  it('keeps the log, says it once, and reads again with "Try again" from the keyboard', async () => {
    render(room());
    server = range(1, 5);
    vi.mocked(chat.list).mockResolvedValue(refused(500));

    await reconnect();

    expect(shown()).toEqual(texts(1, 3));
    const alert = screen.getByRole('alert');
    expect(alert).toHaveTextContent(/^The newest messages did not load\.$/);
    expect(
      (await axe.run(document.body, { rules: { region: { enabled: false }, 'color-contrast': { enabled: false } } })).violations,
    ).toEqual([]);

    // The next failure changes nothing in the alert: a screen reader says it once
    const changes = vi.fn();
    const observer = new MutationObserver(changes);
    observer.observe(alert, { childList: true, characterData: true, subtree: true });
    await reconnect();
    await waitFor(() => expect(chat.list).toHaveBeenCalledTimes(2), { timeout: 5000 });
    await act(async () => undefined);
    expect(screen.getByRole('alert')).toBe(alert);
    expect(changes).not.toHaveBeenCalled();
    observer.disconnect();

    vi.mocked(chat.list).mockImplementation((_community, _space, before) => Promise.resolve(pageBefore(before)));
    // Tab goes from the log to the button, then to the message field
    const button = screen.getByRole('button', { name: 'Try again' });
    field().focus();
    for (let step = 0; step < 6 && document.activeElement !== button; step++) {
      await userEvent.tab({ shift: true });
    }
    expect(button).toHaveFocus();
    await userEvent.keyboard('{Enter}');

    await waitFor(() => expect(shown()).toEqual(texts(1, 5)), { timeout: 5000 });
    expect(screen.queryByRole('alert')).toBeNull();
    expect(log()).toHaveFocus();
  }, 20_000);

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
    expect(
      (await axe.run(document.body, { rules: { region: { enabled: false }, 'color-contrast': { enabled: false } } })).violations,
    ).toEqual([]);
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

  it('marks the newest message as read, once', async () => {
    render(room());
    vi.mocked(chat.markAsRead).mockClear();
    server = range(1, 9);

    await reconnect();

    expect(vi.mocked(chat.markAsRead).mock.calls).toEqual([['c1', 's1', 'm9']]);
  });
});
