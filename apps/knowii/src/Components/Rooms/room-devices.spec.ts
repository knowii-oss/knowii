import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FalseMediaDevices, deviceError } from '@/test-utils/false-devices';
import type { DeviceProblem } from './room-devices';
import { ROOM_DEVICES_KEY, RoomDevices } from './room-devices';

let browser: FalseMediaDevices;
let devices: RoomDevices;

beforeEach(() => {
  localStorage.clear();
  browser = new FalseMediaDevices().install();
  devices = new RoomDevices();
});
afterEach(() => {
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

const microphone = () => devices.getState().microphone;
const camera = () => devices.getState().camera;

describe('the devices of a person in a live room (#1933)', () => {
  it('asks the browser for nothing before a press', () => {
    expect(browser.asked).toEqual([]);
    expect(devices.outgoing('microphone')).toBeNull();
    expect(devices.level()).toBe(0);
  });

  it('turns the camera on and off, and gives it back', async () => {
    expect(await devices.turnOn('camera')).toBe(true);
    expect(camera()).toMatchObject({ on: true, asking: false, problem: null, chosen: 'camera-1' });
    expect(devices.outgoing('camera')).toBe(camera().track);
    expect(camera().choices).toEqual([{ id: 'camera-1', label: 'The camera' }]);

    devices.turnOff('camera', { keepsOpen: true });
    expect(camera()).toMatchObject({ on: false, track: null });
    expect(browser.live('camera')).toEqual([]);
  });

  it('sends a copy of the microphone, and hears the person while nothing is sent', async () => {
    await devices.turnOn('microphone');
    const copy = devices.outgoing('microphone');
    expect(copy).not.toBeNull();
    expect(copy).not.toBe(microphone().track);

    devices.turnOff('microphone', { keepsOpen: true });
    expect(devices.outgoing('microphone')).toBeNull();
    expect(microphone().track?.readyState).toBe('live');

    // On again: the same track, and no second question to the browser
    await devices.turnOn('microphone');
    expect(browser.asked).toHaveLength(1);
    expect(devices.outgoing('microphone')).toBe(copy);
  });

  it('stops the microphone and its copy at the door, and at the end', async () => {
    for (const end of [() => devices.turnOff('microphone'), () => devices.stop()]) {
      await devices.turnOn('microphone');
      const copy = devices.outgoing('microphone');
      end();
      expect(browser.live('microphone')).toEqual([]);
      expect(copy?.readyState).toBe('ended');
      expect(microphone()).toMatchObject({ on: false, track: null });
    }
  });

  it('throws an answer of the browser away that comes after "off"', async () => {
    const answer = browser.holdBack();
    const asked = devices.turnOn('camera');
    expect(camera()).toMatchObject({ on: false, asking: true });
    devices.turnOff('camera');
    answer();
    expect(await asked).toBe(false);
    expect(camera()).toMatchObject({ on: false, asking: false, track: null, problem: null });
    expect(browser.live('camera')).toEqual([]);
  });

  it.each<[string, string, PermissionState | null, DeviceProblem]>([
    ['NotAllowedError', 'Permission dismissed', 'prompt', 'dismissed'],
    ['NotAllowedError', 'Permission denied', 'denied', 'refused'],
    ['NotAllowedError', 'Permission denied', null, 'refused'],
    ['NotAllowedError', 'Permission denied by system', 'granted', 'system'],
    ['SecurityError', '', 'denied', 'refused'],
    ['NotFoundError', '', 'granted', 'none'],
    ['OverconstrainedError', '', 'granted', 'none'],
    ['NotReadableError', '', 'granted', 'busy'],
    ['AbortError', '', 'granted', 'busy'],
    ['TypeError', '', 'granted', 'other'],
  ])('reads %s "%s" with the permission %s as %s', async (name, message, permission, problem) => {
    browser.refuses = { camera: deviceError(name, message) };
    browser.permission = permission;
    expect(await devices.turnOn('camera')).toBe(false);
    expect(camera()).toMatchObject({ on: false, asking: false, track: null, problem });
    // The other device is another question
    expect(await devices.turnOn('microphone')).toBe(true);
  });

  it('works in a browser without media devices: a problem, and no error', async () => {
    vi.stubGlobal('navigator', { userAgent: '' });
    devices.start()();
    expect(await devices.turnOn('microphone')).toBe(false);
    expect(microphone().problem).toBe('other');
  });

  it('changes the microphone: the first one goes after the second one came', async () => {
    browser.devices.push({ kind: 'audioinput', deviceId: 'headset', label: 'The headset' });
    await devices.turnOn('microphone');
    const first = devices.outgoing('microphone');
    await devices.turnOn('microphone', 'headset');
    expect(microphone()).toMatchObject({ on: true, chosen: 'headset' });
    expect(first?.readyState).toBe('ended');
    expect(browser.live('microphone')).toHaveLength(1);
  });

  it('asks for a small camera, and takes a larger one when there is no other', async () => {
    const sizes = () => browser.asked.map(({ video }) => [(video as MediaTrackConstraints).width, (video as MediaTrackConstraints).height]);
    await devices.turnOn('camera');
    const small = [
      { ideal: 640, max: 1280 },
      { ideal: 360, max: 720 },
    ];
    expect(sizes()).toEqual([small]);

    browser.isLarge = true;
    expect(await devices.turnOn('camera')).toBe(true);
    expect(sizes()).toEqual([small, small, [{ ideal: 640 }, { ideal: 360 }]]);
  });

  const idOf = (at: number) => {
    const { audio, video } = browser.asked.at(at) ?? {};
    return ((audio ?? video) as MediaTrackConstraints).deviceId;
  };

  it.each([
    ['camera', 'videoinput'],
    ['microphone', 'audioinput'],
  ] as const)('gives the %s that the person chooses, and no other (#1976)', async (kind, media) => {
    browser.devices.push({ kind: media, deviceId: 'second', label: 'The second one' });
    localStorage.setItem(ROOM_DEVICES_KEY, JSON.stringify({ [kind]: { id: `${kind}-1`, off: true } }));
    devices = new RoomDevices();
    // One of another day can be gone: then another one is good
    await devices.turnOn(kind);
    expect(idOf(-1)).toEqual({ ideal: `${kind}-1` });

    devices.choose(kind, 'second');
    await vi.waitFor(() => expect(devices.getState()[kind]).toMatchObject({ on: true, chosen: 'second', name: 'The second one' }));
    expect(idOf(-1)).toEqual({ exact: 'second' });

    // Also when it was off at the choice, and after "off" and "on"
    devices.turnOff(kind);
    devices.choose(kind, `${kind}-1`);
    await devices.turnOn(kind);
    expect(idOf(-1)).toEqual({ exact: `${kind}-1` });
  });

  it('says that the chosen camera is gone, and "Try again" gives another one (#1976)', async () => {
    browser.devices.push({ kind: 'videoinput', deviceId: 'second', label: 'The second one' });
    await devices.turnOn('camera');
    devices.choose('camera', 'second');
    await vi.waitFor(() => expect(camera()).toMatchObject({ on: true, chosen: 'second' }));
    devices.turnOff('camera');
    browser.devices.pop();
    expect(await devices.turnOn('camera')).toBe(false);
    expect(camera()).toMatchObject({ on: false, problem: 'gone', name: 'The second one' });
    expect(await devices.turnOn('camera')).toBe(true);
    expect(camera()).toMatchObject({ on: true, chosen: 'camera-1', problem: null });
  });

  it('gives another camera with the first "Try again" after the chosen one went away while it was on (#1976)', async () => {
    browser.devices.push({ kind: 'videoinput', deviceId: 'second', label: 'The second one' });
    await devices.turnOn('camera');
    devices.choose('camera', 'second');
    await vi.waitFor(() => expect(camera()).toMatchObject({ on: true, chosen: 'second' }));
    browser.devices.pop();
    browser.live('camera')[0]?.emit('ended');
    expect(camera()).toMatchObject({ on: false, problem: 'gone', name: 'The second one' });
    expect(await devices.turnOn('camera')).toBe(true);
    expect(camera()).toMatchObject({ on: true, chosen: 'camera-1', problem: null });
  });

  it('closes everything of a microphone whose change failed', async () => {
    await devices.turnOn('microphone');
    browser.refuses = { microphone: deviceError('NotReadableError') };
    await devices.turnOn('microphone', 'another');
    expect(microphone()).toMatchObject({ on: false, problem: 'busy', track: null });
    expect(browser.live('microphone')).toEqual([]);
  });

  it('says that a device went away, with its name', async () => {
    await devices.turnOn('microphone');
    const copy = devices.outgoing('microphone');
    browser.tracks[0]?.emit('ended');
    expect(microphone()).toMatchObject({ on: false, track: null, problem: 'gone', name: 'The microphone' });
    expect(copy?.readyState).toBe('ended');
  });

  it('knows that a call holds the microphone, and takes it back when the page is there again', async () => {
    const stop = devices.start();
    await devices.turnOn('microphone');
    vi.useFakeTimers();
    browser.tracks[0]?.emit('mute');
    expect(microphone()).toMatchObject({ on: true, held: true });
    document.dispatchEvent(new Event('visibilitychange'));
    await vi.advanceTimersByTimeAsync(1000);
    expect(microphone()).toMatchObject({ on: true, held: false });
    expect(browser.asked).toHaveLength(2);
    expect(browser.live('microphone')).toHaveLength(1);

    // A phone that gives it back by itself gets no second question
    browser.live('microphone')[0]?.emit('mute');
    document.dispatchEvent(new Event('visibilitychange'));
    browser.live('microphone')[0]?.emit('unmute');
    await vi.advanceTimersByTimeAsync(5000);
    expect(browser.asked).toHaveLength(2);
    stop();
  });

  it('leaves a device that is off alone when the page is there again', async () => {
    const stop = devices.start();
    await devices.turnOn('camera');
    devices.turnOff('camera');
    vi.useFakeTimers();
    document.dispatchEvent(new Event('visibilitychange'));
    await vi.advanceTimersByTimeAsync(5000);
    expect(browser.asked).toHaveLength(1);
    stop();
  });

  it('lists a device that is connected later', async () => {
    const stop = devices.start();
    browser.devices.push({ kind: 'videoinput', deviceId: 'camera-2', label: 'The second camera' });
    browser.changed();
    await vi.waitFor(() => expect(camera().choices).toHaveLength(2));
    stop();
  });

  it('remembers the device and "off" in this browser, and nothing else', async () => {
    await devices.turnOn('microphone');
    devices.turnOff('microphone');
    await devices.turnOn('camera');
    devices.stop();
    expect(JSON.parse(localStorage.getItem(ROOM_DEVICES_KEY) ?? '')).toEqual({
      microphone: { id: 'microphone-1', off: true },
      camera: { id: 'camera-1', off: false },
    });
    expect(Object.keys(localStorage)).toEqual([ROOM_DEVICES_KEY]);

    const next = new RoomDevices();
    await next.turnOnAsBefore(() => true);
    expect(next.getState().camera.on).toBe(true);
    expect(next.getState().microphone).toMatchObject({ on: false, chosen: 'microphone-1' });
    next.stop();
  });

  it.each<PermissionState | null>(['prompt', 'denied', null])('turns nothing on by itself when the browser says %s', async (permission) => {
    localStorage.setItem(ROOM_DEVICES_KEY, JSON.stringify({ camera: { id: null, off: false } }));
    browser.permission = permission;
    await devices.turnOnAsBefore(() => true);
    expect(browser.asked).toEqual([]);
  });

  it('turns nothing on by itself for a person who went back meanwhile', async () => {
    localStorage.setItem(ROOM_DEVICES_KEY, JSON.stringify({ camera: { id: null, off: false } }));
    await devices.turnOnAsBefore(() => false);
    expect(browser.asked).toEqual([]);
  });

  it('remembers a choice, and not what the page did', async () => {
    await devices.turnOn('camera');
    devices.turnOff('camera', { isChoice: false });
    expect(JSON.parse(localStorage.getItem(ROOM_DEVICES_KEY) ?? '')).toEqual({ camera: { id: 'camera-1', off: false } });
  });

  it.each(['no JSON', '{"camera":3}', 'null'])('starts new with "%s" in the storage', (text) => {
    localStorage.setItem(ROOM_DEVICES_KEY, text);
    expect(new RoomDevices().getState().camera).toMatchObject({ on: false, chosen: null });
  });
});
