import { LiveKitConnection } from '@/Components/Rooms/livekit-connection';
import type { ConnectionPlace } from '@/Components/Rooms/connection';
import type { ContractWorld } from './room-contract';
import { ROOM_CONTRACT } from './room-contract';

/*
 * The page of tools/test/room-browser.mjs (#1933): the contract of the live room with the real connection, in a browser, against a real
 * media server. The program that opens it does what our server does: only it has the secret
 */

async function ask<T>(name: string, ...given: unknown[]): Promise<T> {
  const answer = await fetch(`/${name}`, { method: 'POST', body: JSON.stringify(given) });
  if (!answer.ok) {
    throw new Error(`${name}: ${await answer.text()}`);
  }
  return (await answer.json()) as T;
}

const sound = new AudioContext();

// Made here and not asked for, so that the test gets as many as it wants, at once
function microphoneTrack(): MediaStreamTrack {
  const voice = sound.createOscillator();
  const out = sound.createMediaStreamDestination();
  voice.connect(out);
  voice.start();
  return firstOf(out.stream);
}

function cameraTrack(): MediaStreamTrack {
  const picture = document.createElement('canvas');
  picture.width = 640;
  picture.height = 360;
  const pen = picture.getContext('2d');
  let turn = 0;
  setInterval(() => {
    if (pen) {
      pen.fillStyle = `hsl(${(turn += 5) % 360} 80% 50%)`;
      pen.fillRect(0, 0, 640, 360);
    }
  }, 50);
  return firstOf(picture.captureStream(20));
}

function firstOf(stream: MediaStream): MediaStreamTrack {
  const [track] = stream.getTracks();
  if (track === undefined) {
    throw new Error('No track');
  }
  return track;
}

const world: ContractWorld = {
  connection: () => new LiveKitConnection(),
  openRoom: () => ask<string>('openRoom'),
  sign: (...place) => ask<ConnectionPlace>('sign', ...place),
  allow: (...right) => ask('allow', ...right),
  mute: (...who) => ask('mute', ...who),
  people: (room) => ask('people', room),
  remove: (...who) => ask('remove', ...who),
  endRoom: (room) => ask('endRoom', room),
  cut: (ms) => ask('cut', ms),
  restart: () => ask('restart'),
  track: (kind) => (kind === 'microphone' || kind === 'screen-sound' ? microphoneTrack() : cameraTrack()),
  element: () => {
    const video = document.createElement('video');
    video.muted = true;
    document.body.append(video);
    return video;
  },
};

for (const { name, run } of ROOM_CONTRACT) {
  let error: string | null = null;
  try {
    await run(world);
  } catch (caught) {
    error = String(caught);
  }
  await ask('result', { name, error });
}
await ask('done', ROOM_CONTRACT.length);
