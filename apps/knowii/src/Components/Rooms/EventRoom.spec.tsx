import { StrictMode } from 'react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import type { SpaceEvent } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { startHistoryMoves } from '@/history-moves';
import { EVENT_START, replayFixture } from '@/test-utils/events';
import { emitChannelHeard, emitSocketEvent } from '@/test-utils/fake-echo';
import { ROOM_IDS, refused, refusedByPlan } from '@/test-utils/false-room-api';
import type { RoomWorld } from '@/test-utils/room-page';
import { endRoomWorld, passes, roomEvent, show, startRoomWorld } from '@/test-utils/room-page';
import { EventRoom } from './EventRoom';
import { isRoomFirst } from './live-room';
import { ROOM_DEVICES_KEY } from './room-devices';
import { textsOf } from '@/typed-texts';

const reader = vi.hoisted(() => ({ cuid: 'u1' }));
vi.mock('@inertiajs/react', () => ({
  Link: ({ children, ...props }: React.ComponentProps<'a'>) => <a {...props}>{children}</a>,
  usePage: () => ({ props: { auth: { user: { cuid: reader.cuid, name: 'Ada Lovelace', username: 'ada', avatar_url: null } } } }),
  router: { on: vi.fn() },
}));

const START = Date.parse(EVENT_START);
const MINUTE = 60_000;
const { room: calls } = knowiiApiClient.communities.events;
let world: RoomWorld;

const block = (event: SpaceEvent = roomEvent()) => <EventRoom event={event} ids={ROOM_IDS} now={new Date()} makes={world.api.makes} />;
const region = () => screen.getByRole('region', { name: /Live room|The room is open/ });
const press = async (name: string | RegExp) => {
  fireEvent.click(screen.getByRole('button', { name }));
  await passes(50);
};
const back = async () => {
  window.history.back();
  await passes(100);
};

// As main.tsx, before the application
beforeAll(async () => {
  startHistoryMoves();
  // The file of the door is there: the tests do not wait for it
  await import('./RoomFrame');
});
beforeEach(() => {
  world = startRoomWorld();
});
afterEach(async () => {
  document.body.innerHTML = '';
  await passes(50);
  endRoomWorld();
});

describe('the live room on the page of an event (#1933)', () => {
  it('says before the start when it can open', async () => {
    vi.setSystemTime(START - 180 * MINUTE);
    const { rerender } = await show(block());
    expect(region()).toHaveTextContent('This event is here, in a live room. The room can open today at ');
    expect(within(region()).queryByRole('button')).toBeNull();
    world.api.room = { can_run: true };
    vi.setSystemTime(START - 179 * MINUTE);
    document.dispatchEvent(new Event('visibilitychange'));
    await passes();
    rerender(block());
    expect(region()).toHaveTextContent('You can open the room today from ');
  });

  it('tells a member to wait, names the host after the start, and offers "Join" by itself when the room opens', async () => {
    vi.setSystemTime(START - 5 * MINUTE);
    const { rerender, container } = await show(block());
    expect(region()).toHaveTextContent('The room is not open yet. This page tells you when it opens.');
    expect(region()).toHaveTextContent('The first 12 people get in.');
    vi.setSystemTime(START + MINUTE);
    rerender(block());
    expect(region()).toHaveTextContent(/is not here yet\. This page tells you when the room opens\./);

    world.api.openRoom();
    await world.api.comesIn('u2');
    await passes(15_000);
    expect(screen.getByRole('heading', { name: 'The room is open' })).toBeVisible();
    expect(region()).toHaveTextContent('Ben Host is there.');
    expect(screen.getByRole('button', { name: 'Join' })).toBeVisible();
    // It never takes the focus
    expect(document.body).toHaveFocus();
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it('lets a person who runs it open it, and goes to the door', async () => {
    world.api.room = { can_run: true };
    await show(block());
    world.api.next.open = [refused(422, 'The rooms are booked.')];
    await press('Open the room');
    expect(screen.getByRole('alert')).toHaveTextContent('The rooms are booked.');
    await press('Open the room');
    expect(screen.getByRole('dialog', { name: /Before you go in/ })).toBeVisible();
    expect(world.session.getState().step).toBe('page');
  });

  it('turns nothing on when the person went to another page before the door came', async () => {
    localStorage.setItem(ROOM_DEVICES_KEY, JSON.stringify({ camera: { id: 'camera-1', off: false } }));
    world.api.openRoom();
    const { unmount } = await show(block());
    fireEvent.click(screen.getByRole('button', { name: 'Join' }));
    expect(screen.getByRole('button', { name: /Join/ })).toHaveAttribute('aria-busy', 'true');
    unmount();
    await passes(200);
    expect(world.browser.asked).toEqual([]);
  });

  it('says that the rooms do not answer, and shows nothing to a person who may not know the room', async () => {
    world.api.next.get = [refused(503)];
    const { rerender } = await show(block());
    expect(region()).toHaveTextContent('The rooms do not answer at the moment. We try again.');
    world.api.next.get = [refused(404)];
    document.dispatchEvent(new Event('visibilitychange'));
    await passes();
    rerender(block());
    expect(screen.queryByRole('region')).toBeNull();
  });

  it('says some seconds after the rooms answer again that the room is open', async () => {
    world.api.openRoom();
    world.api.next.get = [refused(503)];
    await show(block());
    expect(region()).toHaveTextContent('The rooms do not answer at the moment. We try again.');
    await passes(8000);
    expect(region()).not.toHaveTextContent('The rooms do not answer');
    expect(screen.getByRole('button', { name: 'Join' })).toBeVisible();
  });

  it.each([
    ['a person who is signed out', 401, 'You are signed out. Sign in, then try again.'],
    ['a page that asked too often', 429, 'Too many tries. Wait a minute, then try again.'],
  ])('does not say to %s that the rooms do not answer', async (_who, status, words) => {
    vi.mocked(calls.get).mockResolvedValue(refused(status, words));
    await show(block());
    expect(region()).not.toHaveTextContent('do not answer');
    expect(region().textContent.includes(words)).toBe(status === 401);
  });

  it('asks at once when the replay of the event has another state: this person can be out of it (#1941)', async () => {
    const withReplay = (state: string) => block(roomEvent({ replay: replayFixture({ state }) }));
    const { rerender } = await show(withReplay('published'));
    const asked = vi.mocked(calls.get).mock.calls.length;
    rerender(withReplay('published'));
    await passes(50);
    expect(calls.get).toHaveBeenCalledTimes(asked);
    rerender(withReplay('again'));
    await passes(50);
    expect(calls.get).toHaveBeenCalledTimes(asked + 1);
  });

  it('says one sentence when the access of a person ends during the session', async () => {
    world.api.openRoom();
    await show(block());
    await press('Join');
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Join' }));
    await passes(100);
    vi.mocked(calls.get).mockResolvedValue(refused(403, 'You cannot do this any more.'));
    world.api.connection.end('out');
    await passes(10_000);
    expect(within(region()).getByRole('status').textContent).toBe('You are not in this session any more.');
  });

  it.each([
    ['no room', { has_room: false }],
    ['a room for the people with a Yes', { can_view_location: false }],
    ['a cancelled event', { state: 'cancelled' }],
  ])('asks for nothing with %s', async (_name, changes) => {
    const { container } = await show(block(roomEvent(changes)));
    expect(container).toBeEmptyDOMElement();
    expect(calls.get).not.toHaveBeenCalled();
  });

  it('goes through the door into the room and out again, with the focus on what happened', async () => {
    world.api.openRoom();
    await world.api.comesIn('u2');
    await show(<StrictMode>{block()}</StrictMode>);
    await press('Join');
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Join' }));
    await passes(100);
    expect(screen.getByRole('heading', { name: 'Review of the week' })).toBeVisible();
    await press('Leave');
    await passes(400);
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(region()).toHaveTextContent('You left the session.');
    expect(screen.getByRole('heading', { name: 'The room is open' })).toHaveFocus();
    expect(screen.getByRole('button', { name: 'Join again' })).toBeVisible();
    expect(calls.leave).toHaveBeenCalledOnce();
  });

  it('says that it is over and why, and that a host can open it again', async () => {
    vi.setSystemTime(START + 40 * MINUTE);
    world.api.room = { ended_at: new Date(START + 30 * MINUTE), ended_because: 'no_host', can_run: true };
    await show(block());
    expect(region()).toHaveTextContent('This session is over. Nobody who can run it was there any more.');
    expect(screen.getByRole('button', { name: 'Open the room again' })).toBeVisible();
  });

  it('leaves "The room is open" within 2 seconds of the end, when this person is not in it', async () => {
    vi.setSystemTime(START + 10 * MINUTE);
    world.api.room = { open: true };
    await show(block());
    const isOver = () => region().textContent.includes('This session is over.');
    world.api.room = { open: false, ended_at: new Date(START + 10 * MINUTE), ended_because: 'host' };
    await passes(2000);
    expect(isOver()).toBe(false);
    emitSocketEvent(`community.${ROOM_IDS[0]}.event.${ROOM_IDS[2]}.room`, 'room.ended', { event_cuid: ROOM_IDS[2] });
    await passes(2000);
    expect(isOver()).toBe(true);
  });

  const ends = () => emitSocketEvent(`community.${ROOM_IDS[0]}.event.${ROOM_IDS[2]}.room`, 'room.ended', { event_cuid: ROOM_IDS[2] });

  it.each([
    ['asks again', true],
    ['asks nothing more for a page that left', false],
  ])('%s when the answer on its way is older than the end', async (_what, isThere) => {
    vi.setSystemTime(START + 10 * MINUTE);
    world.api.openRoom();
    const { unmount } = await show(block());
    let answer = () => undefined as void;
    const old = { ok: true as const, message: '', data: world.api.answer() };
    vi.mocked(calls.get).mockImplementationOnce(() => new Promise((resolve) => (answer = () => resolve(old))));
    document.dispatchEvent(new Event('visibilitychange'));
    world.api.closeRoom('host');
    ends();
    if (!isThere) {
      unmount();
    }
    vi.mocked(calls.get).mockClear();
    answer();
    await passes(2000);
    expect(calls.get).toHaveBeenCalledTimes(isThere ? 1 : 0);
    expect(document.body.textContent.includes('This session is over.')).toBe(isThere);
  });

  it.each([
    [0.1, 0, 800],
    [0.9, 1000, 1000],
  ])('asks one time after the end, and the pages of an event not all at once (%s)', async (random, silent, asks) => {
    vi.setSystemTime(START + 10 * MINUTE);
    vi.spyOn(Math, 'random').mockReturnValue(random);
    world.api.openRoom();
    await show(block());
    vi.mocked(calls.get).mockClear();
    ends();
    await passes(silent);
    expect(calls.get).not.toHaveBeenCalled();
    await passes(asks);
    expect(calls.get).toHaveBeenCalledOnce();
    // The answer is newer than the end
    await passes(5000);
    expect(calls.get).toHaveBeenCalledOnce();
  });

  it('hears the end only while it says that the room is open, and not after the page left', async () => {
    vi.setSystemTime(START + 10 * MINUTE);
    const { unmount } = await show(block());
    vi.mocked(calls.get).mockClear();
    ends();
    await passes(2000);
    expect(calls.get).not.toHaveBeenCalled();

    world.api.openRoom();
    document.dispatchEvent(new Event('visibilitychange'));
    await passes(50);
    vi.mocked(calls.get).mockClear();
    ends();
    unmount();
    await passes(2000);
    expect(calls.get).not.toHaveBeenCalled();
  });

  it('asks once when it begins to hear the end of the room, and after each drop: the room can have closed before', async () => {
    vi.setSystemTime(START + 10 * MINUTE);
    const channel = `community.${ROOM_IDS[0]}.event.${ROOM_IDS[2]}.room`;
    world.api.openRoom();
    await show(block());
    world.api.closeRoom('host');
    emitChannelHeard(channel);
    await passes(1600);
    expect(region()).toHaveTextContent('This session is over.');

    // Nothing to hear before the next room
    vi.mocked(calls.get).mockClear();
    emitChannelHeard(channel);
    await passes(1600);
    expect(calls.get).not.toHaveBeenCalled();
  });

  it('leaves the end to the media server while this person is in the room, and hears it again after "Leave"', async () => {
    world.api.openRoom();
    await show(block());
    await press('Join');
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Join' }));
    await passes(100);
    vi.mocked(calls.get).mockClear();
    ends();
    await passes(1600);
    expect(calls.get).not.toHaveBeenCalled();

    await press('Leave');
    await passes(400);
    vi.mocked(calls.get).mockClear();
    ends();
    await passes(1600);
    expect(calls.get).toHaveBeenCalled();
  });

  it('says one thing after a session that ended before the planned start (#1976)', async () => {
    vi.setSystemTime(START - 20 * MINUTE);
    world.api.room = { ended_at: new Date(START - 30 * MINUTE), ended_because: 'host' };
    const { unmount } = await show(block());
    expect(region().textContent).toBe('Live roomThis session is over. This page tells you when the room opens again. ');
    unmount();

    world.api.room = { ...world.api.room, can_run: true };
    await show(block());
    expect(region()).toHaveTextContent('This session is over. You can open the room again.');
    expect(screen.getByRole('button', { name: 'Open the room' })).toBeVisible();
  });

  it('says it one time to a person who was there when the host ended it before the start (#1976)', async () => {
    vi.setSystemTime(START - 20 * MINUTE);
    world.api.openRoom();
    await show(block());
    await press('Join');
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Join' }));
    await passes(100);
    world.api.closeRoom('host');
    await passes(100);
    expect(region().textContent?.match(/This session is over/g)).toHaveLength(1);
    expect(region()).not.toHaveTextContent('not open yet');
  });

  it('does not read a session of another day as the one of this event', async () => {
    vi.setSystemTime(START - 20 * MINUTE);
    world.api.room = { ended_at: new Date(START - 24 * 60 * MINUTE), ended_because: 'host' };
    await show(block());
    expect(region()).toHaveTextContent('The room is not open yet. This page tells you when it opens.');
  });

  it('takes the focus after "Try again" of the block, and never from the person (#1976)', async () => {
    world.api.openRoom();
    const after = <EventRoom event={roomEvent()} ids={ROOM_IDS} now={new Date()} makes={world.api.makes} takesFocus />;
    const { unmount } = await show(after);
    expect(screen.getByRole('heading', { name: 'The room is open' })).toHaveFocus();
    unmount();

    const other = (
      <button type="button" key="other">
        Something else
      </button>
    );
    const { rerender } = await show(<div>{other}</div>);
    screen.getByRole('button', { name: 'Something else' }).focus();
    rerender(
      <div>
        {other}
        {after}
      </div>,
    );
    await passes();
    expect(screen.getByRole('heading', { name: 'The room is open' })).toBeVisible();
    expect(screen.getByRole('button', { name: 'Something else' })).toHaveFocus();
  });

  it('says nothing about the room after a removal, until our server answers (#1976)', async () => {
    world.api.openRoom();
    await show(block());
    await press('Join');
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Join' }));
    await passes(100);
    vi.mocked(calls.get).mockImplementation(() => new Promise(() => undefined));
    world.api.media.remove(world.api.name, 'u1');
    await passes(100);
    expect(region().textContent).toBe('Live roomYou are not in this session any more.');
    expect(within(region()).queryByRole('button')).toBeNull();
  });

  it('says who removed the person, in the words of our server, also after a new load, until the session ends (#1934)', async () => {
    const removed = refused(404, 'The team removed you from this session.', { isRule: true });
    world.api.openRoom();
    world.api.next.get = [removed, removed, removed];
    await show(block());
    expect(region().textContent).toBe('Live roomThe team removed you from this session.');
    expect(within(region()).queryByRole('button')).toBeNull();
    world.api.next.get = [];
    document.dispatchEvent(new Event('visibilitychange'));
    await passes();
    expect(region()).not.toHaveTextContent('removed you');
    expect(within(region()).getByRole('button', { name: 'Join' })).toBeVisible();
  });

  describe('the chat after the session (#1935)', () => {
    const LABEL = 'You wrote this in the chat, and it was not sent. You can copy your words.';
    const withChat = (props: Partial<React.ComponentProps<typeof EventRoom>> = {}) => (
      <AppDataProvider>
        <EventRoom event={roomEvent()} ids={ROOM_IDS} now={new Date()} makes={world.api.makes} {...props} />
      </AppDataProvider>
    );
    afterEach(() => {
      reader.cuid = 'u1';
    });

    it('keeps the words that a person typed when the session ended, until they close them, and for nobody else', async () => {
      vi.setSystemTime(START + MINUTE);
      world.api.openRoom();
      const { unmount } = await show(withChat());
      await press('Join');
      fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Join' }));
      await passes(200);
      await press('Chat');
      await passes(500);
      fireEvent.change(screen.getByRole('textbox', { name: 'Write in the chat' }), { target: { value: 'My last question' } });
      world.api.closeRoom();
      await passes(1000);
      expect(region()).toHaveTextContent('This session is over.');
      expect(within(region()).getByRole('textbox', { name: LABEL })).toHaveValue('My last question');
      // The person comes back to the page. Then somebody else signs in, in the same tab
      unmount();
      reader.cuid = 'u2';
      const other = await show(withChat());
      expect(region()).toHaveTextContent('This session is over.');
      expect(within(region()).queryByRole('textbox')).toBeNull();
      other.unmount();
      reader.cuid = 'u1';
      await show(withChat());
      await press('Discard');
      expect(within(region()).queryByRole('textbox')).toBeNull();
      expect(screen.getByRole('heading', { name: 'Live room' })).toHaveFocus();
    });

    it('shows a reply and an edit too, and nothing while the room is open', async () => {
      vi.setSystemTime(START + MINUTE);
      const texts = textsOf('u1', { communityCuid: 'c1', communitySlug: '', cuid: 'e1', spaceCuid: 's1' });
      texts.field('m1').set('My reply');
      texts.startEdit('m2', 'Before').set('After');
      texts.startEdit('m3', 'Not touched');
      world.api.openRoom();
      const { unmount } = await show(withChat());
      expect(within(region()).queryByRole('textbox')).toBeNull();
      world.api.closeRoom();
      unmount();
      await show(withChat());
      const words = () =>
        within(region())
          .queryAllByRole<HTMLTextAreaElement>('textbox')
          .map((one) => one.value);
      expect(words()).toEqual(['My reply', 'After']);
      fireEvent.click(screen.getAllByRole('button', { name: 'Discard' })[1] as HTMLElement);
      await passes();
      expect(words()).toEqual(['My reply']);
    });

    it('leads to the messages of the page when a session is over, and only when there are some', async () => {
      vi.setSystemTime(START + MINUTE);
      world.api.openRoom();
      const onReadChat = vi.fn();
      const props = { chatCount: 12, onReadChat };
      const { rerender } = await show(withChat(props));
      expect(screen.queryByRole('button', { name: 'Read the chat (12)' })).toBeNull();
      world.api.closeRoom();
      await passes(70_000);
      await press('Read the chat (12)');
      expect(onReadChat).toHaveBeenCalledOnce();
      rerender(withChat({ ...props, chatCount: 0 }));
      expect(screen.queryByRole('button', { name: /^Read the chat/ })).toBeNull();
    });
  });

  it('says that it is over when the event is cancelled while the person is there', async () => {
    world.api.openRoom();
    const { rerender } = await show(block());
    await press('Join');
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Join' }));
    await passes(100);
    rerender(block(roomEvent({ state: 'cancelled' })));
    world.api.closeRoom('event');
    await passes(100);
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(region()).toHaveTextContent('This session is over.');
    expect(within(region()).queryByRole('button')).toBeNull();
  });

  it('never says "open" and "over" together, also before our server answers', async () => {
    world.api.openRoom();
    await show(block());
    await press('Join');
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Join' }));
    await passes(100);
    vi.mocked(calls.get).mockImplementation(() => new Promise(() => undefined));
    world.api.closeRoom('host');
    await passes(100);
    expect(region()).toHaveTextContent('This session is over.');
    expect(region()).not.toHaveTextContent('The room is open');
  });

  it('gives the camera, the microphone and the place back when the page goes', async () => {
    world.api.openRoom();
    const { unmount } = await show(block());
    await press('Join');
    await press('Use my microphone');
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Join' }));
    await passes(100);
    unmount();
    await passes(100);
    expect(world.browser.live('microphone')).toEqual([]);
    expect(world.api.connection.getState().status).toBe('closed');
    expect(calls.leave).toHaveBeenCalledOnce();
  });

  describe('a plan without live rooms (#1910)', () => {
    const OWNER = {
      message:
        'The room of this event cannot open: live rooms are in the plan Oak. Choose an address or a place, so that people know where to go.',
      plan_url: '/tests/plan',
    };
    const HOST = {
      message:
        'The room of this event cannot open: this community has no live rooms at the moment. Choose an address or a place, or ask the owner or an admin.',
    };
    const MEMBER = { message: 'The room cannot open at the moment. The host can choose another place for this event.' };
    const buttons = () => within(region()).queryAllByRole('button');

    it.each([
      ['two hours before the start', -120],
      ['ten minutes before it', -10],
      ['during the event', 20],
    ])('says to each reader why the room cannot open, and offers no button: %s', async (_name, minutes) => {
      vi.setSystemTime(START + minutes * MINUTE);
      for (const [cannot_open, can_run, links] of [
        [OWNER, true, 1],
        [HOST, true, 0],
        [MEMBER, false, 0],
      ] as const) {
        world.api.room = { can_run, cannot_open };
        const { unmount, container } = await show(block());
        // The words of the server and nothing beside them: no time at which it opens, and no "The first 12 people get in."
        expect(
          region()
            .textContent.replace(/See the plans\s*$/, '')
            .trim(),
        ).toBe(`Live room${cannot_open.message}`);
        expect(buttons()).toEqual([]);
        const plans = within(region()).queryAllByRole('link', { name: 'See the plans' });
        expect(plans.map((link) => link.getAttribute('href'))).toEqual(links === 1 ? ['/tests/plan'] : []);
        // It comes by itself when the plan ends: a screen reader reads it
        expect(within(region()).getByRole('status')).toHaveTextContent(cannot_open.message);
        expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
        unmount();
      }
    });

    it('puts the notice in the place of "Open the room" on a page from before, with the focus on the title', async () => {
      world.api.room = { can_run: true };
      await show(block());
      world.api.next.open = [refusedByPlan(OWNER.message, OWNER.plan_url)];
      const button = screen.getByRole('button', { name: 'Open the room' });
      button.focus();
      await press('Open the room');

      expect(region()).toHaveTextContent(OWNER.message);
      expect(within(region()).getByRole('link', { name: 'See the plans' })).toHaveAttribute('href', '/tests/plan');
      expect(buttons()).toEqual([]);
      expect(screen.queryByText(/You can open the room now/)).toBeNull();
      expect(screen.getByRole('heading', { name: 'Live room' })).toHaveFocus();
      expect(screen.queryByRole('dialog')).toBeNull();

      // An answer from after the plan came back
      world.api.room = { can_run: true };
      await passes(80_000);
      expect(screen.getByRole('button', { name: 'Open the room' })).toBeVisible();
      expect(region()).not.toHaveTextContent('cannot open');
    });

    it.each([
      ['on the button: the title gets it', true],
      ['elsewhere: it stays', false],
    ])('comes by itself when the plan ends, with the focus %s', async (_name, isOnButton) => {
      world.api.room = { can_run: true };
      await show(
        <div>
          <button type="button">Something else</button>
          {block()}
        </div>,
      );
      const other = screen.getByRole('button', { name: 'Something else' });
      (isOnButton ? screen.getByRole('button', { name: 'Open the room' }) : other).focus();
      world.api.room = { can_run: true, cannot_open: HOST };
      document.dispatchEvent(new Event('visibilitychange'));
      await passes();
      expect(region()).toHaveTextContent(HOST.message);
      expect(buttons()).toEqual([]);
      expect(isOnButton ? screen.getByRole('heading', { name: 'Live room' }) : other).toHaveFocus();
    });

    it('keeps "Join" in a session that is open, also when the answer has the words of the plan', async () => {
      world.api.openRoom();
      world.api.room = { ...world.api.room, can_run: true, cannot_open: OWNER };
      await show(block());
      expect(screen.getByRole('button', { name: 'Join' })).toBeVisible();
      expect(region()).not.toHaveTextContent('cannot open');
    });

    it('says nothing about the plan when the event is cancelled while a person is in its room', async () => {
      world.api.openRoom();
      world.api.room = { ...world.api.room, can_run: true };
      const { rerender } = await show(block());
      await press('Join');
      fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Join' }));
      await passes(100);
      world.api.room = { ...world.api.room, cannot_open: OWNER };
      world.api.closeRoom('host');
      rerender(block(roomEvent({ state: 'cancelled' })));
      await passes(200);
      expect(region()).toHaveTextContent('This session is over.');
      expect(region()).not.toHaveTextContent('cannot open');
    });

    it('keeps the words of the plan when the next question gets no answer', async () => {
      world.api.room = { cannot_open: MEMBER };
      await show(block());
      world.api.next.get = [refused(503)];
      document.dispatchEvent(new Event('visibilitychange'));
      await passes();
      expect(region()).toHaveTextContent(MEMBER.message);
      expect(region()).not.toHaveTextContent('do not answer');
    });

    it('goes on asking: the page says it when the plan is back and the room opens', async () => {
      world.api.room = { cannot_open: MEMBER };
      await show(block());
      await passes(80_000);
      expect(region()).toHaveTextContent(MEMBER.message);
      world.api.room = {};
      world.api.openRoom();
      await passes(80_000);
      expect(screen.getByRole('button', { name: 'Join' })).toBeVisible();
    });

    it.each([
      ['on nothing', false],
      ['on another button', true],
    ])('takes no focus later, when the button went away with it for an open room: the focus is %s', async (_name, isElsewhere) => {
      const look = async () => {
        document.dispatchEvent(new Event('visibilitychange'));
        await passes();
      };
      world.api.room = { can_run: true };
      await show(
        <div>
          <button type="button">Something else</button>
          {block()}
        </div>,
      );
      screen.getByRole('button', { name: 'Open the room' }).focus();
      world.api.openRoom();
      await look();
      expect(screen.queryByRole('button', { name: 'Open the room' })).toBeNull();
      const other = screen.getByRole('button', { name: 'Something else' });
      if (isElsewhere) {
        other.focus();
      }
      world.api.room = { can_run: true, cannot_open: HOST };
      world.api.closeRoom('host');
      await look();
      expect(region()).toHaveTextContent(HOST.message);
      expect(isElsewhere ? other : document.body).toHaveFocus();
    });

    it('takes no focus from the page when nobody was on the button', async () => {
      world.api.room = { can_run: true };
      await show(block());
      world.api.room = { can_run: true, cannot_open: HOST };
      document.dispatchEvent(new Event('visibilitychange'));
      await passes();
      expect(region()).toHaveTextContent(HOST.message);
      expect(document.body).toHaveFocus();
    });

    it('reads no older answer after the refusal', async () => {
      world.api.room = { can_run: true };
      await show(block());
      // A question that was on its way before the press: its answer comes after the refusal
      let late: (answer: unknown) => void = () => undefined;
      const before = { ok: true, data: world.api.answer() };
      vi.mocked(calls.get).mockImplementationOnce(() => new Promise((resolve) => (late = resolve as typeof late)));
      document.dispatchEvent(new Event('visibilitychange'));
      world.api.next.open = [refusedByPlan(HOST.message)];
      await press('Open the room');
      late(before);
      await passes(50);
      expect(region()).toHaveTextContent(HOST.message);
      expect(buttons()).toEqual([]);
    });

    it('goes on with a session that is open, and says it after the session only', async () => {
      world.api.openRoom();
      await show(block());
      expect(screen.getByRole('button', { name: 'Join' })).toBeVisible();
      await press('Join');
      fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Join' }));
      await passes(100);
      // The plan ended meanwhile, and the host ends the session before the planned start
      vi.setSystemTime(START - 20 * MINUTE);
      world.api.room = { can_run: false, cannot_open: MEMBER };
      world.api.closeRoom('host');
      await passes(100);
      expect(region()).toHaveTextContent('This session is over.');
      expect(region().textContent.match(/This session is over/g)).toHaveLength(1);
      expect(region()).toHaveTextContent(MEMBER.message);
      expect(region()).not.toHaveTextContent('when the room opens');
    });

    it('says to a member that the session is over, and to the people who run it also why it does not open again', async () => {
      vi.setSystemTime(START + 40 * MINUTE);
      const over = { ended_at: new Date(START + 30 * MINUTE), ended_because: 'host' } as const;
      world.api.room = { ...over, cannot_open: MEMBER };
      const { unmount } = await show(block());
      expect(region().textContent.trim()).toBe('Live roomThis session is over.');
      unmount();

      world.api.room = { ...over, can_run: true, cannot_open: OWNER };
      await show(block());
      expect(region()).toHaveTextContent('This session is over.');
      expect(region()).toHaveTextContent(OWNER.message);
      expect(buttons()).toEqual([]);
    });

    it('says nothing about it when the room does not open any more', async () => {
      vi.setSystemTime(START + 300 * MINUTE);
      world.api.room = { can_run: true, cannot_open: OWNER };
      await show(block());
      expect(region().textContent.trim()).toBe('Live roomThis session is over.');
    });
  });

  describe('"Back" of the browser', () => {
    it('closes the door, and the page stays', async () => {
      world.api.openRoom();
      const { href } = window.location;
      await show(block());
      await press('Join');
      expect(screen.getByRole('dialog', { name: /Before you go in/ })).toBeVisible();
      await back();
      expect(screen.queryByRole('dialog')).toBeNull();
      expect(window.location.href).toBe(href);
      expect(screen.getByRole('button', { name: 'Join' })).toBeVisible();
    });

    it('asks in the room each time, and the person stays in', async () => {
      world.api.openRoom();
      await world.api.comesIn('u2');
      await show(block());
      await press('Join');
      fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Join' }));
      await passes(100);
      for (let turn = 0; turn < 2; turn += 1) {
        await back();
        const question = within(screen.getByRole('dialog', { name: 'Leave the session?' }));
        expect(question.queryByRole('button', { name: 'End for everyone' })).toBeNull();
        fireEvent.click(question.getByRole('button', { name: 'Stay' }));
        await passes(500);
      }
      expect(world.api.connection.getState().status).toBe('open');
    });
  });
});

describe('where the block stands', () => {
  it.each([
    ['two hours before', -120, false],
    ['one hour before', -60, true],
    ['during it', 30, true],
    ['long after it', 300, false],
  ])('%s: before the details %s', (_name, minutes, isFirst) => {
    expect(isRoomFirst(roomEvent(), new Date(START + minutes * MINUTE))).toBe(isFirst);
  });
});
