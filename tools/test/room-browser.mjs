// The contract of the live room with the real client, in a real browser, against a real media server (#1933). Vitest runs the same
// cases with the connection of the tests (apps/knowii/src/test-utils/room-contract.spec.ts). tools/test/rooms.sh calls it.
//
//   ROOMS_TEST_API_URL=http://127.0.0.1:13402 ROOMS_TEST_API_KEY=... ROOMS_TEST_API_SECRET=... node tools/test/room-browser.mjs
//
// It needs the packages of the front end (npm ci) and Chrome: CHROME_PATH, or `google-chrome`.
import { spawn } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { mkdtemp, rm } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { build } from 'vite';

const root = resolve(import.meta.dirname, '../..');
const { ROOMS_TEST_API_URL: url, ROOMS_TEST_API_KEY: key, ROOMS_TEST_API_SECRET: secret } = process.env;
if (!url || !key || !secret) {
  throw new Error('ROOMS_TEST_API_URL, ROOMS_TEST_API_KEY and ROOMS_TEST_API_SECRET are needed');
}
const LIMIT_MS = 180_000;

const now = () => Math.floor(Date.now() / 1000);
const encoded = (value) => Buffer.from(JSON.stringify(value)).toString('base64url');

function sign(claims, seconds, by = secret) {
  // As our server does: a place begins now. One that ended also began before
  const begins = seconds < 0 ? now() + seconds - 1 : now();
  const text = `${encoded({ alg: 'HS256', typ: 'JWT' })}.${encoded({ iss: key, nbf: begins, exp: now() + seconds, ...claims })}`;
  return `${text}.${createHmac('sha256', by).update(text).digest('base64url')}`;
}

// The same calls and rights as App\Support\Rooms\LiveKitMediaServer
async function call(method, body, right) {
  const answer = await fetch(`${url}/twirp/livekit.RoomService/${method}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${sign({ video: right }, 30)}` },
    body: JSON.stringify(body),
  });
  if (!answer.ok) {
    throw new Error(`${method}: ${answer.status} ${await answer.text()}`);
  }
  return answer.json();
}
const about = (method, room, body) => call(method, { room, ...body }, { roomAdmin: true, room });

let rooms = 0;
const calls = {
  openRoom: async () => {
    const name = `contract-browser-${(rooms += 1)}`;
    await call('CreateRoom', { name, max_participants: 12 }, { roomCreate: true });
    return name;
  },
  sign: async (room, identity, { lasts = 120, isOurs = true } = {}) => {
    const video = {
      roomJoin: true,
      room,
      canPublish: true,
      canPublishSources: ['microphone'],
      canSubscribe: true,
      canPublishData: false,
      canUpdateOwnMetadata: false,
    };
    return { url: url.replace(/^http/, 'ws'), token: sign({ sub: identity, video }, lasts, isOurs ? secret : `not ${secret}`) };
  },
  allowCamera: (room, identity, isAllowed) =>
    about('UpdateParticipant', room, {
      identity,
      permission: {
        can_subscribe: true,
        can_publish: true,
        can_publish_sources: ['MICROPHONE', ...(isAllowed ? ['CAMERA'] : [])],
        can_publish_data: false,
        can_update_metadata: false,
      },
    }),
  mute: async (room, identity) => {
    const { participants } = await about('ListParticipants', room, {});
    const track = participants.find((one) => one.identity === identity)?.tracks.find((one) => one.source === 'MICROPHONE');
    return about('MutePublishedTrack', room, { identity, track_sid: track?.sid, muted: true });
  },
  remove: (room, identity) => about('RemoveParticipant', room, { identity, revoke_token_ts: now() + 1 }),
  endRoom: (room) => call('DeleteRoom', { room }, { roomCreate: true }),
};

const built = await build({
  configFile: false,
  root,
  logLevel: 'error',
  publicDir: false,
  resolve: { alias: { '@': join(root, 'apps/knowii/src') }, tsconfigPaths: true },
  build: { write: false, target: 'esnext', rolldownOptions: { input: join(root, 'apps/knowii/src/test-utils/room-contract-page.ts') } },
});
const script = built.output.find((one) => one.type === 'chunk' && one.isEntry).code;

let failed = 0;
let ended;
const end = new Promise((done) => (ended = done));
const server = createServer(async (request, response) => {
  const name = request.url.slice(1);
  if (request.method === 'GET') {
    const isScript = name === 'contract.js';
    response.writeHead(isScript || name === '' ? 200 : 404, { 'Content-Type': isScript ? 'text/javascript' : 'text/html; charset=utf-8' });
    response.end(isScript ? script : '<!doctype html><title>Contract</title><script type="module" src="/contract.js"></script>');
    return;
  }
  try {
    let body = '';
    for await (const part of request) {
      body += part;
    }
    const given = JSON.parse(body);
    if (name === 'result') {
      failed += given[0].error === null ? 0 : 1;
      console.log(given[0].error === null ? `  ok    ${given[0].name}` : `  FAILS ${given[0].name}\n        ${given[0].error}`);
    } else if (name === 'done') {
      ended(`${given[0]} cases`);
    }
    const answer = Object.hasOwn(calls, name) ? await calls[name](...given) : null;
    response.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify(answer ?? null));
  } catch (error) {
    response.writeHead(500).end(String(error));
  }
});
await new Promise((done) => server.listen(0, '127.0.0.1', done));

const profile = await mkdtemp(join(tmpdir(), 'knowii-room-browser-'));
const browser = spawn(
  process.env.CHROME_PATH ?? 'google-chrome',
  [
    '--headless=new',
    `--user-data-dir=${profile}`,
    '--no-first-run',
    '--disable-gpu',
    // No press in this page: the sound of the others starts by itself
    '--autoplay-policy=no-user-gesture-required',
    `http://127.0.0.1:${server.address().port}/`,
  ],
  { stdio: 'ignore' },
);
const gone = new Promise((done) => browser.once('exit', done));
browser.once('error', (error) => ended(error));
void gone.then(() => ended(new Error('The browser ended')));
const timer = setTimeout(() => ended(new Error('The browser did not end the cases in time')), LIMIT_MS);

const result = await end;
clearTimeout(timer);
browser.kill();
await Promise.race([gone, new Promise((done) => setTimeout(done, 5000))]);
server.close();
server.closeAllConnections();
await rm(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
if (result instanceof Error || failed > 0) {
  console.error(result instanceof Error ? result.message : `${failed} of ${result} failed`);
  process.exit(1);
}
console.log(`${result}, all good`);
