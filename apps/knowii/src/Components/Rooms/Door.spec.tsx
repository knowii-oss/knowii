import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { knowiiApiClient } from '@knowii/common';
import { deviceError } from '@/test-utils/false-devices';
import { refused } from '@/test-utils/false-room-api';
import type { RoomWorld } from '@/test-utils/room-page';
import { ROOM_TIMES, endRoomWorld, passes, show, startRoomWorld } from '@/test-utils/room-page';
import { EVENT_END } from '@/test-utils/events';
import { AccountTimeZoneProvider } from '../ui/AccountTimeZone';
import { Door } from './Door';
import { ROOM_DEVICES_KEY } from './room-devices';

let world: RoomWorld;
let stop: () => void;
const me = { cuid: 'u1', name: 'Ada Lovelace', username: 'ada', avatar_url: null };
const press = async (name: string | RegExp) => {
  fireEvent.click(screen.getByRole('button', { name }));
  await passes();
};

async function stand(people = ['u2']) {
  for (const cuid of people) {
    await world.api.comesIn(cuid);
  }
  stop = world.session.start(ROOM_TIMES);
  await passes();
  world.session.toDoor();
  return show(<Door session={world.session} me={me} hostName="Ben Host" endsAt={EVENT_END} />);
}

beforeEach(() => {
  world = startRoomWorld();
  world.api.openRoom();
});
afterEach(() => {
  stop();
  endRoomWorld();
});

describe('the door of a live room (#1933)', () => {
  it('does not count this person among the others: a tab that crashed is there for a moment more', async () => {
    await stand(['u1']);
    expect(screen.getByRole('heading', { name: 'Nobody else is there yet.' })).toBeVisible();
    expect(screen.queryByRole('list', { name: 'Who is here' })).not.toBeInTheDocument();
  });

  it('asks a person who is there on another device, and moves them here with one press (#1934)', async () => {
    const { container } = await stand(['u1', 'u2']);
    expect(screen.getByText('You are in this session on another device. Move it here?')).toHaveAttribute('role', 'status');
    expect(screen.getByRole('heading', { name: 'Ben Host is there.' })).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Join' })).toBeNull();
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    const button = screen.getByRole('button', { name: 'Move it here' });
    button.focus();
    await press('Move it here');
    await passes(100);
    expect(world.session.getState().step).toBe('in');
    expect(world.api.others.get('u1')?.getState()).toMatchObject({ status: 'closed', closed: 'elsewhere' });
    // A press moves it, whatever the last device was
    expect(vi.mocked(knowiiApiClient.communities.events.room.join).mock.lastCall?.[3]).toEqual({ device: expect.any(String) });
  });

  it('keeps the focus on the button when the other device goes (#1934)', async () => {
    await stand(['u1']);
    screen.getByRole('button', { name: 'Move it here' }).focus();
    await world.api.others.get('u1')?.close();
    await passes(14_000);
    expect(screen.getByRole('button', { name: 'Join' })).toHaveFocus();
    expect(screen.queryByText(/on another device/)).toBeNull();
  });

  it.each([
    ['before the end of the event', '2026-11-18T16:30:00Z', 'Your access ends at 16:30.'],
    ['at the end of the event', EVENT_END, null],
    ['never', null, null],
  ])('says when the access ends, only when it is before the event does: %s (#1934)', async (_when, end, words) => {
    world.api.room = { access_ends_at: end === null ? null : new Date(end) };
    await stand();
    if (words === null) {
      expect(screen.queryByText(/Your access ends/)).toBeNull();
    } else {
      expect(screen.getByText(words)).toBeVisible();
    }
  });

  it('says the end of the access in the time zone of the account (#1934)', async () => {
    world.api.room = { access_ends_at: new Date('2026-11-18T16:30:00Z') };
    stop = world.session.start(ROOM_TIMES);
    await passes();
    world.session.toDoor();
    await show(
      <AccountTimeZoneProvider value="Asia/Tokyo">
        <Door session={world.session} me={me} hostName="Ben Host" endsAt={EVENT_END} />
      </AccountTimeZoneProvider>,
    );
    expect(screen.getByText(/^Your access ends at 01:30/)).toBeVisible();
  });

  it('asks the browser for nothing before a press, and says who is there and that nothing is recorded', async () => {
    const { container } = await stand(['u2', 'u3', 'u4', 'u5']);
    expect(world.browser.asked).toEqual([]);
    expect(screen.getByRole('heading', { name: 'Ben Host, Cem Aksoy, Dana Ruiz and 1 more are there.' })).toBeVisible();
    expect(screen.getByRole('list', { name: 'Who is here' }).children).toHaveLength(4);
    expect(screen.getByText('Ben Host hosts this session.')).toBeVisible();
    expect(screen.getByText('Nobody sees or hears you yet.')).toBeVisible();
    expect(
      screen.getByText(
        'This session is not recorded. We keep no list of who came. What you write in the chat stays on the page of the event, for everybody who can open it.',
      ),
    ).toBeVisible();
    expect(screen.getByText('You go in with the microphone and the camera off. You can turn them on in the room.')).toBeVisible();
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it('says nothing about who is there before it knows it (#1976)', async () => {
    let answers = (): void => undefined;
    const cem = await world.api.comesIn('u3');
    stop = world.session.start(ROOM_TIMES);
    await passes();
    await cem.close();
    await world.api.comesIn('u2');
    vi.mocked(knowiiApiClient.communities.events.room.get).mockImplementationOnce(async () => {
      await new Promise<void>((done) => (answers = done));
      return { ok: true, data: world.api.answer() } as Awaited<ReturnType<typeof knowiiApiClient.communities.events.room.get>>;
    });
    world.session.toDoor();
    await show(<Door session={world.session} me={me} hostName={null} endsAt={EVENT_END} />);
    expect(screen.queryByText(/ there/)).toBeNull();
    answers();
    await passes();
    expect(screen.getByRole('heading', { name: 'Ben Host is there.' })).toBeVisible();
  });

  it('goes in without any device', async () => {
    await stand();
    await press('Join');
    await passes(100);
    expect(world.session.getState().step).toBe('in');
    expect(world.browser.asked).toEqual([]);
  });

  it('shows the own picture, and says what goes in', async () => {
    await stand();
    await press('Use my camera');
    expect(screen.getByLabelText('Your picture')).toBeVisible();
    expect(screen.getByRole('button', { name: 'Camera on' })).not.toHaveAttribute('aria-pressed');
    expect(screen.getByText('You go in with the microphone off.')).toBeVisible();
    await press('Use my microphone');
    expect(screen.queryByText(/You go in with/)).toBeNull();
    await press('Camera on');
    expect(screen.queryByLabelText('Your picture')).toBeNull();
    expect(world.browser.live('camera')).toEqual([]);
  });

  it('says that the browser asks, while it asks', async () => {
    await stand();
    const answer = world.browser.holdBack();
    await press('Use my microphone');
    expect(screen.getByText('Your browser asks. Choose "Allow".')).toBeVisible();
    answer();
    await passes();
    expect(screen.queryByText('Your browser asks. Choose "Allow".')).toBeNull();
  });

  it('says after some seconds of silence that it hears nothing', async () => {
    await stand();
    await press('Use my microphone');
    expect(screen.getByText('Say something: the bar moves when we hear you.')).toBeVisible();
    await passes(7000);
    expect(screen.getByText(/We hear nothing/)).toBeVisible();
  });

  it('says what to do about a refusal, tries again, and still lets the person in', async () => {
    await stand();
    world.browser.permission = 'denied';
    world.browser.refuses = { camera: deviceError('NotAllowedError') };
    await press('Use my camera');
    const alert = screen.getByRole('alert');
    expect(alert).toHaveTextContent('Your browser does not give us the camera.');
    expect(alert).toHaveTextContent('Turn the camera on.');
    expect(alert).toHaveTextContent('You can go in without it.');
    expect(screen.getByRole('button', { name: 'Join' })).toBeEnabled();
    world.browser.refuses = {};
    await press('Try again');
    expect(screen.queryByRole('alert')).toBeNull();
    expect(screen.getByRole('button', { name: 'Camera on' })).toBeVisible();
  });

  it('lets a person choose another device when there are two', async () => {
    world.browser.devices.push({ kind: 'audioinput', deviceId: 'microphone-2', label: 'The headset' });
    await stand();
    expect(screen.queryByText('Choose another microphone or camera')).toBeNull();
    await press('Use my microphone');
    fireEvent.click(screen.getByText('Choose another microphone or camera'));
    const user = userEvent.setup({ advanceTimers: (ms) => void vi.advanceTimersByTime(ms) });
    await user.click(screen.getByLabelText('Microphone'));
    await user.click(await screen.findByRole('option', { name: 'The headset' }));
    await passes();
    expect(world.session.devices.getState().microphone.chosen).toBe('microphone-2');
  });

  it('turns the microphone off once when many people are there, and does not remember it as a choice', async () => {
    localStorage.setItem(ROOM_DEVICES_KEY, JSON.stringify({ microphone: { id: 'microphone-1', off: false } }));
    await stand(['u2', 'u3', 'u4', 'u5', 'u6', 'u7', 'u8']);
    await passes();
    expect(screen.getByRole('button', { name: 'Microphone on' })).toBeVisible();
    await world.api.comesIn('u9');
    await passes(14_000);
    expect(screen.getByText('With so many people, you go in with the microphone off.')).toBeVisible();
    expect(JSON.parse(localStorage.getItem(ROOM_DEVICES_KEY) ?? '{}').microphone.off).toBe(false);
    // The person turns it on again, and it stays on
    await press('Use my microphone');
    await passes(14_000);
    expect(screen.getByRole('button', { name: 'Microphone on' })).toBeVisible();
  });

  it('says the words of our server when the room is full, counts down out of the way of a screen reader, and waits for a press when there is a place', async () => {
    await stand();
    world.api.next.join = [refused(422, 'The room is full. 12 people are there.')];
    await press('Join');
    await passes(50);
    expect(screen.getByRole('alert')).toHaveTextContent('The room is full. 12 people are there.');
    expect(screen.getByText(/We try again in \d+ seconds\./).closest('[aria-hidden]')).not.toBeNull();
    await passes(31_000);
    expect(world.session.getState().step).toBe('door');
    expect(screen.getByRole('alert')).toHaveTextContent('There is a place for you now. Press "Join" to go in.');
    expect(screen.queryByText(/We try again in/)).toBeNull();
    await press('Join');
    await passes(100);
    expect(world.session.getState().step).toBe('in');
  });

  it('plays a sound in the press, and says what to hear', async () => {
    const resume = vi.fn(async () => undefined);
    const part = () => ({
      frequency: {},
      gain: { setValueAtTime: vi.fn(), linearRampToValueAtTime: vi.fn(), exponentialRampToValueAtTime: vi.fn() },
      connect: (next: unknown) => next,
      start: vi.fn(),
      stop: vi.fn(),
    });
    vi.stubGlobal(
      'AudioContext',
      class {
        currentTime = 0;
        resume = resume;
        createOscillator = part;
        createGain = part;
      },
    );
    await stand();
    await press('Test the sound');
    expect(resume).toHaveBeenCalled();
    expect(screen.getByText(/You hear three notes now/)).toBeVisible();
  });
});
