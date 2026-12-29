import { execFile } from 'node:child_process';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { promisify } from 'node:util';
import { afterAll, beforeAll, describe, expect, it } from 'vitest';

interface Chunk {
  file: string;
  imports?: string[];
}

const ROOT = resolve(import.meta.dirname, '../../../../..');
const CONNECTION = 'apps/knowii/src/Components/Rooms/livekit-connection.ts';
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
});
