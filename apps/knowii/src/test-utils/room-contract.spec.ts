import { afterEach, beforeEach, describe, it, vi } from 'vitest';
import { FalseConnection, FalseMediaServer } from './false-room';
import type { ContractWorld } from './room-contract';
import { ROOM_CONTRACT } from './room-contract';
import { falseTrack } from './false-devices';

function falseWorld(): ContractWorld {
  const server = new FalseMediaServer();
  return {
    connection: () => new FalseConnection(server),
    openRoom: async () => server.openRoom(),
    sign: async (...place) => server.sign(...place),
    allow: async (...right) => server.allow(...right),
    mute: async (...who) => server.mute(...who),
    hand: async (...hand) => server.hand(...hand),
    people: async (room) => server.people(room),
    mark: async (...mark) => server.mark(...mark),
    remove: async (...who) => server.remove(...who),
    endRoom: async (room) => server.endRoom(room),
    cut: (ms) => server.cut(ms),
    restart: async () => server.restart(),
    track: (kind) => falseTrack(kind === 'microphone' || kind === 'screen-sound' ? 'microphone' : 'camera'),
    element: () => document.createElement('video'),
  };
}

// The same cases run with the real connection in tools/test/rooms.sh
describe('the false connection keeps the contract of the live room (#1933)', () => {
  beforeEach(() => vi.useFakeTimers());
  afterEach(() => vi.useRealTimers());

  it.each(ROOM_CONTRACT)('$name', async ({ run }) => {
    const running = run(falseWorld());
    let isDone = false;
    void running.then(
      () => (isDone = true),
      () => (isDone = true),
    );
    while (!isDone) {
      await vi.advanceTimersByTimeAsync(1000);
    }
    await running;
  });
});
