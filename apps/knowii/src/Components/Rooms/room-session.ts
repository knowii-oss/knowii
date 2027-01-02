import type { ApiResult, DateInput, EventRoom, RoomPlace } from '@knowii/common';
import { REFUSAL_WORDS, knowiiApiClient, toDate } from '@knowii/common';
import { planNoticeOf } from '@/Components/Communities/plan-refusal-words';
import type { ClosedBecause, ConnectedPerson, MakesConnection, RoomConnection } from './connection';
import { CannotConnect } from './connection';
import type { GroupRef } from './room-groups';
import { RoomGroups } from './room-groups';
import type { RoomDeviceKind } from './room-devices';
import { ROOM_DEVICE_KINDS, RoomDevices } from './room-devices';
import { RoomLine } from './room-line';
import { RoomRecording, wantsAnswer } from './room-recording';
import { COMES_BACK_MS, CutAtDoor, EVERYTHING_MS, RoomReturn } from './room-return';
import { RoomScreen } from './room-screen';
import { ROOM_WORDS } from './room-words';
import { Watched } from './watched';

/*
 * One session of this person in a live room (#1933), from the page of the event to the end. It is no component: a view shows it, and
 * the small window of R3 is a second view of the same object. It holds what our server says (`room`), the connection to the media
 * server and the devices together, and copies nothing out of them.
 */

export type RoomIds = readonly [communityCuid: string, spaceCuid: string, eventCuid: string];

/**
 * One person as our server tells it: the name, the picture and the rights
 */
export type RoomPerson = NonNullable<EventRoom['people']>[number];

export type RoomStep = 'page' | 'door' | 'joining' | 'in';

/**
 * What the door says when a "Join" did not work
 */
export interface JoinRefusal {
  text: string;
  /**
   * The door asks again by itself at this moment (milliseconds). Null: it does not
   */
  againAt: number | null;
  /**
   * What the page tried, when the network lets nothing through
   */
  tried?: string;
  /**
   * The room was full, and our server keeps a place for this person now. Only a press goes in
   */
  hasPlace?: boolean;
}

export interface RoomSessionState {
  step: RoomStep;
  /**
   * GET /room. Null: not read yet, or this person may not know it
   */
  room: EventRoom | null;
  /**
   * Everybody that our server named since the page opened, by cuid, with its last word. `room.people` is null while the media server does
   * not answer, and a person keeps their name then. Who is there is a matter of the connection
   */
  named: ReadonlyMap<string, RoomPerson>;
  /**
   * The first answer came: what `room` says is known
   */
  isKnown: boolean;
  noAnswer: boolean;
  /**
   * Our server answered since the door opened. Before it, the door says nothing about who is there
   */
  isFresh: boolean;
  refusal: JoinRefusal | null;
  /**
   * Why this person is back on the page. `elsewhereWithoutNo`: they took back a yes here, and our server does not know it (#1941)
   */
  back: ClosedBecause | 'elsewhereWithoutNo' | null;
  /**
   * Why our server keeps this person out, in its words: "The team removed you from this session."
   */
  outWords: string | null;
  opening: boolean;
  /**
   * The hand of this person goes up or down (#1935). The connection says when it did
   */
  turnsHand: boolean;
  /**
   * One short line for some seconds: "12 cameras are on, and that is the most."
   */
  notice: string | null;
  connection: RoomConnection | null;
  /**
   * The connection broke, and the page says "Connecting again" (#1934). The step stays `in`
   */
  isAway: boolean;
  /**
   * The connection of before is closed: who was there. Without a picture, because nothing comes from them
   */
  kept: readonly ConnectedPerson[] | null;
}

export interface EventTimes {
  starts_at: DateInput;
  ends_at: DateInput;
}

const SECOND = 1000;
const MINUTE = 60 * SECOND;
const HOUR = 60 * MINUTE;
const FULL_AGAIN_MS = 30 * SECOND;
// WARNING: aligned with MediaPlace::OPENS_SECONDS: until then our server counts the place, and refuses others
const PLACE_MS = 3 * MINUTE;
const NOTICE_MS = 8 * SECOND;
const TURNED_OFF: Record<RoomDeviceKind, string> = { microphone: ROOM_WORDS.microphoneTurnedOff, camera: ROOM_WORDS.cameraTurnedOff };
// The moment at which the team turned the microphone of this person off, in the last minute
const muteOf = (room: EventRoom | null): number | null => room?.turned_off.find(({ what }) => what === 'microphone')?.at.getTime() ?? null;
const CROWD = 8;
// A place that opens nothing yet, and a 409, get better in a second or two
const TRIES = 4;
// How often the door looks if the browser has a network again
const LOOKS_FOR_NETWORK_MS = SECOND / 4;
const SAYS_OFFLINE_MS = SECOND / 2;
// The page says that the rooms do not answer, and that it tries again: soon in the first minute, then less often
const NO_ANSWER_MS = 5 * SECOND;
const NO_ANSWER_LATER_MS = 30 * SECOND;
// Our server counts the requests of a minute
const LIMIT_MS = MINUTE;
// After the word that the room closed: the pages that are not in it ask within this time
const END_LOOK_MS = 1.5 * SECOND;
// And the ones in it, after the word that the small groups changed (rooms design 18.9)
const GROUPS_LOOK_MS = SECOND;
// A host who only lost the line is back by then, most of the time. Until then nobody reads that the host left
const HOST_COMES_BACK_MS = 20 * SECOND;
// WARNING: aligned with RoomSessions::WITHOUT_HOST_MINUTES
const WITHOUT_HOST_MS = 10 * MINUTE;
// Another device of this person can still be on its way in with a place of before (TRY_MS in room-return.ts), and take this one's place
const OTHER_COMES_WITHIN_MS = 10 * SECOND;
// What this person sends can be away for a moment while it is changed
const STAYS_AWAY_MS = SECOND;
// How long a person who comes back waits for the word of our server about what the team turned off. Without it, the microphone stays off
const ASKS_MS = 3 * SECOND;
// "Your microphone is on." stands on the page before somebody hears it
const SAYS_FIRST_MS = SECOND;
// WARNING: aligned with RoomSessions::OPENS_MINUTES_BEFORE and CLOSES_HOURS_AFTER
const OPENS_BEFORE_MS = HOUR;
const CLOSES_AFTER_MS = 2 * HOUR;

const wait = (ms: number): Promise<void> => new Promise((done) => setTimeout(done, ms));

/**
 * When the page asks for the room again, in milliseconds. Null: nothing can change any more
 *
 * @param noAnswerFor How long the rooms do not answer, in milliseconds
 */
export function nextLookIn(
  { step, room, noAnswer }: Pick<RoomSessionState, 'step' | 'room' | 'noAnswer'>,
  times: EventTimes,
  now: number,
  noAnswerFor = 0,
): number | null {
  if (step === 'in') {
    // The people who run the room read that nobody is in the recording: the first yes takes that line away
    return (room?.recording?.is_empty ? 10 : 30) * SECOND;
  }
  const isPast = now >= toDate(times.ends_at).getTime() + CLOSES_AFTER_MS;
  if (noAnswer) {
    if (isPast && step !== 'joining') {
      return null;
    }
    return noAnswerFor < MINUTE ? NO_ANSWER_MS : NO_ANSWER_LATER_MS;
  }
  if (step !== 'page') {
    return 10 * SECOND;
  }
  const start = toDate(times.starts_at).getTime();
  const opensAt = room === null ? start - OPENS_BEFORE_MS : toDate(room.opens_at).getTime();
  if (room?.open) {
    return MINUTE;
  }
  if (now < opensAt) {
    return Math.min(opensAt - now, HOUR);
  }
  if (isPast) {
    return null;
  }
  // Each 10 seconds from 10 minutes before the start until it opens, else once a minute
  const soon = start - 10 * MINUTE;
  if (now < soon) {
    return Math.min(MINUTE, Math.max(soon - now, 10 * SECOND));
  }
  return room !== null && hasSessionEnded(room, times) ? MINUTE : 10 * SECOND;
}

/**
 * A session of this event ended before the planned start, for example a try of the host. The room can open again
 */
export function hasEndedBeforeStart(
  room: Pick<EventRoom, 'open' | 'ended_at' | 'opens_at'>,
  times: Pick<EventTimes, 'starts_at'>,
): boolean {
  return (
    !room.open &&
    room.ended_at !== null &&
    toDate(room.ended_at).getTime() >= toDate(room.opens_at).getTime() &&
    !hasSessionEnded(room, times)
  );
}

/**
 * The session of the event is over. `ended_at` can be from long before: a try of the host, or an event that moved. The room opens an
 * hour before the start, so an end after the start is an end after `opens_at` too
 */
export function hasSessionEnded(room: Pick<EventRoom, 'open' | 'ended_at'>, times: Pick<EventTimes, 'starts_at'>): boolean {
  return !room.open && room.ended_at !== null && toDate(room.ended_at).getTime() >= toDate(times.starts_at).getTime();
}

class JoinRefused extends Error {
  constructor(
    readonly status: number,
    message: string,
    /**
     * The door asks about the recording first
     */
    readonly wantsAnswer = false,
  ) {
    super(message);
    this.name = 'JoinRefused';
  }
}

/**
 * This person went back to the page while they were going in
 */
class WentBack extends Error {}

export class RoomSession extends Watched<RoomSessionState> {
  readonly devices = new RoomDevices();
  readonly screen: RoomScreen;
  readonly recording: RoomRecording;
  readonly line = new RoomLine((words) => this.say(words));
  readonly groups: RoomGroups;
  readonly #return: RoomReturn;
  readonly #ids: RoomIds;
  readonly #makes: MakesConnection;
  // The word by which our server knows this page again
  readonly #device = Array.from(crypto.getRandomValues(new Uint8Array(16)), (one) => one.toString(16).padStart(2, '0')).join('');
  #times: EventTimes | null = null;
  #lookTimer: ReturnType<typeof setTimeout> | undefined;
  // A live word about the room came after the last question to our server. The next one comes within this time
  #looksWithin: number | null = null;
  #againTimer: ReturnType<typeof setTimeout> | undefined;
  #noticeTimer: ReturnType<typeof setTimeout> | undefined;
  // The newest answer wins, whatever the order in which they come
  #asked = 0;
  #answered = 0;
  // The first question since the door opened
  #freshFrom = 0;
  #join = 0;
  // On its way in
  #coming: RoomConnection | null = null;
  // The connection is on its way: the media server can know this person already
  #isConnecting = false;
  // Our server keeps this place for this person, who is not in the room with it
  #place: Pick<RoomPlace, 'expires_at'> | null = null;
  // A connection that closes, and a place that goes back. The next "Join" comes after it
  #goingOut: Promise<void> = Promise.resolve();
  // The room is full. The page looks for a place while it is visible
  #isWaiting = false;
  #isLeaving = false;
  // No page shows the event any more
  #isGone = false;
  #stops: (() => void)[] = [];
  // From when on the page says that the host left, by the clock of the page. Null: a host is there
  #saysHostLeftAt: number | null = null;
  // The people whose name was asked for: once for each
  readonly #strangers = new Set<string>();

  // Since when the rooms do not answer, and until when our server wants no question, by the clock of the page
  #noAnswerFrom: number | null = null;
  #limitedUntil = 0;
  // Who was there before the connection broke
  #people: readonly ConnectedPerson[] = [];
  // When this connection came in, by the clock of the page
  #cameInAt = 0;
  // It waits for the word of our server, and then this person is connected again
  #comingBack: RoomConnection | null = null;
  // The page did not say yet that the microphone is on again
  #isQuiet = false;
  // This person took back a yes, and our server did not confirm it yet (#1939): what is not on its way waits
  #isGated = false;
  #hasLostScreen = false;
  // The last mute by the team that the page had read when this person turned the microphone on: they know that one, and no later one
  #knownMute: number | null = null;

  // The hand of this person, as the page said it last
  #hand: number | null = null;
  // They lower it themselves, and nobody of the team
  #lowersHand = false;
  // "Your hand is up. You are number 2.", as it was said last
  #handWords = '';

  // What this person sends, or what is on its way
  #sent: Record<RoomDeviceKind, MediaStreamTrack | null> = { microphone: null, camera: null };
  #arrived: Record<RoomDeviceKind, boolean> = { microphone: false, camera: false };
  // Our server gave the right to send a camera, and did not get it back
  #hasCameraRight = false;
  #sending: Record<RoomDeviceKind, Promise<void>> = { microphone: Promise.resolve(), camera: Promise.resolve() };
  #awayTimers: Partial<Record<RoomDeviceKind, ReturnType<typeof setTimeout>>> = {};

  constructor(ids: RoomIds, makes: MakesConnection) {
    super({
      step: 'page',
      room: null,
      named: new Map(),
      isKnown: false,
      noAnswer: false,
      isFresh: false,
      refusal: null,
      back: null,
      outWords: null,
      opening: false,
      turnsHand: false,
      notice: null,
      connection: null,
      isAway: false,
      kept: null,
    });
    this.#ids = ids;
    const connection = () => (this.getState().isAway ? null : this.getState().connection);
    this.recording = new RoomRecording({
      ids,
      connection,
      room: () => this.getState().room,
      look: this.look,
      says: (words) => this.say(words),
      gate: this.#gate,
      shares: () => (this.screen.getState().step === 'off' ? null : { isTab: this.screen.isTab() }),
    });
    this.#return = new RoomReturn({
      ids,
      device: this.#device,
      makes,
      recording: this.recording,
      isLong: () => {
        if (this.devices.getState().microphone.on || this.devices.getState().microphone.asking) {
          this.devices.turnOff('microphone', { keepsOpen: true, isChoice: false });
        }
        this.#dropScreen();
      },
      isOver: (because) => this.#end(because),
      stoodStill: () => this.groups.getState().group !== null && void this.look(),
      comesIn: (connection, group) => this.#comesBack(connection, group),
    });
    this.groups = new RoomGroups({
      ids,
      device: this.#device,
      makes,
      devices: this.devices,
      recording: this.recording,
      connection,
      isAway: () => this.getState().isAway,
      settles: () =>
        ROOM_DEVICE_KINDS.filter((kind) => this.#awayTimers[kind] !== undefined).forEach((kind) =>
          this.devices.turnOff(kind, { keepsOpen: true, isChoice: false }),
        ),
      look: this.look,
      says: (words) => this.say(words),
      goesOnWith: (next, id) => {
        const { connection: before } = this.getState();
        this.#stopFollowing();
        // In this order: nothing of this person goes into two rooms, and no voice comes from two. A shared screen ends with its room
        void before?.close();
        this.screen.letGo();
        this.recording.takesPlace(id);
        this.#hand = null;
        this.#lowersHand = false;
        // They can be connected again since less than a second (`#speaksAgain`)
        this.#isQuiet = false;
        this.devices.hush(false);
        this.#goesOnWith(next, {});
      },
      isOver: () => {
        this.screen.stop();
        this.#send();
      },
      ends: (because) => this.#end(because),
    });
    this.screen = new RoomScreen({
      ids,
      connection,
      says: (words) => this.say(words),
      nameOf: (cuid) => this.nameOf(cuid),
      beforeChoice: () => {
        const { mark, said } = this.recording.getState();
        // After a yes, a line of its own says that the pictures of the others are closed
        return mark === null || said === true ? null : ROOM_WORDS.screenNotRecorded;
      },
      covers: this.recording.coversFirst,
      isShown: this.recording.screenChanged,
    });
    this.screen.subscribe(this.recording.screenSteps);
    this.#makes = makes;
  }

  /**
   * A page shows the event: it asks for the room from now on. Returns the stop
   */
  readonly start = (times: EventTimes): (() => void) => {
    this.#times = times;
    this.#isGone = false;
    const stopDevices = this.devices.start();
    const seen = () => {
      if (document.visibilityState === 'visible') {
        this.#return.wakes();
        void this.look();
        if (this.#isWaiting) {
          void this.#askForPlace();
        }
      }
    };
    // The tab closes, or a phone puts the page away: nothing of this person stays open
    const hide = () => {
      void this.leave();
      // Now, also while the connection is on its way: nothing of this page runs a moment later
      void this.#giveBack();
    };
    document.addEventListener('visibilitychange', seen);
    window.addEventListener('pagehide', hide);
    window.addEventListener('online', this.#return.wakes);
    void this.look();
    return () => {
      this.#times = null;
      this.#isGone = true;
      clearTimeout(this.#lookTimer);
      stopDevices();
      document.removeEventListener('visibilitychange', seen);
      window.removeEventListener('pagehide', hide);
      window.removeEventListener('online', this.#return.wakes);
    };
  };

  /**
   * Returns what our server said. Null: it said nothing about the room
   */
  readonly look = async (): Promise<EventRoom | null> => {
    clearTimeout(this.#lookTimer);
    this.#looksWithin = null;
    const turn = (this.#asked += 1);
    const said = this.recording.asks();
    const answer = await knowiiApiClient.communities.events.room.get(...this.#ids, this.recording.place());
    if (turn > this.#answered) {
      this.#answered = turn;
      // A 429 says nothing about who is there
      if (turn >= this.#freshFrom && (answer.ok || answer.status !== 429)) {
        this.set({ isFresh: true });
      }
      this.#hears(answer);
      if (answer.ok) {
        this.recording.hears(answer.data.recording?.your_answer, said);
      }
    }
    if (this.#looksWithin !== null) {
      // This answer can be older than the word
      this.#looksSoon(this.#looksWithin);
    } else {
      this.#lookLater();
    }
    return answer.ok ? answer.data : null;
  };

  /**
   * The live connection says that the room closed. The page asks a moment later, and 100 pages not all at the same one. In the room, the
   * media server says it
   */
  readonly lookAtEnd = (): void => this.#looksSoon(END_LOOK_MS);

  // Small groups opened or closed. The word says no more, and comes to the people who are in the session
  readonly lookAtGroups = (): void => this.#looksSoon(GROUPS_LOOK_MS);

  #looksSoon(within: number): void {
    if (this.#times !== null) {
      this.#looksWithin = within;
      clearTimeout(this.#lookTimer);
      this.#lookTimer = setTimeout(() => void this.look(), Math.random() * within);
    }
  }

  #hears(answer: ApiResult<EventRoom>): void {
    this.#learnsFrom(answer);
    this.#noAnswerFrom = this.getState().noAnswer ? (this.#noAnswerFrom ?? performance.now()) : null;
  }

  #learnsFrom(answer: ApiResult<EventRoom>): void {
    if (answer.ok) {
      const { people } = answer.data;
      const { named } = this.getState();
      this.set({
        room: this.#withSureHost(answer.data),
        named: people === null ? named : new Map([...named, ...people.map((one) => [one.author.cuid, one] as const)]),
        isKnown: true,
        noAnswer: people === null,
        outWords: null,
      });
      this.groups.hears(answer.data);
      if (!answer.data.open) {
        // The room closed while this person stood at the door, or was in it: our server says it, also when the media server is late
        this.#end('over');
        if (this.getState().step === 'door') {
          this.toPage();
        }
      }
    } else if (answer.status === 404 || answer.status === 403 || answer.status === 401) {
      // 403: this person is no member any more, for example because their access ended. 401: they are signed out, and the words say so
      this.#place = null;
      this.set({ room: null, isKnown: true, noAnswer: false, outWords: answer.isRule || answer.status === 401 ? answer.message : null });
      this.#end('out');
      if (this.getState().step === 'door') {
        this.toPage();
        this.set({ back: 'out' });
      }
    } else if (answer.status === 429) {
      // Our server answers, and wants to be asked later. What it said before about the media server holds
      this.#limitedUntil = performance.now() + LIMIT_MS;
      this.set({ noAnswer: this.getState().room?.people === null });
    } else {
      this.set({ noAnswer: true });
    }
  }

  /**
   * The rooms never answered, and the time of the event is over: no room is open any more, and the page does not say that it tries again
   */
  #asksNoMore(): void {
    const { noAnswer, room, step } = this.getState();
    if (noAnswer) {
      this.#noAnswerFrom = null;
      this.set({ noAnswer: false, room: room && { ...room, open: false } });
      if (step === 'door') {
        this.toPage();
      }
    }
  }

  /**
   * "The host left" waits: the host can have lost the line too, and come back
   */
  #withSureHost(answer: EventRoom): EventRoom {
    // The people of several rooms come in no order
    const byName = answer.groups && answer.people?.toSorted((a, b) => a.author.name.localeCompare(b.author.name));
    const room = byName ? { ...answer, people: byName } : answer;
    if (!room.open || room.closes_at === null || room.closes_because !== 'no_host') {
      this.#saysHostLeftAt = null;
      return room;
    }
    const isAwayFor = Math.max(0, Date.now() - (toDate(room.closes_at).getTime() - WITHOUT_HOST_MS));
    this.#saysHostLeftAt ??= performance.now() + Math.max(0, HOST_COMES_BACK_MS - isAwayFor);
    return performance.now() < this.#saysHostLeftAt ? { ...room, closes_at: null, closes_because: null } : room;
  }

  #lookLater(): void {
    clearTimeout(this.#lookTimer);
    if (this.#times === null) {
      return;
    }
    const now = performance.now();
    const next = nextLookIn(this.getState(), this.#times, Date.now(), now - (this.#noAnswerFrom ?? now));
    if (next === null) {
      this.#asksNoMore();
      return;
    }
    const saysItIn = (this.#saysHostLeftAt ?? 0) - now;
    const delay = Math.max(saysItIn > 0 ? Math.min(next, saysItIn) : next, this.#limitedUntil - now);
    // Some seconds more for each page: 100 people do not ask at the same moment
    this.#lookTimer = setTimeout(
      () => {
        if (document.visibilityState === 'visible' || this.getState().step === 'in') {
          void this.look();
        } else {
          this.#lookLater();
        }
      },
      delay + Math.random() * Math.min(5 * SECOND, delay * 0.3),
    );
  }

  /**
   * From the 9th person on, a person goes in with the microphone off (design 3.2)
   */
  readonly isCrowded = (): boolean => (this.getState().room?.people ?? []).filter((one) => !one.in_other_room).length >= CROWD;

  /**
   * Opens the room and goes to the door. Returns the words of a refusal
   */
  readonly open = async (): Promise<string | null> => {
    if (this.getState().opening) {
      return null;
    }
    this.set({ opening: true });
    const answer = await knowiiApiClient.communities.events.room.open(...this.#ids);
    this.set({ opening: false });
    if (!answer.ok) {
      const { room } = this.getState();
      const notice = planNoticeOf(answer);
      if (notice === null || room === null) {
        return answer.message;
      }
      // The plan of the community has no live rooms (#1910): the page says it in the place of the button
      this.#answered = this.#asked;
      this.set({ room: { ...room, cannot_open: notice } });
      return null;
    }
    // Every answer to an earlier question is older than this one
    this.#answered = this.#asked;
    this.#hears(answer);
    this.toDoor();
    return null;
  };

  readonly toDoor = (): void => {
    // The files of the door, or the answer of our server, can come after the person went to another page: nothing goes on there
    if (this.getState().step !== 'page' || this.#isGone || this.getState().room?.open === false) {
      return;
    }
    // The person did not leave, and can be away from the page since: they turn the microphone on themselves
    const wasLost = this.getState().back === 'lost';
    this.set({ step: 'door', refusal: null, back: null, isFresh: false });
    this.#freshFrom = this.#asked + 1;
    void this.look();
    void this.devices.turnOnAsBefore(
      (kind) => this.getState().step === 'door' && !(kind === 'microphone' && (wasLost || this.isCrowded())),
    );
  };

  readonly toPage = (): void => {
    if (this.getState().step === 'in') {
      return;
    }
    this.#stopWaiting();
    this.#join += 1;
    this.devices.stop();
    const coming = this.#coming;
    this.#coming = null;
    if (coming !== null && this.#isConnecting) {
      // It comes in, and goes out at once
      this.#isConnecting = false;
      this.#goingOut = coming
        .close()
        .catch(() => undefined)
        .then(() => this.#giveBack());
    } else {
      void coming?.close();
      void this.#giveBack();
    }
    this.set({ step: 'page', refusal: null });
    this.#lookLater();
  };

  /**
   * A place that this person did not use is free for others at once. Our server takes nobody out of the room for it, so another device of
   * the same person stays there, and so does a newer place for it
   */
  #giveBack(): Promise<void> {
    const place = this.#place;
    if (place === null) {
      return Promise.resolve();
    }
    this.#place = null;
    const isBack = knowiiApiClient.communities.events.room.giveBack(...this.#ids, place).then(() => undefined);
    this.#goingOut = isBack;
    return isBack;
  }

  /**
   * Our server gave a place. It goes back when the person went away before the answer came
   */
  #getsPlace({ expires_at, id }: RoomPlace): void {
    this.#place = { expires_at };
    this.recording.takesPlace(id);
    const { step } = this.getState();
    if (step === 'page') {
      void this.#giveBack();
    }
  }

  /**
   * `recorded`: what this person says about the recording, when the door asks for it (#1939). `to`: the small group to which they come back,
   * after the page was loaded again (#2049)
   */
  readonly join = async (recorded: boolean | null = null, to: GroupRef | null = null): Promise<void> => {
    if (this.getState().step !== 'door') {
      return;
    }
    this.recording.saysAtDoor(recorded);
    this.#stopWaiting();
    const turn = (this.#join += 1);
    // The door says what goes in, and nothing comes on after the press
    this.devices.stopAsking();
    this.set({ step: 'joining', refusal: null });
    let connection: RoomConnection | null = null;
    let came: { isLate: boolean; group: GroupRef | null };
    try {
      connection = await this.#makes();
      if (turn === this.#join) {
        this.#coming = connection;
      }
      // As near to the press as it can be: a phone gives sound to a press only
      void connection.unlockSound();
      came = await this.#connect(connection, turn, to);
    } catch (error) {
      await connection?.close();
      if (turn === this.#join) {
        this.#coming = null;
        await this.#refuse(error, turn);
      }
      return;
    }
    this.#coming = null;
    this.#isLeaving = false;
    this.#place = null;
    this.#return.starts();
    const words = to !== null && came.group === null ? this.groups.isInstead() : this.groups.isIn(came.group);
    this.#goesOnWith(connection, { step: 'in' });
    if (came.isLate || words !== null) {
      this.say(words ?? ROOM_WORDS.microphoneTurnedOff);
    }
    void this.look();
  };

  // The room is this connection from now on. A new one knows nothing of what the one before sent
  #goesOnWith(connection: RoomConnection, change: Partial<RoomSessionState>): void {
    this.#stopFollowing();
    this.#cameInAt = performance.now();
    this.#sent = { microphone: null, camera: null };
    this.#arrived = { microphone: false, camera: false };
    this.#hasCameraRight = false;
    this.#sending = { microphone: Promise.resolve(), camera: Promise.resolve() };
    this.set({ ...change, connection });
    this.#stops = [connection.subscribe(this.#follow), this.devices.subscribe(this.#send)];
    this.#send();
    // It can have ended meanwhile
    this.#follow();
    this.recording.connected();
    this.line.connected(connection);
  }

  #stopFollowing(): void {
    this.#stops.forEach((stop) => stop());
    this.#stops = [];
    ROOM_DEVICE_KINDS.forEach((kind) => clearTimeout(this.#awayTimers[kind]));
    this.#awayTimers = {};
  }

  /**
   * "Connecting again": nobody hears this person from now on, and what they turn on or off waits
   */
  #goesAway(isGroupOver = false): void {
    if (this.getState().isAway) {
      return;
    }
    this.groups.breaks(isGroupOver);
    this.devices.hush(true);
    this.#hasLostScreen = false;
    ROOM_DEVICE_KINDS.forEach((kind) => clearTimeout(this.#awayTimers[kind]));
    this.#awayTimers = {};
    clearTimeout(this.#noticeTimer);
    this.set({ isAway: true, notice: null });
    this.screen.breaks();
    this.#return.begins();
  }

  #dropScreen(): void {
    this.#hasLostScreen ||= this.screen.getState().step === 'on';
    this.screen.letGo();
  }

  /**
   * A new connection is open. First our server says what the team turned off, then the page says that the person is connected, and what they
   * send goes out after it. False: it went away again
   */
  async #comesBack(connection: RoomConnection, group: GroupRef | null): Promise<boolean> {
    const { away } = this.#return;
    if (away === null) {
      return false;
    }
    this.#comingBack = connection;
    const room = await Promise.race([this.look(), wait(ASKS_MS).then(() => null)]);
    if (this.#comingBack === connection) {
      this.#comingBack = null;
    }
    this.#return.looksAtClock();
    const { status, closed } = connection.getState();
    if (this.#return.away !== away || status !== 'open') {
      void connection.close();
      if (this.#return.away === away && closed !== null && closed !== 'lost') {
        this.#end(closed);
      }
      return false;
    }
    const { microphone } = this.devices.getState();
    if ((microphone.on || microphone.asking) && (room === null || !this.#knowsMute(room))) {
      this.devices.turnOff('microphone', { keepsOpen: true, isChoice: false });
    }
    if (room === null || room.turned_off.some(({ what }) => what === 'screen')) {
      this.#dropScreen();
    }
    this.#return.isBack();
    this.#isQuiet = true;
    const hand = connection.getState().people.find((one) => one.isMe)?.hand ?? null;
    // The groups can have closed meanwhile: our server says in which room this person is
    const words =
      this.groups.isIn(group) ??
      ROOM_WORDS.isBack(this.devices.getState().microphone.on, this.#hasLostScreen, this.#hand !== null && hand === null);
    this.#hand = hand;
    // One change: "Connecting again" and "You are connected again" never stand on the page together
    this.#goesOnWith(connection, { isAway: false, kept: null, notice: words });
    this.screen.endsWhatEnded();
    this.#noticeLater();
    void this.#speaksAgain(connection, words);
    this.groups.isConnected();
    return true;
  }

  #knowsMute(room: EventRoom): boolean {
    const mute = muteOf(room);
    return mute === null || mute === this.#knownMute;
  }

  async #speaksAgain(connection: RoomConnection, words: string): Promise<void> {
    const isHere = () => this.getState().connection === connection && !this.getState().isAway;
    await wait(SAYS_FIRST_MS);
    if (!isHere()) {
      return;
    }
    this.#isQuiet = false;
    this.devices.hush(false);
    this.#send();
    const more = await this.screen.comesBack();
    if (more !== null && isHere()) {
      this.say(this.getState().notice === words ? `${words} ${more}` : more);
    }
  }

  /**
   * `isLate`: the microphone went off on the way, because the network was away for too long. `group`: the one in whose room this person is
   */
  async #connect(connection: RoomConnection, turn: number, to: GroupRef | null): Promise<{ isLate: boolean; group: GroupRef | null }> {
    const assertStays = () => {
      if (turn !== this.#join) {
        throw new WentBack();
      }
    };
    const cut = new CutAtDoor();
    let wanted = to;
    try {
      // What goes out would close this connection, or take its place away
      await this.#goingOut;
      for (let tries = 1; ; tries += 1) {
        assertStays();
        const place = await knowiiApiClient.communities.events.room.join(...this.#ids, {
          device: this.#device,
          ...(wanted === null ? {} : { group: wanted.id }),
          ...this.recording.answer(),
        });
        if (place.ok) {
          this.#getsPlace(place.data);
        }
        assertStays();
        if (wanted !== null && !place.ok && place.status === 409 && !wantsAnswer(place)) {
          // The groups closed while this person stood at the door: they go to the session
          wanted = null;
          continue;
        }
        let error: unknown;
        if (place.ok) {
          try {
            this.#isConnecting = true;
            await connection.connect(place.data);
            assertStays();
            this.#isConnecting = false;
            this.#holdsTimes(cut);
            return { isLate: cut.tookMicrophone, group: place.data.group ?? null };
          } catch (failure) {
            assertStays();
            this.#isConnecting = false;
            error = failure;
          }
        } else {
          error = new JoinRefused(place.status, place.message, wantsAnswer(place));
        }
        const isOfNetwork = error instanceof CannotConnect ? error.why === 'network' : error instanceof JoinRefused && error.status === 0;
        if (isOfNetwork && cut.ms === null) {
          // The connection can fail a moment before the browser says that its network is gone
          await wait(SAYS_OFFLINE_MS);
          assertStays();
        }
        const isCut = isOfNetwork && cut.ms !== null;
        // A question to this person is asked at the door, and not again by itself
        const getsBetter =
          error instanceof CannotConnect
            ? error.why === 'place'
            : error instanceof JoinRefused && error.status === 409 && !error.wantsAnswer;
        if (tries === TRIES || !(isCut || getsBetter)) {
          // The network of a person who was offline blocks nothing
          if (isOfNetwork && (isCut || !navigator.onLine)) {
            throw new JoinRefused(0, REFUSAL_WORDS.noAnswer);
          }
          throw isOfNetwork && error instanceof CannotConnect ? await this.#whoBlocks(error, assertStays) : error;
        }
        await (isCut ? this.#waitsForNetwork(cut, turn) : wait(SECOND));
      }
    } finally {
      cut.stops();
    }
  }

  /**
   * Nothing came through. The network of this person blocks the session only when our server says now that the media server answers: while
   * that one is away, nobody gets in from anywhere
   */
  async #whoBlocks(error: CannotConnect, assertStays: () => void): Promise<Error> {
    const room = await this.look();
    assertStays();
    // The door says beside it that the rooms do not answer
    return room !== null && room.people !== null ? error : new JoinRefused(0, ROOM_WORDS.notJoined);
  }

  /**
   * What was on at the door comes in by the times of a lost connection (rooms design 6.11): all of it within 15 seconds, the person and the
   * camera within a minute, and nobody after it
   */
  #holdsTimes(cut: CutAtDoor): void {
    const ms = cut.ms ?? 0;
    if (ms > EVERYTHING_MS && this.devices.getState().microphone.on) {
      cut.tookMicrophone = true;
      this.devices.turnOff('microphone', { keepsOpen: true, isChoice: false });
    }
  }

  async #waitsForNetwork(cut: CutAtDoor, turn: number): Promise<void> {
    do {
      await wait(navigator.onLine ? SECOND : LOOKS_FOR_NETWORK_MS);
      if (turn !== this.#join) {
        return;
      }
      this.#holdsTimes(cut);
      if ((cut.ms ?? 0) > COMES_BACK_MS) {
        throw new JoinRefused(0, REFUSAL_WORDS.noAnswer);
      }
    } while (!navigator.onLine);
  }

  async #refuse(error: unknown, turn: number): Promise<void> {
    const status = error instanceof JoinRefused ? error.status : null;
    if (status === 404) {
      this.#place = null;
      this.toPage();
      this.set({ back: 'out' });
      void this.look();
      return;
    }
    let text: string = error instanceof JoinRefused ? error.message : ROOM_WORDS.notJoined;
    let isFull = false;
    let tried: string | undefined;
    if (error instanceof JoinRefused && error.wantsAnswer) {
      // It is recorded since a moment, or the words changed: the door has them after this look
      this.set({ step: 'door' });
      await this.look();
      if (turn !== this.#join) {
        return;
      }
    } else if (error instanceof JoinRefused && status === 422) {
      // Full, or not open any more: the page of a closed room says so
      this.set({ step: 'door' });
      await this.look();
      if (turn !== this.#join) {
        return;
      }
      isFull = true;
    } else if (error instanceof CannotConnect && error.why === 'network') {
      text = ROOM_WORDS.networkBlocks;
      tried = ROOM_WORDS.networkBlocksWhat(error.isReached);
    } else if (error instanceof CannotConnect && error.why === 'browser') {
      text = ROOM_WORDS.browserCannot;
    }
    this.set({ step: 'door', refusal: { text, againAt: isFull ? Date.now() + FULL_AGAIN_MS : null, ...(tried ? { tried } : {}) } });
    this.#lookLater();
    if (isFull) {
      this.#waitForPlace();
    }
  }

  #waitForPlace(): void {
    this.#isWaiting = true;
    clearTimeout(this.#againTimer);
    // A hidden page asks when it is visible again
    this.#againTimer = setTimeout(() => document.visibilityState === 'visible' && void this.#askForPlace(), FULL_AGAIN_MS);
  }

  #stopWaiting(): void {
    this.#isWaiting = false;
    clearTimeout(this.#againTimer);
  }

  /**
   * The room was full: is there a place now? Nobody goes in by it. The person can be away from the screen with the camera on, so the door
   * says that there is a place, and waits for a press
   */
  async #askForPlace(): Promise<void> {
    this.#stopWaiting();
    const turn = this.#join;
    const place = await knowiiApiClient.communities.events.room.join(...this.#ids, { device: this.#device, ...this.recording.answer() });
    if (place.ok) {
      this.#getsPlace(place.data);
    }
    if (turn !== this.#join) {
      return;
    }
    if (place.ok) {
      this.set({ refusal: { text: ROOM_WORDS.hasPlace, againAt: null, hasPlace: true } });
      // Nobody holds a place for a person who is not there
      this.#againTimer = setTimeout(() => {
        this.set({ refusal: { text: ROOM_WORDS.placeWent, againAt: null } });
        void this.#giveBack();
      }, PLACE_MS);
    } else if (place.status === 404 || wantsAnswer(place)) {
      await this.#refuse(new JoinRefused(place.status, place.message, wantsAnswer(place)), turn);
    } else {
      const { refusal } = this.getState();
      const text = place.status === 422 ? place.message : (refusal?.text ?? place.message);
      this.set({ refusal: { text, againAt: Date.now() + FULL_AGAIN_MS } });
      this.#waitForPlace();
    }
  }

  readonly #gate = (isClosed: boolean): void => {
    this.devices.gate(isClosed);
    this.screen.gate(isClosed);
    this.#isGated = isClosed;
    if (!isClosed && this.#stops.length > 0) {
      this.#send();
    }
  };

  /**
   * "Stop the pictures" (#1934): this person sees no picture and sends none until they turn it off. The camera and the shared screen stay
   * off after it, until they turn them on
   */
  readonly stopPictures = (isOff: boolean): void => {
    if (isOff) {
      this.devices.turnOff('camera', { keepsOpen: true, isChoice: false });
      this.screen.stop();
    }
    this.line.turnOff(isOff);
  };

  // What this person sends follows the devices, and nothing else
  readonly #send = (): void => {
    const { connection, isAway } = this.getState();
    if (connection === null || isAway) {
      return;
    }
    const { isOver } = this.groups.getState();
    ROOM_DEVICE_KINDS.forEach((kind) => {
      const track = isOver ? null : this.devices.outgoing(kind);
      if (this.#sent[kind] === track || (track !== null && (this.#isGated || (kind === 'microphone' && this.#isQuiet)))) {
        return;
      }
      if (kind === 'microphone' && track !== null && !this.#sent.microphone) {
        this.#knownMute = muteOf(this.getState().room);
      }
      this.#sent[kind] = track;
      this.#arrived[kind] = false;
      // In the order of the presses: a quick "on, off" never ends as "on". A microphone needs no right of our server, so it does not wait
      // here: the connection has the order
      this.#sending[kind] =
        kind === 'microphone'
          ? this.#sendOne(connection, kind, track)
          : this.#sending[kind].then(() => this.#sendOne(connection, kind, track));
    });
  };

  async #sendOne(connection: RoomConnection, kind: RoomDeviceKind, track: MediaStreamTrack | null): Promise<void> {
    // A connection that broke sends nothing any more, and says nothing: what is on goes out with the next one
    const isHere = () => this.getState().connection === connection && !this.getState().isAway;
    const isWanted = () => isHere() && this.#sent[kind] === track;
    if (track !== null && !isWanted()) {
      return;
    }
    try {
      if (kind === 'camera' && track !== null) {
        // Our server gives the right to send a camera for each new place and after each stop (ROOMS_MAX_CAMERAS)
        const answer = await this.#asksForCamera(isWanted);
        if (!isHere()) {
          return;
        }
        if (!answer.ok) {
          if (isWanted()) {
            this.devices.turnOff('camera', { isChoice: false });
            this.say(answer.message);
          }
          return;
        }
        this.#hasCameraRight = true;
        if (!isWanted()) {
          // The next one in the row gives the right back, or uses it
          return;
        }
      }
      await connection.send(kind, track);
      // The client of the media server turns on what it sends
      this.devices.gate(this.#isGated);
      if (!isHere()) {
        return;
      }
      this.#arrived[kind] = track !== null;
      if (kind === 'camera' && track === null && this.#hasCameraRight && isWanted()) {
        this.#hasCameraRight = false;
        // The picture stops first, then its right is free for somebody else
        await knowiiApiClient.communities.events.room.setCamera(...this.#ids, false);
      }
    } catch {
      if (isWanted()) {
        this.devices.turnOff(kind, { keepsOpen: true, isChoice: false });
        this.say(ROOM_WORDS.notSwitched(kind, track !== null));
      }
    }
  }

  // Without an answer, the network of this person can have gone a moment before their connection says so
  async #asksForCamera(isWanted: () => boolean): Promise<ApiResult<undefined>> {
    for (let tries = 1; ; tries += 1) {
      const answer = await knowiiApiClient.communities.events.room.setCamera(...this.#ids, true);
      if (answer.ok || answer.status !== 0 || tries === TRIES || !isWanted()) {
        return answer;
      }
      await wait(SECOND);
      if (!isWanted()) {
        return answer;
      }
    }
  }

  readonly #follow = (): void => {
    const { connection } = this.getState();
    if (connection === null) {
      return;
    }
    const state = connection.getState();
    if (state.status === 'closed') {
      // Our server knows which device has the place: a new try of this one says it
      const isUnsure =
        (state.closed === 'elsewhere' && performance.now() - this.#cameInAt < OTHER_COMES_WITHIN_MS) ||
        (state.closed !== null && this.groups.isOneOfMany(state.closed));
      if (state.closed !== null && state.closed !== 'lost' && !isUnsure) {
        this.#end(state.closed);
        return;
      }
      this.#stopFollowing();
      this.#goesAway(state.closed === 'over');
      if (this.getState().isAway) {
        this.set({ kept: this.#people.map((one) => ({ ...one, camera: false, screen: false, speaking: false, weak: false })) });
        void this.#triesAfter(state.closed === 'over');
      }
      return;
    }
    this.#people = state.people;
    this.#learn(state.people.map((one) => one.cuid));
    const me = state.people.find((one) => one.isMe);
    this.screen.follow();
    this.recording.follow();
    if (state.status === 'open' && me !== undefined) {
      this.#followHand(me.hand, state.people);
    }
    ROOM_DEVICE_KINDS.forEach((kind) => {
      // Somebody of the team turned it off, or our server took the right back. The button says so too
      const isAway = state.status === 'open' && me !== undefined && this.#arrived[kind] && !me[kind];
      if (!isAway) {
        clearTimeout(this.#awayTimers[kind]);
        delete this.#awayTimers[kind];
        if (me?.[kind] && this.getState().notice === TURNED_OFF[kind]) {
          this.say(null);
        }
      } else {
        this.#awayTimers[kind] ??= setTimeout(() => {
          delete this.#awayTimers[kind];
          if (this.#arrived[kind]) {
            this.devices.turnOff(kind, { keepsOpen: true, isChoice: false });
            this.say(TURNED_OFF[kind]);
            // The moment of it, before the person turns it on again
            void this.look();
          }
        }, STAYS_AWAY_MS);
      }
    });
  };

  /**
   * @param isGroupOver The room of a small group closed. The whole session can have ended in the same second, and our server says it
   */
  async #triesAfter(isGroupOver: boolean): Promise<void> {
    const { away } = this.#return;
    if (isGroupOver) {
      await Promise.race([this.look(), wait(ASKS_MS)]);
    }
    if (this.#return.away === away) {
      void this.#return.tries();
    }
  }

  #followHand(hand: number | null, people: readonly ConnectedPerson[]): void {
    const isNew = hand !== this.#hand;
    this.#hand = hand;
    if (hand !== null) {
      const words = ROOM_WORDS.handIsUp(people.filter((one) => one.hand !== null && one.hand <= hand).length);
      if (isNew) {
        this.say(words);
      } else if (words !== this.#handWords && this.getState().notice === this.#handWords) {
        // The hand of somebody who asked first can come to this page after the own one: the line says the number that the host sees
        this.set({ notice: words });
      }
      this.#handWords = words;
    } else if (isNew) {
      this.say(this.#lowersHand ? ROOM_WORDS.handIsDown : ROOM_WORDS.handWasLowered);
    }
    if (isNew) {
      this.#lowersHand = false;
    }
  }

  /**
   * Raises the hand of this person, or lowers it. Everybody sees it when our server did it
   */
  readonly turnHand = async (isUp: boolean): Promise<void> => {
    const { step, isAway, turnsHand } = this.getState();
    if (step !== 'in' || isAway || turnsHand) {
      return;
    }
    this.#lowersHand = !isUp;
    this.set({ turnsHand: true });
    const answer = await knowiiApiClient.communities.events.room.setHand(...this.#ids, isUp);
    this.set({ turnsHand: false });
    if (!answer.ok && this.getState().step === 'in') {
      this.#lowersHand = false;
      this.say(answer.message);
    }
  };

  // Somebody whose name we do not know yet: one more look
  #learn(cuids: readonly string[]): void {
    const { named } = this.getState();
    const strangers = cuids.filter((cuid) => !named.has(cuid) && !this.#strangers.has(cuid));
    if (strangers.length > 0) {
      strangers.forEach((cuid) => this.#strangers.add(cuid));
      void this.look();
    }
  }

  /**
   * Null: the line is not true any more
   */
  readonly say = (notice: string | null): void => {
    this.set({ notice });
    this.#noticeLater();
  };

  #noticeLater(): void {
    clearTimeout(this.#noticeTimer);
    this.#noticeTimer = setTimeout(() => this.set({ notice: null }), NOTICE_MS);
  }

  // Nothing follows the devices and the connection any more
  #letGo(): RoomConnection | null {
    this.#stopFollowing();
    // The next "Join" comes after what is still on its way in
    this.#goingOut = Promise.all([this.#return.stops(), this.groups.stops()]).then(() => undefined);
    void this.#comingBack?.close();
    this.#comingBack = null;
    this.#isQuiet = false;
    this.#people = [];
    this.#hand = null;
    this.#lowersHand = false;
    this.#strangers.clear();
    clearTimeout(this.#noticeTimer);
    this.screen.letGo();
    this.devices.stop();
    this.devices.hush(false);
    this.recording.ends();
    this.line.ends();
    return this.getState().connection;
  }

  #end(back: ClosedBecause): void {
    if (this.getState().step !== 'in') {
      return;
    }
    const isNoLost = back === 'elsewhere' && this.recording.getState().isHeld;
    // Also a connection that is closed: its place in the page goes
    void this.#letGo()?.close();
    const { room } = this.getState();
    this.set({
      step: 'page',
      back: isNoLost ? 'elsewhereWithoutNo' : back,
      connection: null,
      notice: null,
      isAway: false,
      kept: null,
      // What our server said before the end is not true any more, and its next answer comes in a moment
      room:
        back === 'over' && room?.open
          ? { ...room, open: false, people: [], closes_at: null, closes_because: null, ended_at: new Date() }
          : back === 'out'
            ? null
            : room,
    });
    void this.look().then(() => {
      // A connection that only broke gives no reason. Our server knows it: the room is closed, or it is not for this person any more
      const { room, noAnswer, back: said, step } = this.getState();
      if (said === 'lost' && step === 'page' && !noAnswer && room?.open !== true) {
        this.set({ back: room === null ? 'out' : 'over' });
      }
    });
  }

  /**
   * The camera and the microphone stop first, then the connection, then our server frees the place. From the door, back to the page
   */
  readonly leave = async (): Promise<void> => {
    if (this.getState().step !== 'in') {
      this.toPage();
      return;
    }
    if (this.#isLeaving) {
      return;
    }
    this.#isLeaving = true;
    await this.#letGo()?.close();
    this.set({ step: 'page', back: 'left', connection: null, notice: null, isAway: false, kept: null });
    await knowiiApiClient.communities.events.room.leave(...this.#ids, { device: this.#device });
    void this.look();
  };

  readonly nameOf = (cuid: string): string => this.getState().named.get(cuid)?.author.name ?? ROOM_WORDS.someone;

  /**
   * For the people who run or moderate the session: our server does it first, and the picture follows the media server. Returns what the
   * person reads, also after a refusal
   */
  readonly turnOffOf = async (cuid: string, what: 'microphone' | 'screen' | 'hand'): Promise<string> => {
    const isOwnHand = what === 'hand' && this.#people.some((one) => one.isMe && one.cuid === cuid);
    this.#lowersHand ||= isOwnHand;
    const answer = await knowiiApiClient.communities.events.room.turnOff(...this.#ids, cuid, what);
    this.#lowersHand &&= answer.ok || !isOwnHand;
    return answer.ok ? ROOM_WORDS.isTurnedOff[what](this.nameOf(cuid)) : this.#whyNot(cuid, answer);
  };

  /**
   * Every hand up to this one, for the same people. Returns what the person reads
   */
  readonly lowerHands = async (until: number): Promise<string> => {
    this.#lowersHand ||= this.#hand !== null && this.#hand <= until;
    const answer = await knowiiApiClient.communities.events.room.lowerHands(...this.#ids, new Date(until));
    this.#lowersHand &&= answer.ok;
    return answer.ok ? ROOM_WORDS.handsAreDown : answer.message;
  };

  /**
   * Returns the words of a refusal
   */
  readonly removePerson = async (cuid: string): Promise<string | null> => {
    const answer = await knowiiApiClient.communities.events.room.remove(...this.#ids, cuid);
    if (answer.ok) {
      this.say(ROOM_WORDS.isRemoved(this.nameOf(cuid)));
    }
    return answer.ok ? null : this.#whyNot(cuid, answer);
  };

  // They left a moment before
  #whyNot(cuid: string, { status, isRule, message }: Extract<ApiResult<unknown>, { ok: false }>): string {
    return status === 404 && !isRule ? ROOM_WORDS.isGone(this.nameOf(cuid)) : message;
  }

  /**
   * Returns the words of a refusal
   */
  readonly endForEveryone = async (): Promise<string | null> => {
    const answer = await knowiiApiClient.communities.events.room.end(...this.#ids);
    if (!answer.ok) {
      return answer.message;
    }
    // The media server can have said it before our server answered
    this.#end('over');
    return null;
  };
}
