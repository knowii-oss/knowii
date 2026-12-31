import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { knowiiApiClient } from '@knowii/common';
import { EVENT_END } from '@/test-utils/events';
import type { FalseTrack } from '@/test-utils/false-devices';
import { ROOM_IDS, refused } from '@/test-utils/false-room-api';
import type { RoomWorld } from '@/test-utils/room-page';
import { CHAT_IDS, ROOM_TIMES, endRoomWorld, passes, roomEvent, show, startRoomWorld } from '@/test-utils/room-page';
import { EventRoom } from './EventRoom';
import { ROOM_DEVICES_KEY } from './room-devices';
import type { RoomDeviceKind } from './room-devices';
import { RoomFrame } from './RoomFrame';

vi.mock('@inertiajs/react', () => ({
  usePage: () => ({ props: { auth: { user: { cuid: 'u1', name: 'Ada Lovelace', username: 'ada', avatar_url: null } } } }),
  router: { on: vi.fn() },
}));

let world: RoomWorld;
let stop: () => void;
const { room: calls } = knowiiApiClient.communities.events;
const me = { cuid: 'u1', name: 'Ada Lovelace', username: 'ada', avatar_url: null };
const press = async (name: string | RegExp) => {
  fireEvent.click(screen.getByRole('button', { name }));
  await passes(50);
};
const key = async (type: 'keyDown' | 'keyUp', target: Element = document.body, ms = 400) => {
  fireEvent[type](target, { key: ' ' });
  await passes(ms);
};
const sent = (kind: RoomDeviceKind) => world.api.connection.sent(kind);
const first = (kind: RoomDeviceKind): FalseTrack => {
  const track = world.browser.live(kind)[0];
  if (!track) throw new Error(`No ${kind}`);
  return track;
};
const isVisible = async (state: DocumentVisibilityState, ms = 1500) => {
  vi.spyOn(document, 'visibilityState', 'get').mockReturnValue(state);
  document.dispatchEvent(new Event('visibilitychange'));
  await passes(ms);
};
const remember = (microphone: boolean, camera: boolean) =>
  localStorage.setItem(
    ROOM_DEVICES_KEY,
    JSON.stringify({ microphone: { id: 'microphone-1', off: !microphone }, camera: { id: 'camera-1', off: !camera } }),
  );
const remembered = () => JSON.parse(localStorage.getItem(ROOM_DEVICES_KEY) ?? '{}');

async function stand(people = ['u2']) {
  for (const cuid of people) {
    await world.api.comesIn(cuid);
  }
  stop = world.session.start(ROOM_TIMES);
  await passes();
  world.session.toDoor();
  await show(
    <RoomFrame chatIds={CHAT_IDS} session={world.session} title="Review" when="" endsAt={EVENT_END} me={me} hostName="Ben Host" />,
  );
}
async function goIn() {
  await stand();
  await press('Join');
  await passes(100);
}
const mutedIn = async () => {
  await goIn();
  await press('Microphone off');
  await press('Microphone on');
};

beforeEach(() => {
  stop = () => undefined;
  world = startRoomWorld();
  world.api.openRoom();
});
afterEach(async () => {
  stop();
  await passes();
  endRoomWorld();
});

describe('nobody hears or sees a person who did not choose it (#1933)', () => {
  it('is silent from the press on, also while the connection does something else', async () => {
    await goIn();
    await press('Microphone off');
    const track = sent('microphone');
    expect(track?.enabled).toBe(true);
    vi.spyOn(world.api.connection, 'send').mockImplementation(() => new Promise(() => undefined));
    await press('Microphone on');
    expect(track?.enabled).toBe(false);
    await press('Microphone off');
    expect(track?.enabled).toBe(true);
  });

  it('leaves a muted person muted when the headset goes away and the page is looked at again', async () => {
    await mutedIn();
    vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden');
    first('microphone').emit('ended');
    await isVisible('visible');
    expect(sent('microphone')).toBeUndefined();
    expect(world.browser.live('microphone')).toEqual([]);
  });

  it('leaves a camera off that somebody unplugged in front of the page', async () => {
    await goIn();
    await press('Camera off');
    first('camera').emit('ended');
    await isVisible('visible');
    expect(sent('camera')).toBeUndefined();
  });

  it('takes the same device back that the system took while the page was away, and no other one', async () => {
    await goIn();
    await press('Camera off');
    await isVisible('hidden');
    first('camera').emit('ended');
    await isVisible('visible');
    expect(sent('camera')).toBeDefined();
    expect(world.browser.asked.at(-1)).toMatchObject({ video: { deviceId: { exact: 'camera-1' } } });
  });

  it('leaves a headset off that somebody pulled out while the page was away', async () => {
    world.browser.devices.push({ kind: 'audioinput', deviceId: 'speaker-phone', label: 'The phone' });
    await goIn();
    await press('Microphone off');
    await isVisible('hidden');
    first('microphone').emit('ended');
    const [headset] = world.browser.devices.splice(0, 1);
    world.browser.changed();
    await passes();
    // It comes back later: that is no press either
    world.browser.devices.unshift(...(headset ? [headset] : []));
    world.browser.changed();
    await isVisible('visible');
    expect(sent('microphone')).toBeUndefined();
    expect(world.browser.live('microphone')).toEqual([]);
    expect(screen.getByRole('button', { name: 'Microphone off' })).toBeVisible();
  });

  it('does not take another microphone that has the same name in the browser ("default")', async () => {
    const named = (groupId: string) => ({ kind: 'audioinput', deviceId: 'default', label: 'Default', groupId });
    world.browser.devices = [named('headset')];
    await goIn();
    await press('Microphone off');
    await isVisible('hidden');
    first('microphone').emit('ended');
    world.browser.devices = [named('laptop')];
    await isVisible('visible');
    expect(sent('microphone')).toBeUndefined();
    expect(world.browser.live('microphone')).toEqual([]);
  });

  it('asks one time for a camera when the page shows two times quickly, and "off" wins over it', async () => {
    await goIn();
    await press('Camera off');
    await isVisible('hidden');
    first('camera').emit('ended');
    const asked = world.browser.asked.length;
    const answer = world.browser.holdBack();
    await isVisible('visible', 100);
    await isVisible('hidden', 100);
    await isVisible('visible');
    expect(world.browser.asked).toHaveLength(asked + 1);
    await isVisible('hidden', 100);
    await isVisible('visible');
    expect(world.browser.asked).toHaveLength(asked + 1);
    world.session.devices.turnOff('camera');
    answer();
    await passes(100);
    expect(sent('camera')).toBeUndefined();
    expect(world.browser.live('camera')).toEqual([]);
  });

  // What a call or another application does with a camera that is on, and the page shows again
  const takenAndBack = async (ms: number) => {
    await goIn();
    await press('Camera off');
    await isVisible('hidden', 0);
    first('camera').emit('ended');
    await isVisible('visible', ms);
  };

  it('turns nothing on after "Leave", when the system took the camera a moment before', async () => {
    await takenAndBack(300);
    await press('Leave');
    await passes(3000);
    expect(world.session.getState().step).toBe('page');
    expect(world.browser.live('camera')).toEqual([]);
  });

  it('leaves another camera off that the person chose before the first one came back', async () => {
    world.browser.devices.push({ kind: 'videoinput', deviceId: 'camera-2', label: 'The other camera' });
    await takenAndBack(300);
    world.session.devices.choose('camera', 'camera-2');
    await passes(3000);
    expect(world.browser.live('camera')).toEqual([]);
    expect(world.session.devices.getState().camera).toMatchObject({ on: false, chosen: 'camera-2' });
  });

  it('leaves a camera off that is gone, also when the browser did not say that it went', async () => {
    world.browser.devices.push({ kind: 'videoinput', deviceId: 'camera-2', label: 'The other camera' });
    await goIn();
    await press('Camera off');
    await isVisible('hidden');
    first('camera').emit('ended');
    await passes();
    world.browser.devices = world.browser.devices.filter((one) => one.deviceId !== 'camera-1');
    const asked = world.browser.asked.length;
    await isVisible('visible');
    expect(world.browser.asked).toHaveLength(asked);
    expect(sent('camera')).toBeUndefined();
  });

  it('gives a camera back at once when the browser answers with another piece of hardware', async () => {
    const named = (groupId: string) => ({ kind: 'videoinput', deviceId: 'camera-1', label: 'The camera', groupId });
    world.browser.devices = [named('first')];
    await takenAndBack(300);
    const answer = world.browser.holdBack();
    await passes(1000);
    world.browser.devices = [named('second')];
    answer();
    await passes(100);
    expect(sent('camera')).toBeUndefined();
    expect(world.browser.live('camera')).toEqual([]);
  });

  it('asks for nothing while the page is hidden again', async () => {
    await takenAndBack(900);
    const asked = world.browser.asked.length;
    const { enumerateDevices } = navigator.mediaDevices;
    let tell: () => void = () => undefined;
    vi.spyOn(navigator.mediaDevices, 'enumerateDevices').mockImplementationOnce(async () => {
      await new Promise<void>((done) => (tell = done));
      return enumerateDevices.call(navigator.mediaDevices);
    });
    await passes(200);
    await isVisible('hidden', 0);
    tell();
    await passes(100);
    expect(world.browser.asked).toHaveLength(asked);
  });

  it('keeps the microphone that the person chooses while a call holds the first one', async () => {
    world.browser.devices.push({ kind: 'audioinput', deviceId: 'headset', label: 'The headset' });
    await goIn();
    await press('Microphone off');
    first('microphone').emit('mute');
    const answer = world.browser.holdBack();
    world.session.devices.choose('microphone', 'headset');
    await isVisible('visible');
    answer();
    await passes(200);
    expect(sent('microphone')?.getSettings().deviceId).toBe('headset');
    expect(world.browser.live('microphone')).toHaveLength(1);
  });

  it('keeps the microphone of before when "Join" comes while the browser gives another one', async () => {
    world.browser.devices.push({ kind: 'audioinput', deviceId: 'headset', label: 'The headset' });
    await stand();
    await press('Use my microphone');
    const answer = world.browser.holdBack();
    world.session.devices.choose('microphone', 'headset');
    await passes();
    await press('Join');
    answer();
    await passes(200);
    expect(sent('microphone')?.getSettings().deviceId).toBe('microphone-1');
    expect(world.browser.live('microphone')).toHaveLength(1);
  });

  it('asks for nothing with "Try again" when a device that was off went away', async () => {
    await mutedIn();
    first('microphone').emit('ended');
    await passes();
    expect(world.session.devices.getState().microphone).toMatchObject({ on: false, problem: null });
    expect(screen.queryByRole('button', { name: 'Try again' })).toBeNull();
  });

  it('leaves a device that is off alone when a call held it', async () => {
    await mutedIn();
    first('microphone').emit('mute');
    await isVisible('visible');
    expect(sent('microphone')).toBeUndefined();
    expect(world.browser.asked).toHaveLength(1);
  });

  it('chooses another microphone in the room, and it stays off', async () => {
    world.browser.devices.push({ kind: 'audioinput', deviceId: 'headset', label: 'The headset' });
    await mutedIn();
    await press('More');
    fireEvent.click(screen.getByText('Choose another microphone or camera'));
    const user = userEvent.setup({ advanceTimers: (ms) => void vi.advanceTimersByTime(ms) });
    await user.click(screen.getByLabelText('Microphone'));
    await user.click(await screen.findByRole('option', { name: 'The headset' }));
    await passes(50);
    expect(sent('microphone')).toBeUndefined();
    expect(world.session.devices.getState().microphone).toMatchObject({ on: false, chosen: 'headset' });
    expect(remembered().microphone).toEqual({ id: 'headset', off: true });
  });

  it('takes a press back with a second one, while the browser gives the device', async () => {
    await goIn();
    const answer = world.browser.holdBack();
    await press('Camera off');
    await press('Camera off');
    answer();
    await passes(100);
    expect(sent('camera')).toBeUndefined();
    expect(world.browser.live('camera')).toEqual([]);
  });

  it('turns on the microphone that the person chooses at the door, where nobody hears it, and the door says so', async () => {
    world.browser.devices.push({ kind: 'audioinput', deviceId: 'headset', label: 'The headset' });
    await stand();
    await press('Use my microphone');
    await press('Microphone on');
    fireEvent.click(screen.getByText('Choose another microphone or camera'));
    const user = userEvent.setup({ advanceTimers: (ms) => void vi.advanceTimersByTime(ms) });
    await user.click(screen.getByLabelText('Microphone'));
    await user.click(await screen.findByRole('option', { name: 'The headset' }));
    await passes(50);
    expect(world.session.devices.getState().microphone).toMatchObject({ on: true, chosen: 'headset' });
    expect(screen.getByText('You go in with the camera off.')).toBeVisible();
  });

  it('takes a press back with a second one at the door too', async () => {
    await stand();
    const answer = world.browser.holdBack();
    await press('Use my camera');
    fireEvent.click(screen.getByRole('button', { name: /my camera|Camera/ }));
    answer();
    await passes(100);
    expect(world.browser.live('camera')).toEqual([]);
  });

  it('goes in with what the door said, and nothing comes on after "Join"', async () => {
    remember(true, true);
    const answer = world.browser.holdBack();
    await stand();
    await passes(50);
    expect(screen.getByText(/You go in with the microphone and the camera off\./)).toBeVisible();
    await press('Join');
    answer();
    await passes(200);
    expect(world.session.getState().step).toBe('in');
    expect([sent('microphone'), sent('camera')]).toEqual([undefined, undefined]);
    expect([...world.browser.live('microphone'), ...world.browser.live('camera')]).toEqual([]);
    // It was no choice of the person
    expect(remembered().microphone.off).toBe(false);
  });

  it('does not turn a microphone on by itself where many people are', async () => {
    remember(true, true);
    await stand(['u2', 'u3', 'u4', 'u5', 'u6', 'u7', 'u8', 'u9']);
    await passes(100);
    expect(world.browser.asked).toHaveLength(1);
    expect(world.browser.live('camera')).toHaveLength(1);
  });

  it('forgets a full room on the way back: the next door waits for a press', async () => {
    world.api.next.join = [refused(422, 'Full.')];
    await stand();
    await press('Join');
    world.session.toPage();
    await passes(5000);
    world.session.toDoor();
    await passes(60_000);
    expect(world.session.getState().step).toBe('door');
  });

  describe('the space bar', () => {
    it('is no choice for the next session', async () => {
      await mutedIn();
      await key('keyDown');
      expect(sent('microphone')).toBeDefined();
      await key('keyUp');
      expect(sent('microphone')).toBeUndefined();
      expect(remembered().microphone.off).toBe(true);
    });

    it('writes in a text field', async () => {
      await goIn();
      const field = document.createElement('input');
      document.body.append(field);
      await key('keyDown', field);
      expect(world.browser.asked).toEqual([]);
      field.remove();
    });

    it('does nothing behind a panel, and ends when one opens', async () => {
      await mutedIn();
      await key('keyDown');
      expect(sent('microphone')).toBeDefined();
      await press('More');
      expect(sent('microphone')).toBeUndefined();
      await key('keyUp');
      await key('keyDown');
      expect(sent('microphone')).toBeUndefined();
    });
  });

  it('goes from the door back to the page with Escape', async () => {
    await stand();
    fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Escape' });
    await passes(500);
    expect(world.session.getState().step).toBe('page');
  });

  it('stays in with Escape, and the focus stays where it is', async () => {
    await goIn();
    const control = screen.getByRole('button', { name: 'More' });
    control.focus();
    fireEvent.keyDown(control, { key: 'Escape' });
    await passes(100);
    expect(world.session.getState().step).toBe('in');
    expect(control).toHaveFocus();
    // A window of the room still closes with it
    await press('More');
    await passes(500);
    fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Escape' });
    await passes(500);
    expect(screen.queryByRole('dialog', { name: 'Settings' })).toBeNull();
    expect(world.session.getState().step).toBe('in');
  });

  it('gives the first camera back before it asks for the next, and the ear of the level at the end', async () => {
    const close = vi.fn(async () => undefined);
    vi.stubGlobal(
      'AudioContext',
      class {
        state = 'running';
        close = close;
        createAnalyser = () => ({ getFloatTimeDomainData: () => undefined });
        createMediaStreamSource = () => ({ connect: () => undefined });
      },
    );
    await goIn();
    await press('Camera off');
    const camera = first('camera');
    const answer = world.browser.holdBack();
    void world.session.devices.turnOn('camera', 'camera-2');
    expect(camera.readyState).toBe('ended');
    answer();
    await press('Microphone off');
    expect(close).not.toHaveBeenCalled();
    await press('Leave');
    expect(close).toHaveBeenCalledOnce();
  });
});

it('keeps the microphone on when the media server is late with it', async () => {
  await goIn();
  await press('Microphone off');
  world.api.media.mute(world.api.name, 'u1');
  const connection = world.api.connection;
  await passes(500);
  const track = world.session.devices.outgoing('microphone');
  await connection.send('microphone', track);
  await passes(2000);
  expect(world.session.devices.getState().microphone.on).toBe(true);
});

it('keeps the screen on in the room, and not after it', async () => {
  const release = vi.fn(async () => undefined);
  const request = vi.fn(async () => ({ release }));
  Object.assign(navigator, { wakeLock: { request } });
  await stand();
  expect(request).not.toHaveBeenCalled();
  await press('Join');
  await passes(100);
  expect(request).toHaveBeenCalledWith('screen');
  await press('Leave');
  expect(release).toHaveBeenCalledOnce();
});

describe('the words on the page', () => {
  const region = () => screen.getByRole('region', { name: /Live room|The room is open/ });
  const block = () => <EventRoom event={roomEvent()} ids={ROOM_IDS} now={new Date()} makes={world.api.makes} />;

  it('says nothing about the room to a person who was taken out of it', async () => {
    await world.api.comesIn('u2');
    await show(block());
    await press('Join');
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Join' }));
    await passes(100);
    vi.mocked(calls.get).mockResolvedValue(refused(404));
    world.api.connection.end('out');
    await passes(100);
    expect(region()).toHaveTextContent('You are not in this session any more.');
    expect(region()).not.toHaveTextContent(/is not here yet|not open yet|tells you when/);
  });

  it('never says a time that is over', async () => {
    world.api.room = { closes_at: new Date(Date.now() - 30_000), closes_because: 'no_host' };
    await show(block());
    expect(region()).toHaveTextContent('This room closes in a moment.');
  });
});
