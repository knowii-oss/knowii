import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import axe from 'axe-core';
import { knowiiApiClient } from '@knowii/common';
import { EVENT_END, EVENT_START } from '@/test-utils/events';
import { deviceError } from '@/test-utils/false-devices';
import { refused } from '@/test-utils/false-room-api';
import type { RoomWorld } from '@/test-utils/room-page';
import { ROOM_TIMES, endRoomWorld, passes, show, startRoomWorld } from '@/test-utils/room-page';
import { RoomFrame } from './RoomFrame';

vi.mock('@inertiajs/react', () => ({ router: { on: vi.fn() } }));

let world: RoomWorld;
let stop: () => void;
const { room: calls } = knowiiApiClient.communities.events;
const me = { cuid: 'u1', name: 'Ada Lovelace', username: 'ada', avatar_url: null };
const press = async (name: string | RegExp) => {
  fireEvent.click(screen.getByRole('button', { name }));
  await passes(50);
};
const controls = () => within(screen.getByRole('group', { name: 'Your controls' }));
const other = (cuid: string) => {
  const connection = world.api.others.get(cuid);
  if (!connection) throw new Error(`${cuid} is not there`);
  return connection;
};

async function goIn(people = ['u2']) {
  for (const cuid of people) {
    await world.api.comesIn(cuid);
  }
  stop = world.session.start(ROOM_TIMES);
  await passes();
  world.session.toDoor();
  const view = await show(
    <RoomFrame session={world.session} title="Review of the week" when="" endsAt={EVENT_END} me={me} hostName="Ben Host" />,
  );
  await press('Join');
  await passes(100);
  return view;
}

beforeEach(() => {
  world = startRoomWorld();
  world.api.openRoom();
});
afterEach(async () => {
  stop();
  await passes();
  endRoomWorld();
});

describe('a live room (#1933)', () => {
  it('shows the people with their name and their state in words, and the title has the focus', async () => {
    await goIn();
    expect(screen.getByRole('heading', { name: 'Review of the week' })).toHaveFocus();
    expect(screen.getByText('ends at 17:00')).toBeVisible();
    const people = within(screen.getByRole('list', { name: 'Who is here' })).getAllByRole('listitem');
    expect(people.map((one) => one.textContent)).toEqual([
      expect.stringContaining('You, microphone off'),
      expect.stringContaining('Ben Host, microphone off'),
    ]);
    other('u2').is({ speaking: true, weak: true });
    await passes();
    expect(screen.getByText(', speaking, microphone off, weak connection')).toBeInTheDocument();
    expect(
      (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations,
    ).toEqual([]);
  });

  it('turns the microphone and the camera on and off, each with one press', async () => {
    await goIn();
    // The name says the state, so "pressed" does not say it a second time
    expect(controls().getByRole('button', { name: 'Microphone off' })).not.toHaveAttribute('aria-pressed');
    const said = (words: string) => screen.getAllByRole('status').filter((one) => one.textContent === words);
    expect(said('Microphone off')).toHaveLength(1);
    await press('Microphone off');
    expect(said('Microphone on')).toHaveLength(1);
    expect(world.api.connection.sent('microphone')).toBeDefined();
    await press('Microphone on');
    expect(world.api.connection.sent('microphone')).toBeUndefined();
    await press('Camera off');
    expect(calls.setCamera).toHaveBeenCalledWith('c1', 's1', 'e1', true);
    expect(world.api.connection.sent('camera')).toBeDefined();
  });

  it('opens what to do when the browser refuses the microphone', async () => {
    await goIn();
    world.browser.permission = 'denied';
    world.browser.refuses = { microphone: deviceError('NotAllowedError') };
    await press('Microphone off');
    expect(screen.getByRole('dialog', { name: 'Camera and microphone' })).toHaveTextContent(
      'Your browser does not give us the microphone.',
    );
  });

  it('says the words of our server when no camera is left, and the camera goes off', async () => {
    await goIn();
    world.api.next.setCamera = [refused(422, '12 cameras are on, and that is the most.')];
    await press('Camera off');
    expect(screen.getByText('12 cameras are on, and that is the most.')).toBeVisible();
    expect(controls().getByRole('button', { name: 'Camera off' })).toBeVisible();
    await passes(9000);
    expect(screen.queryByText('12 cameras are on, and that is the most.')).toBeNull();
  });

  it('says that the person is alone, that the browser holds the sound, and that it connects again', async () => {
    world.api.room = { can_run: true };
    await goIn([]);
    expect(screen.getByText('Nobody else is here yet.')).toBeVisible();
    expect(screen.getByText('The members who open the event read "The room is open".')).toBeVisible();
    world.api.connection.holdSound();
    world.api.connection.breaks(true);
    await passes();
    expect(screen.getByText('Connecting again')).toBeVisible();
    screen.getByRole('button', { name: 'Hear the others' }).focus();
    await press('Hear the others');
    // The button goes with its banner
    await waitFor(() => expect(screen.getByRole('heading', { name: 'Review of the week' })).toHaveFocus());
    expect(screen.queryByText('Your browser holds the sound back.')).toBeNull();
    world.api.connection.breaks(false);
    await passes();
    expect(screen.queryByText('Connecting again')).toBeNull();
  });

  it('never says "yet" after somebody was there (#1976)', async () => {
    await goIn();
    await other('u2').close();
    await passes();
    expect(screen.getByText('Nobody else is here now.')).toBeVisible();
    expect(screen.queryByText(/here yet/)).toBeNull();
  });

  it('shows the word of the button that leads out on a phone too (#1976)', async () => {
    await goIn();
    expect(within(controls().getByRole('button', { name: 'Leave' })).getByText('Leave')).not.toHaveClass('max-sm:hidden');
    expect(within(controls().getByRole('button', { name: 'More' })).getByText('More')).toHaveClass('max-sm:hidden');
  });

  it('says when a call takes the microphone, and when a device goes away', async () => {
    await goIn();
    await press('Microphone off');
    world.browser.live('microphone')[0]?.emit('mute');
    await passes();
    expect(screen.getByText('Nobody hears you. Another app or a call uses the microphone.')).toBeVisible();
    world.browser.live('microphone')[0]?.emit('unmute');
    await passes();
    expect(screen.queryByText(/Nobody hears you/)).toBeNull();
    world.browser.live('microphone')[0]?.emit('ended');
    await passes();
    expect(screen.getByText('The microphone went away.')).toBeVisible();
    expect(controls().getByRole('button', { name: 'Microphone off' })).toBeVisible();
  });

  it('says when and why the room closes, and never a time that is over', async () => {
    const at = new Date(Date.parse(EVENT_START) + 60_000);
    world.api.room = { closes_at: at, closes_because: 'no_host' };
    await goIn();
    expect(screen.getByText('The host left. The room closes at 16:01 unless a host comes back.')).toBeVisible();
    await passes(75_000);
    expect(screen.getByText('This room closes in a moment.')).toBeVisible();
  });

  it('keeps one person large, from the list of the people too', async () => {
    await goIn(['u2', 'u3', 'u4', 'u5']);
    await press('5 people');
    const list = screen.getByRole('dialog', { name: 'Who is here (5)' });
    expect(within(list).getByText('Ada Lovelace (you)')).toBeVisible();
    expect(within(list).getByText(/can run the session/)).toBeVisible();
    fireEvent.click(within(list).getByRole('button', { name: 'Keep large: Cem Aksoy' }));
    await passes(500);
    await press('5 people');
    expect(screen.getByRole('button', { name: 'Keep large: Cem Aksoy' })).toHaveAttribute('aria-pressed', 'true');
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    await passes(500);
    await press('Kept large: stop keeping Cem Aksoy large');
    expect(screen.queryByRole('button', { name: /stop keeping Cem Aksoy/ })).toBeNull();
    await press('Show everybody');
    expect(screen.getByRole('button', { name: 'Show the speaker' })).toBeVisible();
  });

  it('opens the list of the people from "and more"', async () => {
    await goIn(['u2', 'u3', 'u4', 'u5', 'u6', 'u7', 'u8']);
    await press('and 2 more: show the list of the people');
    expect(screen.getByRole('dialog', { name: 'Who is here (8)' })).toBeVisible();
  });

  it('asks for the name of somebody new', async () => {
    await goIn();
    vi.mocked(calls.get).mockClear();
    await world.api.comesIn('u3');
    await passes(50);
    expect(calls.get).toHaveBeenCalled();
    expect(screen.getByText('Cem Aksoy')).toBeInTheDocument();
  });

  describe('the keys', () => {
    const key = (type: 'keyDown' | 'keyUp', init: object, target: Element = document.body) => fireEvent[type](target, init);

    it('turns the devices on and off with Ctrl+D and Ctrl+E, and with no single letter', async () => {
      await goIn();
      key('keyDown', { key: 'd' });
      key('keyDown', { key: 'd', ctrlKey: true, altKey: true });
      await passes(50);
      expect(world.browser.asked).toEqual([]);
      // `false`: the browser does not make a bookmark
      expect(key('keyDown', { key: 'd', ctrlKey: true })).toBe(false);
      key('keyDown', { key: 'd', ctrlKey: true, repeat: true });
      key('keyDown', { key: 'e', ctrlKey: true });
      await passes(50);
      expect(controls().getByRole('button', { name: 'Microphone on' })).toBeVisible();
      expect(controls().getByRole('button', { name: 'Camera on' })).toBeVisible();
    });

    it('speaks while the space bar is held, and a short press is a press', async () => {
      await goIn();
      const button = controls().getByRole('button', { name: 'Camera off' });
      key('keyDown', { key: ' ' }, button);
      await passes(100);
      // `true`: the button gets its press
      expect(key('keyUp', { key: ' ' }, button)).toBe(true);
      await passes(400);
      expect(world.browser.asked).toEqual([]);

      key('keyDown', { key: ' ' }, button);
      await passes(400);
      expect(world.api.connection.sent('microphone')).toBeDefined();
      expect(key('keyUp', { key: ' ' }, button)).toBe(false);
      await passes(50);
      expect(world.api.connection.sent('microphone')).toBeUndefined();
    });

    it('ends the speech when another window takes the keys', async () => {
      await goIn();
      key('keyDown', { key: ' ' });
      await passes(400);
      fireEvent.blur(window);
      await passes(50);
      expect(world.api.connection.sent('microphone')).toBeUndefined();
    });

    it('goes off with the switch', async () => {
      await goIn();
      await press('More');
      fireEvent.click(screen.getByRole('switch', { name: 'Use these keys' }));
      fireEvent.click(screen.getByRole('button', { name: 'Close' }));
      await passes(500);
      key('keyDown', { key: 'd', ctrlKey: true });
      await passes(50);
      expect(world.browser.asked).toEqual([]);
    });
  });

  describe('leaving', () => {
    it('leaves with one press', async () => {
      await goIn();
      await press('Leave');
      expect(world.session.getState()).toMatchObject({ step: 'page', back: 'left' });
      expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('tells the only person who can run it what happens, and ends it for everybody', async () => {
      world.api.room = { can_run: true };
      await goIn(['u3', 'u4']);
      await press('Leave');
      const dialog = within(screen.getByRole('dialog', { name: 'Leave the session?' }));
      expect(dialog.getByText('Nobody else can run this session. It closes 10 minutes after you leave.')).toBeVisible();
      expect(dialog.getByText('2 people go out now, and everybody reads that the session is over.')).toBeVisible();
      world.api.next.end = [refused(503, 'The rooms do not answer.')];
      fireEvent.click(dialog.getByRole('button', { name: 'End for everyone' }));
      await passes(50);
      expect(dialog.getByRole('alert')).toHaveTextContent('The rooms do not answer.');
      fireEvent.click(dialog.getByRole('button', { name: 'End for everyone' }));
      await passes(50);
      expect(world.session.getState()).toMatchObject({ step: 'page', back: 'over' });
    });

    it('asks the browser to ask before the tab closes, and only in the room', async () => {
      const asks = () => !fireEvent(window, new Event('beforeunload', { cancelable: true }));
      await goIn();
      expect(asks()).toBe(true);
      await press('Leave');
      await waitFor(() => expect(asks()).toBe(false));
    });
  });
});
