import { execFile } from 'node:child_process';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { promisify } from 'node:util';
import { gzipSync } from 'node:zlib';
import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import { ROOM_WORDS } from './room-words';

interface Chunk {
  file: string;
  imports?: string[];
}

const ROOT = resolve(import.meta.dirname, '../../../../..');
const ROOMS = 'apps/knowii/src/Components/Rooms';
const CONNECTION = `${ROOMS}/livekit-connection.ts`;
const PAGE = 'apps/knowii/src/Pages/Events/Show.tsx';
// What the page of an event without a room brings by itself, in bytes over the network. A larger page is fine when its reason is not the room
const PAGE_MAX_BYTES = 18_000;
// A text of the client of the media server (its ConnectionState), which stays when the code is made small
const TEXT_OF_CLIENT = 'signalReconnecting';

let folder: string;
let manifest: Record<string, Chunk>;

/*
 * The real build of the application. It is large, and most people never go into a live room: the client of the media server comes after
 * "Join" only
 */
describe('the client of the media server in the build (#1933)', () => {
  beforeAll(async () => {
    folder = await mkdtemp(join(tmpdir(), 'knowii-build-'));
    const vite = join(ROOT, 'node_modules/vite/bin/vite.js');
    await promisify(execFile)(
      process.execPath,
      [vite, 'build', '-c', 'apps/knowii/vite.config.mts', '--outDir', folder, '--logLevel', 'error'],
      {
        cwd: ROOT,
        env: { ...process.env, NODE_ENV: 'production' },
      },
    );
    manifest = JSON.parse(await readFile(join(folder, 'manifest.json'), 'utf8')) as Record<string, Chunk>;
  }, 120_000);
  afterAll(() => rm(folder, { recursive: true, force: true }));

  it('is in one file, and no other file brings it with it', async () => {
    const chunks = Object.entries(manifest).filter(([, { file }]) => file.endsWith('.js'));
    expect(chunks.length).toBeGreaterThan(10);
    const withClient: string[] = [];
    for (const [name, { file }] of chunks) {
      if ((await readFile(join(folder, file), 'utf8')).includes(TEXT_OF_CLIENT)) {
        withClient.push(name);
      }
    }
    expect(withClient).toEqual([CONNECTION]);
    expect(chunks.filter(([, { imports = [] }]) => imports.includes(CONNECTION))).toEqual([]);
  });

  it('leaves the page of an event without a room light: the block, the door and the room are files of their own', async () => {
    const withPage = new Set<string>();
    const add = (name: string) => {
      if (!withPage.has(name)) {
        withPage.add(name);
        manifest[name]?.imports?.forEach(add);
      }
    };
    add(PAGE);
    const code = await Promise.all([...withPage].map((name) => readFile(join(folder, manifest[name]?.file ?? ''), 'utf8')));
    // A word of the block, and one of the door
    expect(code.filter((one) => one.includes(ROOM_WORDS.youLeft) || one.includes(ROOM_WORDS.nobodyHears))).toEqual([]);
    expect(Object.keys(manifest)).toEqual(expect.arrayContaining([`${ROOMS}/EventRoom.tsx`, `${ROOMS}/RoomFrame.tsx`]));
    expect(gzipSync(await readFile(join(folder, manifest[PAGE]?.file ?? ''))).length).toBeLessThan(PAGE_MAX_BYTES);
  });
});
