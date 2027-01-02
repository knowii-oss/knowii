import type { DateInput, EventRoom, RoomRecording } from '@knowii/common';
import { browserTimeZone, couldNot, formatEventStart, isKnownTimeZone, isolate, readsTheSameInZones, toDate } from '@knowii/common';
import type { DeviceProblem, RoomDeviceKind } from './room-devices';

const list = (names: readonly string[]): string =>
  names.length < 2 ? isolate(names[0] ?? '') : `${names.slice(0, -1).map(isolate).join(', ')} and ${isolate(names.at(-1) ?? '')}`;
const people = (count: number): string => (count === 1 ? '1 person' : `${count} people`);

/**
 * Every word of a live room (#1933), in one place. The ones of the design (3, 6 and 13) are as they are there
 */
export const ROOM_WORDS = {
  title: 'Live room',

  // The page of the event, before
  here: 'This event is here, in a live room.',
  opensAt: (time: string) => `The room can open ${time}.`,
  youOpenFrom: (time: string) => `You can open the room ${time}.`,
  notOpen: 'The room is not open yet. This page tells you when it opens.',
  hostNotHere: (host: string) => `${isolate(host)} is not here yet. This page tells you when the room opens.`,
  firstIn: (count: number) => `The first ${count} people get in.`,
  open: 'The room is open',
  openRoom: 'Open the room',
  openAgain: 'Open the room again',
  youOpen: 'You can open the room now. The members come in when you do.',
  join: 'Join',
  joining: 'You are going in',
  nobodyThere: 'Nobody else is there yet.',
  there: (names: readonly string[], count: number) =>
    count <= names.length
      ? `${list(names)} ${count === 1 ? 'is' : 'are'} there.`
      : `${names.map(isolate).join(', ')} and ${count - names.length} more are there.`,
  hosts: (name: string) => `${isolate(name)} hosts this session.`,
  noAnswer: 'The rooms do not answer at the moment. We try again.',

  // The page of the event, after
  over: 'This session is over.',
  overBefore: 'This session is over. This page tells you when the room opens again.',
  youOpenAgain: 'This session is over. You can open the room again.',
  overBecause: {
    no_host: 'Nobody who can run it was there any more.',
    too_long: 'It lasted as long as a session can.',
    booked: 'The rooms are booked for another event.',
  } as Partial<Record<NonNullable<EventRoom['ended_because']>, string>>,
  youLeft: 'You left the session.',
  elsewhere: 'You went on with another device.',
  elsewhereWithoutNo: 'You went on with another device. Your no did not arrive. Say it on the other device.',
  out: 'You are not in this session any more.',
  lost: 'You are not connected.',
  joinAgain: 'Join again',

  // The door
  door: 'Before you go in',
  back: 'Back to the event',
  nobodyHears: 'Nobody sees or hears you yet.',
  yourPicture: 'Your picture',
  useMicrophone: 'Use my microphone',
  useCamera: 'Use my camera',
  asking: 'Your browser asks. Choose "Allow".',
  say: 'Say something: the bar moves when we hear you.',
  silent: 'We hear nothing. Is the microphone muted on the device? You can choose another one.',
  heard: 'We hear you.',
  testSound: 'Test the sound',
  testing: 'You hear three notes now. No sound? Turn the volume up, and look if a headset is connected.',
  settings: 'Settings',
  chooseOther: 'Choose another microphone or camera',
  chooseMicrophone: 'Microphone',
  chooseCamera: 'Camera',
  withoutIt: 'You can go in without it.',
  joinWith: {
    both: '',
    microphone: 'You go in with the camera off.',
    camera: 'You go in with the microphone off.',
    none: 'You go in with the microphone and the camera off. You can turn them on in the room.',
  },
  manyThere: 'With so many people, you go in with the microphone off.',
  notRecorded: 'This session is not recorded.',
  noList: 'We keep no list of who came.',
  chatIsKept: 'What you write in the chat stays on the page of the event, for everybody who can open it.',
  tryAgain: 'Try again',
  isElsewhere: 'You are in this session on another device. Move it here?',
  moveHere: 'Move it here',
  accessEnds: (time: string) => `Your access ends at ${time}.`,
  hasPlace: 'There is a place for you now. Press "Join" to go in.',
  placeWent: 'We kept a place for you for three minutes. It is free for others now.',
  againIn: (seconds: number) => `We try again in ${seconds} ${seconds === 1 ? 'second' : 'seconds'}.`,
  doorNotLoaded: couldNot('load the live room'),
  // The words of our server and of the API client (`events.room.*`) are for the other failures
  notJoined: couldNot('join the room'),
  notSwitched: (kind: RoomDeviceKind, isOn: boolean) => couldNot(`turn your ${kind} ${isOn ? 'on' : 'off'}`),
  networkBlocks: 'Your network blocks the session. Try your phone with mobile data.',
  // What the page tried
  networkBlocksWhat: (isReached: boolean) =>
    isReached
      ? 'We reached the rooms, and no sound and no picture came through.'
      : 'Our server reaches the rooms, and your browser does not.',
  browserCannot: 'This browser cannot open a live room. Try a newer version, or another browser.',

  // The room
  soundWaits: 'Your browser holds the sound back.',
  hearOthers: 'Hear the others',
  microphone: (on: boolean) => (on ? 'Microphone on' : 'Microphone off'),
  camera: (on: boolean) => (on ? 'Camera on' : 'Camera off'),
  share: (on: boolean) => (on ? 'Stop sharing' : 'Share screen'),
  // On a phone, under the sign
  shareShort: 'Stop',
  shares: (name: string) => `${isolate(name)} shares the screen`,
  screenOf: (name: string) => `The screen of ${isolate(name)}`,
  youShare: 'You share your screen',
  youShareWhat: 'Everybody in this session sees it. This page does not show it to you again.',
  youShareSound: 'They also hear the sound of the tab.',
  someoneShares: (name: string) => `${isolate(name)} is sharing. Share your screen instead?`,
  shareInstead: 'Share my screen instead',
  sharesNow: (name: string) => `${isolate(name)} shares now, in place of your screen.`,
  screenEnded: 'Your shared screen was ended. You can share it again.',
  notShared: couldNot('share your screen'),
  screenBlocked: 'Your computer does not let this browser show the screen. Allow it in the settings of the system, then try again.',
  cancel: 'Cancel',
  enlarge: 'Enlarge',
  enlargeScreen: (name: string) => `Enlarge the screen of ${isolate(name)}`,
  larger: 'Larger',
  smaller: 'Smaller',
  asLarge: (percent: number) => `${percent} %`,
  backToRoom: 'Back to the room',
  actOn: (name: string) => `What you can do about ${isolate(name)}`,
  turnOffMicrophone: 'Turn the microphone off',
  endScreen: 'End the shared screen',
  removePerson: 'Remove from the session',
  removeTitle: (name: string) => `Remove ${isolate(name)} from the session?`,
  removeWhat: (name: string) => `${isolate(name)} cannot come back to this session.`,
  isRemoved: (name: string) => `${isolate(name)} is not in this session any more.`,
  isGone: (name: string) => `${isolate(name)} is not here any more.`,
  isTurnedOff: {
    microphone: (name: string) => `The microphone of ${isolate(name)} is off.`,
    screen: (name: string) => `The shared screen of ${isolate(name)} ended.`,
    hand: (name: string) => `The hand of ${isolate(name)} is down.`,
  },
  controls: 'Your controls',

  // The raised hands (#1935)
  hand: (isUp: boolean) => (isUp ? 'Lower hand' : 'Raise hand'),
  handShort: (isUp: boolean) => (isUp ? 'Lower hand' : 'Raise hand'),
  handUp: 'hand raised',
  handNumber: (number: number) => `hand raised, number ${number}`,
  handIsUp: (number: number) => `Your hand is up. You are ${number === 1 ? 'the first' : `number ${number}`}.`,
  handIsDown: 'Your hand is down.',
  handWasLowered: 'The team lowered your hand.',
  spokeWithHand: 'You spoke, and your hand is still up.',
  raised: (names: readonly string[]) =>
    names.length === 1 ? `${isolate(names[0] ?? '')} raised a hand.` : `${people(names.length)} raised a hand.`,
  hands: (count: number) => (count === 1 ? '1 raised hand' : `${count} raised hands`),
  lower: 'Lower',
  lowerOf: (name: string) => `Lower the hand of ${isolate(name)}`,
  lowerAll: 'Lower all hands',
  handsAreDown: 'The hands are down.',

  // The chat (#1935)
  chat: 'Chat',
  chatNew: (count: number) => (count === 0 ? 'Chat' : `Chat, ${count === 1 ? '1 new message' : `${count} new messages`}`),
  chatStays: 'Stays on the page of the event',
  closeChat: 'Close the chat',
  writeInChat: 'Write in the chat',
  aloud: 'What my screen reader says about new messages and raised hands',
  aloudChoices: { number: 'A few words, now and then', each: 'Each of them', nothing: 'Nothing' },
  newInChat: (count: number) => (count === 1 ? '1 new message in the chat' : `${count} new messages in the chat`),
  openChat: 'Open the chat',
  sessionOf: (time: string) => `Session of ${time}`,
  readChat: (count: number) => `Read the chat (${count})`,
  notSent: 'You wrote this in the chat, and it was not sent. You can copy your words.',
  chatSound: 'A soft sound for new messages',
  chatIsShown: 'You share your whole screen: everybody sees this chat.',
  more: 'More',
  leave: 'Leave',
  you: 'You',
  isYou: (name: string) => `${isolate(name)} (you)`,
  someone: 'Somebody new',
  speaking: 'speaking',
  microphoneOff: 'microphone off',
  weak: 'weak connection',
  pictureStopped: 'picture stopped',

  // A weak line (#1934)
  lineSays: {
    silent: 'Nothing comes through at the moment. We keep trying.',
    all: 'Your connection is weak. We stopped the pictures to keep the sound.',
    some: 'Your connection is weak. We stopped some pictures to keep the sound.',
    fewer: 'Your connection is weak. Some pictures do not come.',
    unheard: 'The others may not hear you well.',
    unsent: 'The others do not hear you. If this stays, leave and join again.',
    busy: 'This device is very busy. To help it, stop the pictures or close other programs.',
  },
  busyWithoutPictures: 'This device is very busy. To help it, close other programs.',
  lineIsGood: 'Your connection is good again. The pictures are back.',
  stopPictures: 'Stop the pictures',
  stopPicturesWhat:
    'You see no pictures, and nobody sees you. You hear each other as before. It needs less data, and helps a slow computer.',
  picturesAreStopped: 'You stopped the pictures. Turn them on again in "More" first.',
  screenIsStopped: 'We stopped this picture to keep the sound. It comes back by itself.',
  screenIsStoppedByYou: 'You stopped the pictures. You can turn them on again in "More".',
  yourPictureLower: 'your picture',
  pin: (name: string) => `Keep ${isolate(name)} large`,
  // It begins with the words that the button shows
  unpin: (name: string) => `Kept large: stop keeping ${isolate(name)} large`,
  pinned: 'Kept large',
  keepLarge: 'Keep large',
  keepThisLarge: (name: string) => `Keep large: ${isolate(name)}`,
  everybody: 'Show everybody',
  speaker: 'Show the speaker',
  showScreen: 'Show the shared screen',
  andMore: (count: number) => `and ${count} more`,
  andMoreList: (count: number) => `and ${count} more: show the list of the people`,
  peopleCount: people,
  peopleTitle: 'Who is here',
  canRun: 'can run the session',
  alone: 'Nobody else is here yet.',
  aloneAgain: 'Nobody else is here now.',
  aloneHost: 'The members who open the event read "The room is open".',
  muted: 'You are muted. Hold the space bar to speak, or turn the microphone on.',
  mutedTouch: 'You are muted. Turn the microphone on to speak.',
  held: 'Nobody hears you. Another app or a call uses the microphone.',
  microphoneTurnedOff: 'Your microphone was turned off. You can turn it on again.',
  cameraTurnedOff: 'Your camera was turned off. You can turn it on again.',
  keys: 'Keys',
  keyList: [
    ['Ctrl+D', 'Microphone on or off'],
    ['Ctrl+E', 'Camera on or off'],
    ['Space bar, held', 'Speak while you are muted'],
  ] as const,
  keysOn: 'Use these keys',
  openPage: 'Open the page of the event in a new tab',
  again: 'Connecting again',
  isBack: (isMicrophoneOn: boolean, isScreenGone: boolean, isHandDown = false) =>
    `You are connected again. Your microphone is ${isMicrophoneOn ? 'on' : 'off'}.${isScreenGone ? ' Your screen is not shared any more.' : ''}${isHandDown ? ' The team lowered your hand.' : ''}`,
  screenStaysOff: 'Your screen is not shared any more.',
  closes: (time: string, why: NonNullable<EventRoom['closes_because']>) =>
    ({
      booked: `This room closes at ${time}. The rooms are booked after that.`,
      too_long: `This room closes at ${time}. A session cannot last longer.`,
      no_host: `The host left. The room closes at ${time} unless a host comes back.`,
    })[why],
  closesNow: 'This room closes in a moment.',
  ends: (time: string) => `ends at ${time}`,

  // The recording (#1939). What a person says yes to comes from our server (RecordingNotice)
  asksFirst: 'If the host wants to record, you are asked first.',
  joinRecorded: 'Join and be recorded',
  joinNotRecorded: 'Join without being recorded',
  moreAboutRecordings: 'More about recordings',
  inNewTab: '(opens in a new tab)',
  wantsToRecord: (name: string | null) =>
    name === null ? 'Do you want to be in the recording?' : `${isolate(name)} wants to record this session`,
  youRecord: 'Do you want to be in the recording?',
  beIn: 'Be in the recording',
  stayOut: 'Stay without being recorded',
  notInUntilYes: 'You are not in the recording until you say yes.',
  recording: 'The recording',
  record: 'Record',
  recordTitle: 'Record this session?',
  recordWhat: 'Everybody here is asked. Only the people who say yes are in the recording. It begins after 5 seconds.',
  stopRecording: 'Stop recording',
  stopping: 'Stopping',
  recordAgain: 'Record again',
  goOnWithout: 'Go on without it',
  recorded: 'Recorded',
  recordedNotYou: 'Recorded, not you',
  // In the place of the mark, while a replay is planned and nothing runs
  noMark: { yet: 'Not recorded yet', now: 'Not recorded now', not: 'Not recorded' },
  noMarkAloud: {
    yet: 'This session is not recorded yet.',
    now: 'This session is not recorded now.',
    not: 'This session is not recorded.',
  },
  nothingYet: 'Nothing is recorded yet, and a replay is planned.',
  // After a recording of an earlier session, for example a test
  nothingOfThisYet: 'This session is not recorded yet, and a replay is planned.',
  notThisTime: 'Not this time',
  openOwnRecording: 'Open your part in the recording',
  beginsIn: (seconds: number) => (seconds > 0 ? `The recording begins in ${seconds}` : 'The recording begins'),
  begins: 'The recording begins in a moment.',
  recordedNow: 'This session is recorded now.',
  recordingStopped: 'The recording stopped.',
  close: 'Close',
  isIn: 'You are in the recording.',
  isNotIn: 'You are not in it.',
  goingOut: 'We take you out of it.',
  yesOnItsWay: 'Your answer did not arrive yet, so you can be in the recording already.',
  saidYes: 'If this session is recorded, you are in the recording.',
  saidNo: 'If this session is recorded, you are not in the recording.',
  takeBack: 'Do not record me',
  stopRecordingMe: 'Stop recording me',
  notRecordedAnyMore:
    'You are not in the recording any more. What was recorded before stays, and you can take yourself out later, in your profile.',
  willNotBeIn: 'You will not be in the recording.',
  // Nothing of the person goes out meanwhile
  takingOut: 'We take you out of the recording. Nobody hears or sees you until that is done.',
  notTakenOut: 'We could not take you out of the recording yet.',
  notTakenOutWhat: 'Nobody hears or sees you until that is done. We try again.',
  // After it, when the recording stopped (`recordingStopped` comes first): the mark goes only when the recorder stores nothing any more
  stoppedWithoutAnswer: 'Nobody hears or sees you until our server has your answer. We try again.',
  stoppedAndOut: 'Nothing more of you is recorded. What was recorded before stays, and you can take yourself out later, in your profile.',
  // The people who run the event took this person out while they were recorded (#1941)
  takenOutByTeam: 'Somebody who runs this event took you out of the recording.',
  takenOutSoon: 'We tell the recorder now.',
  takenOutWhat:
    'Nothing more of you is recorded, and we delete your voice, your camera and your screen from this recording. The page of this event says what happens with its replay.',
  // Only while there is a recording: without one, "More" has no such button
  takenOutAgain: 'To be in it again, use \u201cBe in the recording\u201d in \u201cMore\u201d.',
  answerIsLate: 'Your answer did not arrive yet. We try again.',
  screenNotRecorded: 'Your screen will not be in the recording.',
  picturesClosed: 'The pictures of the others are closed here, so that your screen does not show them in the recording.',
  whoIsIn: 'The people who said yes are in the recording.',
  nobodyIsIn: 'Nobody is in the recording. Go on without it, or record your own voice and screen.',
  recorderSilent: 'We cannot reach the recorder. We try again.',
  stoppedBecause: {
    no_host: 'Nobody who can run the session was here.',
    disk: 'The server has too little space.',
    too_long: 'It lasted as long as a recording can.',
    connection: 'The recorder lost the connection.',
    recorder: 'The recorder stopped.',
    not_started: 'It did not begin.',
    answer: 'Somebody took their yes back, and the recorder did not answer.',
    off: 'Recordings are switched off here.',
    groups: 'The small groups opened.',
  } as Partial<Record<NonNullable<RoomRecording['last_ended_because']>, string>>,

  // Leaving
  nothingRecorded: 'Nothing was recorded. A replay was planned, and without a recording the members get none, unless you add a link later.',
  nothingOfThisRecorded: 'This session was not recorded. The replay will have only what you recorded in an earlier session.',
  leaveTitle: 'Leave the session?',
  leaveOnly: 'Nobody else can run this session. It closes 10 minutes after you leave.',
  leaveEmpty: 'The room stays open for 5 minutes without anybody in it.',
  leaveOthers: 'The session goes on without you.',
  endForAll: 'End for everyone',
  endWhat: (count: number) =>
    count === 0
      ? 'Nobody else is here.'
      : `${people(count)} ${count === 1 ? 'goes' : 'go'} out now, and everybody reads that the session is over.`,
  stay: 'Stay',
} as const;

/**
 * "16:30", in the zone of the person
 */
export function roomTime(at: DateInput, zone: string | null): string {
  return new Intl.DateTimeFormat('en-GB', {
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
    ...(isKnownTimeZone(zone) ? { timeZone: zone } : {}),
  }).format(toDate(at));
}

/**
 * When a room can open, in the middle of a sentence: "today at 14:38", "tomorrow from 09:00", "on Tue 18 Nov at 16:00". The zone is named
 * only when the device of the person reads another time
 */
export function openingTime(at: DateInput, zone: string | null, now: Date, word: 'at' | 'from'): string {
  const known = isKnownTimeZone(zone) ? { timeZone: zone } : {};
  const dayOf = (date: Date) => new Intl.DateTimeFormat('en-CA', known).format(date);
  const day = dayOf(toDate(at));
  // The day after the one of now, whatever the change of the clocks
  const tomorrow = new Date(`${dayOf(now)}T12:00:00Z`);
  tomorrow.setUTCDate(tomorrow.getUTCDate() + 1);
  const words = day === dayOf(now) ? 'today' : day === tomorrow.toISOString().slice(0, 10) ? 'tomorrow' : `on ${shortDay(at, zone)}`;
  const browserZone = browserTimeZone();
  const isElsewhere = isKnownTimeZone(zone) && browserZone !== null && !readsTheSameInZones(at, zone, browserZone);
  const name = isElsewhere
    ? new Intl.DateTimeFormat('en-GB', { ...known, timeZoneName: 'long' })
        .formatToParts(toDate(at))
        .find((part) => part.type === 'timeZoneName')
    : undefined;
  return `${words} ${word} ${roomTime(at, zone)}${name ? ` (${name.value})` : ''}`;
}

function shortDay(at: DateInput, zone: string | null): string {
  return new Intl.DateTimeFormat('en-GB', {
    weekday: 'short',
    day: 'numeric',
    month: 'short',
    ...(isKnownTimeZone(zone) ? { timeZone: zone } : {}),
  })
    .format(toDate(at))
    .replace(',', '');
}

/**
 * The start at the door: "Tue 18 Nov, 17:00". The zone is named only when the device of the person reads another time
 */
export function doorTime(start: DateInput, zone: string | null, now: Date): string {
  const browserZone = browserTimeZone();
  if (isKnownTimeZone(zone) && browserZone !== null && !readsTheSameInZones(start, zone, browserZone)) {
    return formatEventStart(start, zone, now);
  }
  return `${shortDay(start, zone)}, ${roomTime(start, zone)}`;
}

/**
 * The browsers whose steps differ
 */
export type RoomBrowser = 'iphone' | 'android' | 'firefox' | 'safari' | 'chrome';

export function roomBrowser(agent = navigator.userAgent, touches = navigator.maxTouchPoints): RoomBrowser {
  // An iPad says that it is a Mac
  if (/iPhone|iPad|iPod/.test(agent) || (/Macintosh/.test(agent) && touches > 1)) {
    return 'iphone';
  }
  if (/Android/.test(agent)) {
    return /Firefox\//.test(agent) ? 'firefox' : 'android';
  }
  if (/Firefox\//.test(agent)) {
    return 'firefox';
  }
  return /Safari\//.test(agent) && !/Chrome|Chromium|Edg\//.test(agent) ? 'safari' : 'chrome';
}

const PRESS_TRY_AGAIN = 'Press "Try again" here.';

function stepsOfRefusal(kind: RoomDeviceKind, browser: RoomBrowser): string[] {
  switch (browser) {
    case 'iphone':
      return [
        'Press the button at the left of the address of this page, then "Website Settings".',
        `Set the ${kind} to "Allow".`,
        'Load the page again, and come back to the door.',
      ];
    case 'android':
      return ['Press the sign at the left of the address of this page, then "Permissions".', `Allow the ${kind}.`, PRESS_TRY_AGAIN];
    case 'firefox':
      return [
        `Press the crossed out ${kind} at the left of the address of this page.`,
        'Remove the block with the cross beside it.',
        PRESS_TRY_AGAIN,
      ];
    case 'safari':
      return ['Open the menu "Safari", then "Settings for This Website".', `Set the ${kind} to "Allow".`, PRESS_TRY_AGAIN];
    case 'chrome':
      return ['Press the sign at the left of the address of this page.', `Turn the ${kind} on.`, PRESS_TRY_AGAIN];
  }
}

/**
 * What went wrong with a device, and what the person does about it
 */
export function problemWords(
  kind: RoomDeviceKind,
  problem: DeviceProblem,
  name: string | null,
  browser: RoomBrowser,
): { title: string; steps: string[] } {
  switch (problem) {
    case 'dismissed':
      return { title: `Your browser asked for the ${kind}, and got no answer.`, steps: ['Press "Try again", then choose "Allow".'] };
    case 'refused':
      return { title: `Your browser does not give us the ${kind}.`, steps: stepsOfRefusal(kind, browser) };
    case 'system':
      return {
        title: `Your device does not let the browser use the ${kind}.`,
        steps: ['Open the settings of the device, then "Privacy".', `Allow the ${kind} for this browser.`, PRESS_TRY_AGAIN],
      };
    case 'none':
      return { title: `We found no ${kind}.`, steps: [`Connect a ${kind}, then press "Try again".`] };
    case 'busy':
      return {
        title: `Another program uses ${name === null ? `your ${kind}` : isolate(name)}.`,
        steps: ['Close the program or the tab that uses it, then press "Try again".', `Or choose another ${kind}.`],
      };
    case 'gone':
      return { title: `${name === null ? `The ${kind}` : isolate(name)} went away.`, steps: ['Connect it again, or choose another one.'] };
    case 'other':
      return { title: `The ${kind} does not work.`, steps: ['Press "Try again". When it stays so, start the browser again.'] };
  }
}
