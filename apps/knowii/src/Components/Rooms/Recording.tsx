import type { ReactNode } from 'react';
import { useEffect, useEffectEvent, useLayoutEffect, useRef, useState, useSyncExternalStore } from 'react';
import { createPortal } from 'react-dom';
import type { RecordingNotice as Notice } from '@knowii/common';
import { useTypedPage } from '@knowii/common';
import { PlanRefusal } from '@/Components/Communities/PlanRefusal';
import { Button, Dialog, cn } from '@/Components/ui';
import { playNotes } from './DeviceControls';
import type { RoomRecording } from './room-recording';
import type { RoomSession } from './room-session';
import { ROOM_WORDS } from './room-words';

// WARNING: aligned with the title of the point in resources/legal-templates/policy.md. A list has no anchor, its section has one
const POLICY = '/privacy-policy#the-data-we-collect';

export const useRecording = (recording: RoomRecording) => useSyncExternalStore(recording.subscribe, recording.getState);

/**
 * What a person reads before they say yes (#1939, rooms design 3.2 and 7.2), in the words of our server. It is never folded
 */
export function RecordingNotice({ notice, isTitled = true }: { notice: Notice; isTitled?: boolean }) {
  const { legalPages = [] } = useTypedPage().props;
  return (
    <div className="flex flex-col gap-1.5 text-sm">
      <p>
        {isTitled && <strong>{notice.title} </strong>}
        {isTitled ? notice.what : `${notice.title} ${notice.what}`}
      </p>
      {notice.texts.map((text) => (
        <p key={text}>{text}</p>
      ))}
      {legalPages.includes('privacy-policy') && (
        <a
          href={POLICY}
          target="_blank"
          rel="noreferrer"
          className="inline-flex min-h-6 items-center self-start underline underline-offset-2"
        >
          {ROOM_WORDS.moreAboutRecordings} <span className="sr-only">{ROOM_WORDS.inNewTab}</span>
        </a>
      )}
    </div>
  );
}

/**
 * Yes and no, of the same size and look: no answer is easier than the other one
 */
export function TwoAnswers({
  yes,
  no,
  onSay,
  loading,
}: {
  yes: string;
  no: string;
  onSay: (said: boolean) => void;
  loading?: boolean | undefined;
}) {
  return (
    <div className="grid gap-2 sm:grid-cols-2">
      {[true, false].map((said) => (
        <Button
          key={String(said)}
          variant="secondary"
          fullWidth
          className="h-auto min-h-12 px-3 py-2 whitespace-normal"
          disabled={loading}
          onClick={() => onSay(said)}
        >
          {said ? yes : no}
        </Button>
      ))}
    </div>
  );
}

/**
 * "Mara wants to record this session": the question in the room. To close it is no answer, and the person is not recorded then
 */
export function RecordingQuestion({ session, isMine }: { session: RoomSession; isMine: boolean }) {
  const { recording } = session;
  const { isAsked } = useRecording(recording);
  const { room } = useSyncExternalStore(session.subscribe, session.getState);
  const now = room?.recording;
  // The words stay while the dialog closes
  const [words, setWords] = useState<{ notice: Notice; title: string } | null>(null);
  const title = isMine ? ROOM_WORDS.youRecord : ROOM_WORDS.wantsToRecord(now?.started_by ?? null);
  if (isAsked && now !== undefined && (words?.title !== title || words.notice !== now.notice)) {
    setWords({ notice: now.notice, title });
  }
  return (
    <Dialog open={isAsked && words !== null} onClose={recording.later} title={words?.title ?? ''}>
      {words !== null && (
        <div className="flex flex-col gap-4">
          <RecordingNotice notice={words.notice} />
          <TwoAnswers yes={ROOM_WORDS.beIn} no={ROOM_WORDS.stayOut} onSay={(said) => (said ? recording.yes() : recording.no())} />
          <p className="text-sm font-bold">{ROOM_WORDS.notInUntilYes}</p>
          <p className="text-sm text-muted">{words.notice.no}</p>
        </div>
      )}
    </Dialog>
  );
}

function useCountdown(until: number | null): number | null {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    if (until === null) {
      return;
    }
    const look = () => setNow(Date.now());
    look();
    const timer = setInterval(look, 200);
    return () => clearInterval(timer);
  }, [until]);
  return until === null ? null : Math.max(0, Math.ceil((until - now) / 1000));
}

/**
 * The countdown, then "Recorded": a word with a dot, for everybody in the room
 */
export function RecordingMark({ recording, className }: { recording: RoomRecording; className?: string }) {
  const { mark, beginsAt } = useRecording(recording);
  const seconds = useCountdown(beginsAt);
  if (mark === null) {
    return null;
  }
  return (
    <span
      className={cn(
        'inline-flex shrink-0 items-center gap-1.5 rounded-md border border-danger px-2 py-0.5 text-sm font-bold whitespace-nowrap',
        className,
      )}
    >
      <span aria-hidden="true" className="size-2.5 rounded-full bg-danger forced-colors:bg-[CanvasText]" />
      {mark.state === 'starting' ? (
        // Not read each second: the room says once that it begins
        <span aria-hidden="true">{ROOM_WORDS.beginsIn(seconds ?? 0)}</span>
      ) : (
        ROOM_WORDS.recorded
      )}
    </span>
  );
}

/**
 * What a screen reader hears once, with a sound: it begins, it runs, it stopped. It is a child of the body, beside the room: a dialog
 * makes the room inert, and the question stands there at the start of each recording
 */
export function RecordingNews({ recording }: { recording: RoomRecording }) {
  const { mark } = useRecording(recording);
  const state = mark?.state ?? null;
  const [place] = useState(() => document.createElement('div'));
  useLayoutEffect(() => {
    document.body.append(place);
    return () => place.remove();
  }, [place]);
  const before = useRef(state);
  const [hadOne, setHadOne] = useState(false);
  if (state === 'running' && !hadOne) {
    setHadOne(true);
  }
  const plays = useEffectEvent((was: typeof state) => {
    if (state === 'running') {
      playNotes([523, 784]);
    } else if (state === null && (was === 'running' || was === 'stopping')) {
      playNotes([784, 523]);
    }
  });
  useEffect(() => {
    if (before.current !== state) {
      const was = before.current;
      before.current = state;
      plays(was);
    }
  }, [state]);
  const words =
    state === 'starting' ? ROOM_WORDS.begins : state !== null ? ROOM_WORDS.recordedNow : hadOne ? ROOM_WORDS.recordingStopped : null;
  return createPortal(
    <p role="status" className="sr-only">
      {words}
    </p>,
    place,
  );
}

/**
 * The own part, in "More": in it or not, and the way to change it at any moment
 */
export function OwnRecording({ session, onDone }: { session: RoomSession; onDone: () => void }) {
  const { recording } = session;
  const { mark, said, step } = useRecording(recording);
  if (recording.notice() === null || (mark === null && said !== true)) {
    return null;
  }
  const isIn = said === true && step !== 'no';
  // Our server can have it already: the way out is here from the press on
  const isOnItsWay = !isIn && step === 'yes';
  const press = (act: () => void) => () => {
    act();
    onDone();
  };
  return (
    <section aria-labelledby="room-recording" className="flex flex-col items-start gap-2 border-b border-border pb-4">
      <h3 id="room-recording" className="font-bold">
        {ROOM_WORDS.recording}
      </h3>
      <p>{isIn ? (mark === null ? ROOM_WORDS.saidYes : ROOM_WORDS.isIn) : isOnItsWay ? ROOM_WORDS.yesOnItsWay : ROOM_WORDS.isNotIn}</p>
      {isIn || isOnItsWay ? (
        <Button variant="secondary" className="h-11" onClick={press(recording.no)}>
          {mark === null ? ROOM_WORDS.takeBack : ROOM_WORDS.stopRecordingMe}
        </Button>
      ) : (
        // The notice comes first
        <Button variant="secondary" className="h-11" disabled={step === 'no'} onClick={press(recording.ask)}>
          {ROOM_WORDS.beIn}
        </Button>
      )}
    </section>
  );
}

// For a finger, also on a phone that is turned
export const TALL = 'max-sm:h-11 [@media(height<30rem)]:h-11';

type Line = (props: { tone: 'plain' | 'warning'; children: ReactNode; action?: ReactNode }) => ReactNode;

/**
 * What a person must know about the recording now. `Banner` is the line of the room
 */
export function RecordingLines({
  session,
  canRun,
  onRecord,
  Banner,
}: {
  session: RoomSession;
  canRun: boolean;
  onRecord: () => void;
  Banner: Line;
}) {
  const { recording } = session;
  const { mark, step, isLate, isHeld, isCovered } = useRecording(recording);
  const { room } = useSyncExternalStore(session.subscribe, session.getState);
  const now = room?.recording;
  // "Go on without it" counts for this end. The next recording that stops says it again
  const [isRead, setIsRead] = useState(false);
  if (mark !== null && isRead) {
    setIsRead(false);
  }
  const why = canRun && mark === null && !isRead && now?.last_ended_because ? ROOM_WORDS.stoppedBecause[now.last_ended_because] : undefined;
  return (
    <>
      <RecordingNews recording={recording} />
      {isHeld && !isLate && <Banner tone="plain">{ROOM_WORDS.takingOut}</Banner>}
      {isHeld && isLate && (
        <Banner
          tone="warning"
          action={
            <span className="flex gap-2">
              <Button size="sm" className={TALL} onClick={recording.no}>
                {ROOM_WORDS.tryAgain}
              </Button>
              <Button size="sm" variant="secondary" className={TALL} onClick={() => void session.leave()}>
                {ROOM_WORDS.leave}
              </Button>
            </span>
          }
        >
          {ROOM_WORDS.notTakenOut} <span className="font-normal">{ROOM_WORDS.notTakenOutWhat}</span>
        </Banner>
      )}
      {step === 'yes' && isLate && <Banner tone="plain">{ROOM_WORDS.answerIsLate}</Banner>}
      {isCovered && <Banner tone="plain">{ROOM_WORDS.picturesClosed}</Banner>}
      {canRun && mark !== null && now?.has_no_answer && <Banner tone="warning">{ROOM_WORDS.recorderSilent}</Banner>}
      {canRun && mark?.state === 'running' && !now?.has_no_answer && now?.is_empty !== undefined && (
        <Banner tone={now.is_empty ? 'warning' : 'plain'}>{now.is_empty ? ROOM_WORDS.nobodyIsIn : ROOM_WORDS.whoIsIn}</Banner>
      )}
      {why !== undefined && (
        <Banner
          tone="warning"
          action={
            <span className="flex flex-wrap justify-center gap-2">
              <Button size="sm" className={TALL} aria-haspopup="dialog" onClick={onRecord}>
                {ROOM_WORDS.recordAgain}
              </Button>
              <Button
                size="sm"
                variant="secondary"
                className={TALL}
                onClick={() => {
                  // The button goes with the line
                  document.getElementById('room-title')?.focus();
                  setIsRead(true);
                }}
              >
                {ROOM_WORDS.goOnWithout}
              </Button>
            </span>
          }
        >
          {ROOM_WORDS.recordingStopped} <span className="font-normal">{why}</span>
        </Banner>
      )}
    </>
  );
}

/**
 * "Record": what will happen, then the countdown for everybody. Our server can say before why it cannot
 */
export function RecordDialog({
  session,
  open,
  onClose,
  onStart,
}: {
  session: RoomSession;
  open: boolean;
  onClose: () => void;
  /**
   * True with the press, and false when it did not start
   */
  onStart: (isMine: boolean) => void;
}) {
  const { recording } = session;
  const { isPressed } = useRecording(recording);
  const { room } = useSyncExternalStore(session.subscribe, session.getState);
  const [refusal, setRefusal] = useState<string | null>(null);
  const cannot = room?.recording?.cannot_start ?? null;
  const start = async () => {
    setRefusal(null);
    onStart(true);
    const words = await recording.start();
    setRefusal(words);
    if (words === null) {
      onClose();
    } else {
      onStart(false);
    }
  };
  return (
    <Dialog
      open={open}
      onClose={onClose}
      onAfterClose={() => setRefusal(null)}
      title={ROOM_WORDS.recordTitle}
      size="sm"
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            {ROOM_WORDS.cancel}
          </Button>
          {cannot === null && (
            <Button loading={isPressed} onClick={() => void start()}>
              {ROOM_WORDS.record}
            </Button>
          )}
        </>
      }
    >
      <div className="flex flex-col gap-4">
        {cannot === null ? <p>{ROOM_WORDS.recordWhat}</p> : <PlanRefusal notice={cannot} inForm />}
        {refusal !== null && (
          <p role="alert" className="text-sm font-bold text-danger-text">
            {refusal}
          </p>
        )}
      </div>
    </Dialog>
  );
}
