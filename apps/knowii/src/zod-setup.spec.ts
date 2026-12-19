import { readFileSync } from 'node:fs';
import { describe, expect, it, vi } from 'vitest';
import type { ZodType } from 'zod';

// The arguments of each use of the Function constructor (a call or `new`) while `run` runs
async function functionConstructorUses(run: () => Promise<void>): Promise<unknown[][]> {
  const realFunction = globalThis.Function;
  const uses: unknown[][] = [];
  globalThis.Function = new Proxy(realFunction, {
    apply(target, thisArg: unknown, args: unknown[]) {
      uses.push(args);
      return Reflect.apply(target, thisArg, args);
    },
    construct(target, args: unknown[]) {
      uses.push(args);
      return Reflect.construct(target, args);
    },
  });
  try {
    await run();
  } finally {
    globalThis.Function = realFunction;
  }
  return uses;
}

describe('zod-setup', () => {
  // No report of the Content Security Policy on a page load (#1777): Zod creates and parses the schemas without the
  // Function constructor. The modules load inside the spy, so the first schema that Zod creates is seen too
  it('lets Zod create and parse every schema of the common library without the Function constructor', async () => {
    let schemaCount = 0;
    const uses = await functionConstructorUses(async () => {
      await import('./zod-setup');
      const common = await vi.importActual<Record<string, unknown>>('@knowii/common');
      const { ZodType: ZodTypeClass } = await import('zod');
      const schemas: ZodType[] = Object.values(common).flatMap((value) => (value instanceof ZodTypeClass ? [value] : []));
      schemaCount = schemas.length;
      for (const schema of schemas) {
        try {
          schema.safeParse({});
        } catch {
          // A schema with an asynchronous check throws in a synchronous parse: the parse ran all the same
        }
      }
    });

    expect(schemaCount).toBeGreaterThan(20);
    // The start of the body of each function, so that a failure stays short
    expect(uses.map((args) => String(args.at(-1)).slice(0, 40))).toEqual([]);
  });

  // Zod reads the setting when it creates a schema: a schema created before the setting runs still uses the Function
  // constructor. So the setup is the first import of each entry point of the build (the inputs of vite.config.mts)
  it('is the first import of every entry point of the build', () => {
    const viteConfig = readFileSync(`${import.meta.dirname}/../vite.config.mts`, 'utf8');
    // The `input` array of the Laravel plugin is the only list of entry points, and each of its elements has the one form
    // that this test reads: a new entry in another form makes the test fail, so that it cannot escape the check
    expect(viteConfig.match(/\binput\s*:/g), 'the lists of entry points in vite.config.mts').toHaveLength(1);
    const inputs = /\binput:\s*\[([^\]]*)\]/.exec(viteConfig)?.[1];
    expect(inputs, 'the input array of the Laravel plugin in vite.config.mts').toBeDefined();
    const elements = (inputs ?? '')
      .split(',')
      .map((element) => element.trim())
      .filter((element) => element !== '');
    const entries = elements.map((element) => {
      const entry = /^`\$\{import\.meta\.dirname\}\/src\/([\w./-]+\.tsx?)`$/.exec(element)?.[1];
      expect(entry, `an entry point of vite.config.mts in a form that this test cannot read: ${element}`).toBeDefined();
      return entry ?? '';
    });

    expect(entries).toContain('main.tsx');
    for (const entry of entries) {
      const source = readFileSync(`${import.meta.dirname}/${entry}`, 'utf8');
      expect(/^import\b[^;]*;/m.exec(source)?.[0], entry).toBe("import './zod-setup';");
    }
  });
});
