import type { ComponentProps, ReactNode } from 'react';
import { useCallback, useEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react';
import { DialogTitle } from '@headlessui/react';
import type { Author, DateInput } from '@knowii/common';
import { toDate } from '@knowii/common';
import {
  FaArrowRightFromBracket,
  FaArrowUpRightFromSquare,
  FaCircleDot,
  FaDisplay,
  FaEllipsis,
  FaRegHand,
  FaRegMessage,
  FaRectangleXmark,
  FaEllipsisVertical,
  FaHand,
  FaMicrophoneSlash,
  FaStop,
  FaThumbtack,
  FaUserMinus,
  FaUsers,
} from 'react-icons/fa6';
import { useNow } from '@/Components/Events/event-state';
import {
  Avatar,
  Badge,
  Button,
  ConfirmDialog,
  CountBadge,
  Dialog,
  Drawer,
  DropdownMenu,
  DropdownMenuItem,
  Switch,
  cn,
  dropdownMenuItemClasses,
  useAccountTimeZone,
  useCoarsePointer,
  useMediaQuery,
} from '@/Components/ui';
import type { ConnectedPerson, RoomConnection } from './connection';
import { STOPS } from './connection';
import type { LineSays } from './line-words';
import { DeviceControls, DeviceIcon, DeviceStates, useDevices } from './DeviceControls';
import { GROUP_WORDS } from './group-words';
import { BackToSession, GroupLines, GroupQuestion, GroupTime, LeaveGroupDialog, WayToGroup, useGroups } from './Groups';
import { LeaveRoomDialog } from './LeaveRoomDialog';
import {
  ANY_LENGTH,
  FocusStays,
  OwnRecording,
  RecordDialog,
  RecordingLines,
  RecordingMark,
  RecordingQuestion,
  RecordingReminder,
  TALL,
  useNoMark,
  useRecording,
} from './Recording';
import type { ChatIds } from './RoomChat';
import { ChatSettings, NewMessagesAloud, NewestMessages, RoomChat, useAloud, useRoomChat } from './RoomChat';
import type { RoomDeviceKind, RoomDevices } from './room-devices';
import { isMissing } from './room-recording';
import { ROOM_DEVICE_KINDS } from './room-devices';
import { canShareScreen } from './room-screen';
import type { RoomSession } from './room-session';
import { ROOM_WORDS, problemWords, roomBrowser, roomTime } from './room-words';
import { EVENT_WORDS } from '@/Components/Events/event-words';
import type { RaisedHand } from './RoomHands';
import { HandCount, HandsAloud, RaisedHands, SpokeWithHand, handsOf } from './RoomHands';
import { RoomStage, useSpeaker } from './RoomStage';
import { isTyping, useRoomKeys } from './use-room-keys';
import type { RoomChoices } from './view';

interface BarButtonProps extends ComponentProps<'button'> {
  label: string;
  icon: ReactNode;
  look?: 'plain' | 'off' | 'on' | 'open' | 'leave';
  /**
   * The words under the sign, when the name says more
   */
  words?: string;
  /**
   * The words on a phone, for a state that the sign does not say
   */
  short?: string;
  /**
   * A number of new things on the sign. The name says it too
   */
  count?: number;
}

function BarButton({ label, icon, look = 'plain', words = label, short, count = 0, ...props }: BarButtonProps) {
  return (
    <button
      type="button"
      {...props}
      aria-label={label}
      className={cn(
        // Six of them are in one row of 320 px
        'flex h-13 min-w-11 grow basis-0 cursor-pointer flex-col items-center justify-center gap-0.5 rounded-xl px-1 text-xs font-bold whitespace-nowrap transition-colors',
        'aria-disabled:cursor-not-allowed aria-disabled:opacity-50',
        // With large text on a phone: two rows of three
        'large-text:h-11 large-text:min-w-11',
        'sm:h-15 sm:min-w-26 sm:grow-0 sm:basis-auto forced-colors:border',
        // Seven buttons with their words in one row, in a window that is narrow for its text: each one is as wide as its words
        'sm:max-[58rem]:min-w-16 sm:max-[58rem]:px-2',
        // And eight of them, with "Record", in a narrower one
        'sm:max-[46rem]:min-w-14 sm:max-[46rem]:px-1',
        look === 'plain' && 'bg-overlay/10 hover:bg-overlay/20',
        look === 'off' && 'bg-primary text-background hover:bg-primary/85',
        look === 'on' && 'bg-success/20 outline-2 -outline-offset-2 outline-success hover:bg-success/30',
        look === 'open' && 'bg-overlay/20 outline-2 -outline-offset-2 outline-primary hover:bg-overlay/30',
        look === 'leave' && 'bg-danger text-white hover:bg-danger-hover',
      )}
    >
      <span aria-hidden="true" className="relative text-xl">
        {icon}
        <span className="absolute top-0 -right-2">
          <CountBadge count={count} max={9} placement="corner" />
        </span>
      </span>
      {short !== undefined && (
        <span aria-hidden="true" className="sm:hidden">
          {short}
        </span>
      )}
      {/* A phone has no room for four words, and the sign of "Leave" is the one that people do not know */}
      <span aria-hidden="true" className={cn(look !== 'leave' && 'max-sm:hidden')}>
        {words}
      </span>
    </button>
  );
}

function Banner({ tone, children, action }: { tone: 'plain' | 'warning'; children: ReactNode; action?: ReactNode }) {
  return (
    <div
      className={cn(
        'flex flex-wrap items-center justify-center gap-x-4 gap-y-1 rounded-lg px-3 py-2 text-center text-sm font-bold',
        tone === 'warning' ? 'border border-warning bg-warning/15' : 'bg-overlay/10',
      )}
    >
      <span>{children}</span>
      {action}
    </div>
  );
}

/**
 * What the page says about the line of this person, or about their device
 */
function LineBanner({ says, canStop, onStop }: { says: LineSays; canStop: boolean; onStop: () => void }) {
  return (
    <Banner
      tone="warning"
      action={
        says === 'busy' &&
        canStop && (
          <Button
            size="sm"
            variant="secondary"
            className={TALL}
            onClick={() => {
              // The button goes with the message
              document.getElementById('room-title')?.focus();
              onStop();
            }}
          >
            {ROOM_WORDS.stopPictures}
          </Button>
        )
      }
    >
      {says === 'busy' && !canStop ? ROOM_WORDS.busyWithoutPictures : ROOM_WORDS.lineSays[says]}
    </Banner>
  );
}

const SPEECH = 0.45;
const LOOKS_EVERY_MS = 150;
// 0.6 seconds: not a cough
const LOUD_LOOKS = 4;
const SAYS_FOR_MS = 5000;

/**
 * This person is muted and speaks: true for some seconds
 */
function useSpeaksMuted(devices: RoomDevices, isMuted: boolean): boolean {
  const [speaks, setSpeaks] = useState(false);
  useEffect(() => {
    if (!isMuted) {
      return;
    }
    let loud = 0;
    let until = 0;
    const timer = setInterval(() => {
      loud = devices.level() > SPEECH ? loud + 1 : 0;
      if (loud >= LOUD_LOOKS) {
        until = Date.now() + SAYS_FOR_MS;
      }
      setSpeaks(Date.now() < until);
    }, LOOKS_EVERY_MS);
    return () => {
      clearInterval(timer);
      setSpeaks(false);
    };
  }, [devices, isMuted]);
  return speaks;
}

/**
 * The screen of a phone stays on. The browser ends the lock when the page is hidden
 */
function useScreenStaysOn(): void {
  useEffect(() => {
    let lock: WakeLockSentinel | null = null;
    let isOver = false;
    const ask = async () => {
      if (document.visibilityState !== 'visible' || !('wakeLock' in navigator)) {
        return;
      }
      try {
        const next = await navigator.wakeLock.request('screen');
        if (isOver) {
          void next.release();
        } else {
          lock = next;
        }
      } catch {
        // A phone with little battery refuses it
      }
    };
    void ask();
    document.addEventListener('visibilitychange', ask);
    return () => {
      isOver = true;
      document.removeEventListener('visibilitychange', ask);
      void lock?.release();
    };
  }, []);
}

type Panel = 'people' | 'more' | 'leave' | 'record' | 'whereTo';

/**
 * One panel at a time over the room. The focus comes back to the control that opened it
 */
function usePanel(): [Panel | null, (panel: Panel | null) => void] {
  const [panel, setPanel] = useState<Panel | null>(null);
  const opener = useRef<HTMLElement | null>(null);
  const show = useCallback((next: Panel | null) => {
    if (next !== null && document.activeElement instanceof HTMLElement && document.activeElement !== document.body) {
      opener.current = document.activeElement;
    }
    setPanel(next);
  }, []);
  useEffect(() => {
    if (panel !== null) {
      return;
    }
    // After the transition of the panel
    const timer = setTimeout(() => {
      const isLost = document.activeElement === null || document.activeElement === document.body;
      if (isLost && opener.current !== null) {
        // "Record" beside the mark is gone when the recording begins
        (opener.current.isConnected ? opener.current : document.getElementById('room-title'))?.focus();
      }
    }, 300);
    return () => clearTimeout(timer);
  }, [panel]);
  return [panel, show];
}

export interface RoomProps {
  session: RoomSession;
  connection: RoomConnection;
  title: string;
  endsAt: DateInput;
  me: Author;
  hostCuid: string | null;
  /**
   * How many times the person pressed "Back" of the browser: each one asks "Leave the session?"
   */
  backPresses: number;
  chatIds: ChatIds;
  chatBefore: Promise<string | null | undefined> | null;
}

/**
 * A live room (#1933, rooms design 6): the pictures, what a person must know now, and the controls. The names, the rights and the times
 * come from our server, the microphones, the cameras and the speech from the connection. The two meet here
 */
export function Room({ session, connection, title, endsAt, me, hostCuid, backPresses, chatIds, chatBefore }: RoomProps) {
  const { room, named, notice, isAway, kept, turnsHand } = useSyncExternalStore(session.subscribe, session.getState);
  const { people: connected, soundWaits } = useSyncExternalStore(connection.subscribe, connection.getState);
  // A connection that closed knows nobody any more, and the people stay on the screen while the page is "Connecting again" (#1934)
  const people = kept ?? connected;
  const devices = useDevices(session.devices);
  const screen = useSyncExternalStore(session.screen.subscribe, session.screen.getState);
  const recording = useRecording(session.recording);
  const { mark, isCovered, isAsked, pressed } = recording;
  const noMark = useNoMark(session);
  const { group, moving } = useGroups(session.groups);
  const line = useSyncExternalStore(session.line.subscribe, session.line.getState);
  // The people of the stage: while the own screen can be in the recording, it shows names in place of the pictures of the others (#1939)
  const shown = useMemo(
    () => (isCovered ? people.map((one) => (one.isMe ? one : { ...one, camera: false })) : people),
    [isCovered, people],
  );
  // This person pressed "Record" for the recording of now
  const [isMine, setIsMine] = useState(false);
  const [markBefore, setMarkBefore] = useState(mark);
  if (mark !== markBefore) {
    setMarkBefore(mark);
    if (mark === null) {
      setIsMine(false);
    }
  }
  // The names stay while a dialog closes
  const [holder, setHolder] = useState(screen.holder);
  if (screen.holder !== null && screen.holder !== holder) {
    setHolder(screen.holder);
  }
  const [removing, setRemoving] = useState({ cuid: '', name: '', isOpen: false });
  // What the list of the people says about the last press in it
  const [listNotice, setListNotice] = useState('');
  const isPhone = useMediaQuery('(max-width: 599px), (max-height: 479px)');
  // The countdown is too long for the line of the title on a phone
  const isCountedBelow = isPhone && mark?.state === 'starting';
  const isTouch = useCoarsePointer();
  const zone = useAccountTimeZone();
  const now = useNow(10_000);
  const [choices, setChoices] = useState<RoomChoices>({ pinned: null, everybody: false });
  const [panel, setPanel] = usePanel();
  const [hasKeys, setHasKeys] = useState(true);
  const chat = useRoomChat({
    ids: chatIds,
    sessionCuid: room?.session ?? null,
    meCuid: me.cuid,
    isSharing: screen.step === 'on',
    before: chatBefore,
    onGone: () => session.say(EVENT_WORDS.messageGone),
  });
  const [aloud, setAloud] = useAloud();
  const speaker = useSpeaker(people);
  const isBelow = chat.isOpen && chat.place === 'below';
  const isBeside = chat.isOpen && chat.place === 'beside';
  const chatButton = useRef<HTMLButtonElement>(null);
  const wasOpen = useRef(false);
  useEffect(() => {
    // The column goes away with the focus in it. The drawer gives it back itself
    if (wasOpen.current && !chat.isOpen && (document.activeElement === null || document.activeElement === document.body)) {
      chatButton.current?.focus({ preventScroll: true });
    }
    wasOpen.current = chat.isOpen;
  }, [chat.isOpen]);
  const toggle = async (kind: RoomDeviceKind) => {
    const { on, asking } = session.devices.getState()[kind];
    if (kind === 'camera' && line.isOff) {
      session.say(ROOM_WORDS.picturesAreStopped);
      return;
    }
    if (on || asking) {
      session.devices.turnOff(kind, { keepsOpen: true });
      return;
    }
    await session.devices.turnOn(kind);
    if (session.devices.getState()[kind].problem !== null) {
      // What the person does about it is there
      setPanel('more');
    }
  };
  useRoomKeys(session.devices, hasKeys && panel === null, (kind) => void toggle(kind));
  useScreenStaysOn();
  const speaksMuted = useSpeaksMuted(session.devices, !devices.microphone.on && devices.microphone.track !== null);

  const seenPresses = useRef(backPresses);
  useEffect(() => {
    if (backPresses !== seenPresses.current) {
      seenPresses.current = backPresses;
      setPanel(group === null ? 'leave' : 'whereTo');
    }
  }, [backPresses, group, setPanel]);

  // Another room: the focus goes to its name. Not out of a text, where the next letter would be lost
  const groupId = group?.id;
  const seenGroup = useRef(groupId);
  useEffect(() => {
    if (groupId !== seenGroup.current) {
      seenGroup.current = groupId;
      if (!isTyping(document.activeElement)) {
        document.getElementById('room-title')?.focus();
      }
    }
  }, [groupId]);

  // The photo of a profile is a picture of the person too
  const authors = useMemo(
    () =>
      new Map([
        [me.cuid, me],
        ...[...named].map(
          ([cuid, { author }]) => [cuid, isCovered && cuid !== me.cuid ? { ...author, avatar_url: null } : author] as const,
        ),
      ]),
    [named, me, isCovered],
  );
  const runners = useMemo(() => new Set([...named].filter(([, one]) => one.runs_room).map(([cuid]) => cuid)), [named]);
  const canRun = room?.can_run === true;
  const hasRecorder = canRun && room?.recording !== undefined;
  const isRecording = mark !== null;
  // Nobody records while small groups are open: our server refuses it
  const canRecord = hasRecorder && (isRecording || (group === null && room.groups === undefined));
  // "Record" stands beside "Not recorded yet", also on a phone. Without such a mark it is in the bar, or in "More"
  const isRecordBeside = canRecord && noMark !== null && !room.recording?.cannot_start;
  // One of the people who can record reads the reminder: the host, or the first one without the host
  const recorders = people.filter((one) => (one.isMe ? canRecord : runners.has(one.cuid))).map(({ cuid }) => cuid);
  const reminded = recorders.find((cuid) => cuid === hostCuid) ?? recorders.toSorted()[0];
  const isStopping = session.recording.stops();
  const pressRecord = async () => {
    if (isStopping) {
      return;
    }
    if (!isRecording) {
      setPanel('record');
      return;
    }
    const refusal = await session.recording.stop();
    if (refusal !== null) {
      session.say(refusal);
    }
  };
  const recordLabel = isStopping ? ROOM_WORDS.stopping : isRecording ? ROOM_WORDS.stopRecording : ROOM_WORDS.record;
  const nameOf = (one: ConnectedPerson) => (one.isMe ? ROOM_WORDS.isYou(me.name) : (authors.get(one.cuid)?.name ?? ROOM_WORDS.someone));
  const others = people.filter((one) => !one.isMe);
  const mine = people.find((one) => one.isMe);
  const hands = handsOf(people);
  const isHandUp = mine !== undefined && mine.hand !== null;
  const canModerate = room?.can_moderate === true;
  const [hadOthers, setHadOthers] = useState(false);
  if (others.length > 0 && !hadOthers) {
    setHadOthers(true);
  }
  const sharer = people.find((one) => one.screen) ?? null;
  // A shared screen that starts is large for everybody, also after "Show everybody" (rooms design 6.1)
  const [lastSharer, setLastSharer] = useState<string | null>(null);
  if ((sharer?.cuid ?? null) !== lastSharer) {
    setLastSharer(sharer?.cuid ?? null);
    if (sharer !== null && choices.everybody) {
      setChoices({ ...choices, everybody: false });
    }
  }
  const removable = useMemo(() => new Set([...named].filter(([, one]) => one.can_remove).map(([cuid]) => cuid)), [named]);
  const turnOffOf = async (cuid: string, what: 'microphone' | 'screen' | 'hand') => {
    setListNotice('');
    setListNotice(await session.turnOffOf(cuid, what));
  };
  // In the list of the people, or in the card of the own shared screen
  const raisedHands = (says: (words: string) => void) => ({
    hands,
    nameOf,
    onLower: canModerate ? (one: RaisedHand) => void session.turnOffOf(one.cuid, 'hand').then(says) : null,
    onLowerAll: (until: number) => void session.lowerHands(until).then(says),
  });
  // The own part of the recording is the first one there
  const openOwn = () => setPanel('more');
  const showPeople = () => {
    setListNotice('');
    setPanel('people');
  };
  const stopRemoving = () => setRemoving((before) => ({ ...before, isOpen: false }));
  const hasOtherRunner = others.some((one) => runners.has(one.cuid));
  const pin = (pinned: string | null) => setChoices((before) => ({ ...before, pinned }));
  // Also the way back to a shared screen
  const canShowEverybody = people.length > 4 || sharer !== null;
  const toggleEverybody = () => {
    setChoices((before) => ({ pinned: null, everybody: !before.everybody }));
    setPanel(null);
  };
  const everybodyLabel = choices.everybody ? (sharer === null ? ROOM_WORDS.speaker : ROOM_WORDS.showScreen) : ROOM_WORDS.everybody;
  // Our server can end it a moment later than it said
  const closes =
    room?.closes_at && room.closes_because
      ? toDate(room.closes_at) > now
        ? ROOM_WORDS.closes(roomTime(room.closes_at, zone), room.closes_because)
        : ROOM_WORDS.closesNow
      : null;

  return (
    <div className="flex h-full flex-col gap-2 overflow-y-auto px-2 pt-2 sm:px-3 [@media(height>=17rem)]:scroll-pb-32">
      <div className={cn('flex min-w-0 grow', isBelow ? 'flex-col gap-2' : 'gap-3', isBeside && 'min-h-56 basis-0')}>
        {/* In a low window the pictures scroll beside the chat, which is as high as the room that is left */}
        <div className={cn('flex min-w-0 flex-col gap-2', isBelow ? 'shrink-0' : 'grow basis-0', isBeside && 'overflow-y-auto')}>
          <div className="flex flex-wrap items-center gap-2">
            <div className="min-w-24 flex-1">
              <DialogTitle
                as="h2"
                id="room-title"
                tabIndex={-1}
                dir="auto"
                className="truncate rounded-sm text-base font-extrabold focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary sm:text-lg"
              >
                {group === null ? title : GROUP_WORDS.name(group)}
              </DialogTitle>
              <p className="mt-0.5 text-xs text-muted">
                {group === null ? ROOM_WORDS.ends(roomTime(endsAt, zone)) : <GroupTime session={session} title={title} />}
              </p>
            </div>
            {/* The mark keeps its words whole beside the title. With large text, it goes below, as the buttons do */}
            {isRecordBeside ? (
              // On a phone, below the title and as wide as the room. With large text, the button goes below the mark
              <FocusStays className="flex flex-wrap items-center gap-2 max-sm:order-last max-sm:w-full">
                <RecordingMark session={session} onOpen={openOwn} className="max-sm:max-w-none" />
                <Button
                  className="h-11 max-sm:grow"
                  variant={noMark === 'not' ? 'secondary' : 'primary'}
                  leftIcon={<FaCircleDot aria-hidden="true" />}
                  aria-haspopup="dialog"
                  onClick={() => setPanel('record')}
                >
                  {ROOM_WORDS.record}
                </Button>
              </FocusStays>
            ) : (
              !isCountedBelow && <RecordingMark session={session} onOpen={openOwn} />
            )}
            {group !== null && <Badge>{GROUP_WORDS.notRecordedShort}</Badge>}
            {group !== null && !isPhone && <BackToSession session={session} />}
            {canShowEverybody && !isPhone && (
              <Button variant="ghost" size="sm" className={TALL} onClick={toggleEverybody}>
                {everybodyLabel}
              </Button>
            )}
            <Button
              variant="secondary"
              size="sm"
              className={TALL}
              leftIcon={<FaUsers aria-hidden="true" />}
              aria-haspopup="dialog"
              onClick={showPeople}
            >
              {ROOM_WORDS.peopleCount(people.length)}
              {canModerate && hands.length > 0 && (
                <>
                  <span className="sr-only">, {ROOM_WORDS.hands(hands.length)}</span>
                  <HandCount count={hands.length} />
                </>
              )}
            </Button>
          </div>

          {group !== null && isPhone && (
            <div>
              <BackToSession session={session} />
            </div>
          )}
          {isCountedBelow && <RecordingMark session={session} onOpen={openOwn} className="self-center" />}
          <DeviceStates devices={session.devices} />
          {/* Never over a picture. Always in the page, so that a screen reader reads what comes */}
          <div role="status" aria-live="polite" className="flex flex-col gap-1 empty:sr-only">
            {isAway && moving === null && <Banner tone="warning">{ROOM_WORDS.again}</Banner>}
            <GroupLines {...{ session, others, Banner }} me={me.cuid} />
            {line.says !== null && !(isAway && line.says !== 'all' && line.says !== 'some') && (
              <LineBanner
                says={line.says}
                canStop={!line.isOff && people.some((one) => one.camera || one.screen)}
                onStop={() => session.stopPictures(true)}
              />
            )}
            {sharer !== null && <p className="sr-only">{sharer.isMe ? ROOM_WORDS.youShare : ROOM_WORDS.shares(nameOf(sharer))}.</p>}
            <RecordingLines {...{ session, canRun, Banner }} onRecord={() => setPanel('record')} />
            {closes !== null && <Banner tone="warning">{closes}</Banner>}
            {devices.microphone.on && devices.microphone.held && <Banner tone="warning">{ROOM_WORDS.held}</Banner>}
            {ROOM_DEVICE_KINDS.filter((kind) => devices[kind].problem === 'gone').map((kind) => (
              <Banner
                key={kind}
                tone="warning"
                action={
                  <Button size="sm" variant="secondary" className={TALL} onClick={() => setPanel('more')}>
                    {ROOM_WORDS.settings}
                  </Button>
                }
              >
                {problemWords(kind, 'gone', devices[kind].name, roomBrowser()).title}
              </Banner>
            ))}
            {notice !== null && <Banner tone="plain">{notice}</Banner>}
            <SpokeWithHand me={mine} onLower={() => void session.turnHand(false)} Banner={Banner} />
            <RecordingReminder
              {...{ session, Banner }}
              isForMe={reminded === me.cuid && others.length > 0}
              isTogether={hadOthers}
              waits={isAway || soundWaits || isAsked || panel !== null || removing.isOpen || screen.holder !== null || line.says === 'busy'}
              onRecord={() => setPanel('record')}
            />
            {speaksMuted && <Banner tone="plain">{isTouch ? ROOM_WORDS.mutedTouch : ROOM_WORDS.muted}</Banner>}
            {others.length === 0 && !isAway && group === null && room?.groups === undefined && (
              <Banner tone="plain">
                {hadOthers ? ROOM_WORDS.aloneAgain : ROOM_WORDS.alone}{' '}
                {canRun && <span className="font-normal">{ROOM_WORDS.aloneHost}</span>}
              </Banner>
            )}
          </div>
          <WayToGroup {...{ session, Banner }} />
          <NewMessagesAloud
            // "Each of them" says the ones of the open chat itself
            count={chat.isOpen && chat.newCount === 0 && aloud === 'number' ? null : chat.newCount}
            seenCount={chat.seenCount}
            aloud={aloud}
          />
          <HandsAloud {...{ hands, nameOf, aloud }} />
          {soundWaits && (
            <Banner
              tone="warning"
              action={
                <Button
                  size="sm"
                  className={TALL}
                  onClick={() => {
                    // The button goes with the banner
                    document.getElementById('room-title')?.focus();
                    void connection.unlockSound();
                  }}
                >
                  {ROOM_WORDS.hearOthers}
                </Button>
              }
            >
              {ROOM_WORDS.soundWaits}
            </Banner>
          )}

          <RoomStage
            {...{ connection, authors, choices, isPhone }}
            people={shown}
            mark={<RecordingMark session={session} onOpen={openOwn} className={cn(isCountedBelow && 'order-last mx-auto')} />}
            onPin={pin}
            onShowPeople={showPeople}
            hasSound={screen.hasSound}
            onStopScreen={session.screen.stop}
            stoppedWords={
              line.isOff
                ? ROOM_WORDS.screenIsStoppedByYou
                : STOPS.indexOf(line.stops) >= STOPS.indexOf('screen')
                  ? ROOM_WORDS.screenIsStopped
                  : null
            }
            isLow={isBelow}
            aside={
              screen.step === 'on' && (
                <>
                  {hands.length > 0 && (
                    <RaisedHands
                      {...raisedHands(session.say)}
                      most={3}
                      focusAfter="room-title"
                      className="mt-3 w-full max-w-md bg-surface"
                    />
                  )}
                  {room?.session && <NewestMessages ids={chatIds} chat={chat} />}
                </>
              )
            }
          />
        </div>
        {room?.session && (
          <RoomChat
            {...{ chat, aloud }}
            ids={chatIds}
            // Over the pictures, or beside a shared screen without the faces
            speaker={
              speaker !== null && (chat.place === 'over' || (isBelow && sharer !== null)) ? (authors.get(speaker)?.name ?? null) : null
            }
            isAway={isAway}
            isInGroup={group !== null}
            onRefused={() => void session.look()}
            isWholeScreenShown={screen.step === 'on' && session.screen.isWhole()}
            sessionCuid={room.session}
            meCuid={me.cuid}
            microphone={
              <button
                type="button"
                aria-label={ROOM_WORDS.microphone(devices.microphone.on)}
                aria-busy={devices.microphone.asking || undefined}
                onClick={() => void toggle('microphone')}
                className={cn(
                  'flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-lg text-lg forced-colors:border',
                  devices.microphone.on ? 'bg-overlay/10 hover:bg-overlay/20' : 'bg-primary text-background hover:bg-primary/85',
                )}
              >
                <DeviceIcon kind="microphone" on={devices.microphone.on} />
              </button>
            }
          />
        )}
      </div>

      {/* With large text it has a second row, and nothing pushes it out of the window: it stays at the foot, and the room scrolls under it.
          Not in a window that is too low for it (a phone on its side, a large zoom) */}
      <div
        role="group"
        aria-label={ROOM_WORDS.controls}
        data-room-bar=""
        onKeyDown={(event) => {
          if (event.key === 'Escape' && !event.defaultPrevented && chat.isOpen) {
            event.preventDefault();
            chat.close();
          }
        }}
        className="z-10 -mx-2 flex flex-wrap items-stretch justify-center gap-1.5 bg-background px-2 pt-1 pb-[max(0.5rem,env(safe-area-inset-bottom))] sm:-mx-3 sm:gap-2 sm:px-3 sm:max-[46rem]:gap-1 [@media(height>=17rem)]:sticky [@media(height>=17rem)]:bottom-0"
      >
        {ROOM_DEVICE_KINDS.map((kind) => {
          const { on, asking } = devices[kind];
          return (
            <BarButton
              key={kind}
              label={ROOM_WORDS[kind](on)}
              aria-busy={asking || undefined}
              aria-disabled={(kind === 'camera' && line.isOff) || undefined}
              look={on ? 'plain' : 'off'}
              icon={<DeviceIcon kind={kind} on={on} />}
              onClick={() => void toggle(kind)}
            />
          );
        })}
        {canShareScreen() && (
          <BarButton
            label={ROOM_WORDS.share(screen.step === 'on')}
            aria-busy={screen.step === 'choosing' || screen.step === 'asking' || undefined}
            // It keeps the focus: the connection can be back in a second
            aria-disabled={((isAway || line.isOff) && screen.step !== 'on') || undefined}
            look={screen.step === 'on' ? 'on' : 'plain'}
            icon={screen.step === 'on' ? <FaRectangleXmark /> : <FaDisplay />}
            // The own screen goes out: the border does not say it alone
            {...(screen.step === 'on' ? { short: ROOM_WORDS.shareShort } : {})}
            onClick={() => (line.isOff ? session.say(ROOM_WORDS.picturesAreStopped) : session.screen.press())}
          />
        )}
        {canRecord && !isPhone && !isRecordBeside && (
          <BarButton
            label={recordLabel}
            aria-busy={pressed !== null || undefined}
            aria-disabled={isStopping || undefined}
            look={isRecording ? 'on' : 'plain'}
            icon={isRecording ? <FaStop /> : <FaCircleDot />}
            {...(isRecording ? {} : { 'aria-haspopup': 'dialog' as const })}
            onClick={() => void pressRecord()}
          />
        )}
        <BarButton
          label={ROOM_WORDS.hand(isHandUp)}
          words={ROOM_WORDS.handShort(isHandUp)}
          aria-busy={turnsHand || undefined}
          aria-disabled={isAway || undefined}
          look={isHandUp ? 'on' : 'plain'}
          icon={isHandUp ? <FaHand /> : <FaRegHand />}
          onClick={() => void session.turnHand(!isHandUp)}
        />
        {room?.session && (
          <BarButton
            ref={chatButton}
            label={ROOM_WORDS.chatNew(chat.newCount)}
            words={ROOM_WORDS.chat}
            count={chat.newCount}
            aria-expanded={chat.isOpen}
            look={chat.isOpen ? 'open' : 'plain'}
            icon={<FaRegMessage />}
            onClick={chat.isOpen ? chat.close : chat.open}
          />
        )}
        <BarButton label={ROOM_WORDS.more} icon={<FaEllipsis />} aria-haspopup="dialog" onClick={() => setPanel('more')} />
        <BarButton
          label={ROOM_WORDS.leave}
          look="leave"
          icon={<FaArrowRightFromBracket />}
          {...(canRun || group !== null ? { 'aria-haspopup': 'dialog' as const } : {})}
          onClick={() => (group !== null ? setPanel('whereTo') : canRun ? setPanel('leave') : void session.leave())}
        />
      </div>

      <Drawer
        side="right"
        open={panel === 'people'}
        onClose={() => setPanel(null)}
        title={`${ROOM_WORDS.peopleTitle} (${people.length})`}
        closeLabel="Close"
      >
        <p role="status" className="text-sm font-bold not-empty:mb-2">
          {listNotice}
        </p>
        {canModerate && hands.length > 0 && <RaisedHands {...raisedHands(setListNotice)} focusAfter="room-people" className="mb-2" />}
        <ul id="room-people" tabIndex={-1} aria-label={ROOM_WORDS.peopleTitle} className="flex flex-col">
          {people.map((one) => {
            const isPinned = choices.pinned === one.cuid;
            const name = nameOf(one);
            return (
              <li key={one.cuid} className="flex flex-wrap items-center gap-3 border-b border-border py-2">
                <Avatar name={one.isMe ? me.name : name} imageUrl={authors.get(one.cuid)?.avatar_url} size="sm" />
                {/* With large text, the buttons go below the name */}
                <span className="min-w-20 flex-1">
                  <span dir="auto" className="block font-bold wrap-anywhere">
                    {name}
                  </span>
                  <span className="flex items-center gap-1.5 text-xs text-muted">
                    <DeviceIcon kind="microphone" on={one.microphone} className="shrink-0" />
                    <span>
                      {ROOM_WORDS.microphone(one.microphone)}
                      {(one.isMe ? canRun : runners.has(one.cuid)) && `, ${ROOM_WORDS.canRun}`}
                      {one.hand !== null && `, ${ROOM_WORDS.handNumber(hands.findIndex(({ cuid }) => cuid === one.cuid) + 1)}`}
                    </span>
                  </span>
                </span>
                {others.length > 0 && (
                  <Button
                    variant={isPinned ? 'secondary' : 'ghost'}
                    size="sm"
                    className={TALL}
                    aria-pressed={isPinned}
                    aria-label={ROOM_WORDS.keepThisLarge(name)}
                    leftIcon={isPinned ? <FaThumbtack aria-hidden="true" /> : null}
                    onClick={() => {
                      pin(isPinned ? null : one.cuid);
                      setPanel(null);
                    }}
                  >
                    {ROOM_WORDS.keepLarge}
                  </Button>
                )}
                {canModerate && !one.isMe && (one.microphone || one.screen || removable.has(one.cuid)) && (
                  <DropdownMenu
                    label={ROOM_WORDS.actOn(name)}
                    trigger={<FaEllipsisVertical aria-hidden="true" />}
                    triggerClassName="size-11 shrink-0 justify-center rounded-lg hover:bg-overlay/10"
                  >
                    {one.microphone && (
                      <DropdownMenuItem>
                        <button type="button" className={dropdownMenuItemClasses} onClick={() => void turnOffOf(one.cuid, 'microphone')}>
                          <FaMicrophoneSlash aria-hidden="true" /> {ROOM_WORDS.turnOffMicrophone}
                        </button>
                      </DropdownMenuItem>
                    )}
                    {one.screen && (
                      <DropdownMenuItem>
                        <button type="button" className={dropdownMenuItemClasses} onClick={() => void turnOffOf(one.cuid, 'screen')}>
                          <FaDisplay aria-hidden="true" /> {ROOM_WORDS.endScreen}
                        </button>
                      </DropdownMenuItem>
                    )}
                    {removable.has(one.cuid) && (
                      <DropdownMenuItem>
                        <button
                          type="button"
                          className={dropdownMenuItemClasses}
                          onClick={() => {
                            setRemoving({ cuid: one.cuid, name, isOpen: true });
                            setPanel(null);
                          }}
                        >
                          <FaUserMinus aria-hidden="true" className="text-danger-text" /> {ROOM_WORDS.removePerson}
                        </button>
                      </DropdownMenuItem>
                    )}
                  </DropdownMenu>
                )}
              </li>
            );
          })}
        </ul>
      </Drawer>

      <Dialog open={panel === 'more'} onClose={() => setPanel(null)} title={ROOM_WORDS.settings}>
        <div className="flex flex-col gap-4">
          <OwnRecording session={session} onDone={() => setPanel(null)} />
          <DeviceControls devices={session.devices} isAtDoor={false} hasCamera={!line.isOff} />
          <Switch
            label={ROOM_WORDS.stopPictures}
            description={ROOM_WORDS.stopPicturesWhat}
            checked={line.isOff}
            onChange={session.stopPictures}
          />
          {room?.session && <ChatSettings {...{ chat, aloud }} onAloud={setAloud} />}
          {canRecord && isPhone && !isRecordBeside && (
            // Far from "Stop recording me", which stands at the top: this one is for everybody
            <Button
              variant="secondary"
              className={ANY_LENGTH}
              disabled={isStopping}
              onClick={() => {
                setPanel(null);
                void pressRecord();
              }}
            >
              {recordLabel}
            </Button>
          )}
          {canShowEverybody && isPhone && (
            <Button variant="secondary" className="h-11" onClick={toggleEverybody}>
              {everybodyLabel}
            </Button>
          )}
          {!isTouch && (
            <section aria-labelledby="room-keys" className="flex flex-col gap-2 border-t border-border pt-4">
              <h3 id="room-keys" className="font-bold">
                {ROOM_WORDS.keys}
              </h3>
              <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                {ROOM_WORDS.keyList.map(([key, what]) => (
                  <div key={key} className="contents">
                    <dt className="font-bold">{key}</dt>
                    <dd>{what}</dd>
                  </div>
                ))}
              </dl>
              <Switch label={ROOM_WORDS.keysOn} checked={hasKeys} onChange={setHasKeys} />
            </section>
          )}
          <a
            href={window.location.href}
            target="_blank"
            rel="noopener noreferrer"
            className="inline-flex min-h-11 items-center gap-2 self-start text-sm underline underline-offset-2"
          >
            <FaArrowUpRightFromSquare aria-hidden="true" /> {ROOM_WORDS.openPage}
          </a>
        </div>
      </Dialog>

      <Dialog
        open={screen.holder !== null}
        onClose={session.screen.cancel}
        size="sm"
        title={ROOM_WORDS.someoneShares(holder?.name ?? '')}
        footer={
          <>
            <Button variant="secondary" data-autofocus onClick={session.screen.cancel}>
              {ROOM_WORDS.cancel}
            </Button>
            <Button onClick={session.screen.takesPlace}>{ROOM_WORDS.shareInstead}</Button>
          </>
        }
      />

      <ConfirmDialog
        open={removing.isOpen}
        onClose={stopRemoving}
        title={ROOM_WORDS.removeTitle(removing.name)}
        description={ROOM_WORDS.removeWhat(removing.name)}
        confirmLabel={ROOM_WORDS.removePerson}
        onConfirm={async () => {
          const refusal = await session.removePerson(removing.cuid);
          if (refusal === null) {
            stopRemoving();
          }
          return refusal ?? undefined;
        }}
      />

      <GroupQuestion
        session={session}
        me={me.cuid}
        waits={isAway || removing.isOpen || screen.holder !== null}
        onOpen={() => setPanel(null)}
      />
      <LeaveGroupDialog
        session={session}
        open={panel === 'whereTo'}
        onClose={() => setPanel(null)}
        onLeave={() => (canRun ? setPanel('leave') : void session.leave())}
      />
      <RecordingQuestion session={session} isMine={isMine} />
      {canRecord && <RecordDialog session={session} open={panel === 'record'} onClose={() => setPanel(null)} onStart={setIsMine} />}

      <LeaveRoomDialog
        open={panel === 'leave'}
        onClose={() => setPanel(null)}
        session={session}
        canEnd={canRun}
        othersCount={others.length}
        isLastRunner={canRun && others.length > 0 && !hasOtherRunner}
        missing={
          hasRecorder && isMissing(recording, room)
            ? room.recording?.began_before
              ? ROOM_WORDS.nothingOfThisRecorded
              : ROOM_WORDS.nothingRecorded
            : null
        }
      />
    </div>
  );
}
