import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { beforeAll, describe, expect, it } from 'vitest';
import { compile } from 'tailwindcss';

// The utilities and the variant of a page that fills a small screen (#1582), as Tailwind writes them for the browser. jsdom
// has no layout: these tests read the rules
const requireHere = createRequire(import.meta.url);
// Under md (--breakpoint-md)
const SMALL_SCREEN = '@media (width < 960px)';

/**
 * The rules of a style sheet without spaces, line ends and comments, so that a test does not depend on them
 */
const compact = (css: string) => css.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\s+/g, '');

describe('the styles of a page that fills a small screen (#1582)', () => {
  let css = '';

  beforeAll(async () => {
    const { build } = await compile(readFileSync(`${import.meta.dirname}/styles.css`, 'utf8'), {
      base: import.meta.dirname,
      loadStylesheet: (id, base) => {
        const path = requireHere.resolve(id === 'tailwindcss' ? 'tailwindcss/index.css' : id);
        return Promise.resolve({ path, base, content: readFileSync(path, 'utf8') });
      },
      loadModule: async (id, base) => {
        const path = requireHere.resolve(id);
        const module = (await import(path)) as { default: never };
        return { path, base, module: module.default };
      },
    });
    css = compact(build(['fill-screen-part', 'compact-editor:hidden']));
  });

  it('puts the messages of the application above the message field, on a small screen only', () => {
    // Higher for an edit, in the room or in a thread (a drawer, outside the page): its buttons are under its field
    expect(css).toContain(
      compact(`${SMALL_SCREEN} {
        :root:has([data-fills-screen]) { --toaster-bottom: min(5.5rem, 30dvh); }
        :root:has([data-fills-screen]):has([data-edits-message]) { --toaster-bottom: min(9rem, 50dvh); }
      }`),
    );
    expect(css.split('--toaster-bottom:')).toHaveLength(3);
  });

  it('gives each part of the page the height that is left, with a basis in a length and no minimum of 0', () => {
    expect(css).toContain(
      compact(
        `${SMALL_SCREEN} { .fill-screen-part { display: flex; min-width: 0px; flex-grow: 1; flex-basis: 0px; flex-direction: column; } }`,
      ),
    );
  });

  it('makes an editor compact in a narrow place, and in a low window', () => {
    expect(css).toContain(compact('@container (width < 36rem) { .compact-editor\\:hidden { display: none; } }'));
    expect(css).toContain(compact('@media (height < 36rem) { .compact-editor\\:hidden { display: none; } }'));
  });
});
