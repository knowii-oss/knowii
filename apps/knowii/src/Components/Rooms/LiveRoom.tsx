import { Suspense, lazy, useState } from 'react';
import { ErrorBoundary } from '@/Components/ui';
import type { EventRoomProps } from './EventRoom';
import { isInLiveRoom } from './live-room';

const EventRoom = lazy(async () => ({ default: (await import('./EventRoom')).EventRoom }));

/**
 * The live room of an event (#1933), and the only part of it in the page of every event: the rest comes in three files, each when it is
 * needed. The block with an event that has a room, the door and the room with the first press on it, the client of the media server
 * with "Join" (room-bundle.spec.ts)
 */
export function LiveRoom(props: EventRoomProps) {
  const isHere = isInLiveRoom(props.event);
  // It stays when the event loses its room, until it said what happened
  const [wasHere, setWasHere] = useState(isHere);
  if (isHere && !wasHere) {
    setWasHere(true);
  }
  if (!wasHere) {
    return null;
  }
  return (
    <ErrorBoundary variant="block" label="the live room">
      {/* The place of the block, so that the page does not jump */}
      <Suspense fallback={<div aria-hidden="true" className="min-h-36 rounded-xl border border-border bg-surface" />}>
        <EventRoom {...props} />
      </Suspense>
    </ErrorBoundary>
  );
}
