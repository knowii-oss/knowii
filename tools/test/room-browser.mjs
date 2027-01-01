// The contract of the live room with the real client, in a real browser, against a real media server (#1933). Vitest runs the same
// cases with the connection of the tests (apps/knowii/src/test-utils/room-contract.spec.ts). tools/test/rooms.sh calls it.
//
//   ROOMS_TEST_PAGE_URL=ws://127.0.0.1:13402 ROOMS_TEST_PHP=php node tools/test/room-browser.mjs
//
// The page connects to ROOMS_TEST_PAGE_URL. Rooms, places and rights come from room-server.php, which ROOMS_TEST_PHP starts: it needs
// ROOMS_TEST_API_URL, ROOMS_TEST_API_KEY and ROOMS_TEST_API_SECRET. ROOMS_TEST_NETWORK is a command that takes `cut`, `back` or `restart`
// and does it to the media server (#1934). ROOMS_TEST_TCP_PORT and ROOMS_TEST_UDP_PORT are its ports for the voices and the pictures: each
// person of the cuts (room-cuts.ts) has a line of their own to them (room-line.mjs). ROOMS_TEST_ONLY runs the cases with these words in
// their name. This file needs the packages of the front end (npm ci) and Chrome: CHROME_PATH, or `google-chrome`.
import { execFile, spawn } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { createInterface } from 'node:readline';
import { promisify } from 'node:util';
import { build } from 'vite';
import { openLine } from './room-line.mjs';

const root = resolve(import.meta.dirname, '../..');
const { ROOMS_TEST_PAGE_URL: url, ROOMS_TEST_PHP: php = 'php', ROOMS_TEST_NETWORK: network, ROOMS_TEST_ONLY: only = '' } = process.env;
const media = { tcp: Number(process.env.ROOMS_TEST_TCP_PORT), udp: Number(process.env.ROOMS_TEST_UDP_PORT) };
if (!url || !network || !media.tcp || !media.udp) {
  throw new Error('ROOMS_TEST_PAGE_URL, ROOMS_TEST_NETWORK, ROOMS_TEST_TCP_PORT and ROOMS_TEST_UDP_PORT are needed');
}
const LIMIT_MS = 900_000;
let ended;
const end = new Promise((done) => (ended = done));

// Our server: one question at a time, and the answers come in their order
const [command, ...words] = php.split(' ');
const ours = spawn(command, [...words, 'tools/test/room-server.php'], { cwd: root, stdio: ['pipe', 'pipe', 'inherit'] });
const waiting = [];
createInterface({ input: ours.stdout }).on('line', (line) => {
  const { answer, error } = JSON.parse(line);
  const [done, fail] = waiting.shift();
  if (error === undefined) {
    done(answer);
  } else {
    fail(new Error(error));
  }
});
const stops = (error) => {
  waiting.splice(0).forEach(([, fail]) => fail(error));
  ended(error);
};
ours.once('error', stops);
ours.once('exit', () => stops(new Error('room-server.php ended')));
const ask = (name, ...given) =>
  new Promise((done, fail) => {
    waiting.push([done, fail]);
    ours.stdin.write(`${JSON.stringify([name, given])}\n`);
  });

const [networkCommand, ...networkWords] = network.split(' ');
const onNetwork = async (what) => void (await promisify(execFile)(networkCommand, [...networkWords, what]));

// The network of each person of the cuts (room-cuts.ts)
const lines = [];

const CALLS = ['openRoom', 'allow', 'mute', 'hand', 'people', 'mark', 'remove', 'endRoom'];
/**
 * On a busy computer our server waits in vain for a connection to the media server now and then. That is not what a case tests, and each of
 * these calls can come twice
 */
const asksAgain = async (name, ...given) => {
  for (let more = 2; ; more -= 1) {
    try {
      return await ask(name, ...given);
    } catch (error) {
      if (more === 0 || !/no connection/.test(String(error))) {
        throw error;
      }
      console.log(`        ${name}, once more: our server got no connection`);
      await new Promise((done) => setTimeout(done, 500));
    }
  }
};
const calls = {
  ...Object.fromEntries(CALLS.map((name) => [name, (...given) => asksAgain(name, ...given)])),
  sign: async (...given) => ({ url, token: await ask('sign', ...given) }),
  cut: async (ms) => {
    await onNetwork('cut');
    try {
      await new Promise((done) => setTimeout(done, ms));
    } finally {
      await onNetwork('back');
    }
  },
  restart: () => onNetwork('restart'),
  openLine: async () => {
    const line = await openLine({ signal: Number(new URL(url).port), ...media });
    return { id: lines.push(line) - 1, ports: line.ports, from: media };
  },
  line: async (id, state) => lines[id].gives(state),
  closeLine: async (id) => lines[id].close(),
  tells: async (line) => console.log(`        ${line}`),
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
const server = createServer(async (request, response) => {
  const name = new URL(request.url, 'http://page').pathname.slice(1);
  if (request.method === 'GET') {
    const isScript = name === 'contract.js';
    response.writeHead(isScript || name === '' || name === 'person' ? 200 : 404, {
      'Content-Type': isScript ? 'text/javascript' : 'text/html; charset=utf-8',
    });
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
    `http://127.0.0.1:${server.address().port}/?only=${encodeURIComponent(only)}`,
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
ours.removeAllListeners('exit').stdin.end();
await rm(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
if (result instanceof Error || failed > 0) {
  console.error(result instanceof Error ? result.message : `${failed} of ${result} failed`);
  process.exit(1);
}
console.log(`${result}, all good`);
