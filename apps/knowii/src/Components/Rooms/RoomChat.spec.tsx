import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import type { ChatMessage } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { EVENT_END } from '@/test-utils/events';
import { dropAndReconnect, emitChannelHeard, emitSocketEvent, fakeEcho } from '@/test-utils/fake-echo';
import { refused } from '@/test-utils/false-room-api';
import type { RoomWorld } from '@/test-utils/room-page';
import { CHAT_IDS, ROOM_TIMES, endRoomWorld, passes, show, startRoomWorld } from '@/test-utils/room-page';
import type * as MessageList from '@/Components/Chat/message-list';
import { leavingCount } from '@/Components/Chat/message-list';
import { RoomFrame } from './RoomFrame';

vi.mock('@/Components/Chat/message-list', async (original) => {
  const list = await original<typeof MessageList>();
  return { ...list, leavingCount: vi.fn(list.leavingCount) };
});
vi.mock('@inertiajs/react', async (original) => ({ ...(await original<object>()), router: { on: vi.fn(() => vi.fn()) } }));

// A whole room for each case, on a machine that can be busy
vi.setConfig({ testTimeout: 15_000 });

const CHANNEL = 'community.c1.event.e1.session.cksession';
const { chat: api, room: calls } = knowiiApiClient.communities.events;
const me = { cuid: 'u1', name: 'Ada Lovelace', username: 'ada', avatar_url: null };
const ok = <T,>(data: T) => ({ ok: true as const, message: '', data });
const NAMES: Record<string, string> = { u1: 'Ada Lovelace', u2: 'Ben Host', u3: 'Cem Aksoy' };

let world: RoomWorld;
let stop: () => void;
let written: ChatMessage[];

/**
 * Somebody writes. The server has it, and nobody was told yet
 */
function writes(body: string, by = 'u2', more: Partial<ChatMessage> = {}): ChatMessage {
  const cuid = `m${written.length + 1}`;
  const message = {
    cuid,
    body,
    body_html: `<p>${body}</p>`,
    author: { cuid: by, name: NAMES[by], username: by, avatar_url: null, can_open: true },
    parent_cuid: null,
    reply_count: 0,
    last_reply_at: null,
    edited_at: null,
    deleted_at: null,
    reactions: [],
    session: { cuid: 'cksession', opened_at: new Date() },
    created_at: new Date(Date.now() + written.length),
    ...more,
  } as ChatMessage;
  written.push(message);
  return message;
}
const tell = async (message: ChatMessage, name = 'session.message.created') => {
  emitSocketEvent(CHANNEL, name, { event_cuid: 'e1', message_cuid: message.cuid, parent_cuid: message.parent_cuid });
  await passes(50);
};
const comes = async (body: string, by?: string, more?: Partial<ChatMessage>) => {
  const message = writes(body, by, more);
  await tell(message);
  return message;
};
const press = async (name: string | RegExp) => {
  fireEvent.click(screen.getByRole('button', { name }));
  await passes(1100);
};
const controls = () => within(screen.getByRole('group', { name: 'Your controls' }));
const chatButton = () => controls().getByRole('button', { name: /^Chat/ });
const log = () => screen.getByRole('log', { name: 'Messages' });
const field = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Write in the chat' });
const said = () => screen.getAllByRole('status').map((one) => one.textContent);
const saysNew = () => said().filter((one) => /new messages? in the chat/.test(one ?? ''));
const reply = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Reply in the thread' });
const turns = (state: 'visible' | 'hidden') => {
  Object.defineProperty(document, 'visibilityState', { value: state, configurable: true });
  fireEvent(document, new Event('visibilitychange'));
};
/**
 * A wide window: the chat is beside the pictures. Without it, a phone with large text: over them
 */
let isWide = true;
/**
 * A tall window: the chat is under the pictures
 */
let isUpright = false;
let isTouch = false;
const watchers = new Set<(event: { matches: boolean }) => void>();
const stubWindow = () =>
  vi.stubGlobal('matchMedia', (query: string) => ({
    get matches() {
      return (isWide && query.includes('landscape')) || (isUpright && query.includes('portrait')) || (isTouch && query.includes('coarse'));
    },
    addEventListener: (_: string, watcher: () => void) => watchers.add(watcher),
    removeEventListener: (_: string, watcher: () => void) => watchers.delete(watcher),
  }));
const changesWindow = async (to: { isWide: boolean; width: number }) => {
  isWide = to.isWide;
  vi.stubGlobal('innerWidth', to.width);
  act(() => watchers.forEach((watcher) => watcher({ matches: false })));
  await passes(500);
};

async function goIn(address = '/') {
  await world.api.comesIn('u2');
  stop = world.session.start(ROOM_TIMES);
  await passes();
  world.session.toDoor();
  const view = await show(
    <AppDataProvider>
      <RoomFrame chatIds={CHAT_IDS} session={world.session} title="Review" when="" endsAt={EVENT_END} me={me} hostName="Ben Host" />
    </AppDataProvider>,
  );
  // After the door, which adds an entry to the history, and after the one of the last test went away
  window.history.replaceState(null, '', address);
  fireEvent.click(screen.getByRole('button', { name: 'Join' }));
  await passes(100);
  return view;
}

beforeEach(() => {
  vi.mocked(leavingCount).mockReset();
  world = startRoomWorld();
  world.api.openRoom();
  isWide = true;
  isUpright = false;
  isTouch = false;
  localStorage.clear();
  stubWindow();
  written = [];
  document.title = 'Review';
  const byCuid = async (_ids: unknown, cuid: string) => {
    const message = written.find((one) => one.cuid === cuid);
    return message ? ok(message) : refused(404, 'Not found.');
  };
  const firstLevel = () => written.filter((one) => one.parent_cuid === null);
  vi.spyOn(api, 'list').mockImplementation(async () => ok({ messages: firstLevel(), hasMore: false, hasNewer: false }));
  vi.spyOn(api, 'get').mockImplementation(byCuid);
  vi.spyOn(api, 'thread').mockImplementation(async (_ids, cuid) =>
    ok({ message: written.find((one) => one.cuid === cuid) as ChatMessage, replies: written.filter((one) => one.parent_cuid === cuid) }),
  );
  vi.spyOn(api, 'create').mockImplementation(async (_ids, { body, parent_cuid }) =>
    ok(writes(body, 'u1', { parent_cuid: parent_cuid ?? null })),
  );
});
afterEach(async () => {
  turns('visible');
  stop();
  await passes();
  endRoomWorld();
});

describe('the chat of a live room (#1935)', () => {
  it('counts what comes while it is closed, on the button and on the tab, and opens at the first new message', async () => {
    writes('Before me');
    await goIn();
    expect(chatButton()).toHaveAccessibleName('Chat');
    const { title } = document;
    await comes('One');
    await comes('Two', 'u3');
    const gone = await comes('Three');
    expect(chatButton()).toHaveAccessibleName('Chat, 3 new messages');
    expect(document.title).toBe(`(3) ${title}`);
    await tell(gone, 'session.message.deleted');
    expect(chatButton()).toHaveAccessibleName('Chat, 2 new messages');

    await press(/^Chat/);
    expect(chatButton()).toHaveAttribute('aria-expanded', 'true');
    expect(chatButton()).toHaveAccessibleName('Chat');
    expect(document.title).toBe(title);
    const line = within(log()).getByRole('separator', { name: '2 new messages' });
    expect(line.parentElement).toHaveTextContent('One');
    expect(field()).toHaveFocus();
  });

  it('has no automated violation (axe) when it is open', async () => {
    writes('Before me');
    await goIn();
    await comes('One');
    await press(/^Chat/);
    expect(log()).toHaveTextContent('One');
    expect(
      (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations,
    ).toEqual([]);
  });

  it('closes with Escape, which does one thing, and keeps the words for the next time, with the cursor behind them', async () => {
    await goIn();
    await press('Chat');
    fireEvent.change(field(), { target: { value: 'Half a thought' } });
    fireEvent.keyDown(field(), { key: 'Escape' });
    await passes(500);
    expect(screen.queryByRole('log')).toBeNull();
    expect(chatButton()).toHaveFocus();
    await press('Chat');
    expect(field()).toHaveValue('Half a thought');
    expect(field().selectionStart).toBe(14);
    controls().getByRole('button', { name: 'More' }).focus();
    fireEvent.keyDown(document.activeElement as Element, { key: 'Escape' });
    await passes(500);
    expect(screen.queryByRole('log')).toBeNull();
    expect(world.session.getState().step).toBe('in');
  });

  it('counts what came before the channel was ready and while it was lost, and loses nothing while it opens', async () => {
    writes('Before me');
    // The answer about the messages comes at the press of "Join", and this one after it
    vi.mocked(api.list).mockImplementationOnce(async () => {
      const page = ok({ messages: [...written], hasMore: false, hasNewer: false });
      writes('While I go in');
      return page;
    });
    await goIn();
    writes('Too early to hear');
    emitChannelHeard(CHANNEL);
    await comes('Heard');
    expect(chatButton()).toHaveAccessibleName('Chat, 3 new messages');
    writes('In the dark', 'u3');
    writes('Mine, from my phone', 'u1');
    writes('Gone again', 'u3', { deleted_at: new Date() });
    dropAndReconnect(CHANNEL);
    await passes(50);
    expect(chatButton()).toHaveAccessibleName('Chat, 4 new messages');

    // The list is on its way, and somebody writes
    const answer = await api.list(CHAT_IDS);
    vi.mocked(api.list).mockImplementationOnce(() => new Promise((done) => setTimeout(() => done(answer), 400)));
    fireEvent.click(chatButton());
    await passes(50);
    await comes('Just now');
    await passes(1500);
    expect(within(log()).getByText('Just now')).toBeVisible();
  });

  it('counts a message once, also when the list has it before the channel tells it', async () => {
    writes('Before me');
    await goIn();
    const early = writes('In the list first');
    emitChannelHeard(CHANNEL);
    await passes(100);
    await tell(early);
    expect(chatButton()).toHaveAccessibleName('Chat, 1 new message');
  });

  it('does not call new what the open chat showed, when the connection comes back later', async () => {
    writes('Before me');
    await goIn();
    await press('Chat');
    await comes('Seen');
    await press('Close the chat');
    writes('Missed');
    emitChannelHeard(CHANNEL);
    await passes(100);
    expect(chatButton()).toHaveAccessibleName('Chat, 1 new message');
  });

  it('counts the first message of all when it comes between "Join" and the room', async () => {
    vi.mocked(api.list).mockImplementationOnce(async () => {
      writes('While I go in');
      return ok({ messages: [], hasMore: false, hasNewer: false });
    });
    await goIn();
    emitChannelHeard(CHANNEL);
    await passes(100);
    expect(chatButton()).toHaveAccessibleName('Chat, 1 new message');
  });

  it('calls nothing new when no read says what was there before', async () => {
    writes('Old one');
    writes('Old two');
    vi.mocked(api.list).mockResolvedValueOnce(refused(503, 'No answer.'));
    await goIn();
    emitChannelHeard(CHANNEL);
    await passes(100);
    expect(chatButton()).toHaveAccessibleName('Chat');
    await comes('New');
    expect(chatButton()).toHaveAccessibleName('Chat, 1 new message');
  });

  it('opens at the first one that is there when more came than one page has', async () => {
    await goIn();
    for (let at = 0; at < 4; at += 1) {
      await comes(`New ${at}`);
    }
    vi.mocked(api.list).mockResolvedValue(ok({ messages: written.slice(-2), hasMore: true, hasNewer: false }));
    await press(/^Chat/);
    expect(within(log()).getByRole('separator', { name: '4 new messages' }).parentElement).toHaveTextContent('New 2');
  });

  it('shows where a person left when they looked at another tab', async () => {
    await goIn();
    await press('Chat');
    turns('hidden');
    await comes('While away');
    await passes(1100);
    expect(document.title).toMatch(/^\(1\) /);
    turns('visible');
    await passes(200);
    expect(within(log()).getByRole('separator', { name: '1 new message' }).parentElement).toHaveTextContent('While away');
  });

  it('says how many by itself, at most every 30 seconds, and each message or nothing when the person chooses it', async () => {
    await goIn();
    const NEW = /new messages? in the chat/;
    const heard = () => said().filter((one) => NEW.test(one ?? ''));
    await comes('One');
    await comes('Two');
    expect(heard()).toEqual([]);
    await passes(2200);
    expect(heard()).toEqual(['2 new messages in the chat']);
    await comes('Three');
    await passes(25_000);
    expect(heard()).toEqual(['2 new messages in the chat']);
    await passes(5000);
    expect(heard()).toEqual(['3 new messages in the chat']);
    await press(/^Chat/);
    expect(log()).toHaveAttribute('aria-live', 'off');

    const choose = async (choice: string) => {
      await press('More');
      fireEvent.click(screen.getByRole('button', { name: /^What my screen reader says/ }));
      await passes(100);
      fireEvent.click(screen.getByRole('option', { name: choice }));
      await passes(100);
      fireEvent.click(within(screen.getByRole('dialog', { name: 'Settings' })).getByRole('button', { name: 'Close' }));
      await passes(500);
    };
    await choose('Each of them');
    expect(localStorage.getItem('room-chat-aloud')).toBe('each');
    expect(log()).toHaveAttribute('aria-live', 'polite');
    await press('Close the chat');
    await choose('Nothing');
    await comes('Four');
    await passes(60_000);
    expect(heard()).toEqual([]);
  });

  // 38 seconds, with never two of them quiet
  const manyWrite = async () => {
    const heard: string[] = [];
    for (let at = 0; at < 21; at += 1) {
      await comes(`Message ${at}`);
      await passes(1800);
      const [now] = saysNew();
      if (now && now !== heard.at(-1)) {
        heard.push(now);
      }
    }
    return heard;
  };

  it('says how many while many people write, with the chat closed', async () => {
    await goIn();
    expect(await manyWrite()).toHaveLength(2);
  });

  it('says how many while many people write, with the chat open, and the 30 seconds go on when it opens', async () => {
    await goIn();
    await comes('One');
    await passes(2200);
    expect(saysNew()).toEqual(['1 new message in the chat']);
    await press(/^Chat/);
    expect(saysNew()).toEqual([]);
    expect(await manyWrite()).toHaveLength(1);
  });

  it('says the same number again when the chat is open and one more comes', async () => {
    await goIn();
    await press('Chat');
    await comes('One');
    await passes(2500);
    expect(saysNew()).toEqual(['1 new message in the chat']);
    await comes('Two');
    // Nothing changes before the end of the 30 seconds
    await passes(25_000);
    expect(saysNew()).toEqual(['1 new message in the chat']);
    const heard: string[][] = [];
    for (let at = 0; at < 120; at += 1) {
      await passes(50);
      heard.push(saysNew() as string[]);
    }
    // Empty for a moment, and there again
    expect(heard.some((one) => one.length === 0)).toBe(true);
    expect(heard.at(-1)).toEqual(['1 new message in the chat']);
  });

  it('has a sound for the person who shares, and for the others when they turn it on. The card shows the last three', async () => {
    const sounds = vi.fn();
    const node = () => ({
      ...{ frequency: {}, gain: { setValueAtTime: vi.fn(), linearRampToValueAtTime: vi.fn(), exponentialRampToValueAtTime: vi.fn() } },
      ...{ connect: (next: object) => next, start: vi.fn(), stop: vi.fn() },
    });
    class Sound {
      currentTime = 0;
      createOscillator = node;
      createGain = node;
      close = async () => undefined;
      constructor() {
        sounds();
      }
    }
    vi.stubGlobal('AudioContext', Sound);
    await goIn();
    await comes('Nobody hears this');
    expect(sounds).not.toHaveBeenCalled();
    await press('Share screen');
    await comes('Can you show the second note?');
    expect(sounds).toHaveBeenCalledOnce();
    for (const body of ['Yes please', 'Thank you']) {
      await comes(body);
    }
    await passes(2000);
    // At most one in 8 seconds
    expect(sounds).toHaveBeenCalledOnce();
    const card = within(screen.getByRole('region', { name: '4 new messages in the chat' }));
    expect(card.getAllByRole('listitem')).toHaveLength(3);
    expect(card.getByRole('list')).toHaveTextContent(/Can you show the second note\?.*Yes please.*Thank you/);
    fireEvent.click(screen.getByRole('switch', { name: 'A soft sound for new messages' }));
    await passes(10_000);
    await comes('Quiet now');
    expect(sounds).toHaveBeenCalledOnce();
    // For the next session too, and only for a person who shares
    expect(localStorage.getItem('room-chat-sound-sharing')).toBe('no');
    expect(localStorage.getItem('room-chat-sound')).toBeNull();
    // The whole screen shows this page too
    vi.spyOn(world.session.screen, 'isWhole').mockReturnValue(true);
    await press('Open the chat');
    expect(screen.getByText('You share your whole screen: everybody sees this chat.')).toBeVisible();
  });

  it('keeps the words that were not sent beside their reason, and asks what is open', async () => {
    await goIn();
    await press('Chat');
    vi.mocked(api.create).mockResolvedValueOnce(refused(422, 'The session is over.', { isRule: true }));
    const asked = vi.mocked(calls.get).mock.calls.length;
    fireEvent.change(field(), { target: { value: 'My question' } });
    fireEvent.keyDown(field(), { key: 'Enter' });
    await passes(100);
    expect(screen.getByRole('alert')).toHaveTextContent('Not sent. The session is over. Your words are still in the box.');
    expect(field()).toHaveValue('My question');
    expect(vi.mocked(calls.get).mock.calls.length).toBe(asked + 1);
    fireEvent.keyDown(field(), { key: 'Enter' });
    await passes(100);
    expect(screen.queryByRole('alert')).toBeNull();
    expect(said()).toContain('Sent');
    expect(within(log()).getByText('My question')).toBeVisible();
    // A second try of the same text (#1981)
    const [first, second] = vi.mocked(api.create).mock.calls;
    expect(second?.[2]).toBe(first?.[2]);
  });

  it.each([
    ['cksession', true],
    ['another', false],
  ])('opens at the message of a link when it is of this session: %s', async (session, opens) => {
    writes('The start', 'u2', { reply_count: 1 });
    writes('Look at this, Ada', 'u3', { parent_cuid: 'm1', session: { cuid: session, opened_at: new Date() } });
    await goIn('/?message=m2#message-m2');
    await passes(1000);
    expect(api.get).toHaveBeenCalledWith(expect.anything(), 'm2');
    if (opens) {
      expect(document.activeElement).toHaveTextContent('Look at this, Ada');
    } else {
      expect(screen.queryByRole('region', { name: 'Chat' })).toBeNull();
    }
  });

  it('follows a link while the person is in the room, and says one sentence for a message that is not there', async () => {
    writes('The start');
    const gone = writes('Gone', 'u3', { deleted_at: new Date() });
    await goIn();
    const goes = async (cuid: string) => {
      // jsdom says a new `location.hash` by its own clock
      window.history.replaceState(null, '', `#message-${cuid}`);
      fireEvent(window, new Event('hashchange'));
      // Each answer is on the screen before the next question
      for (let at = 0; at < 6; at += 1) {
        await passes(100);
      }
    };
    for (const cuid of [gone.cuid, 'nothinghere']) {
      await goes(cuid);
      expect(screen.getByText('This message is not available. It was deleted, or you may not read it.')).toBeVisible();
      expect(screen.queryByRole('region', { name: 'Chat' })).toBeNull();
      await passes(9000);
    }
    await goes('m1');
    expect(document.activeElement).toHaveTextContent('The start');
  });

  const followsLink = async (cuid: string) => {
    window.history.replaceState(null, '', `#message-${cuid}`);
    fireEvent(window, new Event('hashchange'));
    // Each answer is on the screen before the next question
    for (let at = 0; at < 12; at += 1) {
      await passes(100);
    }
  };

  it('opens a link over a thread, and does not go back to it when the phone turns', async () => {
    writes('The start', 'u2', { reply_count: 1 });
    writes('First answer', 'u3', { parent_cuid: 'm1' });
    writes('Another start', 'u2', { reply_count: 1 });
    writes('Second answer', 'u3', { parent_cuid: 'm3' });
    await goIn();
    await followsLink('m2');
    expect(document.activeElement).toHaveTextContent('First answer');
    await followsLink('m4');
    expect(document.activeElement).toHaveTextContent('Second answer');
    // The person goes on from there, and the phone turns
    await press('All messages');
    await changesWindow({ isWide: false, width: 360 });
    await passes(1100);
    expect(within(screen.getByRole('dialog', { name: 'Chat' })).queryByText('Second answer')).toBeNull();
    // The same link again opens it again
    await followsLink('m4');
    expect(document.activeElement).toHaveTextContent('Second answer');
  });

  it('asks before a link takes an image or a video that waits away', async () => {
    writes('The start');
    await goIn();
    await press('Chat');
    await press('Add a video');
    const address = () => document.querySelector<HTMLInputElement>('[data-room-chat] input[type=url]');
    fireEvent.change(address() as HTMLInputElement, { target: { value: 'https://www.youtube.com/watch?v=' } });
    await followsLink('m1');
    expect(address()).toHaveValue('https://www.youtube.com/watch?v=');
    await press('Discard');
    expect(address()).toBeNull();
    expect(document.activeElement).toHaveTextContent('The start');
    await press('Close the chat');
    expect(screen.queryByRole('log')).toBeNull();
  });

  it('reads the replies that come together one time', async () => {
    writes('How long are your titles?', 'u3', { reply_count: 1 });
    writes('Two words', 'u2', { parent_cuid: 'm1' });
    await goIn();
    await press('Chat');
    await press('1 reply to Cem Aksoy');
    const { thread, get } = { thread: vi.mocked(api.thread), get: vi.mocked(api.get) };
    const [threads, replies] = [thread.mock.calls.length, get.mock.calls.length];
    for (let at = 0; at < 5; at += 1) {
      await tell(writes(`Reply ${at}`, 'u3', { parent_cuid: 'm1' }));
    }
    await passes(1100);
    expect(within(screen.getByRole('log', { name: 'Replies' })).getAllByRole('article')).toHaveLength(6);
    expect(thread.mock.calls.length - threads).toBe(1);
    // The first reply, and the message that they answer
    expect(get.mock.calls.length - replies).toBeLessThanOrEqual(3);
  });

  it('opens a thread in the place of the messages, with the number of what comes meanwhile', async () => {
    writes('How long are your titles?', 'u3', { reply_count: 1 });
    writes('Two words', 'u2', { parent_cuid: 'm1' });
    await goIn();
    await press('Chat');
    await press('1 reply to Cem Aksoy');
    expect(screen.getByRole('heading', { name: 'Thread: Cem Aksoy How long are your titles?' })).toBeVisible();
    // No place in the address: "Back" asks if the person leaves the session
    expect(window.location.search).toBe('');
    await comes('Something else');
    await passes(1100);
    fireEvent.keyDown(screen.getByRole('textbox', { name: 'Reply in the thread' }), { key: 'Escape' });
    await passes(200);
    expect(within(log()).getByRole('separator', { name: '1 new message' }).parentElement).toHaveTextContent('Something else');
    // Names lead out of the session: they are words here
    expect(within(log()).queryByRole('link')).toBeNull();
  });

  it('says in a small group that everybody reads a reply too, and sends one time what is sent again there (#2049)', async () => {
    writes('How long are your titles?', 'u3', { reply_count: 1 });
    writes('Two words', 'u2', { parent_cuid: 'm1' });
    await goIn();
    world.api.opensGroups([['u1', 'u3']]);
    world.session.lookAtGroups();
    await passes(1100);
    await press('Go to Group 1');
    await press('Chat');
    await press('1 reply to Cem Aksoy');
    expect(reply()).toHaveAccessibleDescription(expect.stringContaining('not only your group'));
    fireEvent.keyDown(reply(), { key: 'Escape' });
    await passes(200);
    // A text that is sent again after the way back has the key of the first try (#1981)
    vi.mocked(api.create).mockResolvedValueOnce(refused(500, 'We could not send it.'));
    fireEvent.change(field(), { target: { value: 'We are ready' } });
    await press('Send to everybody');
    await act(() => world.session.groups.goTo(null));
    await passes(200);
    expect(field()).toHaveValue('We are ready');
    await press(/^Send/);
    const sent = vi.mocked(api.create).mock.calls;
    expect(sent.map(([, { body }]) => body)).toEqual(['We are ready', 'We are ready']);
    expect(sent[1]?.[2]).toBe(sent[0]?.[2]);
  });

  it('says in its own thread why a reply was not sent, and reads no reply by itself', async () => {
    writes('How long are your titles?', 'u3', { reply_count: 1 });
    writes('Two words', 'u2', { parent_cuid: 'm1' });
    writes('Which notes do you keep?', 'u2', { reply_count: 1 });
    writes('All of them', 'u3', { parent_cuid: 'm3' });
    await goIn();
    await press('Chat');
    await press('1 reply to Cem Aksoy');
    expect(screen.getByRole('log', { name: 'Replies' })).toHaveAttribute('aria-live', 'off');
    vi.mocked(api.create).mockResolvedValueOnce(refused(422, 'Not now.', { isRule: true }));
    fireEvent.change(reply(), { target: { value: 'My answer' } });
    fireEvent.keyDown(reply(), { key: 'Enter' });
    await passes(100);
    expect(screen.getByRole('alert')).toHaveTextContent('Not sent. Not now.');
    await press('All messages');
    await press('1 reply to Ben Host');
    expect(reply()).toHaveValue('');
    expect(screen.queryByRole('alert')).toBeNull();
    await press('All messages');
    await press('1 reply to Cem Aksoy');
    expect(reply()).toHaveValue('My answer');
    expect(screen.getByRole('alert')).toHaveTextContent('Not sent. Not now.');
  });

  const articles = () => within(log()).getAllByRole('article').length;
  const manyCame = (count: number) => Array.from({ length: count }, (_, at) => writes(`Message ${at}`));
  // Ten and five, and not 150 and 100, which take minutes here
  const keepsFew = async () => {
    const { leavingCount: rule } = await vi.importActual<typeof MessageList>('@/Components/Chat/message-list');
    vi.mocked(leavingCount).mockImplementation((messages, isInUse) => rule(messages, isInUse, { showsAtMost: 10, keeps: 5 }));
  };

  it('keeps the last messages of a long session, with each number', async () => {
    await keepsFew();
    manyCame(8);
    writes('How long are your titles?', 'u3', { reply_count: 1 });
    await goIn();
    await press('Chat');
    expect(articles()).toBe(9);
    await comes('One more');
    expect(articles()).toBe(10);
    // In a thread
    await press('1 reply to Cem Aksoy');
    for (let at = 0; at < 8; at += 1) {
      await comes(`The next one ${at}`);
      await passes(1100);
    }
    await press(/^All messages 8 new/);
    expect(articles()).toBeLessThanOrEqual(10);
    expect(within(log()).getByRole('separator', { name: '8 new messages' })).toBeVisible();
    expect(log()).toHaveTextContent('The next one 7');
    expect(within(log()).getByRole('button', { name: 'Load older messages' })).toBeInTheDocument();
  });

  it('keeps the message that a person edits in a long session', async () => {
    await keepsFew();
    writes('Mine', 'u1');
    manyCame(9);
    await goIn();
    await press(/^Chat/);
    fireEvent.keyDown(field(), { key: 'ArrowUp' });
    await passes(100);
    await comes('One more');
    expect(articles()).toBe(11);
    fireEvent.keyDown(screen.getByRole('textbox', { name: 'Edit your message' }), { key: 'Escape' });
    await passes(100);
    expect(articles()).toBe(5);
  });

  it('asks at most once a second when many write', async () => {
    await goIn();
    await press('Chat');
    const asked = () => vi.mocked(api.list).mock.calls.length + vi.mocked(api.get).mock.calls.length;
    const before = asked();
    const from = performance.now();
    for (let at = 0; at < 20; at += 1) {
      await tell(writes(`Message ${at}`));
      await passes(450);
    }
    await passes(1000);
    expect(asked() - before).toBeLessThanOrEqual(Math.ceil((performance.now() - from) / 1000) + 1);
    expect(within(log()).getAllByRole('article')).toHaveLength(20);
  });

  it('moves nothing under a finger that is down', async () => {
    writes('Before me');
    await goIn();
    await press('Chat');
    const smiley = within(log()).getByRole('button', { name: 'Add a reaction to the message by Ben Host' });
    fireEvent.pointerDown(smiley);
    await comes('In a hurry', 'u3');
    await passes(3000);
    expect(within(log()).queryByText('In a hurry')).toBeNull();
    fireEvent.pointerUp(smiley);
    fireEvent.click(smiley);
    await passes(100);
    expect(within(log()).getByText('In a hurry')).toBeVisible();

    // The press opened five reactions in one row, and Escape closes only the row
    const row = within(screen.getByRole('group', { name: 'Add a reaction to the message by Ben Host' }));
    const names = row.getAllByRole('button').map((one) => one.getAttribute('aria-label'));
    expect(names.join(', ')).toBe('Like, Love, Insightful, Funny, Celebrate, More emoji');
    fireEvent.keyDown(row.getByRole('button', { name: 'Like' }), { key: 'Escape' });
    await passes(500);
    expect(smiley).toHaveFocus();
    const toggle = vi
      .spyOn(knowiiApiClient.communities.reactions, 'toggle')
      .mockResolvedValue(ok([{ emoji: '❤️', count: 1, reacted: true }]));
    fireEvent.click(smiley);
    fireEvent.click(screen.getByRole('button', { name: 'Love' }));
    await passes(100);
    expect(toggle).toHaveBeenCalledWith(expect.objectContaining({ eventCuid: 'e1', messageCuid: 'm1' }), '❤️');
    expect(said()).toContain('Your reaction is saved');
  });

  it('is over the pictures where there is no room for both, with the microphone, the speaker and the lost connection', async () => {
    isWide = false;
    await goIn();
    world.api.others.get('u2')?.is({ speaking: true });
    await press('Chat');
    const over = within(screen.getByRole('dialog', { name: 'Chat' }));
    await passes(500);
    expect(over.getByText('Ben Host')).toBeVisible();
    fireEvent.click(over.getByRole('button', { name: 'Microphone off' }));
    await passes(100);
    expect(over.getByRole('button', { name: 'Microphone on' })).toBeVisible();
    world.api.isOffline = true;
    world.api.connection.end('lost');
    await passes(50);
    expect(over.getByText('Connecting again')).toBeVisible();
  });

  it('stays in its place when the keyboard of a phone makes the window low, and moves when the phone turns', async () => {
    await goIn();
    await press('Chat');
    fireEvent.change(field(), { target: { value: 'Half a thought' } });
    await changesWindow({ isWide: false, width: window.innerWidth });
    expect(screen.getByRole('region', { name: 'Chat' })).toBeVisible();
    await changesWindow({ isWide: true, width: window.innerWidth });
    await changesWindow({ isWide: false, width: 360 });
    expect(within(screen.getByRole('dialog', { name: 'Chat' })).getByRole('textbox')).toHaveValue('Half a thought');
  });

  it('stays in the thread when the phone turns, and comes back to an edit', async () => {
    writes('Mine', 'u1', { reply_count: 1 });
    writes('Two words', 'u2', { parent_cuid: 'm1' });
    await goIn();
    await press('Chat');
    await press('1 reply to Ada Lovelace');
    fireEvent.change(reply(), { target: { value: 'My answer' } });
    await changesWindow({ isWide: false, width: 360 });
    expect(within(screen.getByRole('dialog', { name: 'Chat' })).getByRole('textbox', { name: 'Reply in the thread' })).toHaveValue(
      'My answer',
    );

    await press('All messages');
    fireEvent.keyDown(field(), { key: 'ArrowUp' });
    await passes(100);
    const edit = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Edit your message' });
    fireEvent.change(edit(), { target: { value: 'Mine, better' } });
    await press('Close the chat');
    await press(/^Chat/);
    expect(edit()).toHaveValue('Mine, better');
  });

  it('keeps an image or a video that waits in its place, and asks before the chat closes', async () => {
    await goIn();
    await press('Chat');
    await press('Add a video');
    const address = () => document.querySelector<HTMLInputElement>('[data-room-chat] input[type=url]');
    fireEvent.change(address() as HTMLInputElement, { target: { value: 'https://www.youtube.com/watch?v=' } });
    await changesWindow({ isWide: false, width: 360 });
    expect(address()).toHaveValue('https://www.youtube.com/watch?v=');
    await press('Close the chat');
    expect(address()).toHaveValue('https://www.youtube.com/watch?v=');
    await press('Discard');
    expect(screen.queryByRole('log')).toBeNull();
    expect(address()).toBeNull();
  });

  it.each<[string, () => unknown]>([
    ['"Leave"', () => fireEvent.click(controls().getByRole('button', { name: 'Leave' }))],
    ['a removal by the team', () => world.api.media.remove(world.api.name, 'u1')],
    [
      'a Yes that the person takes back',
      () => (world.api.next.get = Array.from({ length: 9 }, () => refused(404))) && world.session.look(),
    ],
    ['another device', () => world.api.goesElsewhere()],
    ['the end of the session', () => world.api.closeRoom()],
    ['a tab that closes', () => fireEvent(window, new Event('pagehide'))],
    [
      'a loss that does not come back',
      () => {
        world.api.isOffline = true;
        world.api.connection.end('lost');
        return passes(65_000);
      },
    ],
  ])('leaves the live channel with the room: %s', async (_, goesOut) => {
    const left = vi.spyOn(fakeEcho, 'leaveChannel');
    await goIn();
    await press('Chat');
    expect(left).not.toHaveBeenCalled();
    await goesOut();
    await passes(5000);
    expect(world.session.getState().step).not.toBe('in');
    expect(left).toHaveBeenCalledExactlyOnceWith(`private-${CHANNEL}`);
  });

  it('joins the channel again with the room, one time, and not at a door that refuses', async () => {
    const joined = vi.spyOn(fakeEcho, 'private');
    const ofChat = () => joined.mock.calls.filter(([name]) => name === CHANNEL).length;
    world.api.next.join = [refused(500, 'No.')];
    await goIn();
    await passes(1000);
    expect(world.session.getState().step).toBe('door');
    expect(ofChat()).toBe(0);
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    await passes(500);
    expect(ofChat()).toBe(1);
    fireEvent.click(controls().getByRole('button', { name: 'Leave' }));
    await passes(500);
    world.session.toDoor();
    await passes(100);
    fireEvent.click(screen.getByRole('button', { name: 'Join' }));
    await passes(500);
    expect(ofChat()).toBe(2);
    await comes('Welcome back');
    expect(chatButton()).toHaveAccessibleName('Chat, 1 new message');
  });

  it('opens a link of a message in another tab', async () => {
    writes('A list', 'u2', { body_html: '<p><a href="https://example.org/list">A list</a></p>' });
    const opened = vi.spyOn(window, 'open').mockReturnValue(null);
    await goIn();
    await press('Chat');
    // `false`: this tab stays in the room
    expect(fireEvent.click(within(log()).getByRole('link', { name: 'A list' }))).toBe(false);
    expect(opened).toHaveBeenCalledWith('https://example.org/list', '_blank', 'noopener');
  });

  it('has the first number of nine and more on the tab, and the full one on the button', async () => {
    await goIn();
    for (let at = 0; at < 11; at += 1) {
      await comes(`Message ${at}`);
    }
    expect(document.title).toBe('(9+) Review');
    expect(chatButton()).toHaveAccessibleName('Chat, 11 new messages');
  });

  it('leaves an image to its large view, and opens no tab for it', async () => {
    writes('A picture', 'u2', {
      body_html: '<p class="image-gallery"><a class="image-gallery-item" href="#picture">The garden</a></p>',
    });
    const opened = vi.spyOn(window, 'open').mockReturnValue(null);
    await goIn();
    await press('Chat');
    fireEvent.click(within(log()).getByText('The garden'));
    expect(opened).not.toHaveBeenCalled();
  });

  it('loads the messages again after a failure', async () => {
    writes('Before me');
    await goIn();
    vi.mocked(api.list).mockResolvedValueOnce(refused(503, 'No answer.'));
    await press('Chat');
    expect(screen.getByRole('alert')).toHaveTextContent('The messages did not load.');
    await press('Try again');
    expect(within(log()).getByText('Before me')).toBeVisible();
    expect(screen.getByText('Stays on the page of the event')).toBeVisible();
  });

  it('stays open when Escape closes a question over it, and says that an edit is saved', async () => {
    writes('Mine', 'u1');
    await goIn();
    await press('Chat');
    await press('More actions for the message by Ada Lovelace');
    fireEvent.click(screen.getByRole('menuitem', { name: 'Delete' }));
    await passes(500);
    const question = screen.getByRole('dialog', { name: /Delete/ });
    fireEvent.keyDown(within(question).getAllByRole('button')[0] as HTMLElement, { key: 'Escape' });
    await passes(500);
    expect(screen.queryByRole('dialog', { name: /Delete/ })).toBeNull();
    expect(log()).toBeVisible();

    vi.spyOn(api, 'update').mockImplementation(async () => ok({ ...(written[0] as ChatMessage), body: 'Better' }));
    fireEvent.keyDown(field(), { key: 'ArrowUp' });
    await passes(100);
    const edit = screen.getByRole('textbox', { name: 'Edit your message' });
    fireEvent.change(edit, { target: { value: 'Better' } });
    fireEvent.keyDown(edit, { key: 'Enter' });
    await passes(200);
    expect(said()).toContain('Saved');
  });

  it('opens a thread from the menu of a message, and shows the list again after the chat was closed', async () => {
    writes('How long are your titles?', 'u3');
    await goIn();
    await press('Chat');
    await press('More actions for the message by Cem Aksoy');
    fireEvent.click(screen.getByRole('menuitem', { name: 'Reply in a thread' }));
    await passes(500);
    expect(reply()).toHaveFocus();
    await press('Close the chat');
    await press('Chat');
    expect(log()).toBeVisible();
    expect(screen.queryByRole('textbox', { name: 'Reply in the thread' })).toBeNull();
  });

  it('closes the row of reactions when the focus goes on, and gives its place to the list of all emoji', async () => {
    writes('Before me');
    await goIn();
    await press('Chat');
    const row = () => screen.queryByRole('group', { name: 'Add a reaction to the message by Ben Host' });
    const smiley = within(log()).getByRole('button', { name: 'Add a reaction to the message by Ben Host' });
    fireEvent.click(smiley);
    expect(row()).not.toBeNull();
    act(() => field().focus());
    expect(row()).toBeNull();
    fireEvent.click(smiley);
    fireEvent.click(screen.getByRole('button', { name: 'More emoji' }));
    expect(row()).toBeNull();
    expect(smiley).toHaveAttribute('aria-expanded', 'true');
  });

  it('leaves the keyboard of a phone closed, and counts no message of the person', async () => {
    isTouch = true;
    writes('Before me');
    await goIn();
    await press('Chat');
    expect(screen.getByRole('button', { name: 'Close the chat' })).toHaveFocus();
    turns('hidden');
    await comes('For you');
    await comes('From my computer', 'u1');
    await passes(1100);
    turns('visible');
    await passes(200);
    expect(within(log()).getByRole('separator', { name: '1 new message' }).parentElement).toHaveTextContent('For you');
    await press('Go to the first new message');
    expect(document.activeElement).toHaveAccessibleName('Message by Ben Host');
    expect(document.activeElement).toHaveTextContent('For you');
  });

  it('starts at the first new message, says how many are under it, and goes to the newest', async () => {
    // The rows of a log that shows three of them
    vi.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (this: Element) {
      const row = this.closest('li');
      const at = row?.closest('[role=log]') ? [...(row.parentElement?.children ?? [])].indexOf(row) * 100 : 0;
      const top = row ? at - (row.closest('[role=log]')?.scrollTop ?? 0) : 0;
      return new DOMRect(0, top, 300, row ? 100 : 300);
    });
    vi.spyOn(Element.prototype, 'clientHeight', 'get').mockReturnValue(300);
    vi.spyOn(Element.prototype, 'scrollHeight', 'get').mockImplementation(function (this: Element) {
      return this.querySelectorAll('li').length * 100;
    });
    writes('Before me');
    await goIn();
    for (let at = 0; at < 8; at += 1) {
      await comes(`Message ${at}`);
    }
    await press(/^Chat/);
    await passes(200);
    expect(log().scrollTop).toBe(100);
    fireEvent.scroll(log());
    await press(/^5\s*more messages$/);
    expect(log().scrollTop).toBe(900);
    expect(field()).toHaveFocus();
    expect(screen.queryByRole('button', { name: /more messages|To the newest/ })).toBeNull();
  });

  it('is under the pictures in a tall window, with the name of the person who speaks beside a shared screen', async () => {
    isWide = false;
    isUpright = true;
    await goIn();
    await press('Chat');
    const chat = within(screen.getByRole('region', { name: 'Chat' }));
    await world.api.shares('u2');
    world.api.others.get('u2')?.is({ speaking: true });
    await passes(1000);
    expect(chat.getByText('Ben Host')).toBeVisible();
    // Only the screen is over it. The faces are there again without the chat
    const faces = () => screen.queryByRole('list', { name: 'Who is here' });
    expect(faces()).toBeNull();
    await press('Close the chat');
    expect(faces()).toBeVisible();
  });
});
