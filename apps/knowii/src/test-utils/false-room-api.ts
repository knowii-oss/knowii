import { vi } from 'vitest';
import type { ApiResult, EventRoom, RoomPerson } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import type { MakesConnection } from '@/Components/Rooms/connection';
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
    Record<'get' | 'open' | 'end' | 'join' | 'setCamera' | 'setScreen' | 'turnOff' | 'remove' | 'leave' | 'giveBack', ApiResult<never>[]>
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

  /**
   * The media server starts again. Our server makes the room again for the next person
   */
  restart(): void {
    this.media.restart();
  }

  /**
   * The reader goes on with another device
   */
  async goesElsewhere(): Promise<FalseConnection> {
    this.device = 'another device';
    return this.comesIn('u1');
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
      turned_off: [],
      access_ends_at: null,
      people: this.isAnswering
        ? there.map((one) =>
            roomPerson(one.cuid, {
              microphone: one.microphone,
              camera: one.camera,
              screen: one.screen,
              ...(this.room.can_moderate ? { can_remove: this.removable.includes(one.cuid) } : {}),
            }),
          )
        : null,
      ...this.room,
    };
  }

  /**
   * As RoomSources: one right changes, and the other one stays
   */
  #gives(cuid: string, what: 'camera' | 'screen', isOn: boolean): void {
    const has = (one: 'camera' | 'screen') => (one === what ? isOn : this.media.rights(this.name, cuid).includes(one));
    this.media.allow(this.name, cuid, (['camera', 'screen'] as const).filter(has));
  }

  /**
   * Another person shares a screen, by the right of our server
   */
  async shares(cuid: string): Promise<void> {
    this.#gives(cuid, 'screen', true);
    await this.others.get(cuid)?.send('screen', falseTrack('camera'));
  }

  install(): this {
    const { room } = knowiiApiClient.communities.events;
    const first = <T>(call: keyof FalseRoomApi['next'], answer: () => ApiResult<T>): Promise<ApiResult<T>> =>
      Promise.resolve(this.isOffline ? refused(0, 'No connection.') : (this.next[call]?.shift() ?? answer()));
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
    vi.spyOn(room, 'join').mockImplementation((_community, _space, _event, { device, again }) =>
      first('join', () => {
        if (this.name === '') {
          return refused(422, 'The room is not open yet.');
        }
        if (again && this.device !== null && this.device !== device) {
          return refused(409, 'You went on with another device.', { metadata: { elsewhere: true } });
        }
        this.device = device;
        if (!this.media.has(this.name)) {
          this.name = this.media.openRoom();
        }
        this.placed.add('u1');
        this.#expiresAt = new Date(Date.now() + 120_000);
        return worked({ ...this.media.sign(this.name, 'u1'), expires_at: this.#expiresAt });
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
        } else {
          this.media.mute(this.name, cuid);
        }
        return worked(this.answer());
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
          this.media.remove(this.name, 'u1');
        }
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
