import type { ReactNode } from 'react';
import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import type { RoomGroups as OpenRound } from '@knowii/common';
import { FaArrowLeft } from 'react-icons/fa6';
import { Button, Dialog, cn, useAccountTimeZone } from '@/Components/ui';
import type { ConnectedPerson } from './connection';
import { DeviceIcon, DeviceProblemBox, playNotes, useDevices } from './DeviceControls';
import { GROUP_WORDS } from './group-words';
import type { LeaveRoomDialogProps } from './LeaveRoomDialog';
import { TALL } from './Recording';
import { ROOM_DEVICE_KINDS } from './room-devices';
import type { RoomGroups } from './room-groups';
import type { RoomSession } from './room-session';
import { ROOM_WORDS, roomTime } from './room-words';

type Line = (props: { tone: 'plain' | 'warning'; children: ReactNode; action?: ReactNode }) => ReactNode;

const LOOKS_EVERY_MS = 500;
const CAME_IN_FOR_MS = 6000;

export const useGroups = (groups: RoomGroups) => useSyncExternalStore(groups.subscribe, groups.getState);

const ticks = (tick: () => void) => {
  const timer = setInterval(tick, LOOKS_EVERY_MS);
  return () => clearInterval(timer);
};

// By the clock of our server. It draws again when the number changes, and not each second
const useMinutesLeft = (groups: RoomGroups): number => useSyncExternalStore(ticks, () => Math.ceil(groups.msLeft() / 60_000));

// As our server said it last. Undefined: no groups are open
const useRound = (session: RoomSession): OpenRound | undefined =>
  useSyncExternalStore(session.subscribe, () => session.getState().room?.groups);

const namesOf = (people: NonNullable<OpenRound['yours']>['people'], me: string): string[] =>
  people.filter(({ author }) => author.cuid !== me).map(({ author }) => author.name);

/**
 * "Your group: Group 2": the question, with a soft sound, one time for each round. Nobody goes by themselves. It opens over what the person
 * does, and takes nothing away: the focus goes to the dialog and not to a button, so an Enter that was on its way presses nothing
 */
export function GroupQuestion({ session, me, waits, onOpen }: { session: RoomSession; me: string; waits: boolean; onOpen: () => void }) {
  const { group, moving } = useGroups(session.groups);
  const round = useRound(session);
  const left = useMinutesLeft(session.groups);
  const zone = useAccountTimeZone();
  const devices = useDevices(session.devices);
  // A person who comes in while the groups are open reads first where the others are
  const [isLate] = useState(round !== undefined);
  const key = round?.yours ? `${round.id}/${round.yours.id}` : null;
  // The door showed this one already
  const [read, setRead] = useState(key);
  const isOpen = key !== null && key !== read && group === null && moving === null && left > 0 && !waits;
  // The words stay while the dialog closes
  const [words, setWords] = useState<{ round: OpenRound; yours: NonNullable<OpenRound['yours']> } | null>(null);
  if (isOpen && round?.yours && words?.round !== round) {
    setWords({ round, yours: round.yours });
  }
  const opens = useRef(onOpen);
  useEffect(() => {
    opens.current = onOpen;
  });
  useEffect(() => {
    if (isOpen) {
      opens.current();
      playNotes([659, 880]);
    }
  }, [isOpen]);
  const close = () => setRead(key);
  const yours = words?.yours ?? { id: '', number: 1, people: [] };
  return (
    <Dialog
      open={isOpen}
      onClose={close}
      size="sm"
      title={isLate ? GROUP_WORDS.othersAreAway : GROUP_WORDS.yours(yours)}
      footer={
        <>
          <Button variant="secondary" onClick={close}>
            {GROUP_WORDS.stayHere}
          </Button>
          <Button
            size="lg"
            onClick={() => {
              close();
              void session.groups.goTo(yours);
            }}
          >
            {GROUP_WORDS.go(yours)}
          </Button>
        </>
      }
    >
      <div className="flex flex-col gap-3">
        {isLate && <p className="text-lg font-extrabold">{GROUP_WORDS.yours(yours)}</p>}
        <p className={cn(!isLate && 'text-lg font-bold')}>{GROUP_WORDS.with(namesOf(yours.people, me))}</p>
        {words !== null && <p>{GROUP_WORDS.until(roomTime(words.round.closes_at, zone), Math.max(1, left))}</p>}
        {/* Before the small text: with large text, a person sees what goes with them */}
        <div role="group" aria-label={GROUP_WORDS.youGoWith} className="flex flex-wrap items-center gap-2">
          <span className="text-sm text-muted">{GROUP_WORDS.youGoWith}</span>
          {ROOM_DEVICE_KINDS.map((kind) => {
            const { on, asking } = devices[kind];
            return (
              <button
                key={kind}
                type="button"
                aria-busy={asking || undefined}
                onClick={() => (on || asking ? session.devices.turnOff(kind, { keepsOpen: true }) : void session.devices.turnOn(kind))}
                className={cn(
                  'flex min-h-11 cursor-pointer items-center gap-2 rounded-lg px-3 py-1 text-sm font-bold forced-colors:border',
                  on ? 'bg-overlay/10 hover:bg-overlay/20' : 'bg-primary text-background hover:bg-primary/85',
                )}
              >
                <DeviceIcon kind={kind} on={on} /> {ROOM_WORDS[kind](on)}
              </button>
            );
          })}
        </div>
        {ROOM_DEVICE_KINDS.map((kind) => (
          <DeviceProblemBox key={kind} kind={kind} devices={session.devices} isAtDoor={false} />
        ))}
        <p className="text-sm">
          {GROUP_WORDS.whoHears} {GROUP_WORDS.notRecorded}
        </p>
      </div>
    </Dialog>
  );
}

interface GroupLinesProps {
  session: RoomSession;
  me: string;
  others: readonly ConnectedPerson[];
  Banner: Line;
}

/**
 * What a person must know now about the groups: a screen reader reads each of these lines one time
 */
export function GroupLines({ session, me, others, Banner }: GroupLinesProps) {
  const { group, moving, notMoved, isOver } = useGroups(session.groups);
  const round = useRound(session);
  const left = useMinutesLeft(session.groups);
  const zone = useAccountTimeZone();
  const id = group?.id ?? null;

  // Somebody comes in: a soft sound and a line, so that nobody listens unseen
  const cuids = others.map((one) => one.cuid).join(' ');
  const [seen, setSeen] = useState({ id, cuids, hadOthers: others.length > 0 });
  const [came, setCame] = useState<{ cuid: string } | null>(null);
  const runs = (cuid: string) => session.getState().named.get(cuid)?.runs_room === true;
  if (seen.id !== id || seen.cuids !== cuids) {
    const before = seen.cuids.split(' ');
    const news = others.filter((one) => !before.includes(one.cuid));
    const next = news.find((one) => runs(one.cuid)) ?? news[0];
    setSeen({ id, cuids, hadOthers: others.length > 0 || (seen.id === id && seen.hadOthers) });
    if (seen.id !== id) {
      setCame(null);
    } else if (id !== null && next !== undefined && (came === null || !runs(came.cuid) || runs(next.cuid))) {
      // Who runs the session stays on the page for their time, whoever comes after them
      setCame({ cuid: next.cuid });
    }
  }
  useEffect(() => {
    if (came === null) {
      return undefined;
    }
    playNotes([784]);
    const timer = setTimeout(() => setCame(null), CAME_IN_FOR_MS);
    return () => clearTimeout(timer);
  }, [came]);

  const isLastMinute = group !== null && left === 1 && !isOver;
  useEffect(() => {
    if (isLastMinute) {
      playNotes([659, 523]);
    }
  }, [isLastMinute]);

  const awaited = group !== null && round?.yours?.id === group.id ? namesOf(round.yours.people, me) : [];
  return (
    <>
      {(moving !== null || isOver) && notMoved === null && (
        <Banner tone="plain">
          {moving?.to ? GROUP_WORDS.going(moving.to) : GROUP_WORDS.goingBack}
          {moving?.isLate && <span className="font-normal"> {GROUP_WORDS.goingLate}</span>}
        </Banner>
      )}
      {notMoved !== null && (
        <Banner
          tone="warning"
          action={
            <Button
              size="sm"
              className={TALL}
              onClick={() => {
                // The button goes with the line
                document.getElementById('room-title')?.focus();
                session.groups.triesAgain();
              }}
            >
              {GROUP_WORDS.tryAgain}
            </Button>
          }
        >
          {notMoved.to === null ? GROUP_WORDS.notBack : GROUP_WORDS.notGone(notMoved.to)}
        </Banner>
      )}
      {isLastMinute && moving === null && <Banner tone="warning">{GROUP_WORDS.oneMinute}</Banner>}
      {came !== null && (
        <Banner tone="plain">{(runs(came.cuid) ? GROUP_WORDS.hostCameIn : GROUP_WORDS.cameIn)(session.nameOf(came.cuid))}</Banner>
      )}
      {group !== null && others.length === 0 && moving === null && !isOver && !isLastMinute && (
        <Banner tone="plain">{!seen.hadOthers && awaited.length > 0 ? GROUP_WORDS.firstThere(awaited) : GROUP_WORDS.alone}</Banner>
      )}
      {group === null && round !== undefined && round.yours === null && left > 0 && (
        <Banner tone="plain">{GROUP_WORDS.othersUntil(roomTime(round.closes_at, zone))}</Banner>
      )}
    </>
  );
}

/**
 * After "Stay here", the way to the group stays. The time in it runs, so it stands beside the lines that a screen reader reads by itself
 */
export function WayToGroup({ session, Banner }: { session: RoomSession; Banner: Line }) {
  const { group, moving, notMoved } = useGroups(session.groups);
  const yours = useRound(session)?.yours ?? null;
  const left = useMinutesLeft(session.groups);
  const isNear = group === null && moving === null && notMoved === null && left > 0;
  return (
    isNear &&
    yours !== null && (
      <Banner
        tone="plain"
        action={
          <Button
            size="sm"
            className={TALL}
            onClick={() => {
              document.getElementById('room-title')?.focus();
              void session.groups.goTo(yours);
            }}
          >
            {GROUP_WORDS.go(yours)}
          </Button>
        }
      >
        {GROUP_WORDS.yours(yours)}. {GROUP_WORDS.left(left)}
      </Banner>
    )
  );
}

/**
 * Under the name of the group: what it is a part of, and the time that is left. A screen reader reads it when the person goes there
 */
export function GroupTime({ session, title }: { session: RoomSession; title: string }) {
  const round = useRound(session);
  const left = useMinutesLeft(session.groups);
  const zone = useAccountTimeZone();
  return (
    <>
      {round !== undefined && <span className="max-sm:sr-only">{GROUP_WORDS.partOf(title, roomTime(round.closes_at, zone))} · </span>}
      <span className="font-bold text-primary">{GROUP_WORDS.left(left)}</span>
    </>
  );
}

export const BackToSession = ({ session }: { session: RoomSession }) => (
  <Button
    size="sm"
    variant="secondary"
    className={TALL}
    leftIcon={<FaArrowLeft aria-hidden="true" />}
    onClick={() => void session.groups.goTo(null)}
  >
    {GROUP_WORDS.back}
  </Button>
);

type LeaveGroupDialogProps = Pick<LeaveRoomDialogProps, 'session' | 'open' | 'onClose'> & { onLeave: () => void };

/**
 * "Leave" in a group: a person can mean the group or the session
 */
export function LeaveGroupDialog({ session, open, onClose, onLeave }: LeaveGroupDialogProps) {
  const goBack = () => {
    onClose();
    void session.groups.goTo(null);
  };
  const ways = [
    [GROUP_WORDS.back, 'primary', goBack],
    [GROUP_WORDS.leaveAll, 'secondary', onLeave],
    [ROOM_WORDS.stay, 'ghost', onClose],
  ] as const;
  return (
    <Dialog open={open} onClose={onClose} title={GROUP_WORDS.leaveTitle} size="sm">
      <div className="flex flex-col gap-3">
        {ways.map(([words, variant, go]) => (
          <Button key={words} variant={variant} fullWidth className="h-11" onClick={go}>
            {words}
          </Button>
        ))}
      </div>
    </Dialog>
  );
}
