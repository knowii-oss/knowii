import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';
import { build } from 'vite';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { liveConnection } from './live-connection';

describe('liveConnection', () => {
  it.each([
    ['the usual one', { port: '443', scheme: 'https' }, { port: 443, isSecure: true }],
    ['another port with https', { port: '8443', scheme: 'https' }, { port: 8443, isSecure: true }],
    ['another port with http', { port: '4201', scheme: 'http' }, { port: 4201, isSecure: false }],
    ['the port of https with http', { port: '443', scheme: 'http' }, { port: 443, isSecure: false }],
    ['no port with https', { port: '', scheme: 'https' }, { port: 443, isSecure: true }],
    ['no port with http', { port: undefined, scheme: 'http' }, { port: 80, isSecure: false }],
    ['another port and an empty scheme', { port: '8443', scheme: '' }, { port: 8443, isSecure: true }],
    ['nothing set', { port: undefined, scheme: undefined }, { port: 443, isSecure: true }],
    ['a port that is none', { port: 'abc', scheme: 'https' }, { port: 443, isSecure: true }],
  ])('%s', (_name, { port, scheme }, expected) => {
    expect(liveConnection(port, scheme)).toEqual(expected);
  });
});

/*
 * One image of the application runs everywhere: its build gets a placeholder for each setting, and the start of the container writes
 * the setting in its place (Dockerfile, docker/production/entrypoint.sh). So the build must not work out a value from a placeholder.
 */
describe('the settings of the live connection in a production build', () => {
  const NAMES = ['VITE_REVERB_APP_KEY', 'VITE_REVERB_HOST', 'VITE_REVERB_PORT', 'VITE_REVERB_SCHEME'];
  const placeholder = (name: string) => `__KNOWII_${name}__`;
  let folder = '';
  let built = '';

  beforeAll(async () => {
    folder = await mkdtemp(join(tmpdir(), 'live-connection-'));
    // The real bootstrap, with an Echo that keeps what it is given
    await writeFile(join(folder, 'echo.js'), 'export default class { constructor(options) { this.options = options; } }');
    await writeFile(
      join(folder, 'empty.js'),
      'export default { defaults: { headers: { common: {} } } }; export const readLiveSocketIdWith = () => {}; export const pageAccountHeaders = () => ({});',
    );
    await build({
      configFile: false,
      root: import.meta.dirname,
      envFile: false,
      logLevel: 'silent',
      mode: 'production',
      define: Object.fromEntries(NAMES.map((name) => [`import.meta.env.${name}`, JSON.stringify(placeholder(name))])),
      resolve: {
        alias: {
          'laravel-echo': join(folder, 'echo.js'),
          axios: join(folder, 'empty.js'),
          'pusher-js': join(folder, 'empty.js'),
          '@knowii/common': join(folder, 'empty.js'),
        },
      },
      build: {
        outDir: join(folder, 'out'),
        rollupOptions: { input: join(import.meta.dirname, 'bootstrap.ts'), output: { entryFileNames: 'built.js' } },
      },
    });
    built = await readFile(join(folder, 'out/built.js'), 'utf8');
  }, 60_000);

  afterAll(() => rm(folder, { recursive: true, force: true }));

  /**
   * What the start of a container writes, then what the page gives to Echo
   */
  const started = (settings: Record<string, string>): Record<string, unknown> => {
    const script = NAMES.reduce((text, name) => text.replaceAll(placeholder(name), settings[name] ?? ''), built);
    const window: { Echo?: { options: Record<string, unknown> } } = {};
    vi.stubGlobal('window', window);
    try {
      new Function(script)();
      return window.Echo?.options ?? {};
    } finally {
      vi.unstubAllGlobals();
    }
  };

  it('holds each placeholder', () => {
    for (const name of NAMES) {
      expect(built).toContain(placeholder(name));
    }
  });

  it.each([
    ['8443', 'https', { wsPort: 8443, wssPort: 8443, forceTLS: true }],
    ['443', 'https', { wsPort: 443, wssPort: 443, forceTLS: true }],
    ['4201', 'http', { wsPort: 4201, wssPort: 4201, forceTLS: false }],
    ['', 'https', { wsPort: 443, wssPort: 443, forceTLS: true }],
    ['', 'http', { wsPort: 80, wssPort: 80, forceTLS: false }],
  ])('uses the port %s with %s of the container', (port, scheme, expected) => {
    const options = started({
      VITE_REVERB_APP_KEY: 'a-key',
      VITE_REVERB_HOST: 'ws.example.com',
      VITE_REVERB_PORT: port,
      VITE_REVERB_SCHEME: scheme,
    });

    expect(options).toMatchObject({ broadcaster: 'reverb', key: 'a-key', wsHost: 'ws.example.com', ...expected });
  });
});
