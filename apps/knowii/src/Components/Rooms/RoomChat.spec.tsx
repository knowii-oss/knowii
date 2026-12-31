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
import { RoomFrame } from './RoomFrame';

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
const turns = (state: 'visible' | 'hidden') => {
  Object.defineProperty(document, 'visibilityState', { value: state, configurable: true });
  fireEvent(document, new Event('visibilitychange'));
};
/**
 * A wide window: the chat is beside the pictures. Without it, a phone with large text: over them
 */
let isWide = true;
const watchers = new Set<(event: { matches: boolean }) => void>();
const stubWindow = () =>
  vi.stubGlobal('matchMedia', (query: string) => ({
    get matches() {
      return isWide && query.includes('landscape');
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
  world = startRoomWorld();
  world.api.openRoom();
  isWide = true;
  stubWindow();
  written = [];
  document.title = 'Review';
  const byCuid = async (_ids: unknown, cuid: string) => {
    const message = written.find((one) => one.cuid === cuid);
    return message ? ok(message) : refused(404, 'Not found.');
  };
  const firstLevel = () => written.filter((one) => one.parent_cuid === null);
  vi.spyOn(api, 'list').mockImplementation(async () => ok({ messages: firstLevel(), hasMore: false }));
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
    expect(
      (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations,
    ).toEqual([]);

    // Escape does one thing, and the words stay for the next time, with the cursor behind them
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
    await goIn();
    writes('Too early to hear');
    emitChannelHeard(CHANNEL);
    await comes('Heard');
    expect(chatButton()).toHaveAccessibleName('Chat, 2 new messages');
    writes('In the dark', 'u3');
    writes('Mine, from my phone', 'u1');
    dropAndReconnect(CHANNEL);
    await passes(50);
    expect(chatButton()).toHaveAccessibleName('Chat, 3 new messages');

    // The list is on its way, and somebody writes
    const answer = await api.list(CHAT_IDS);
    vi.mocked(api.list).mockImplementationOnce(() => new Promise((done) => setTimeout(() => done(answer), 400)));
    fireEvent.click(chatButton());
    await passes(50);
    await comes('Just now');
    await passes(1500);
    expect(within(log()).getByText('Just now')).toBeVisible();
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
    await passes(2000);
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
    await choose('Each message');
    expect(log()).toHaveAttribute('aria-live', 'polite');
    await press('Close the chat');
    await choose('Nothing');
    await comes('Four');
    await passes(60_000);
    expect(heard()).toEqual([]);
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

  it.each<[string, () => unknown]>([
    ['"Leave"', () => fireEvent.click(controls().getByRole('button', { name: 'Leave' }))],
    ['a removal by the team', () => world.api.media.remove(world.api.name, 'u1')],
    [
      'a Yes that the person takes back',
      () => (world.api.next.get = Array.from({ length: 9 }, () => refused(404))) && world.session.look(),
    ],
    ['another device', () => world.api.goesElsewhere()],
    ['the end of the session', () => world.api.closeRoom()],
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

  it('opens a link of a message in another tab', async () => {
    writes('A list', 'u2', { body_html: '<p><a href="https://example.org/list">A list</a></p>' });
    const opened = vi.spyOn(window, 'open').mockReturnValue(null);
    await goIn();
    await press('Chat');
    // `false`: this tab stays in the room
    expect(fireEvent.click(within(log()).getByRole('link', { name: 'A list' }))).toBe(false);
    expect(opened).toHaveBeenCalledWith('https://example.org/list', '_blank', 'noopener');
  });
});
