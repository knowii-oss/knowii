import { useEffect, useState, useSyncExternalStore } from 'react';
import type { Author, DateInput } from '@knowii/common';
import { toDate } from '@knowii/common';
import { FaVideoSlash } from 'react-icons/fa6';
import { Avatar, Button, Callout, cn, useAccountTimeZone } from '@/Components/ui';
import { DeviceControls, OwnPicture, useDevices } from './DeviceControls';
import { PeopleThere, othersOf } from './PeopleThere';
import { GROUP_WORDS } from './group-words';
import { RecordingNotice, TwoAnswers } from './Recording';
import { ROOM_WORDS, roomTime } from './room-words';
import type { RoomSession } from './room-session';

function AgainIn({ at }: { at: number }) {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const timer = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(timer);
  }, []);
  return <>{ROOM_WORDS.againIn(Math.max(0, Math.ceil((at - now) / 1000)))}</>;
}

export interface DoorProps {
  session: RoomSession;
  me: Author;
  hostName: string | null;
  /**
   * The planned end of the event
   */
  endsAt: DateInput;
}

/**
 * The door of a live room (#1933, rooms design 3.2): the own picture, the level, the sound, who is there, and the way in. Nothing is
 * sent yet, and "Join" works without any device
 */
export function Door({ session, me, hostName, endsAt }: DoorProps) {
  const { room, refusal, step, noAnswer, isFresh } = useSyncExternalStore(session.subscribe, session.getState);
  const devices = useDevices(session.devices);
  // The page asked up to a minute ago: only a new answer says who is there
  const people = isFresh ? othersOf(room, me.cuid) : [];
  // A second device of the same person, or a tab that crashed a moment ago: one of them is in the room at a time (#1934)
  const isElsewhere = isFresh && (room?.people ?? []).some((one) => one.author.cuid === me.cuid);
  const zone = useAccountTimeZone();
  const accessEnds = room?.access_ends_at && toDate(room.access_ends_at) < toDate(endsAt) ? roomTime(room.access_ends_at, zone) : null;
  const isCrowded = session.isCrowded();
  useEffect(() => {
    // Once, when it becomes true: the person can turn it on again
    if (isCrowded && session.devices.getState().microphone.on) {
      session.devices.turnOff('microphone', { isChoice: false });
    }
  }, [isCrowded, session]);
  const isJoining = step === 'joining';
  // The door asks about the recording: two buttons go in, and each one is an answer (#1939)
  const notice = session.recording.isAskedAtDoor() ? session.recording.notice() : null;
  // The page was loaded again while small groups are open: their own one has a place for them (#2049)
  const group = isFresh ? (room?.groups?.yours ?? null) : null;
  // With the two answers, the person says first where they go
  const [staysInSession, setStaysInSession] = useState(false);
  const { microphone, camera } = devices;
  const joinsWith = microphone.on ? (camera.on ? 'both' : 'microphone') : camera.on ? 'camera' : 'none';

  return (
    <div className="mx-auto grid w-full max-w-5xl grid-cols-1 gap-x-8 gap-y-4 px-4 pt-3 md:grid-cols-[1.15fr_1fr] md:py-8">
      <div className="flex min-w-0 flex-col gap-3">
        <div className="relative aspect-video overflow-hidden rounded-2xl border border-border bg-well">
          {devices.camera.on ? (
            <OwnPicture devices={session.devices} />
          ) : (
            <div className="flex size-full flex-col items-center justify-center gap-1.5 px-3 pt-9 pb-2 text-center large-text:pt-13">
              <Avatar name={me.name} imageUrl={me.avatar_url} size="lg" className="large-text:hidden" />
              <p className="flex items-center gap-2 text-sm text-muted">
                <FaVideoSlash aria-hidden="true" /> {ROOM_WORDS.camera(false)}
              </p>
            </div>
          )}
          <p className="absolute top-2 left-2 rounded-md bg-background/85 px-2 py-0.5 text-sm font-bold">{ROOM_WORDS.nobodyHears}</p>
        </div>
        <DeviceControls devices={session.devices} isAtDoor />
      </div>

      <div className="flex min-w-0 flex-col gap-4">
        <section aria-label={ROOM_WORDS.peopleTitle} className="flex flex-col gap-2">
          {(people.length > 0 || (isFresh && !noAnswer)) && (
            <h3 className="text-lg font-extrabold wrap-anywhere">
              {people.length === 0 ? ROOM_WORDS.nobodyThere : <PeopleThere people={people} form="words" />}
            </h3>
          )}
          <PeopleThere people={people} form="pictures" />
          {hostName !== null && <p className="text-sm text-muted">{ROOM_WORDS.hosts(hostName)}</p>}
          {accessEnds !== null && <p className="font-bold">{ROOM_WORDS.accessEnds(accessEnds)}</p>}
          {noAnswer && <Callout tone="warning">{ROOM_WORDS.noAnswer}</Callout>}
        </section>

        {notice !== null && (
          <section aria-label={ROOM_WORDS.recording} className="rounded-xl border border-border bg-surface p-3">
            <RecordingNotice notice={notice} />
          </section>
        )}

        {/* The button stays in reach on a phone, and not in a window that is too low for it (a large zoom). With a notice, the person
            reads it on the way to the two buttons */}
        <div
          className={cn(
            'flex flex-col gap-3 max-md:-mx-4 max-md:border-t max-md:border-border max-md:bg-background max-md:px-4 max-md:py-3',
            notice === null && 'max-md:[@media(height>=24rem)]:sticky max-md:[@media(height>=24rem)]:bottom-0',
          )}
        >
          {refusal && (
            <div
              role="alert"
              className={cn('rounded-lg border p-3', refusal.hasPlace ? 'border-success bg-success/10' : 'border-warning bg-warning/10')}
            >
              <p className="font-bold">{refusal.text}</p>
              {refusal.tried !== undefined && <p className="text-sm">{refusal.tried}</p>}
              {refusal.againAt !== null && (
                // Not read each second
                <p aria-hidden="true" className="text-sm">
                  <AgainIn at={refusal.againAt} />
                </p>
              )}
            </div>
          )}
          <p role="status" className="font-bold empty:sr-only">
            {isElsewhere && !isJoining && ROOM_WORDS.isElsewhere}
          </p>
          <p role="status" className="text-sm empty:sr-only">
            {isJoining
              ? `${ROOM_WORDS.joining}.`
              : isCrowded && !devices.microphone.on
                ? ROOM_WORDS.manyThere
                : ROOM_WORDS.joinWith[joinsWith]}
          </p>
          {notice !== null ? (
            <>
              {(isElsewhere || group) && !isJoining && (
                <p role={group ? 'status' : undefined} className="text-sm">
                  {group ? (staysInSession ? GROUP_WORDS.back : GROUP_WORDS.comeBack(group)) : ROOM_WORDS.moveHere}:
                </p>
              )}
              <TwoAnswers
                yes={ROOM_WORDS.joinRecorded}
                no={ROOM_WORDS.joinNotRecorded}
                loading={isJoining}
                onSay={(said) => void session.join(said, staysInSession ? null : group)}
              />
              <p className="text-sm">{notice.no}</p>
              {group && !isJoining && (
                <Button variant="secondary" fullWidth className="h-11" onClick={() => setStaysInSession(!staysInSession)}>
                  {staysInSession ? GROUP_WORDS.comeBack(group) : GROUP_WORDS.back}
                </Button>
              )}
            </>
          ) : (
            <>
              <Button size="lg" fullWidth className="h-auto min-h-12" loading={isJoining} onClick={() => void session.join(null, group)}>
                {isJoining
                  ? ROOM_WORDS.joining
                  : refusal && !refusal.hasPlace
                    ? ROOM_WORDS.tryAgain
                    : group
                      ? GROUP_WORDS.comeBack(group)
                      : isElsewhere
                        ? ROOM_WORDS.moveHere
                        : ROOM_WORDS.join}
              </Button>
              {group && !isJoining && (
                <Button variant="secondary" fullWidth className="h-11" onClick={() => void session.join()}>
                  {GROUP_WORDS.back}
                </Button>
              )}
            </>
          )}
          {/* With the button, so that nobody goes in without a look at it */}
          <p className="text-sm text-muted">
            {notice === null && ROOM_WORDS.notRecorded} {room?.recording !== undefined && notice === null && ROOM_WORDS.asksFirst}{' '}
            {notice === null && ROOM_WORDS.noList} {ROOM_WORDS.chatIsKept}
          </p>
        </div>
      </div>
    </div>
  );
}
