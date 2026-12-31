// What a person must reach is on the screen, whole, with the text of the browser at 200 % (WCAG 1.4.4), at 360 and 1280 px: no control goes
// out of the window, no word goes out of its button, no two controls overlap, and nothing scrolls sideways. In a real browser: jsdom has no
// layout. The cases are in apps/knowii/src/test-utils/large-text-page.tsx. CI runs it (.github/workflows/ci.yml).
//
//   node tools/test/large-text.mjs
//
// LARGE_TEXT_ONLY runs the cases with these words in their name. LARGE_TEXT_SERVE=<port> only serves the page, to look at a case by hand:
// http://127.0.0.1:<port>/?case=the door&theme=light. This file needs the packages of the front end (npm ci) and Chrome: CHROME_PATH, or
// `google-chrome`.
import { spawn } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { extname, join, resolve } from 'node:path';
import react from '@vitejs/plugin-react';
import { build } from 'vite';

const root = resolve(import.meta.dirname, '../..');
const app = join(root, 'apps/knowii');
const { LARGE_TEXT_ONLY: only = '', LARGE_TEXT_SERVE: served, CHROME_PATH: chrome = 'google-chrome' } = process.env;
const LIMIT_MS = 240_000;
// 200 % of the 16 px of each browser
const TEXT_PX = 32;

const built = await build({
  configFile: false,
  root,
  logLevel: 'error',
  publicDir: false,
  css: { postcss: app },
  plugins: [react()],
  resolve: { alias: { '@': join(app, 'src'), vitest: join(app, 'src/test-utils/vi-in-browser.ts') }, tsconfigPaths: true },
  build: { write: false, target: 'esnext', rolldownOptions: { input: join(app, 'src/test-utils/large-text-page.tsx') } },
});
const files = new Map(built.output.map((one) => [`/${one.fileName}`, one.type === 'chunk' ? one.code : one.source]));
const script = built.output.find((one) => one.type === 'chunk' && one.isEntry).fileName;
const styles = [...files.keys()].filter((name) => name.endsWith('.css'));
const page = `<!doctype html><html lang="en"><meta name="viewport" content="width=device-width"><title>Large text</title>${styles.map((name) => `<link rel="stylesheet" href="${name}">`).join('')}<body class="bg-background text-primary"><div id="app"></div><script type="module" src="/${script}"></script>`;
const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.woff2': 'font/woff2' };

let ended;
const end = new Promise((done) => (ended = done));
let looks = 0;
let failed = 0;
const server = createServer(async (request, response) => {
  const { pathname } = new URL(request.url, 'http://page');
  if (request.method === 'GET') {
    const file = files.get(pathname);
    response.writeHead(file === undefined && pathname !== '/' ? 404 : 200, {
      'Content-Type': TYPES[extname(pathname)] ?? 'text/html; charset=utf-8',
    });
    response.end(file ?? page);
    return;
  }
  let body = '';
  for await (const part of request) {
    body += part;
  }
  if (pathname === '/look') {
    const { name, size, faults } = JSON.parse(body);
    looks += 1;
    failed += faults.length === 0 ? 0 : 1;
    console.log([`  ${faults.length === 0 ? 'ok   ' : 'FAILS'} ${name}, ${size}`, ...faults].join('\n          '));
  } else if (pathname === '/done') {
    ended();
  }
  response.writeHead(204).end();
});
await new Promise((done) => server.listen(Number(served ?? 0), '127.0.0.1', done));
const address = `http://127.0.0.1:${server.address().port}/`;

if (served !== undefined) {
  console.log(address);
} else {
  const profile = await mkdtemp(join(tmpdir(), 'knowii-large-text-'));
  const browser = spawn(
    chrome,
    [
      '--headless=new',
      `--user-data-dir=${profile}`,
      '--no-first-run',
      '--disable-gpu',
      `--blink-settings=defaultFontSize=${TEXT_PX}`,
      '--window-size=2600,1600',
      '--use-fake-device-for-media-stream',
      '--use-fake-ui-for-media-stream',
      '--auto-accept-this-tab-capture',
      `${address}?only=${encodeURIComponent(only)}`,
    ],
    { stdio: 'ignore' },
  );
  const gone = new Promise((done) => browser.once('exit', done));
  browser.once('error', ended);
  void gone.then(() => ended(new Error('The browser ended')));
  const timer = setTimeout(() => ended(new Error('The browser did not end the cases in time')), LIMIT_MS);
  const error = await end;
  clearTimeout(timer);
  browser.kill();
  await Promise.race([gone, new Promise((done) => setTimeout(done, 5000))]);
  server.close();
  server.closeAllConnections();
  await rm(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
  if (error || failed > 0 || looks === 0) {
    console.error(error ? error.message : `${failed} of ${looks} failed`);
    process.exit(1);
  }
  console.log(`${looks}, all good`);
}
