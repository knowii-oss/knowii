import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, waitFor } from '@testing-library/react';
import { ROOM_IDS } from '@/test-utils/false-room-api';
import type { RoomWorld } from '@/test-utils/room-page';
import { endRoomWorld, passes, roomEvent, show, startRoomWorld } from '@/test-utils/room-page';
import type * as EventRoomFile from './EventRoom';
import { LiveRoom } from './LiveRoom';
import type * as RoomFrameFile from './RoomFrame';

const comes = vi.hoisted(() => ({ block: true, door: true }));
const file = (isThere: boolean) => {
  if (!isThere) throw new TypeError('Failed to fetch dynamically imported module');
};
vi.mock('./EventRoom', async (original) => {
  const { EventRoom } = await original<typeof EventRoomFile>();
  return {
    get EventRoom() {
      file(comes.block);
      return EventRoom;
    },
  };
});
vi.mock('./RoomFrame', async (original) => {
  const { RoomFrame } = await original<typeof RoomFrameFile>();
  return {
    get RoomFrame() {
      file(comes.door);
      return RoomFrame;
    },
  };
});
vi.mock('@inertiajs/react', () => ({
  usePage: () => ({ props: { auth: { user: { cuid: 'u1', name: 'Ada Lovelace', username: 'ada', avatar_url: null } } } }),
  router: { on: vi.fn() },
}));

let world: RoomWorld;
const live = (event = roomEvent()) => <LiveRoom event={event} ids={ROOM_IDS} now={new Date()} makes={world.api.makes} />;

beforeEach(() => {
  Object.assign(comes, { block: true, door: true });
  world = startRoomWorld();
  world.api.openRoom();
});
afterEach(endRoomWorld);

describe('the files of a live room (#1933)', () => {
  it('says that the block did not come, and "Try again" gets it', async () => {
    const error = vi.spyOn(console, 'error').mockImplementation(() => undefined);
    comes.block = false;
    await show(
      <>
        <p>The event</p>
        {live()}
      </>,
    );
    await passes(100);
    expect(screen.getByText('The event')).toBeVisible();
    expect(await screen.findByRole('alert')).toHaveTextContent('We could not show the live room.');
    comes.block = true;
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    await passes(100);
    expect(await screen.findByRole('button', { name: 'Join' })).toBeVisible();
    // The button that had the focus is gone
    await waitFor(() => expect(screen.getByRole('heading', { name: 'The room is open' })).toHaveFocus());
    expect(error).toHaveBeenCalled();
  });

  it('says that the door did not come, turns nothing on, and gets it with the next press', async () => {
    await show(live());
    comes.door = false;
    fireEvent.click(await screen.findByRole('button', { name: 'Join' }));
    await passes(100);
    expect(await screen.findByRole('alert')).toHaveTextContent('We could not load the live room. Try again.');
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(world.browser.asked).toEqual([]);
    comes.door = true;
    fireEvent.click(screen.getByRole('button', { name: 'Join' }));
    await passes(100);
    expect(await screen.findByRole('dialog')).toBeVisible();
  });

  it('says what happened when the event loses its room', async () => {
    const { rerender } = await show(live());
    fireEvent.click(await screen.findByRole('button', { name: 'Join' }));
    expect(await screen.findByRole('dialog')).toBeVisible();
    rerender(live(roomEvent({ has_room: false, meeting_url: 'https://meet.example.com/x' })));
    await passes(100);
    expect(document.body).not.toHaveTextContent('We could not show');
    expect(screen.getByRole('dialog')).toBeInTheDocument();
  });
});
