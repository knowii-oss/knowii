import type { ReactElement } from 'react';
import { vi } from 'vitest';
import { act, render } from '@testing-library/react';
import type { SpaceEvent } from '@knowii/common';
import { RoomSession } from '@/Components/Rooms/room-session';
import { EVENT_END, EVENT_START, eventFixture } from './events';
import { FalseMediaDevices } from './false-devices';
import { FalseRoomApi, ROOM_IDS } from './false-room-api';

/**
 * What the specs of the screens of a live room (#1933) share. The clock stands at the start of the event and goes on by itself
 */
export const ROOM_TIMES = { starts_at: EVENT_START, ends_at: EVENT_END };

export const CHAT_IDS = { communityCuid: ROOM_IDS[0], spaceCuid: ROOM_IDS[1], eventCuid: ROOM_IDS[2], communitySlug: 'pkm' };

export const roomEvent = (changes: Partial<Record<keyof SpaceEvent, unknown>> = {}): SpaceEvent =>
  eventFixture('e1', 'Review of the week', { has_room: true, meeting_url: null, place: null, ...changes });

const setupObserver = globalThis.ResizeObserver;

/**
 * Every element is 1200 by 640: the room shows its pictures only when it knows its size
 */
class MeasuringObserver {
  readonly #tell: ResizeObserverCallback;
  constructor(tell: ResizeObserverCallback) {
    this.#tell = tell;
  }
  observe(element: Element) {
    if (element.tagName !== 'DIV' || element.hasAttribute('role')) {
      // Headless UI closes a dialog or a list whose place on the screen is empty, and jsdom gives no place
      return;
    }
    this.#tell([{ contentRect: { width: 1200, height: 640 } }] as ResizeObserverEntry[], this);
  }
  unobserve() {
    // Nothing is held
  }
  disconnect() {
    // Nothing is held
  }
}

export interface RoomWorld {
  api: FalseRoomApi;
  browser: FalseMediaDevices;
  session: RoomSession;
}

export function startRoomWorld(now: string | number = EVENT_START): RoomWorld {
  localStorage.clear();
  vi.useFakeTimers({ now: new Date(now), shouldAdvanceTime: true });
  globalThis.ResizeObserver = MeasuringObserver;
  vi.stubGlobal('MediaStream', class {});
  vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue();
  Element.prototype.scrollIntoView = vi.fn();
  const api = new FalseRoomApi().install();
  return { api, browser: new FalseMediaDevices().install(), session: new RoomSession(ROOM_IDS, api.makes) };
}

export function endRoomWorld(): void {
  globalThis.ResizeObserver = setupObserver;
  vi.useRealTimers();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
}

/**
 * Time passes, and React shows it
 */
export const passes = (ms = 0): Promise<void> => act(async () => void (await vi.advanceTimersByTimeAsync(ms)));

export async function show(element: ReactElement) {
  const view = render(element);
  await passes();
  return view;
}
