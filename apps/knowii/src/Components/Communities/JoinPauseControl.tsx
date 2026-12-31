import { useId, useRef, useState } from 'react';
import type { ApiResult, Community } from '@knowii/common';
import { formatEventStart, JOIN_PAUSE_DAYS, knowiiApiClient } from '@knowii/common';
import { Button, Spinner, useAccountTimeZone } from '@/Components/ui';

export interface JoinPauseControlProps {
  community: Community;
  onSaved?: ((community: Community) => void) | undefined;
}

/**
 * "Nobody new for 7 days" (#1910, ADR 0044): the owner and the admins let nobody new join by themselves for some days, and end this pause
 * before its end. It works at once, without a question before it: one press undoes it. An invitation by email still works.
 *
 * The button of the start and the one of the end are the same element, so the focus stays on it, and the sentence before it is a status:
 * a screen reader says what changed.
 */
export function JoinPauseControl({ community, onSaved }: JoinPauseControlProps) {
  const id = useId();
  const zone = useAccountTimeZone();
  const saved = community.joins_paused_until ?? null;
  const [until, setUntil] = useState(saved);
  const [isEnded, setIsEnded] = useState(false);
  const [savedBefore, setSavedBefore] = useState(saved);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // A press that is in flight: a second click or Enter does nothing
  const running = useRef(false);

  // The page loaded the community again: another person can have changed the pause
  if (saved !== savedBefore) {
    setSavedBefore(saved);
    setUntil(saved);
    setIsEnded(savedBefore !== null && saved === null);
    // A press that failed before was about the state of then
    setError(null);
  }

  const press = async () => {
    if (running.current) {
      return;
    }
    running.current = true;
    setBusy(true);
    setError(null);
    const { pauseJoins, endJoinPause } = knowiiApiClient.communities;
    const result: ApiResult<Community> = await (until === null ? pauseJoins : endJoinPause)(community.cuid);
    running.current = false;
    setBusy(false);
    if (!result.ok) {
      setError(result.message);
      return;
    }
    setUntil(result.data.joins_paused_until ?? null);
    setIsEnded(until !== null);
    onSaved?.(result.data);
  };

  return (
    <div className="mt-6 flex flex-col items-start gap-3 border-t border-border pt-6">
      <h3 className="text-base font-bold">Pause new members</h3>
      <p id={`${id}-state`} role="status" className="text-sm text-muted">
        {until === null
          ? `${isEnded ? 'The pause is over. ' : ''}You can pause new members for ${JOIN_PAUSE_DAYS} days: nobody can then join by themselves, not even with an invite link. People whom the team invites by email can still join.`
          : `Nobody new can join until ${formatEventStart(until, zone)}. People whom the team invites by email can still join.`}
      </p>
      <Button
        variant="secondary"
        aria-busy={busy}
        aria-describedby={error === null ? `${id}-state` : `${id}-state ${id}-error`}
        onClick={() => void press()}
      >
        {busy && <Spinner size="sm" label="Saving" />}
        {until === null ? `Nobody new for ${JOIN_PAUSE_DAYS} days` : 'End the pause'}
      </Button>
      {error !== null && (
        <p id={`${id}-error`} role="alert" className="text-sm text-danger-text">
          {error}
        </p>
      )}
    </div>
  );
}
