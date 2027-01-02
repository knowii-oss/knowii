import type { ReactNode } from 'react';
import { useEffect, useEffectEvent, useLayoutEffect, useRef, useState, useSyncExternalStore } from 'react';
import { createPortal } from 'react-dom';
import { Head } from '@inertiajs/react';
import type { EventRoom, RecordingNotice as Notice } from '@knowii/common';
import { useTypedPage } from '@knowii/common';
import { FaCircleDot } from 'react-icons/fa6';
import { PlanRefusal } from '@/Components/Communities/PlanRefusal';
import { Badge, Button, Dialog, cn } from '@/Components/ui';
import { playNotes } from './DeviceControls';
import { RECORDING_BADGES } from './recording-state-badges';
import { COUNTDOWN_SECONDS, isMissing, noMarkOf, type NoMark, type RoomRecording } from './room-recording';
import type { RoomSession } from './room-session';
import { ROOM_WORDS } from './room-words';
import { useFocusStays } from './use-focus-stays';

// WARNING: aligned with the heading in resources/legal-templates/policy.md
const POLICY = '/privacy-policy#recordings-of-live-sessions';

// For a finger, also on a phone that is turned
export const TALL = 'max-sm:h-11 [@media(height<30rem)]:h-11';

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
  const { room } = useSyncExternalStore(session.subscribe, session.getState);
  // The opening of small groups ends the recording, and its question goes with it (#2049): one question at a time
  const isAsked = useRecording(recording).isAsked && room?.groups === undefined;
  const now = room?.recording;
  // The words stay while the dialog closes
  const [words, setWords] = useState<{ notice: Notice; title: string } | null>(null);
  const title = isMine ? ROOM_WORDS.youRecord : ROOM_WORDS.wantsToRecord(now?.started_by ?? null);
  if (isAsked && now !== undefined && (words?.title !== title || words.notice !== now.notice)) {
    setWords({ notice: now.notice, title });
  }
  return (
    <>
      {/* A person who looks at another tab sees that a question waits */}
      {isAsked && words !== null && <Head title={words.title} />}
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
    </>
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
  // A clock that goes back in the middle: it began just now
  return until === null ? null : Math.min(COUNTDOWN_SECONDS, Math.max(0, Math.ceil((until - now) / 1000)));
}

/**
 * Why nothing is recorded, with what our server says now
 */
export function useNoMark(session: RoomSession): NoMark | null {
  useRecording(session.recording);
  useSyncExternalStore(session.subscribe, session.getState);
  return session.recording.noMark();
}

/**
 * The countdown, then "Recorded" with a sign, for everybody in the room. Before it and after it, while a replay is planned: "Not recorded yet".
 * It is a button that opens the own part: a person who is not in the recording reads that here too, and changes it there
 */
export function RecordingMark({ session, onOpen, className }: { session: RoomSession; onOpen: () => void; className?: string }) {
  const { mark, beginsAt, said, step, isHeld } = useRecording(session.recording);
  const noMark = useNoMark(session);
  const seconds = useCountdown(beginsAt);
  if (mark === null && noMark === null) {
    return null;
  }
  // From the press on a yes on, and until our server confirmed a no
  const mayBeIn = said === true || step === 'yes' || isHeld;
  const isBeginning = mark?.state === 'starting';
  const look = noMark ?? (mayBeIn ? 'recorded' : 'notYou');
  return (
    <button
      type="button"
      aria-haspopup="dialog"
      // The name holds the words that a person sees. The room itself says once that it begins
      aria-label={`${isBeginning ? ROOM_WORDS.beginsIn(seconds ?? 0) : RECORDING_BADGES[look].children}. ${ROOM_WORDS.openOwnRecording}`}
      onClick={onOpen}
      className={cn(
        'flex h-9 max-w-full min-w-11 shrink-0 cursor-pointer items-center justify-center rounded-md hover:bg-overlay/10',
        // "Recorded, not you" has two lines beside the title of a phone
        !isBeginning && 'max-sm:max-w-25',
        TALL,
        className,
      )}
    >
      {isBeginning ? <Badge icon={<FaCircleDot />}>{ROOM_WORDS.beginsIn(seconds ?? 0)}</Badge> : <Badge {...RECORDING_BADGES[look]} />}
    </button>
  );
}

// The place of the words is in the page before them: only then a screen reader reads them
const FIRST_WORDS_AFTER_MS = 1000;

/**
 * What a screen reader hears once, with a sound: it begins, it runs, it stopped. Without a sound: nothing is recorded yet. It is a child of
 * the body, beside the room: a dialog makes the room inert, and the question stands there at the start of each recording
 */
export function RecordingNews({ session }: { session: RoomSession }) {
  const seen = useRecording(session.recording);
  const { room } = useSyncExternalStore(session.subscribe, session.getState);
  // Also while the page is "Connecting again": what was read is not read a second time after it
  const noMark = noMarkOf(seen, room);
  const state = seen.mark?.state ?? null;
  const [isThere, setIsThere] = useState(false);
  useEffect(() => {
    const timer = setTimeout(() => setIsThere(true), FIRST_WORDS_AFTER_MS);
    return () => clearTimeout(timer);
  }, []);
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
    } else if (state === null && was === 'running') {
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
  const notNow = noMark === null || !isThere ? null : ROOM_WORDS.noMarkAloud[noMark];
  const words =
    state === 'starting' ? ROOM_WORDS.begins : state !== null ? ROOM_WORDS.recordedNow : hadOne ? ROOM_WORDS.recordingStopped : notNow;
  return createPortal(
    <p role="status" className="sr-only">
      {words}
    </p>,
    place,
  );
}

// With large text on a phone, the words go on with a second line
export const ANY_LENGTH = 'h-auto min-h-11 max-w-full py-2 whitespace-normal';

/**
 * The own part, in "More": in it or not, and the way to change it at any moment
 */
export function OwnRecording({ session, onDone }: { session: RoomSession; onDone: () => void }) {
  const { recording } = session;
  const { mark, said, step, isHeld } = useRecording(recording);
  const noMark = useNoMark(session);
  if (recording.notice() === null || (mark === null && noMark === null && said !== true)) {
    return null;
  }
  const isIn = said === true && step !== 'no';
  // Our server can have it already: the way out is here from the press on
  const isOnItsWay = !isIn && step === 'yes';
  // "You are not in it." waits for the word of our server
  const isGoingOut = step === 'no' && (said === true || isHeld);
  const press = (act: () => void) => () => {
    act();
    onDone();
  };
  return (
    <section aria-labelledby="room-recording" className="flex flex-col items-start gap-2 border-b border-border pb-4">
      <h3 id="room-recording" className="font-bold">
        {ROOM_WORDS.recording}
      </h3>
      <p>
        {isIn
          ? mark === null
            ? ROOM_WORDS.saidYes
            : ROOM_WORDS.isIn
          : isOnItsWay
            ? ROOM_WORDS.yesOnItsWay
            : isGoingOut
              ? ROOM_WORDS.goingOut
              : mark === null
                ? ROOM_WORDS.saidNo
                : ROOM_WORDS.isNotIn}
      </p>
      {isIn || isOnItsWay ? (
        <Button variant="secondary" className={ANY_LENGTH} onClick={press(recording.no)}>
          {mark === null ? ROOM_WORDS.takeBack : ROOM_WORDS.stopRecordingMe}
        </Button>
      ) : (
        // The notice comes first
        <Button variant="secondary" className={ANY_LENGTH} disabled={step === 'no'} onClick={press(recording.ask)}>
          {ROOM_WORDS.beIn}
        </Button>
      )}
    </section>
  );
}

type Line = (props: { tone: 'plain' | 'warning'; children: ReactNode; action?: ReactNode }) => ReactNode;

/**
 * "Not this time", for the whole team. A refusal is a word of our server
 */
async function saysNotThisTime(session: RoomSession): Promise<void> {
  const refusal = await session.recording.skip();
  if (refusal !== null) {
    session.say(refusal);
  }
}

function NotThisTime({ session }: { session: RoomSession }) {
  const { pressed } = useRecording(session.recording);
  return (
    <Button size="sm" variant="secondary" className={TALL} loading={pressed === 'skip'} onClick={() => void saysNotThisTime(session)}>
      {ROOM_WORDS.notThisTime}
    </Button>
  );
}

const TOGETHER_FOR_MS = 60_000;

/**
 * Nobody pressed "Record", one minute after the first two people were together (#1939). One person of the team reads it, one time in a
 * session, and it stays until somebody records or says "Not this time". It does not come while another message waits for an answer, and a
 * recording that did not begin has its own line with the same question
 */
export function RecordingReminder({
  session,
  isForMe,
  isTogether,
  waits,
  onRecord,
  Banner,
}: {
  session: RoomSession;
  isForMe: boolean;
  isTogether: boolean;
  waits: boolean;
  onRecord: () => void;
  Banner: Line;
}) {
  const seen = useRecording(session.recording);
  const { room, isAway } = useSyncExternalStore(session.subscribe, session.getState);
  const [isDue, setIsDue] = useState(false);
  useEffect(() => {
    if (!isTogether) {
      return undefined;
    }
    const timer = setTimeout(() => setIsDue(true), TOGETHER_FOR_MS);
    return () => clearTimeout(timer);
  }, [isTogether]);
  const of = room?.session ?? null;
  const hasCome = of !== null && seen.remindedOf === of;
  const canStart = room?.recording?.can_start === true && room.groups === undefined;
  const isTrue = !isAway && isForMe && isMissing(seen, room) && canStart && whyEnded(room) === undefined;
  const comes = isTrue && isDue && !waits && !hasCome;
  useEffect(() => {
    if (comes && of !== null) {
      session.recording.reminds(of);
    }
  }, [comes, of, session]);
  return (
    isTrue &&
    hasCome && (
      <FocusStays>
        <Banner
          tone="warning"
          action={
            <span className="flex flex-wrap justify-center gap-2">
              <Button size="sm" className={TALL} aria-haspopup="dialog" onClick={onRecord}>
                {ROOM_WORDS.record}
              </Button>
              <NotThisTime session={session} />
            </span>
          }
        >
          {room?.recording?.began_before ? ROOM_WORDS.nothingOfThisYet : ROOM_WORDS.nothingYet}
        </Banner>
      </FocusStays>
    )
  );
}

// Its buttons can go under a press of somebody else: the title of the room gets the focus then
export const FocusStays = ({ children, className }: { children: ReactNode; className?: string }) => (
  <div ref={useFocusStays<HTMLDivElement>('room-title')} className={className}>
    {children}
  </div>
);

/**
 * Why the last recording ended by itself, for the people who can record. Undefined: a person stopped it, or there was none
 */
const whyEnded = (room: EventRoom | null): string | undefined =>
  room?.recording?.last_ended_because && room.groups === undefined
    ? ROOM_WORDS.stoppedBecause[room.recording.last_ended_because]
    : undefined;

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
  const seen = useRecording(recording);
  const { mark, step, isLate, isHeld, isCovered, ended, isTakenOut } = seen;
  const { room } = useSyncExternalStore(session.subscribe, session.getState);
  const now = room?.recording;
  // "Go on without it" counts for this end. The next recording that stops says it again
  const [isRead, setIsRead] = useState(false);
  if (mark !== null && isRead) {
    setIsRead(false);
  }
  const noMark = useNoMark(session);
  const close = (reads: () => void) => (
    <Button
      size="sm"
      variant="secondary"
      className={TALL}
      onClick={() => {
        // The button goes with the line
        document.getElementById('room-title')?.focus();
        reads();
      }}
    >
      {ROOM_WORDS.close}
    </Button>
  );
  const why = canRun && mark === null && !isRead ? whyEnded(room) : undefined;
  return (
    <>
      <RecordingNews session={session} />
      {ended === 'stopped' && !isHeld && !isRead && why === undefined && (
        // A screen reader hears it from the news
        <div aria-hidden="true">
          <Banner tone="plain">{ROOM_WORDS.recordingStopped}</Banner>
        </div>
      )}
      {ended === 'out' && (
        <Banner tone="plain" action={close(recording.readsEnd)}>
          {ROOM_WORDS.recordingStopped} <span className="font-normal">{ROOM_WORDS.stoppedAndOut}</span>
        </Banner>
      )}
      {isTakenOut && (
        <Banner tone="plain" action={close(recording.readsTakenOut)}>
          {ROOM_WORDS.takenOutByTeam}{' '}
          <span className="font-normal">
            {step === 'no' ? ROOM_WORDS.takenOutSoon : ROOM_WORDS.takenOutWhat} {step !== 'no' && mark !== null && ROOM_WORDS.takenOutAgain}
          </span>
        </Banner>
      )}
      {isHeld && !isLate && ended === null && <Banner tone="plain">{ROOM_WORDS.takingOut}</Banner>}
      {isHeld && (isLate || ended !== null) && (
        <Banner
          tone="warning"
          action={
            <span className="flex flex-wrap justify-center gap-2">
              <Button size="sm" className={TALL} onClick={recording.no}>
                {ROOM_WORDS.tryAgain}
              </Button>
              <Button size="sm" variant="secondary" className={TALL} onClick={() => void session.leave()}>
                {ROOM_WORDS.leave}
              </Button>
            </span>
          }
        >
          {ended === null ? ROOM_WORDS.notTakenOut : ROOM_WORDS.recordingStopped}{' '}
          <span className="font-normal">{ended === null ? ROOM_WORDS.notTakenOutWhat : ROOM_WORDS.stoppedWithoutAnswer}</span>
        </Banner>
      )}
      {step === 'yes' && isLate && <Banner tone="plain">{ROOM_WORDS.answerIsLate}</Banner>}
      {isCovered && <Banner tone="plain">{ROOM_WORDS.picturesClosed}</Banner>}
      {canRun && mark !== null && now?.has_no_answer && <Banner tone="warning">{ROOM_WORDS.recorderSilent}</Banner>}
      {canRun && mark?.state === 'running' && !now?.has_no_answer && now?.is_empty !== undefined && (
        <Banner tone={now.is_empty ? 'warning' : 'plain'}>{now.is_empty ? ROOM_WORDS.nobodyIsIn : ROOM_WORDS.whoIsIn}</Banner>
      )}
      {canRun && noMark !== null && why === undefined && now?.cannot_start && !now.is_skipped && (
        <FocusStays>
          <Banner tone="warning" action={isMissing(seen, room) && <NotThisTime session={session} />}>
            {now.cannot_start.message}
          </Banner>
        </FocusStays>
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
                  if (isMissing(seen, room)) {
                    // Nothing of this session is recorded: it is "Not this time", for the whole team
                    void saysNotThisTime(session);
                  }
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
  const { pressed } = useRecording(recording);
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
            <Button loading={pressed === 'record'} onClick={() => void start()}>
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
