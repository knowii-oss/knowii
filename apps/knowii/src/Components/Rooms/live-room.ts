import type { SpaceEvent } from '@knowii/common';
import { toDate } from '@knowii/common';
import { canStillJoin } from '@/Components/Events/event-state';

/**
 * The event takes place in a live room, and the reader may know where it is
 */
export const isInLiveRoom = (event: Pick<SpaceEvent, 'has_room' | 'can_view_location' | 'state'>): boolean =>
  event.has_room === true && event.can_view_location && event.state === 'published';

export const OPENS_BEFORE_MS = 3_600_000;

/**
 * From one hour before the start until the last moment to join, the live room is what people come for: it stands before the details
 */
export const isRoomFirst = (event: SpaceEvent, now: Date): boolean =>
  isInLiveRoom(event) && now.getTime() >= toDate(event.starts_at).getTime() - OPENS_BEFORE_MS && canStillJoin(event, now);
