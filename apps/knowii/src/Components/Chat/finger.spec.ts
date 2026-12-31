import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Finger } from './finger';

describe('nothing moves under a finger that is down (#1935)', () => {
  beforeEach(() => vi.useFakeTimers());
  afterEach(() => vi.useRealTimers());

  const isFree = async (finger: Finger) => {
    const free = vi.fn();
    void finger.whenUp().then(free);
    await vi.advanceTimersByTimeAsync(100);
    return free.mock.calls.length === 1;
  };

  it.each(['pointerup', 'pointercancel', 'contextmenu'])('waits until %s', async (name) => {
    const finger = new Finger();
    expect(await isFree(finger)).toBe(true);
    finger.down({ button: 0 });
    expect(await isFree(finger)).toBe(false);
    window.dispatchEvent(new Event(name));
    await vi.advanceTimersByTimeAsync(100);
    expect(await isFree(finger)).toBe(true);
  });

  it('does not wait for the button that opens the menu of the browser', async () => {
    const finger = new Finger();
    finger.down({ button: 2 });
    expect(await isFree(finger)).toBe(true);
  });
});
