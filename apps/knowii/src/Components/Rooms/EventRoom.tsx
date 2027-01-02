import { useCallback, useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { flushSync } from 'react-dom';
import type { Author, SpaceEvent } from '@knowii/common';
import { toDate, useSocket, useSocketHeard, useTypedPage } from '@knowii/common';
import { FaRegMessage, FaVideo } from 'react-icons/fa6';
import { PlanRefusal } from '@/Components/Communities/PlanRefusal';
import { UnsentWords } from '@/Components/Chat/UnsentWords';
import { COPY_WORDS } from '@/Components/Comments/gone-words';
import { canStillJoin, isOver } from '@/Components/Events/event-state';
import { Button, cn, useAccountTimeZone } from '@/Components/ui';
import { textsOf } from '@/typed-texts';
import type { MakesConnection } from './connection';
import { OPENS_BEFORE_MS, isInLiveRoom } from './live-room';
import { PeopleThere, othersOf } from './PeopleThere';
import type { RoomIds, RoomSessionState } from './room-session';
import { RoomSession, hasEndedBeforeStart, hasSessionEnded } from './room-session';
import { ROOM_WORDS, doorTime, openingTime, roomTime } from './room-words';
import type { RoomFrame } from './RoomFrame';

/**
 * The client of the media server is in a file of its own, which the browser loads after "Join" only (room-bundle.spec.ts)
 */
const makesConnection: MakesConnection = async () => {
  const { LiveKitConnection } = await import('./livekit-connection');
  return new LiveKitConnection();
};

export interface EventRoomProps {
  event: SpaceEvent;
  ids: RoomIds;
  now: Date;
  /**
   * The tests give a false one
   */
  makes?: MakesConnection;
  /**
   * The block comes after "Try again": its title takes the focus that the button had
   */
  takesFocus?: boolean;
  /**
   * What the page around the block must know of the room
   */
  onNow?: (now: RoomNow) => void;
  /**
   * The messages of the sessions that the reader reads, on this page
   */
  chatCount?: number;
  onReadChat?: () => void;
}

export interface RoomNow {
  /**
   * This tab is in the room
   */
  isIn: boolean;
  isOpen: boolean;
  /**
   * As `is_happening` of the event, from the last answer about the room. Absent: no answer yet, or this reader may not know it
   */
  isHappening?: boolean | null;
}

const BACK_WORDS: Record<NonNullable<RoomSessionState['back']>, string> = {
  left: ROOM_WORDS.youLeft,
  over: ROOM_WORDS.over,
  out: ROOM_WORDS.out,
  elsewhere: ROOM_WORDS.elsewhere,
  elsewhereWithoutNo: ROOM_WORDS.elsewhereWithoutNo,
  lost: ROOM_WORDS.lost,
};

/**
 * "Live room" on the page of an event (#1933, rooms design 3): whether it is open and who is there, "Open the room" and "Join". It
 * changes by itself. The page can lose the room while the person is in it, for example when the event is cancelled: the block then stays
 * until it said what happened
 */
export function EventRoom({
  event,
  ids,
  now,
  makes = makesConnection,
  takesFocus = false,
  onNow,
  chatCount = 0,
  onReadChat,
}: EventRoomProps) {
  const isHere = isInLiveRoom(event);
  const [session, setSession] = useState<RoomSession | null>(null);
  const { starts_at: startsAt, ends_at: endsAt } = event;

  // One session for each event and tab, outside of React. It starts with the first moment at which the event has a room
  if (isHere && session === null) {
    setSession(new RoomSession(ids, makes));
  }
  useEffect(() => session?.start({ starts_at: startsAt, ends_at: endsAt }), [session, startsAt, endsAt]);
  // Another page ends it, until the small window of R3
  useEffect(
    () => () => {
      void session?.leave();
    },
    [session],
  );
  // Another state of the replay can mean that this person was taken out of the recording (#1941): the room asks now, not at its next look
  const replay = event.replay?.state;
  const replayBefore = useRef(replay);
  useEffect(() => {
    if (replayBefore.current !== replay) {
      replayBefore.current = replay;
      void session?.look();
    }
  }, [session, replay]);

  return session === null ? null : <EventRoomBlock {...{ session, event, ids, now, isHere, takesFocus, onNow, chatCount, onReadChat }} />;
}

interface EventRoomBlockProps {
  session: RoomSession;
  event: SpaceEvent;
  ids: RoomIds;
  now: Date;
  isHere: boolean;
  takesFocus: boolean;
  onNow: EventRoomProps['onNow'];
  chatCount: number;
  onReadChat: EventRoomProps['onReadChat'];
}

const hasNoFocus = (): boolean => document.activeElement === null || document.activeElement === document.body;

function EventRoomBlock({ session, event, ids, now, isHere, takesFocus, onNow, chatCount, onReadChat }: EventRoomBlockProps) {
  const { room, isKnown, noAnswer, back, outWords, opening, step } = useSyncExternalStore(session.subscribe, session.getState);
  const user = useTypedPage().props.auth.user;
  const zone = useAccountTimeZone();
  const [refusal, setRefusal] = useState<string | null>(null);
  // The door and the room: a file of its own, which comes with the first press
  const [Frame, setFrame] = useState<typeof RoomFrame | null>(null);
  const [isComing, setIsComing] = useState(false);
  const heading = useRef<HTMLHeadingElement>(null);

  useEffect(() => {
    if (takesFocus && hasNoFocus()) {
      heading.current?.focus();
    }
  }, [takesFocus]);

  const chatIds = { communityCuid: ids[0], spaceCuid: ids[1], eventCuid: ids[2], communitySlug: event.community?.slug ?? '' };

  const isOpen = isHere && room?.open === true;
  const isIn = step === 'in';
  const isHappening = isOpen ? true : isHere && room !== null ? (hasSessionEnded(room, event) ? false : null) : undefined;
  useEffect(() => onNow?.({ isIn, isOpen, ...(isHappening === undefined ? {} : { isHappening }) }), [isIn, isOpen, isHappening, onNow]);

  // "End for everyone", or the room closed by itself: the page does not say that it is open until its next look. It asks once when it begins
  // to hear, also after a drop: the room can have closed before
  const roomChannel = { type: 'room' as const, communityCuid: ids[0], eventCuid: ids[2] };
  useSocket({ channel: roomChannel, enabled: isOpen && !isIn, event: 'room.ended', callback: session.lookAtEnd });
  useSocketHeard(roomChannel, session.lookAtEnd, isOpen && !isIn);
  // Small groups opened or closed (#2049): the people who are in the session hear it, each on their own channel
  useSocket({
    channel: { type: 'user', userCuid: user?.cuid ?? '' },
    enabled: step !== 'page' && user !== null,
    event: 'session.groups.changed',
    callback: (_, { event_cuid: eventCuid }) => eventCuid === ids[2] && session.lookAtGroups(),
  });

  // What this account typed in the chat, and no room takes any more. It stays in the memory of the tab, and nobody else reads it
  const [, setClosed] = useState(0);
  const unsent = isOpen || step !== 'page' ? [] : textsOf(user?.cuid ?? null, { ...chatIds, cuid: chatIds.eventCuid }).unsent();

  // After the room, the focus and the eyes go to what happened. After the door, the button that opened it gets the focus from the
  // dialog; when that button is gone, the title gets it
  const lastStep = useRef(step);
  useEffect(() => {
    const before = lastStep.current;
    lastStep.current = step;
    if (step !== 'page' || before === 'page') {
      return;
    }
    const timer = setTimeout(() => {
      if (before === 'in' || hasNoFocus()) {
        heading.current?.focus();
        heading.current?.scrollIntoView({ block: 'nearest' });
      }
    }, 50);
    return () => clearTimeout(timer);
  }, [step]);

  // The notice of a plan takes the place of "Open the room" (#1910), after a press or by itself: the title gets the focus that the button had
  const hadFocus = useRef(false);
  const openButton = useCallback((button: HTMLButtonElement) => () => void (hadFocus.current = document.activeElement === button), []);
  const cannotOpen = room?.cannot_open !== undefined;
  useEffect(() => {
    if (cannotOpen && hadFocus.current) {
      heading.current?.focus();
    }
    // After each render: the button can go for another reason, and its focus counts for that moment only
    hadFocus.current = false;
  });

  // The event has no room any more, and nothing is left to say about it. Or the reader may not know it: they were removed, or the
  // rooms went off meanwhile
  if (
    (!isHere && step === 'page' && back === null) ||
    (isKnown && room === null && !noAnswer && step === 'page' && back === null && outWords === null)
  ) {
    return null;
  }

  /**
   * Nothing goes on before the door is there: a camera that was on the last time comes on with it, and the person must see that
   */
  const withFrame = async (next: () => Promise<string | null> | void) => {
    setRefusal(null);
    if (Frame === null) {
      setIsComing(true);
      try {
        const { RoomFrame } = await import('./RoomFrame');
        // It is there closed, and opens after it: so "Back" of the browser gets its entry one time (use-way-back.ts)
        flushSync(() => setFrame(() => RoomFrame));
      } catch {
        setRefusal(ROOM_WORDS.doorNotLoaded);
        return;
      } finally {
        setIsComing(false);
      }
    }
    setRefusal((await next()) ?? null);
  };

  const people = othersOf(room, user?.cuid ?? '');
  const host = event.host?.name ?? null;
  const opensAt = room ? toDate(room.opens_at) : new Date(toDate(event.starts_at).getTime() - OPENS_BEFORE_MS);
  const isEarly = now < opensAt;
  const hasEnded = !isOpen && (!isHere || isOver(event, now) || (room !== null && hasSessionEnded(room, event)));
  // The room can open again: the page says that this session is over, and what comes
  const isOverEarly = !hasEnded && isHere && room !== null && hasEndedBeforeStart(room, event);
  const canEnter = isOpen && (room.can_join || room.can_run);
  // The plan of the community has no live rooms (#1910): the server says it for this person
  const closed = isHere && !isOpen && canStillJoin(event, now) ? room?.cannot_open : undefined;
  const canOpen = isHere && room !== null && !room.open && room.can_run && !isEarly && canStillJoin(event, now) && closed === undefined;
  const backWords = outWords ?? (back === null ? null : BACK_WORDS[back]);
  const why = hasEnded && room?.ended_because && hasSessionEnded(room, event) ? ROOM_WORDS.overBecause[room.ended_because] : undefined;

  // One sentence says what is true now
  const sentence = (): string => {
    if (closed !== undefined && !hasEnded) {
      // The people who run the room read the notice. A member of an event that is over needs no word
      return room?.can_run ? '' : closed.message;
    }
    if (noAnswer) {
      return ROOM_WORDS.noAnswer;
    }
    if (hasEnded) {
      return ROOM_WORDS.over;
    }
    if (isKnown && room === null) {
      // This person may not know it any more: nothing is said about the room
      return '';
    }
    if (isOpen) {
      return people.length === 0 ? ROOM_WORDS.nobodyThere : '';
    }
    if (isEarly) {
      return room?.can_run
        ? ROOM_WORDS.youOpenFrom(openingTime(opensAt, zone, now, 'from'))
        : `${ROOM_WORDS.here} ${ROOM_WORDS.opensAt(openingTime(opensAt, zone, now, 'at'))}`;
    }
    if (isOverEarly) {
      return room.can_run ? ROOM_WORDS.youOpenAgain : ROOM_WORDS.overBefore;
    }
    if (!isKnown) {
      return ROOM_WORDS.here;
    }
    if (room?.can_run) {
      return ROOM_WORDS.youOpen;
    }
    return host !== null && now >= toDate(event.starts_at) ? ROOM_WORDS.hostNotHere(host) : ROOM_WORDS.notOpen;
  };
  const text = sentence();
  const closes =
    isOpen && room.closes_at && room.closes_because
      ? toDate(room.closes_at) > now
        ? ROOM_WORDS.closes(roomTime(room.closes_at, zone), room.closes_because)
        : ROOM_WORDS.closesNow
      : null;
  const me: Author = {
    cuid: user?.cuid ?? '',
    name: user?.name ?? '',
    username: user?.username ?? '',
    avatar_url: user?.avatar_url ?? null,
  };

  return (
    <section
      aria-labelledby="event-room-title"
      className={cn(
        'flex flex-col items-start gap-3 rounded-xl border p-4',
        isOpen ? 'border-2 border-success bg-success/10' : 'border-border bg-surface',
      )}
    >
      <h2
        id="event-room-title"
        ref={heading}
        tabIndex={-1}
        className="flex scroll-mt-24 items-center gap-2 rounded-sm text-lg font-extrabold focus-visible:outline-2 focus-visible:outline-primary"
      >
        <FaVideo aria-hidden="true" className={isOpen ? 'text-success' : 'text-muted'} />
        {isOpen ? ROOM_WORDS.open : ROOM_WORDS.title}
      </h2>
      {/* Polite, and never the focus: the page changes by itself when the room opens */}
      <div role="status" aria-live="polite" className="flex flex-col gap-1">
        {isOpen && <span className="sr-only">{ROOM_WORDS.open}.</span>}
        {backWords !== null && backWords !== text && !(isOverEarly && closed === undefined && back === 'over') && (
          <p className="font-bold">{backWords}</p>
        )}
        {text !== '' && (
          <p>
            {text} {why}
          </p>
        )}
        {isOpen && people.length > 0 && (
          <p className="wrap-anywhere">
            <PeopleThere people={people} form="words" />
          </p>
        )}
        {closes !== null && <p>{closes}</p>}
        {closed !== undefined && room?.can_run && <PlanRefusal notice={closed} />}
      </div>
      {!isOpen && chatCount > 0 && onReadChat && (
        <Button variant="secondary" size="sm" className="max-sm:h-11" leftIcon={<FaRegMessage aria-hidden="true" />} onClick={onReadChat}>
          {ROOM_WORDS.readChat(chatCount)}
        </Button>
      )}
      {unsent.map((text, at) => (
        <div key={at} className="w-full">
          <UnsentWords
            id={`session-unsent-${at}`}
            text={text}
            label={ROOM_WORDS.notSent}
            button={COPY_WORDS.button}
            words={COPY_WORDS}
            onDiscard={() => {
              text.reset();
              setClosed((count) => count + 1);
              // The button goes away
              heading.current?.focus();
            }}
          />
        </div>
      ))}
      {isOpen && <PeopleThere people={people} form="pictures" />}
      {room &&
        !room.open &&
        !room.can_run &&
        !hasEnded &&
        !isOverEarly &&
        closed === undefined &&
        event.location_visibility === 'members' && <p className="text-sm text-muted">{ROOM_WORDS.firstIn(room.max_people)}</p>}
      {canEnter && (
        <Button size="lg" className="max-sm:w-full" loading={isComing} onClick={() => void withFrame(session.toDoor)}>
          {back === null ? ROOM_WORDS.join : ROOM_WORDS.joinAgain}
        </Button>
      )}
      {canOpen && (
        <Button
          ref={openButton}
          size="lg"
          className="max-sm:w-full"
          variant={hasEnded ? 'secondary' : 'primary'}
          loading={opening || isComing}
          onClick={() => void withFrame(session.open)}
        >
          {hasEnded ? ROOM_WORDS.openAgain : ROOM_WORDS.openRoom}
        </Button>
      )}
      {refusal !== null && (canEnter || canOpen) && (
        <p role="alert" className="font-bold text-danger-text">
          {refusal}
        </p>
      )}
      {Frame !== null && (
        <Frame
          {...{ session, me, chatIds }}
          title={event.title}
          when={doorTime(event.starts_at, zone, now)}
          endsAt={event.ends_at}
          hostName={host}
          hostCuid={event.host?.cuid ?? null}
        />
      )}
    </section>
  );
}
