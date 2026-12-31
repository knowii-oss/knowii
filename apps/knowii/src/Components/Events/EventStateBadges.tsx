import type { DateInput, SpaceEvent } from '@knowii/common';
import { Badge } from '@/Components/ui';
import { isHappeningNow } from './event-state';
import { EVENT_STATE_BADGES } from './event-state-badges';

export interface EventStateBadgesProps {
  event: Pick<SpaceEvent, 'state' | 'is_happening'> & { starts_at: DateInput; ends_at: DateInput };
  now: Date;
}

/**
 * The state of an event as text labels (design 11.2: never a color alone): "Draft", "Cancelled", "Happening now".
 * Nothing for a published event that is not in progress.
 */
export function EventStateBadges({ event, now }: EventStateBadgesProps) {
  if (event.state !== 'published') {
    return <Badge {...EVENT_STATE_BADGES[event.state]} />;
  }
  return isHappeningNow(event, now) ? <Badge {...EVENT_STATE_BADGES.happeningNow} /> : null;
}
