import { vi } from 'vitest';
import type { ApiResult, ChatMessage, EventRoom, RoomPerson, RoomRecording } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import type { MakesConnection } from '@/Components/Rooms/connection';
import type { GroupRef } from '@/Components/Rooms/room-groups';
import { FalseConnection, FalseMediaServer } from './false-room';
import { EVENT_START } from './events';
import { falseTrack } from './false-devices';

export const ROOM_IDS = ['c1', 's1', 'e1'] as const;

const NAMES: Record<string, string> = { u1: 'Ada Lovelace', u2: 'Ben Host', u3: 'Cem Aksoy', u4: 'Dana Ruiz', u5: 'Eli Stone' };

export const roomPerson = (cuid: string, changes: Partial<RoomPerson> = {}): RoomPerson => {
  const name = NAMES[cuid] ?? `Person ${cuid}`;
  return {
    author: { cuid, name, username: cuid, avatar_url: null },
    runs_room: cuid === 'u2',
    microphone: false,
    camera: false,
    screen: false,
    hand_raised_at: null,
    ...changes,
  };
};

export const refused = (status: number, message = 'No.', more = {}): Extract<ApiResult<never>, { ok: false }> =>
  ({ ok: false, status, message, errors: {}, ...more }) as Extract<ApiResult<never>, { ok: false }>;
/**
 * What the plan of the community does not give (#1910). The way to the plans is for the owner and the admins
 */
export const refusedByPlan = (message: string, planUrl?: string): Extract<ApiResult<never>, { ok: false }> => ({
  ...refused(403, message),
  isRule: true,
  isOfPlan: true,
  ...(planUrl === undefined ? {} : { planUrl }),
});
const worked = <T>(data: T): ApiResult<T> => ({ ok: true, data }) as ApiResult<T>;

export const RECORDING_NOTICE = {
  version: '1-30',
  title: 'This session is recorded:',
  what: 'the voices, cameras and shared screens of the people who say yes.',
  texts: ['Why: so that members who could not come can watch it.', 'You can stop at any time.'],
  no: 'If you say no, the recording leaves you out.',
};

const NO_RECORDING: RoomRecording = {
  id: null,
  state: null,
  started_by: null,
  is_planned: false,
  is_skipped: false,
  began: false,
  began_before: false,
  can_start: true,
  notice: RECORDING_NOTICE,
  your_answer: null,
  taken_out_by_team: false,
};

type FalseGroup = GroupRef & { room: string; people: string[] };

type RoomCalls = typeof knowiiApiClient.communities.events.room;
export type GivenAnswer = Parameters<RoomCalls['answer']>[3];

/**
 * The part of our server that a live room asks, over a media server in memory. The reader is Ada (`u1`), Ben (`u2`) hosts
 */
export class FalseRoomApi {
  readonly media = new FalseMediaServer();
  readonly made: FalseConnection[] = [];
  readonly others = new Map<string, FalseConnection>();
  name = '';
  /**
   * What GET /room says beside who is there
   */
  room: Partial<EventRoom> = {};
  /**
   * The next answers of these calls, before the real ones
   */
  next: Partial<
    Record<
      | 'get'
      | 'open'
      | 'end'
      | 'join'
      | 'setCamera'
      | 'setScreen'
      | 'setHand'
      | 'lowerHands'
      | 'turnOff'
      | 'remove'
      | 'leave'
      | 'giveBack'
      | 'answer'
      | 'startRecording'
      | 'stopRecording'
      | 'skipRecording',
      ApiResult<never>[]
    >
  > = {};
  /**
   * The people whom the reader can remove, when they can moderate
   */
  removable: string[] = [];
  isAnswering = true;
  /**
   * The accounts that hold a place and are not in the room with it
   */
  readonly placed = new Set<string>();
  /**
   * Nothing gets through to our server
   */
  isOffline = false;
  /**
   * The device of the reader that got the last place
   */
  device: string | null = null;
  /**
   * What the reader said about the recording, and what each place began with
   */
  readonly answers: GivenAnswer[] = [];
  readonly joins: Parameters<RoomCalls['join']>[3][] = [];
  /**
   * What our server counts for the place of now (`your_answer`). Null: nothing, also after it lost the answer
   */
  counts: boolean | null = null;
  /**
   * The place that the last question about the room came from
   */
  asksFrom: string | undefined;
  /**
   * The recorder does not answer to a stop
   */
  isRecorderSilent = false;
  /**
   * An answer is on its way until this is done
   */
  answersAfter: Promise<void> = Promise.resolve();
  // The open round of small groups (#2048), as our server has it
  round: { id: string; closesAt: number; groups: FalseGroup[] } | null = null;
  // How far the clock of our server is from the one of the page
  clockIsOff = 0;
  #rounds = 0;
  // The rooms of the places of the reader, the last one at the end, and when they asked to go to another one
  #rooms: string[] = [];
  #moves: number[] = [];
  // The end of the last place
  #expiresAt = new Date(0);
  /**
   * The next connections are on their way until this is done
   */
  connectsAfter: Promise<void> = Promise.resolve();

  readonly makes: MakesConnection = async () => {
    const connection = new FalseConnection(this.media);
    connection.waits = this.connectsAfter;
    this.made.push(connection);
    return connection;
  };

  get connection(): FalseConnection {
    const connection = this.made.at(-1);
    if (connection === undefined) {
      throw new Error('Nobody joined');
    }
    return connection;
  }

  /**
   * The first messages of the chat of the session (#1935)
   */
  messages: ChatMessage[] = [];

  openRoom(): void {
    this.name = this.media.openRoom();
    this.room = { ...this.room, ended_at: null, ended_because: null };
  }

  closeRoom(because: EventRoom['ended_because'] = 'host', at = new Date()): void {
    const { name } = this;
    this.name = '';
    this.room = { ...this.room, ended_at: at, ended_because: because };
    this.media.endRoom(name);
  }

  // A round: who belongs to each group
  opensGroups(people: string[][], minutes = 10): FalseGroup[] {
    const id = `round${(this.#rounds += 1)}`;
    const groups = people.map((all, at) => ({ id: `${id}g${at + 1}`, number: at + 1, room: this.media.openRoom(), people: all }));
    this.round = { id, closesAt: Date.now() + minutes * 60_000, groups };
    return groups;
  }

  // As RoomRounds: no place leads into a group any more, and its room ends 15 seconds later
  closesGroups(after = 15_000): void {
    const rooms = this.round?.groups ?? [];
    this.round = null;
    setTimeout(() => rooms.forEach(({ room }) => this.media.endRoom(room)), after);
  }

  #openRound(): typeof this.round {
    if (this.round !== null && Date.now() >= this.round.closesAt) {
      this.closesGroups(Math.max(0, this.round.closesAt + 15_000 - Date.now()));
    }
    return this.round;
  }

  // The newest room in which this person is. Without one: the session
  roomOf(cuid: string): string {
    const rooms = [this.name, ...(this.round?.groups ?? []).map(({ room }) => room)].filter((room) =>
      this.media.people(room).includes(cuid),
    );
    return (cuid === 'u1' ? this.#rooms.findLast((room) => rooms.includes(room)) : rooms.at(-1)) ?? rooms.at(-1) ?? this.name;
  }

  async comesIn(cuid: string, room = this.name): Promise<FalseConnection> {
    const connection = new FalseConnection(this.media);
    await connection.connect(this.media.sign(room, cuid));
    this.others.set(cuid, connection);
    return connection;
  }

  /**
   * The media server starts again. Our server makes the room again for the next person
   */
  restart(): void {
    this.media.restart();
  }

  /**
   * The reader goes on with another device
   */
  async goesElsewhere(room = this.name): Promise<FalseConnection> {
    this.device = 'another device';
    const other = await this.comesIn('u1', room);
    // In another room the media server sees two people, and our server takes the first device out
    this.#rooms.filter((one) => one !== room).forEach((one) => this.media.remove(one, 'u1'));
    return other;
  }

  /**
   * This instance has a recorder
   */
  records(changes: Partial<RoomRecording> = {}): void {
    this.room = { ...this.room, recording: { ...NO_RECORDING, ...this.room.recording, ...changes } };
  }

  recordsNothing(): void {
    this.room = Object.fromEntries(Object.entries(this.room).filter(([key]) => key !== 'recording'));
  }

  /**
   * The recording has this state now, and everybody in the room reads it
   */
  recordingIs(state: 'starting' | 'running' | null, id = 'r1', by = 'Ben Host'): void {
    const began = state === 'running' || this.room.recording?.began === true;
    this.records({ state, id: state === null ? null : id, started_by: state === null ? null : by, began, is_skipped: false });
    this.media.mark(this.name, state === null ? '' : JSON.stringify({ recording: { id, state } }));
  }

  /**
   * The team says "Not this time", and everybody in the room reads another word of our server
   */
  skips(): void {
    this.records({ is_skipped: true });
    this.media.mark(this.name, '{"recording":null}');
  }

  answer(): EventRoom {
    const round = this.name === '' ? null : this.#openRound();
    const here = this.roomOf('u1');
    const rooms = this.name === '' ? [] : [this.name, ...(round?.groups ?? []).map(({ room }) => room)];
    const there = rooms.flatMap((room) => this.media.inRoom(room).map((one) => ({ ...one.asPerson(false), room })));
    const isIn = there.some((one) => one.cuid === 'u1');
    const mine = round?.groups.find(({ people }) => people.includes('u1'));
    const groupOf = ({ id, number, people, room }: FalseGroup): NonNullable<NonNullable<EventRoom['groups']>['yours']> => ({
      id,
      number,
      people: people.map((cuid) => ({ author: roomPerson(cuid).author, is_there: this.media.people(room).includes(cuid) })),
    });
    const at = (ms: number) => new Date(ms + this.clockIsOff);
    return {
      open: this.name !== '',
      session: this.name === '' ? null : 'cksession',
      opened_at: this.name === '' ? null : new Date(EVENT_START),
      opens_at: new Date(Date.parse(EVENT_START) - 3_600_000),
      closes_at: null,
      closes_because: null,
      ended_at: null,
      ended_because: null,
      max_people: 12,
      can_join: true,
      can_run: false,
      can_moderate: false,
      turned_off: [],
      access_ends_at: null,
      people: this.isAnswering
        ? [...new Map(there.map((one) => [one.cuid, one])).values()].map((one) =>
            roomPerson(one.cuid, {
              microphone: one.room === here && one.microphone,
              camera: one.room === here && one.camera,
              screen: one.room === here && one.screen,
              hand_raised_at: one.room !== here || one.hand === null ? null : new Date(one.hand),
              ...(round !== null && (isIn || mine) ? { in_other_room: one.room !== here } : {}),
              ...(this.room.can_moderate ? { can_remove: this.removable.includes(one.cuid) } : {}),
            }),
          )
        : null,
      ...(round !== null && (isIn || mine)
        ? {
            groups: {
              id: round.id,
              opened_at: at(round.closesAt - 600_000),
              closes_at: at(round.closesAt),
              now: at(Date.now()),
              yours: mine ? groupOf(mine) : null,
              ...(this.room.can_moderate ? { all: round.groups.map(groupOf) } : {}),
            },
          }
        : {}),
      ...this.room,
      ...(this.room.recording === undefined ? {} : { recording: { ...this.room.recording, your_answer: this.counts } }),
    };
  }

  /**
   * As RoomSources: one right changes, and the other one stays
   */
  #gives(cuid: string, what: 'camera' | 'screen', isOn: boolean): void {
    const room = this.roomOf(cuid);
    const has = (one: 'camera' | 'screen') => (one === what ? isOn : this.media.rights(room, cuid).includes(one));
    this.media.allow(room, cuid, (['camera', 'screen'] as const).filter(has));
  }

  /**
   * Another person shares a screen, by the right of our server
   */
  async shares(cuid: string): Promise<void> {
    this.#gives(cuid, 'screen', true);
    await this.others.get(cuid)?.send('screen', falseTrack('camera'));
  }

  /**
   * As RoomHands: the hands of the session, which stay for a person whose connection broke
   */
  readonly hands = new Map<string, number>();
  hand(cuid: string, isUp: boolean): void {
    if (isUp) {
      this.hands.set(cuid, this.hands.get(cuid) ?? Math.max(Date.now(), ...[...this.hands.values()].map((at) => at + 1)));
    } else {
      this.hands.delete(cuid);
    }
    this.media.hand(this.roomOf(cuid), cuid, this.hands.get(cuid) ?? null);
  }

  install(): this {
    const { chat, room } = knowiiApiClient.communities.events;
    vi.spyOn(chat, 'list').mockImplementation(async () => worked({ messages: this.messages, hasMore: false, hasNewer: false }));
    const first = <T>(call: keyof FalseRoomApi['next'], answer: () => ApiResult<T>): Promise<ApiResult<T>> =>
      Promise.resolve(this.isOffline ? refused(0, 'No connection.') : (this.next[call]?.shift() ?? answer()));
    vi.spyOn(room, 'get').mockImplementation((_community, _space, _event, place) => {
      this.asksFrom = place;
      return first('get', () => worked(this.answer()));
    });
    vi.spyOn(room, 'open').mockImplementation(() =>
      first('open', () => {
        if (this.name === '') {
          this.openRoom();
        }
        return worked(this.answer());
      }),
    );
    vi.spyOn(room, 'end').mockImplementation(() =>
      first('end', () => {
        this.closeRoom();
        return worked(undefined);
      }),
    );
    vi.spyOn(room, 'join').mockImplementation((_community, _space, _event, from) =>
      first('join', () => {
        const { device, again, group, recorded, notice_version } = from;
        this.joins.push(from);
        if (group !== undefined) {
          this.#moves = [...this.#moves.filter((at) => at > Date.now() - 60_000), Date.now()];
          if (this.#moves.length > 30) {
            return refused(429, 'Too many requests.');
          }
        }
        if (this.name === '') {
          return refused(422, 'The room is not open yet.');
        }
        const before = this.#rooms.at(-1);
        const wanted = this.#openRound()?.groups.find((one) => (group === undefined ? again && one.room === before : one.id === group));
        const goes = wanted && (wanted.people.includes('u1') || this.room.can_moderate) ? wanted : undefined;
        if (typeof group === 'string' && !again && !goes) {
          return refused(409, 'You cannot go to this small group now. Take a place in the session.', { isRule: true });
        }
        const isMove = group !== undefined && this.device === device;
        const { recording } = this.room;
        const isAsked = recording !== undefined && (recording.state !== null || (recording.is_planned && !recording.is_skipped));
        if (
          recording !== undefined &&
          !again &&
          ((isAsked && !isMove && recorded === undefined) || (recorded && notice_version !== recording.notice.version))
        ) {
          return refused(409, 'This session is recorded.', { isRule: true, metadata: { notice_version: recording.notice.version } });
        }
        if (again && this.device !== null && this.device !== device) {
          return refused(409, 'You went on with another device.', { metadata: { elsewhere: true } });
        }
        this.device = device;
        this.counts = recorded === undefined || (recorded && notice_version !== recording?.notice.version) ? null : recorded;
        if (!this.media.has(this.name)) {
          this.name = this.media.openRoom();
        }
        const room = goes?.room ?? this.name;
        this.#rooms = [...this.#rooms.filter((one) => one !== room), room];
        this.placed.add('u1');
        this.#expiresAt = new Date(Date.now() + 120_000);
        return worked({
          ...this.media.sign(room, 'u1', { hand: before === undefined || before === room ? (this.hands.get('u1') ?? null) : null }),
          expires_at: this.#expiresAt,
          ...(recording === undefined ? {} : { id: `p${this.joins.length}` }),
          ...(group !== undefined || goes ? { group: goes ? { id: goes.id, number: goes.number } : null } : {}),
        });
      }),
    );
    vi.spyOn(room, 'answer').mockImplementation(async (_community, _space, _event, given) => {
      this.answers.push(given);
      await this.answersAfter;
      return first('answer', () => {
        const { recording } = this.room;
        if (given.recorded && (given.notice_version !== recording?.notice.version || (given.again === true && this.counts !== true))) {
          return refused(409, 'This session is recorded.', { isRule: true, metadata: { notice_version: recording?.notice.version } });
        }
        this.counts = given.recorded;
        return worked({ in_recording: recording?.state ? given.recorded : null });
      });
    });
    vi.spyOn(room, 'startRecording').mockImplementation(() =>
      first('startRecording', () => {
        this.recordingIs('starting', 'r1', 'Ada Lovelace');
        return worked(this.answer());
      }),
    );
    vi.spyOn(room, 'skipRecording').mockImplementation(() =>
      first('skipRecording', () => {
        this.skips();
        return worked(this.answer());
      }),
    );
    vi.spyOn(room, 'stopRecording').mockImplementation(() =>
      first('stopRecording', () => {
        if (this.isRecorderSilent) {
          // As Recordings::stop: the mark stays until the recorder stopped
          this.records({ state: 'stopping', has_no_answer: true });
        } else {
          this.recordingIs(null);
        }
        return worked(this.answer());
      }),
    );
    vi.spyOn(room, 'setCamera').mockImplementation((_community, _space, _event, isOn) =>
      first('setCamera', () => {
        this.#gives('u1', 'camera', isOn);
        return worked(undefined);
      }),
    );
    vi.spyOn(room, 'setScreen').mockImplementation((_community, _space, _event, isOn, insteadOf) =>
      first('setScreen', () => {
        const holder = this.media.people(this.name).find((cuid) => cuid !== 'u1' && this.media.rights(this.name, cuid).includes('screen'));
        if (isOn && holder !== undefined && holder !== insteadOf) {
          const { name } = roomPerson(holder).author;
          return refused(409, `${name} is sharing the screen.`, { isRule: true, metadata: { shared_by: { cuid: holder, name } } });
        }
        if (isOn && holder !== undefined) {
          this.#gives(holder, 'screen', false);
        }
        this.#gives('u1', 'screen', isOn);
        return worked(undefined);
      }),
    );
    vi.spyOn(room, 'turnOff').mockImplementation((_community, _space, _event, cuid, what) =>
      first('turnOff', () => {
        if (what === 'screen') {
          this.#gives(cuid, 'screen', false);
        } else if (what === 'hand') {
          this.hand(cuid, false);
        } else {
          this.media.mute(this.name, cuid);
        }
        return worked(this.answer());
      }),
    );
    vi.spyOn(room, 'setHand').mockImplementation((_community, _space, _event, isUp) =>
      first('setHand', () => {
        this.hand('u1', isUp);
        return worked(undefined);
      }),
    );
    vi.spyOn(room, 'lowerHands').mockImplementation((_community, _space, _event, until) =>
      first('lowerHands', () => {
        [...this.hands].filter(([, at]) => at <= until.getTime()).forEach(([cuid]) => this.hand(cuid, false));
        return worked(undefined);
      }),
    );
    vi.spyOn(room, 'remove').mockImplementation((_community, _space, _event, cuid) =>
      first('remove', () => {
        this.media.remove(this.name, cuid);
        return worked(undefined);
      }),
    );
    vi.spyOn(room, 'leave').mockImplementation((_community, _space, _event, { device }) =>
      first('leave', () => {
        if (this.device === device) {
          [this.name, ...this.#rooms].forEach((one) => this.media.remove(one, 'u1'));
          this.#rooms = [];
        }
        return worked(undefined);
      }),
    );
    vi.spyOn(room, 'giveBack').mockImplementation((_community, _space, _event, { expires_at }) =>
      first('giveBack', () => {
        // Somebody who is there stays, on any device, and so does a newer place
        const last = this.#rooms.at(-1) ?? this.name;
        const isThere = (one: string) => this.media.people(one).includes('u1');
        if (expires_at >= this.#expiresAt && !isThere(last) && isThere(this.roomOf('u1'))) {
          // They did not go to the small group, or not back: the place where they are stays
          this.#rooms.pop();
          this.device = null;
          this.media.remove(last, 'u1');
          return worked(undefined);
        }
        if (this.name !== '' && expires_at >= this.#expiresAt && !this.media.people(this.name).includes('u1')) {
          this.placed.delete('u1');
          this.media.remove(this.name, 'u1');
        }
        return worked(undefined);
      }),
    );
    return this;
  }
}
