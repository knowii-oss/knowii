import { StrictMode } from 'react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import type { SpaceEvent } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { startHistoryMoves } from '@/history-moves';
import { EVENT_START } from '@/test-utils/events';
import { ROOM_IDS, refused } from '@/test-utils/false-room-api';
import type { RoomWorld } from '@/test-utils/room-page';
import { endRoomWorld, passes, roomEvent, show, startRoomWorld } from '@/test-utils/room-page';
import { EventRoom } from './EventRoom';
import { isRoomFirst } from './live-room';
import { ROOM_DEVICES_KEY } from './room-devices';

vi.mock('@inertiajs/react', () => ({
  usePage: () => ({ props: { auth: { user: { cuid: 'u1', name: 'Ada Lovelace', username: 'ada', avatar_url: null } } } }),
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
