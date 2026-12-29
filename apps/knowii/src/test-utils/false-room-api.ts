import { vi } from 'vitest';
import type { ApiResult, EventRoom, RoomPerson } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import type { MakesConnection } from '@/Components/Rooms/connection';
import { FalseConnection, FalseMediaServer } from './false-room';
import { EVENT_START } from './events';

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
    ...changes,
  };
};

export const refused = (status: number, message = 'No.'): Extract<ApiResult<never>, { ok: false }> =>
  ({ ok: false, status, message, errors: {} }) as Extract<ApiResult<never>, { ok: false }>;
const worked = <T>(data: T): ApiResult<T> => ({ ok: true, data }) as ApiResult<T>;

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
  next: Partial<Record<'get' | 'open' | 'end' | 'join' | 'setCamera' | 'leave' | 'giveBack', ApiResult<never>[]>> = {};
  isAnswering = true;
  /**
   * The accounts that hold a place and are not in the room with it
   */
  readonly placed = new Set<string>();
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

  async comesIn(cuid: string): Promise<FalseConnection> {
    const connection = new FalseConnection(this.media);
    await connection.connect(this.media.sign(this.name, cuid));
    this.others.set(cuid, connection);
    return connection;
  }

  answer(): EventRoom {
    const there = this.name === '' ? [] : this.media.inRoom(this.name).map((one) => one.asPerson(false));
    return {
      open: this.name !== '',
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
      people: this.isAnswering ? there.map((one) => roomPerson(one.cuid, { microphone: one.microphone, camera: one.camera })) : null,
      ...this.room,
    };
  }

  install(): this {
    const { room } = knowiiApiClient.communities.events;
    const first = <T>(call: keyof FalseRoomApi['next'], answer: () => ApiResult<T>): Promise<ApiResult<T>> =>
      Promise.resolve(this.next[call]?.shift() ?? answer());
    vi.spyOn(room, 'get').mockImplementation(() => first('get', () => worked(this.answer())));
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
    vi.spyOn(room, 'join').mockImplementation(() =>
      first('join', () => {
        if (this.name === '') {
          return refused(422, 'The room is not open yet.');
        }
        this.placed.add('u1');
        this.#expiresAt = new Date(Date.now() + 120_000);
        return worked({ ...this.media.sign(this.name, 'u1'), expires_at: this.#expiresAt });
      }),
    );
    vi.spyOn(room, 'setCamera').mockImplementation((_community, _space, _event, isOn) =>
      first('setCamera', () => {
        this.media.allowCamera(this.name, 'u1', isOn);
        return worked(undefined);
      }),
    );
    vi.spyOn(room, 'leave').mockImplementation(() =>
      first('leave', () => {
        this.media.remove(this.name, 'u1');
        return worked(undefined);
      }),
    );
    vi.spyOn(room, 'giveBack').mockImplementation((_community, _space, _event, { expires_at }) =>
      first('giveBack', () => {
        // Somebody who is there stays, on any device, and so does a newer place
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
