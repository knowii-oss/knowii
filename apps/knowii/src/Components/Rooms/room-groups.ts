import type { ApiMetadataResult, EventRoom, RoomPlace } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import type { ClosedBecause, MakesConnection, RoomConnection } from './connection';
import { GROUP_WORDS } from './group-words';
import type { RoomDevices } from './room-devices';
import type { RoomRecording } from './room-recording';
import { isElsewhere } from './room-return';
import type { RoomIds } from './room-session';
import { Watched } from './watched';

/*
 * The small groups of a session, for this person (#2049, rooms design 18.2): the room in which they are, and the way to another one.
 *
 * The new connection is open before the one of now closes. So a person is in a room at each moment, and after a try that failed they are
 * where they were. Our server says until when the groups are open, and the page goes back by itself, without a message for it.
 */

export type GroupRef = NonNullable<RoomPlace['group']>;

const SECOND = 1000;
// "This takes longer than it should."
const LATE_MS = 2.5 * SECOND;
const AGAIN_MS = [1, 2, 4, 5].map((seconds) => seconds * SECOND);
// Into a group. The way back to the session has no last try
const TRIES = 4;
// On a full computer, 30 people needed up to 16 seconds (rooms design 18.13)
const TRY_MS = 20 * SECOND;
// 30 pages do not come back at the same moment
const COMES_BACK_WITHIN_MS = 2 * SECOND;

/**
 * `group`: in whose room this person is. Null is the session, here and in `to`. `moving`: on the way, and until the end of it they are where
 * they were. `notMoved`: it did not work, and to the session the page goes on trying. `isOver`: the time is over and they are still in a
 * group, so nothing of them goes into it any more
 */
export interface RoomGroupsState {
  group: GroupRef | null;
  moving: { to: GroupRef | null; isLate: boolean } | null;
  notMoved: { to: GroupRef | null } | null;
  isOver: boolean;
}

/**
 * `connection`: null when this person is not in the room, or the page is "Connecting again" (`isAway`). `settles`: what the team turned off
 * a moment ago is off from now on. `goesOnWith`: this one is the room from now on, and the one of before closes. `id` is the name of the
 * place, for an answer about the recording. `isOver`: the time of the groups is over
 */
export interface RoomGroupsWorld {
  ids: RoomIds;
  device: string;
  makes: MakesConnection;
  devices: RoomDevices;
  recording: RoomRecording;
  connection: () => RoomConnection | null;
  isAway: () => boolean;
  settles: () => void;
  look: () => Promise<EventRoom | null>;
  says: (words: string) => void;
  goesOnWith: (connection: RoomConnection, id: string | undefined) => void;
  isOver: () => void;
  ends: (because: ClosedBecause) => void;
}

const IN_SESSION: RoomGroupsState = { group: null, moving: null, notMoved: null, isOver: false };

export class RoomGroups extends Watched<RoomGroupsState> {
  readonly #world: RoomGroupsWorld;
  // The way of now. Each one is another object
  #move: object | null = null;
  #coming: RoomConnection | null = null;
  // Given, and not used yet
  #place: RoomPlace | null = null;
  #wake: (() => void) | null = null;
  // When the groups close, by a clock of the page that nobody can set. Null: none are open
  #endsAt: number | null = null;
  #endTimer: ReturnType<typeof setTimeout> | undefined;
  // The camera was on in the session, before the group
  #hadCamera = false;
  // Pressed while the page is "Connecting again". Undefined: nothing was
  #pressed: GroupRef | null | undefined;

  constructor(world: RoomGroupsWorld) {
    super(IN_SESSION);
    this.#world = world;
  }

  readonly msLeft = (): number => (this.#endsAt === null ? 0 : Math.max(0, this.#endsAt - performance.now()));

  readonly hears = ({ groups, people }: Pick<EventRoom, 'groups' | 'people'>): void => {
    const { group } = this.getState();
    if (groups !== undefined && group !== null && ![groups.yours, ...(groups.all ?? [])].some((one) => one?.id === group.id)) {
      // Another round is open since: the time of this group is over
      this.#endsAt = performance.now();
    } else if (groups !== undefined) {
      this.#endsAt = performance.now() + groups.closes_at.getTime() - groups.now.getTime();
    } else if (people !== null) {
      this.#endsAt = null;
    }
    this.#waitsForEnd();
  };

  #waitsForEnd(): void {
    const { group, moving, notMoved, isOver } = this.getState();
    if (isOver) {
      // It is on its way back
      return;
    }
    clearTimeout(this.#endTimer);
    if (group !== null || moving?.to || notMoved?.to) {
      this.#endTimer = setTimeout(this.#ends, this.msLeft());
    }
  }

  readonly #ends = (): void => {
    const { group, moving } = this.getState();
    if (group !== null) {
      if (moving?.to) {
        void this.#stopsWay();
      }
      this.set({ isOver: true, moving: moving?.to ? null : moving });
      this.#turnsOff('microphone');
      this.#world.isOver();
      this.#endTimer = setTimeout(() => void this.goTo(null), Math.random() * COMES_BACK_WITHIN_MS);
      return;
    }
    void this.#stopsWay();
    this.set({ moving: null, notMoved: null });
    if (moving?.to) {
      this.#world.says(GROUP_WORDS.notGone(moving.to));
    }
  };

  readonly goTo = async (to: GroupRef | null): Promise<void> => {
    const { group, moving } = this.getState();
    if (moving !== null || to?.id === group?.id) {
      return;
    }
    if (this.#world.connection() === null) {
      if (this.#world.isAway()) {
        this.#pressed = to;
        this.set({ moving: { to, isLate: false }, notMoved: null });
        this.#waitsForEnd();
      }
      return;
    }
    if (group === null) {
      this.#hadCamera = this.#world.devices.getState().camera.on;
    }
    const move = {};
    this.#move = move;
    const isOn = () => this.#move === move;
    this.set({ moving: { to, isLate: false }, notMoved: null });
    this.#waitsForEnd();
    const timer = setTimeout(() => isOn() && this.set({ moving: { to, isLate: true } }), LATE_MS);
    for (let count = 1; isOn(); count += 1) {
      const canWork = await this.#tries(to, isOn);
      if (isOn() && to !== null && (!canWork || count === TRIES)) {
        if (this.msLeft() === 0) {
          this.#ends();
        } else {
          void this.#stopsWay();
          this.set({ moving: null, notMoved: { to } });
        }
      } else if (isOn()) {
        this.set({ notMoved: to === null ? { to } : null });
        await this.#waits(AGAIN_MS[Math.min(count, AGAIN_MS.length) - 1] ?? SECOND);
      }
    }
    clearTimeout(timer);
  };

  // "Try again": the next try is now
  readonly triesAgain = (): void => {
    const { notMoved } = this.getState();
    if (this.#wake !== null) {
      this.#wake();
    } else if (notMoved !== null) {
      void this.goTo(notMoved.to);
    }
  };

  #waits(ms: number): Promise<void> {
    return new Promise((done) => {
      const goesOn = () => {
        clearTimeout(timer);
        this.#wake = null;
        done();
      };
      const timer = setTimeout(goesOn, ms);
      this.#wake = goesOn;
    });
  }

  // Returns whether another try can work
  async #tries(to: GroupRef | null, isOn: () => boolean): Promise<boolean> {
    let isLong = false;
    let timer: ReturnType<typeof setTimeout> | undefined;
    const canWork = await Promise.race([
      this.#goesIn(to, () => isOn() && !isLong).catch(() => true),
      new Promise<boolean>((done) => {
        timer = setTimeout(() => done((isLong = true)), TRY_MS);
      }),
    ]);
    clearTimeout(timer);
    // It is out before the next one comes in: the media server has one connection for each person in a room
    await this.#closes();
    return canWork;
  }

  async #goesIn(to: GroupRef | null, goesOn: () => boolean): Promise<boolean> {
    const connection = await this.#world.makes();
    if (!goesOn()) {
      return true;
    }
    this.#coming = connection;
    // As near to the press as it can be: a phone gives sound to a press only
    void connection.unlockSound();
    const place = await knowiiApiClient.communities.events.room.join(...this.#world.ids, {
      device: this.#world.device,
      group: to?.id ?? null,
      // By itself, a page never takes the place of another device of this person
      ...(to === null ? { again: true as const } : {}),
      ...this.#world.recording.answer(),
    });
    if (!goesOn()) {
      this.#givesBack(place.ok ? place.data : null);
    } else if (!place.ok) {
      return this.#isRefused(place, to);
    } else {
      this.#place = place.data;
      await connection.connect(place.data);
      if (goesOn()) {
        this.#move = this.#coming = this.#place = null;
        this.#world.settles();
        const words = this.isIn(to);
        this.#world.goesOnWith(connection, place.data.id);
        if (words !== null) {
          this.#world.says(words);
        }
        void this.#world.look();
      }
    }
    return true;
  }

  async #isRefused(place: Extract<ApiMetadataResult<RoomPlace>, { ok: false }>, to: GroupRef | null): Promise<boolean> {
    if (isElsewhere(place)) {
      this.#world.ends('elsewhere');
    } else if (place.status === 404) {
      this.#world.ends('out');
    } else if (to !== null && (place.status === 409 || place.status === 422)) {
      // The groups can be closed since a moment
      await this.#world.look();
      return this.msLeft() > 0;
    }
    return true;
  }

  /**
   * This person is in this room now, also after a lost connection and from the door. Returns what they read. Null: nothing changed
   */
  readonly isIn = (to: GroupRef | null): string | null => {
    const { group } = this.getState();
    const isNew = to?.id !== group?.id;
    const { camera } = this.#world.devices.getState();
    if (isNew && to === null) {
      this.#turnsOff('microphone');
      if (!this.#hadCamera) {
        // A picture that was for some people is not for all of them
        this.#turnsOff('camera');
      }
    } else if (isNew && group === null && this.#world.connection() !== null) {
      this.#hadCamera = camera.on;
    }
    this.set({ group: to, moving: null, notMoved: null, isOver: false });
    this.#waitsForEnd();
    if (!isNew) {
      return null;
    }
    return to === null ? GROUP_WORDS.isBack : GROUP_WORDS.inGroup(to, this.#world.devices.getState().microphone.on);
  };

  /**
   * At the door, this person chose what goes into the group, and it closed meanwhile: not for everybody in the session. Returns what they read
   */
  readonly isInstead = (): string => {
    this.#turnsOff('microphone');
    this.#turnsOff('camera');
    return GROUP_WORDS.isBack;
  };

  /**
   * They are connected again: what they pressed meanwhile comes now
   */
  readonly isConnected = (): void => {
    const to = this.#pressed;
    this.#pressed = undefined;
    if (to !== undefined) {
      void this.goTo(to);
    }
  };

  #turnsOff(kind: 'microphone' | 'camera'): void {
    const { on, asking } = this.#world.devices.getState()[kind];
    if (on || asking) {
      this.#world.devices.turnOff(kind, { keepsOpen: true, isChoice: false });
    }
  }

  /**
   * A room closed for this person, and the session goes on: the time of the group is over, or they came in with another device. Our server
   * knows which
   */
  readonly isOneOfMany = (closed: ClosedBecause): boolean => {
    const { group, moving } = this.getState();
    return (closed === 'over' && group !== null) || (closed === 'out' && (group !== null || moving !== null || this.#endsAt !== null));
  };

  /**
   * The connection of now is gone: the way to another room ends with it, and our server says where this person comes back
   *
   * @param isBack The room of the group is over: they go back to the session
   */
  readonly breaks = (isBack: boolean): void => {
    void this.#stopsWay();
    this.set({ moving: isBack ? { to: null, isLate: false } : null, notMoved: null });
  };

  readonly stops = (): Promise<void> => {
    clearTimeout(this.#endTimer);
    this.#endsAt = null;
    this.#hadCamera = false;
    const isStopped = this.#stopsWay();
    this.set(IN_SESSION);
    return isStopped;
  };

  async #stopsWay(): Promise<void> {
    this.#move = null;
    this.#pressed = undefined;
    this.#wake?.();
    // The next way can have a place of its own before this connection is closed
    const place = this.#place;
    this.#place = null;
    await this.#closes();
    this.#givesBack(place);
  }

  async #closes(): Promise<void> {
    const coming = this.#coming;
    this.#coming = null;
    await coming?.close().catch(() => undefined);
  }

  #givesBack(place: RoomPlace | null): void {
    if (place !== null) {
      const { expires_at } = place;
      void knowiiApiClient.communities.events.room.giveBack(...this.#world.ids, { expires_at });
    }
  }
}
