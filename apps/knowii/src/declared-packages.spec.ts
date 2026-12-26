import { readdirSync, readFileSync } from 'node:fs';
import { isBuiltin } from 'node:module';
import { describe, expect, it } from 'vitest';

// A package that the application imports is in `package.json` of the repository, at its version. One that is there only because
// another package needs it can go, or change its version, with that other package.

const ROOT = `${import.meta.dirname}/../../../`;
const SOURCES = ['apps/knowii/src/', 'libs/common/src/'];
// The aliases of `tsconfig.base.json`
const ALIASES = ['@knowii/common', 'ziggy-js'];

const { dependencies, devDependencies } = JSON.parse(readFileSync(`${ROOT}package.json`, 'utf8')) as Record<
  'dependencies' | 'devDependencies',
  Record<string, string>
>;

const packageOf = (name: string) =>
  name
    .split('/')
    .slice(0, name.startsWith('@') ? 2 : 1)
    .join('/');

describe('the packages of the front end', () => {
  it('are declared in package.json', () => {
    const missing = SOURCES.flatMap((folder) =>
      readdirSync(ROOT + folder, { recursive: true, encoding: 'utf8' })
        .filter((file) => /\.tsx?$/.test(file))
        .flatMap((file) =>
          [...readFileSync(ROOT + folder + file, 'utf8').matchAll(/^(?:import|export|\}) .*?from '([^'.][^']*)';$/gm)]
            .map(([, name = '']) => name)
            .filter((name) => !name.startsWith('@/') && !ALIASES.includes(name) && !isBuiltin(name))
            .filter((name) => !(packageOf(name) in { ...dependencies, ...devDependencies }))
            .map((name) => `${folder}${file}: ${name}`),
        ),
    );

    expect(missing).toEqual([]);
  });

  it('are at one version of Inertia', () => {
    expect(dependencies['@inertiajs/core']).toBe(dependencies['@inertiajs/react']);
  });
});
