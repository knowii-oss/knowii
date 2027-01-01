import { useId, useState } from 'react';
import { Button, Dialog } from '@/Components/ui';
import type { RoomSession } from './room-session';
import { ROOM_WORDS } from './room-words';

export interface LeaveRoomDialogProps {
  open: boolean;
  onClose: () => void;
  session: RoomSession;
  /**
   * This person can end the session for everybody
   */
  canEnd: boolean;
  othersCount: number;
  /**
   * Others are there, and nobody of them can run the session
   */
  isLastRunner: boolean;
  /**
   * A replay is planned, and nothing of this session is recorded: what that means for the replay. Null: nothing to say
   */
  missing?: string | null;
}

/**
 * "Leave the session?" (#1933, rooms design 3.3): for the people who run it, and for everybody after "Back" of the browser. Each way out
 * says what it does
 */
export function LeaveRoomDialog({ open, onClose, session, canEnd, othersCount, isLastRunner, missing = null }: LeaveRoomDialogProps) {
  const id = useId();
  const [isEnding, setIsEnding] = useState(false);
  const [refusal, setRefusal] = useState<string | null>(null);

  // The words of a way out, for a screen reader: first what is lost with it
  const wordsOf = (way: 'leave' | 'end') => (missing !== null ? `${id}-nothing ${id}-${way}` : `${id}-${way}`);

  const end = async () => {
    setIsEnding(true);
    setRefusal(null);
    const words = await session.endForEveryone();
    setIsEnding(false);
    setRefusal(words);
  };

  return (
    <Dialog open={open} onClose={onClose} onAfterClose={() => setRefusal(null)} title={ROOM_WORDS.leaveTitle} size="sm">
      <div className="flex flex-col gap-4">
        {missing !== null && (
          <p id={`${id}-nothing`} className="rounded-lg border border-warning bg-warning/15 px-3 py-2 text-sm font-bold">
            {missing}
          </p>
        )}
        <div className="flex flex-col gap-1.5">
          <Button variant="secondary" fullWidth className="h-11" aria-describedby={wordsOf('leave')} onClick={() => void session.leave()}>
            {ROOM_WORDS.leave}
          </Button>
          <p id={`${id}-leave`} className="text-sm">
            {isLastRunner ? ROOM_WORDS.leaveOnly : othersCount === 0 ? ROOM_WORDS.leaveEmpty : ROOM_WORDS.leaveOthers}
          </p>
        </div>
        {canEnd && (
          <div className="flex flex-col gap-1.5">
            <Button
              variant="danger"
              fullWidth
              className="h-11"
              aria-describedby={wordsOf('end')}
              loading={isEnding}
              onClick={() => void end()}
            >
              {ROOM_WORDS.endForAll}
            </Button>
            <p id={`${id}-end`} className="text-sm">
              {ROOM_WORDS.endWhat(othersCount)}
            </p>
          </div>
        )}
        {refusal !== null && (
          <p role="alert" className="text-sm font-bold text-danger-text">
            {refusal}
          </p>
        )}
        <Button variant="ghost" fullWidth className="h-11" onClick={onClose}>
          {ROOM_WORDS.stay}
        </Button>
      </div>
    </Dialog>
  );
}
