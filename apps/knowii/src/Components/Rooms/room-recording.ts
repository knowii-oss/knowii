import { z } from 'zod';
import type { ApiMetadataResult, EventRoom, RecordingNotice, RoomRecording as RecordingOfRoom } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import type { RoomConnection } from './connection';
import type { RoomIds } from './room-session';
import { ROOM_WORDS } from './room-words';
import { Watched } from './watched';

/*
 * The recording of a live room, for this person (#1939, ADR 0095 and 0101): whether one runs, what they said about it, and what this page
 * does about it. Only our server decides who is stored. This page adds one rule: after "Stop recording me", nothing of this person goes out
 * until our server said that the recorder does not store them any more.
 */

const SECOND = 1000;
// WARNING: aligned with Recordings::COUNTDOWN_SECONDS
export const COUNTDOWN_SECONDS = 5;
// Until then, the page says nothing about an answer that is on its way
const SAYS_AFTER_MS = 3 * SECOND;
// How long everybody reads that the recording stopped
const STOPPED_FOR_MS = 8 * SECOND;
const AGAIN_MS = [1, 2, 3, 5].map((seconds) => seconds * SECOND);
// The browser drew the page without the pictures. A hidden page draws nothing, and waits no longer than this
const DRAWS_WITHIN_MS = 300;

/**
 * What our server writes on the room for everybody in it (Recordings::markOf). That it stops is in the answer of our server only: until the
 * recorder stopped, the room says "Recorded"
 */
const markSchema = z.object({ recording: z.object({ id: z.string(), state: z.enum(['starting', 'running']) }) });
export type RecordingMark = z.infer<typeof markSchema>['recording'];

export function markOf(text: string): RecordingMark | null {
  try {
    return markSchema.parse(JSON.parse(text)).recording;
  } catch {
    // "", or something that is not ours
    return null;
  }
}

/**
 * What everybody reads in the place of the mark while nothing runs: `yet`: a replay is planned, and a person can record. `now`: this event was
 * recorded, and it is not at the moment. `not`: the team said "Not this time", or nobody can record. Null: nobody speaks of a recording
 */
export type NoMark = 'yet' | 'now' | 'not';

type Seen = Pick<RoomRecordingState, 'mark' | 'hasRun' | 'over'>;

// Our server can know of a recording before its mark is here. A mark goes only when nothing is stored any more, and our server says it later
const runs = ({ mark, over }: Seen, { id, state }: RecordingOfRoom): boolean =>
  mark !== null || (id !== over && (state === 'starting' || state === 'running'));

export function noMarkOf(seen: Seen, room: EventRoom | null): NoMark | null {
  const now = room?.recording;
  // Nobody can record while small groups are open (#2049), and nothing of a group is recorded
  if (now === undefined || room?.groups !== undefined || runs(seen, now)) {
    return null;
  }
  if (seen.hasRun || now.began || now.began_before) {
    return 'now';
  }
  return !now.is_planned ? null : now.is_skipped || !now.can_start ? 'not' : 'yet';
}

/**
 * A replay is planned, and nothing of this session was recorded. A recording of an earlier session, for example a test, changes nothing of it
 */
export function isMissing(seen: Seen, room: EventRoom | null): boolean {
  const now = room?.recording;
  return now !== undefined && now.is_planned && !now.is_skipped && !now.began && !seen.hasRun && !runs(seen, now);
}

export interface RoomRecordingState {
  /**
   * The recording of now. Null: nothing is recorded
   */
  mark: RecordingMark | null;
  /**
   * A recording ran while this person was there. Our server says it too, a moment after the mark went
   */
  hasRun: boolean;
  /**
   * The last recording whose mark went
   */
  over: string | null;
  /**
   * The session whose reminder this person got: it is there again when they come back to it
   */
  remindedOf: string | null;
  /**
   * When the countdown ends (milliseconds). Null: none runs
   */
  beginsAt: number | null;
  /**
   * What this person said for the place that they have. Null: they did not answer, and a person who did not answer is not stored
   */
  said: boolean | null;
  /**
   * `yes` and `no`: the answer is on its way
   */
  step: 'still' | 'yes' | 'no';
  /**
   * The answer needs longer than it should, and the page asks again by itself
   */
  isLate: boolean;
  /**
   * This person took back a yes. Until our server confirmed it, nothing of them goes out
   */
  isHeld: boolean;
  /**
   * The question is on the screen
   */
  isAsked: boolean;
  /**
   * This person shares a screen that can be in the recording: the pictures of the others are closed
   */
  isCovered: boolean;
  /**
   * The recording stopped a moment ago. `out`: this person had read that we could not take them out of it yet, and now they are. It
   * stays until they close it. Null: nothing to say
   */
  ended: 'stopped' | 'out' | null;
  /**
   * Somebody who runs the event took this person out of the recording (#1941). It stays until they close it, or say yes again
   */
  isTakenOut: boolean;
  /**
   * "Record", "Stop recording" or "Not this time" is on its way. Null: none of them
   */
  pressed: 'record' | 'stop' | 'skip' | null;
}

export interface RoomRecordingWorld {
  ids: RoomIds;
  /**
   * Null while the page is "Connecting again"
   */
  connection: () => RoomConnection | null;
  room: () => EventRoom | null;
  look: () => Promise<EventRoom | null>;
  says: (words: string | null) => void;
  /**
   * Closed: silence and a black picture, whatever this person turns on. Open: what waited goes out
   */
  gate: (isClosed: boolean) => void;
  /**
   * This person shares a screen, or chooses one now
   */
  shares: () => { isTab: boolean } | null;
}

export type RecordingAnswer = { recorded: true; notice_version: string } | { recorded: false };

const NOTHING: RoomRecordingState = {
  mark: null,
  hasRun: false,
  over: null,
  remindedOf: null,
  beginsAt: null,
  said: null,
  step: 'still',
  isLate: false,
  isHeld: false,
  isAsked: false,
  isCovered: false,
  ended: null,
  isTakenOut: false,
  pressed: null,
};

const wait = (ms: number): Promise<void> => new Promise((done) => setTimeout(done, ms));

const isDrawn = (): Promise<unknown> =>
  // Twice: the first one comes before the picture without them
  Promise.race([new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))), wait(DRAWS_WITHIN_MS)]);

/**
 * Our server wants an answer first, or a yes to the words of today (409, `metadata.notice_version`)
 */
export const wantsAnswer = ({
  status,
  metadata,
}: Pick<Extract<ApiMetadataResult<unknown>, { ok: false }>, 'status' | 'metadata'>): boolean =>
  status === 409 && typeof metadata === 'object' && metadata !== null && 'notice_version' in metadata;

export class RoomRecording extends Watched<RoomRecordingState> {
  readonly #world: RoomRecordingWorld;
  // The name of the place of this person, and how many answers it gave
  #place: string | null = null;
  #number = 0;
  // Each answer begins a new turn: what is still on its way belongs to the turn of before
  #turn = 0;
  // Our server can have a yes of this person
  #canBeIn = false;
  #isClosed = false;
  #opens: (() => void)[] = [];
  // A recording ran while our server had a yes of this person, or can have had one
  #wasIn = false;
  // They read "We could not take you out of the recording yet" about the last recording, and said no yes after it
  #wasLate = false;
  #endedTimer: ReturnType<typeof setTimeout> | undefined;
  // The version of the notice that this person said yes to
  #version = '';
  // The no that is on its way is not a word of this person: they are asked again after it
  #asksAfter = false;
  // What our server wrote on the room, as this page read it last
  #text = '';

  constructor(world: RoomRecordingWorld) {
    super(NOTHING);
    this.#world = world;
  }

  /**
   * What this person reads before they say yes. Null: this instance records nothing
   */
  readonly notice = (): RecordingNotice | null => this.#world.room()?.recording?.notice ?? null;

  /**
   * At the door: this session is recorded, or the event says that it will be, and the team did not say "Not this time". The answer comes
   * before the person goes in
   */
  readonly isAskedAtDoor = (): boolean => {
    const recording = this.#world.room()?.recording;
    return recording !== undefined && (recording.state !== null || (recording.is_planned && !recording.is_skipped));
  };

  /**
   * Null too while the page is "Connecting again": a recording can begin meanwhile, and the mark does not arrive
   */
  readonly noMark = (): NoMark | null => (this.#world.connection() === null ? null : noMarkOf(this.getState(), this.#world.room()));

  readonly reminds = (session: string): void => this.set({ remindedOf: session });

  /**
   * The answer that a new place begins with. Nothing: this person said nothing, and is not in the recording
   */
  readonly answer = (): RecordingAnswer | Record<string, never> => {
    if (this.notice() === null || (this.getState().said === null && this.getState().step !== 'no')) {
      return {};
    }
    return this.#isYes() ? { recorded: true, notice_version: this.#version } : { recorded: false };
  };

  /**
   * At the door, with the press that goes in. Null: nothing was asked
   */
  readonly saysAtDoor = (said: boolean | null): void => {
    this.#version = this.notice()?.version ?? '';
    this.set({ said });
  };

  /**
   * Our server gave a place. The answers of the one before do not count for it
   */
  readonly takesPlace = (place: string | undefined): void => {
    this.#turn += 1;
    this.#place = place ?? null;
    this.#number = 0;
    this.#canBeIn = this.#isYes();
  };

  /**
   * What our server says about the answer is about this place. Another device of this person can have one too
   */
  readonly place = (): string | undefined => this.#place ?? undefined;

  // A yes that this person is taking back is none
  readonly #isYes = (): boolean => this.getState().said === true && this.getState().step !== 'no';

  /**
   * This person is in the room, for the first time or again. Our server hears the answer once more: it is sooner than the media server
   */
  readonly connected = (): void => {
    this.follow();
    const { step, said, mark } = this.getState();
    if (this.#isClosed || step === 'no') {
      void this.#sends(false);
    } else if (step === 'yes' || (said === true && mark !== null)) {
      void this.#sends(true);
    }
  };

  /**
   * The connection says what our server wrote on the room
   */
  readonly follow = (): void => {
    const connection = this.#world.connection();
    if (connection === null) {
      return;
    }
    const text = connection.getState().mark;
    const mark = markOf(text);
    const { mark: before, said, step } = this.getState();
    const isNewText = text !== this.#text;
    this.#text = text;
    if (mark?.id === before?.id && mark?.state === before?.state) {
      if (isNewText) {
        // No recording, and another word about it: "Not this time"
        void this.#world.look();
      }
      return;
    }
    const isNew = mark !== null && mark.id !== before?.id;
    this.set({
      mark,
      hasRun: this.getState().hasRun || mark?.state === 'running',
      ...(mark === null && before !== null ? { over: before.id } : {}),
      beginsAt: mark?.state === 'starting' ? (isNew ? Date.now() + COUNTDOWN_SECONDS * SECOND : this.getState().beginsAt) : null,
      ...(isNew ? { isAsked: said === null && step === 'still' } : mark === null ? { isAsked: false } : {}),
    });
    this.#notesIn();
    if (mark === null && before?.state === 'running') {
      this.#stopped();
    } else if (isNew) {
      this.#wasLate = false;
      this.readsEnd();
    }
    this.#covers();
    if (isNew && said === true && !this.#isClosed && this.#world.shares() !== null) {
      // A screen needs a word of its own for each recording
      void this.#sends(true);
    }
    // Who started it, and what the people who run the room read
    void this.#world.look();
  };

  /**
   * Before a question to our server. Null: an answer of this person is on its way, so what our server says about it can be older
   */
  readonly asks = (): number | null => (this.getState().step === 'still' ? this.#turn : null);

  /**
   * What our server knows of the answer, for the question of `asks`. It can count a yes no more: this person said no at the door of
   * another device, the people who run the event took them out (#1941), the words changed, or our server lost it. The recorder can have the list of before for some time, so the page asks our
   * server to take them out first. Then it asks them again
   */
  readonly hears = (answer: boolean | null | undefined, asked: number | null): void => {
    const { said, mark } = this.getState();
    if (answer === undefined || answer === true || said !== true || asked !== this.#turn || this.#world.connection() === null) {
      return;
    }
    if (mark !== null) {
      this.#losesYes();
      return;
    }
    const isTakenOut = this.#isTakenOut();
    this.set({ said: isTakenOut ? false : null, isTakenOut });
    void this.#covers();
  };

  readonly #isTakenOut = (): boolean => this.#world.room()?.recording?.taken_out_by_team === true;

  /**
   * A yes that counts no more. "Recorded, not you" is true only after our server confirmed it
   */
  #losesYes(): void {
    // Whoever was taken out reads why, and is not asked the same question again
    const isTakenOut = this.#isTakenOut();
    this.#asksAfter = !isTakenOut;
    this.set({ isTakenOut });
    this.#notesIn();
    void this.#sends(false);
  }

  /**
   * "Be in the recording"
   */
  readonly yes = (): void => {
    if (this.#isClosed) {
      return;
    }
    this.#version = this.notice()?.version ?? '';
    this.#asksAfter = false;
    this.#wasLate = false;
    this.set({ isAsked: false, isTakenOut: false });
    void this.#sends(true, true);
  };

  /**
   * "Stop recording me", and "Stay without being recorded". After a yes, nothing of this person goes out before the answer
   */
  readonly no = (): void => {
    this.#notesIn();
    this.#asksAfter = false;
    this.set({ isAsked: false });
    if (this.#canBeIn && !this.#isClosed) {
      this.#gate(true);
      // "The recording stopped" stays until our server has this answer: "We could not take you out" is not true after it
      clearTimeout(this.#endedTimer);
    }
    void this.#sends(false);
  };

  /**
   * The recorder does not say yet that it stopped. Until then, the room says "Recorded", and nobody can press "Stop recording" again
   */
  readonly stops = (): boolean => {
    const { mark, pressed } = this.getState();
    const now = this.#world.room()?.recording;
    return mark !== null && (pressed === 'stop' || (now?.state === 'stopping' && now.id === mark.id));
  };

  /**
   * The question is closed without a button. That is no answer
   */
  readonly later = (): void => this.set({ isAsked: false });

  readonly ask = (): void => this.set({ isAsked: true });

  /**
   * Nobody has to read any more that the recording stopped
   */
  readonly readsEnd = (): void => {
    clearTimeout(this.#endedTimer);
    this.set({ ended: null });
  };

  readonly readsTakenOut = (): void => this.set({ isTakenOut: false });

  /**
   * Before a shared screen goes out: it waits for the gate, and the pictures of the others are closed when the recording can hold it
   */
  readonly coversFirst = async (): Promise<void> => {
    if (this.#isClosed) {
      await new Promise<void>((done) => this.#opens.push(done));
    }
    await this.#covers();
  };

  /**
   * The step of the shared screen changed: the pictures of the others come back by themselves
   */
  readonly screenSteps = (): void => void this.#covers();

  /**
   * The shared screen of this person is out, or shows something else
   */
  readonly screenChanged = (): void => {
    const { said, mark, step } = this.getState();
    if (said === true && step !== 'no' && mark !== null && this.#world.shares() !== null) {
      void this.#sends(true);
    }
  };

  /**
   * "Record". Returns the words of a refusal
   */
  readonly start = (): Promise<string | null> => this.#press('record', knowiiApiClient.communities.events.room.startRecording);

  readonly stop = (): Promise<string | null> => this.#press('stop', knowiiApiClient.communities.events.room.stopRecording);

  /**
   * "Not this time", for the whole team
   */
  readonly skip = (): Promise<string | null> => this.#press('skip', knowiiApiClient.communities.events.room.skipRecording);

  /**
   * The session is over for this person. Nothing of them goes out any more, so nothing waits
   */
  readonly ends = (): void => {
    this.#turn += 1;
    this.#place = null;
    this.#canBeIn = false;
    this.#wasIn = false;
    this.#wasLate = false;
    this.#asksAfter = false;
    this.#text = '';
    clearTimeout(this.#endedTimer);
    if (this.#isClosed) {
      this.#gate(false);
    }
    this.set({ ...NOTHING, remindedOf: this.getState().remindedOf });
  };

  async #press(
    pressed: 'record' | 'stop' | 'skip',
    call: (...ids: RoomIds) => Promise<{ ok: true } | { ok: false; message: string }>,
  ): Promise<string | null> {
    if (this.getState().pressed !== null) {
      return null;
    }
    this.set({ pressed });
    const answer = await call(...this.#world.ids);
    this.set({ pressed: null });
    void this.#world.look();
    return answer.ok ? null : answer.message;
  }

  #gate(isClosed: boolean): void {
    this.#isClosed = isClosed;
    this.set({ isHeld: isClosed });
    this.#world.gate(isClosed);
    if (isClosed) {
      // "You are in the recording." is not true any more
      this.#world.says(null);
    } else {
      this.#opens.splice(0).forEach((opens) => opens());
    }
  }

  /**
   * The pictures come back by themselves
   */
  #covers(): Promise<unknown> {
    const { said, step, mark, isCovered } = this.getState();
    const covers = mark !== null && (said === true || step === 'yes') && this.#world.shares() !== null;
    if (covers !== isCovered) {
      this.set({ isCovered: covers });
    }
    return covers ? isDrawn() : Promise.resolve();
  }

  /**
   * Null: no screen of this person may be stored
   */
  #screen(): { recording: string; track: string; sound: string | null } | null {
    const { mark } = this.getState();
    const shares = this.#world.shares();
    const connection = this.#world.connection();
    const track = connection?.trackId('screen') ?? null;
    // The sound of a window or of the whole computer holds the voices of the others
    return mark === null || shares === null || track === null
      ? null
      : { recording: mark.id, track, sound: shares.isTab ? (connection?.trackId('screen-sound') ?? null) : null };
  }

  /**
   * Until our server took it: the newest answer of this place counts. While the page is "Connecting again" it waits for the next place
   */
  async #sends(recorded: boolean, isPressed = false): Promise<void> {
    const turn = (this.#turn += 1);
    // The page repeats a yes by itself. It never comes after a no that this person said on another device
    const isAgain = recorded && !isPressed && this.getState().said === true;
    const isNow = () => turn === this.#turn;
    this.set({ step: recorded ? 'yes' : 'no', isLate: false });
    const isLate = () => {
      this.#wasLate ||= this.#isClosed;
      this.set({ isLate: true });
    };
    const timer = setTimeout(() => isNow() && isLate(), SAYS_AFTER_MS);
    try {
      for (let count = 0; isNow(); count += 1) {
        await this.#covers();
        const place = this.#place;
        if (!isNow() || place === null || this.#world.connection() === null) {
          return;
        }
        const screen = recorded ? this.#screen() : null;
        this.#canBeIn ||= recorded;
        this.#number += 1;
        const answer = await knowiiApiClient.communities.events.room.answer(...this.#world.ids, {
          place,
          number: this.#number,
          recorded,
          ...(recorded ? { notice_version: this.#version } : {}),
          ...(isAgain ? { again: true } : {}),
          ...(screen === null ? {} : { screen }),
        });
        if (!isNow()) {
          return;
        }
        if (answer.ok) {
          this.#isTaken(recorded);
          return;
        }
        if (recorded && wantsAnswer(answer)) {
          // The words changed, or the yes to repeat counts no more: this person is asked first
          await this.#world.look();
          if (isNow() && this.getState().mark !== null && (this.getState().said === true || count > 0)) {
            // The yes to the words of before can be in the list of the recorder
            this.#losesYes();
          } else if (isNow()) {
            this.set({ said: null, step: 'still', isLate: false, isAsked: this.getState().mark !== null });
          }
          return;
        }
        if (recorded && [400, 401, 403, 404, 422].includes(answer.status)) {
          // It does not get better by itself
          if (count > 0) {
            // A try before this one can have arrived, and nobody knows it: this person is out only after a word of our server
            this.no();
            return;
          }
          this.set({ step: 'still', isLate: false });
          void this.#covers();
          this.#world.says(answer.message);
          return;
        }
        isLate();
        await wait(AGAIN_MS[Math.min(count, AGAIN_MS.length - 1)] ?? SECOND);
      }
    } finally {
      clearTimeout(timer);
    }
  }

  /**
   * The mark went: nothing is stored any more. While nothing of this person goes out, the line stays
   */
  #stopped(): void {
    clearTimeout(this.#endedTimer);
    const isOut = this.#wasLate && this.#wasIn && !this.#isClosed;
    this.set({ ended: isOut ? 'out' : 'stopped' });
    if (isOut) {
      // The line says it all
      this.#world.says(null);
    } else if (!this.#isClosed) {
      this.#endedTimer = setTimeout(this.readsEnd, STOPPED_FOR_MS);
    }
  }

  #notesIn(): void {
    const { said, step, mark } = this.getState();
    this.#wasIn ||= (said === true || step === 'yes') && mark?.state === 'running';
  }

  #isTaken(recorded: boolean): void {
    const { said, mark } = this.getState();
    if (!recorded && this.#asksAfter) {
      this.#asksAfter = false;
      this.#canBeIn = false;
      this.set({ said: null, step: 'still', isLate: false, isAsked: mark !== null });
      // "You are in the recording." is not true any more
      this.#world.says(null);
      void this.#covers();
      return;
    }
    this.set({ said: recorded, step: 'still', isLate: false });
    this.#notesIn();
    void this.#covers();
    this.#canBeIn = recorded;
    if (!recorded && this.#isClosed) {
      this.#gate(false);
      if (this.getState().ended !== null) {
        this.#stopped();
      }
      if (this.getState().ended === 'out') {
        return;
      }
      this.#world.says(this.#wasIn ? ROOM_WORDS.notRecordedAnyMore : ROOM_WORDS.willNotBeIn);
    } else if (recorded && said !== true) {
      this.#world.says(mark === null ? ROOM_WORDS.saidYes : ROOM_WORDS.isIn);
    }
    if (mark !== null) {
      // The people who run the room read whether somebody is in it
      void this.#world.look();
    }
  }
}
