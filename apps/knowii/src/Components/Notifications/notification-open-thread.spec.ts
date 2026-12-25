import { afterEach, describe, expect, it, vi } from 'vitest';
import { stubScreen } from '@/test-utils/pointer';
import { isOpenThread } from './notification-open-thread';

const at = (path: string) => new URL(path, 'https://knowii.test') as unknown as Location;
const lounge = '/community/garden/space/lounge';

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('isOpenThread', () => {
  it.each([
    ['the open thread', `${lounge}?thread=a#message-r1`, true],
    ['another thread', `${lounge}?thread=b#message-r1`, false],
    ['another page', '/community/garden/space/other?thread=a', false],
  ])('compares the thread of the address: %s', (_case, target, expected) => {
    stubScreen({ pointer: 'fine', width: 1920 });

    expect(isOpenThread(target, at(`${lounge}?thread=a`))).toBe(expected);
  });

  it('counts the messages of the room while a thread is a column beside it, not under a drawer (#1582)', () => {
    const change = stubScreen({ pointer: 'fine', width: 1280 });
    expect(isOpenThread(`${lounge}#message-m1`, at(`${lounge}?thread=a`))).toBe(true);

    change({ width: 1279 });
    expect(isOpenThread(`${lounge}#message-m1`, at(`${lounge}?thread=a`))).toBe(false);
    expect(isOpenThread(`${lounge}#message-m1`, at(lounge))).toBe(true);
  });

  it('is false without an address', () => {
    expect(isOpenThread(null)).toBe(false);
  });
});
