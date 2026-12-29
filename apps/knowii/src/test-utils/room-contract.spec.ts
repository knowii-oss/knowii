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
    people: async (room) => server.people(room),
    remove: async (...who) => server.remove(...who),
    endRoom: async (room) => server.endRoom(room),
    track: (kind) => falseTrack(kind === 'microphone' || kind === 'screen-sound' ? 'microphone' : 'camera'),
    element: () => document.createElement('video'),
  };
}

// The same cases run with the real connection in tools/test/rooms.sh
describe('the false connection keeps the contract of the live room (#1933)', () => {
  beforeEach(() => vi.useFakeTimers({ shouldAdvanceTime: true, advanceTimeDelta: 100 }));
  afterEach(() => vi.useRealTimers());

  it.each(ROOM_CONTRACT)('$name', async ({ run }) => {
    await run(falseWorld());
  });
});
