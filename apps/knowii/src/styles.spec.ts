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

describe('the accent color in the style sheet (#1602)', () => {
  it('is in no utility: `accent-color.spec.ts` reads the classes of the elements, and does not see it here', () => {
    const sheet = readFileSync(`${import.meta.dirname}/styles.css`, 'utf8');
    expect(sheet.match(/^.*(var\(--color-secondary|@apply[^;]*-secondary).*$/gm) ?? []).toEqual([]);
  });
});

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
    css = compact(
      build([
        'fill-screen-part',
        'compact-editor:hidden',
        'compact-editor:grows-with-copy',
        'little-room:hidden',
        'little-room:grows-with-copy',
        'md:hidden',
        'low-chat:inline-flex',
        'chat-end:min-h-64',
        'hover-layer',
        'large-text:flex-wrap',
      ]),
    );
  });

  it('knows large text by a window of less than 19 rem: 360 px at 150 %, and not 320 px at 100 %', () => {
    expect(css).toContain('@media(width<19rem){.large-text\\:flex-wrap{flex-wrap:wrap;}}');
  });

  it('gives a ring to every element with the focus of the keyboard, but not to the title of a page', () => {
    // After the rule of the ring, in the same layer
    const ring = css.indexOf(':focus-visible{outline-style:');
    expect(ring).toBeGreaterThan(-1);
    expect(css.indexOf('h1:focus-visible{outline:none;}')).toBeGreaterThan(ring);
  });

  it('puts a layer over a card under the pointer, and keeps the color of the card (#1602)', () => {
    const rules = [...css.matchAll(/\.hover-layer:hover\{([^}]*)\}/g)].map(([, rule = '']) => rule).join('');
    const layer = 'color-mix(in oklab, var(--color-overlay) 5%, transparent)';
    expect(rules).toContain(compact(`background-image: linear-gradient(${layer}, ${layer});`));
    expect(rules).toContain(compact('border-color: var(--color-border-strong);'));
    expect(rules).not.toMatch(/background(-color)?:/);
  });

  it('puts the messages of the application above the message field, on a small screen only', () => {
    // Higher for an edit, in the room or in a thread (a drawer, outside the page): its buttons are under its field
    expect(css).toContain(
      compact(`${SMALL_SCREEN} {
        :root:has([data-fills-screen]) { --toaster-bottom: min(5.5rem, 30dvh); }
        :root:has([data-fills-screen]):has([data-edits-message]) { --toaster-bottom: min(9rem, 50dvh); }
      }`),
    );
    // In a live room (#1935), above its buttons at every width
    expect(css).toContain(compact(':root:has([data-room-bar]) { --toaster-bottom: min(5.5rem, 45dvh); }'));
    expect(css.split('--toaster-bottom:')).toHaveLength(6);
  });

  it('puts the messages of the application at the top while a dialog is open, on a phone only, also over a chat', () => {
    const inDialog = css.indexOf(
      compact(":root:has([data-slot='dialog-panel']:not([data-leave])) { --toaster-top: 0.75rem; --toaster-bottom: auto; }"),
    );
    // After the rule of a chat, which is as specific
    expect(inDialog).toBeGreaterThan(css.lastIndexOf('[data-edits-message]'));
    expect(css.slice(0, inDialog)).toMatch(/@media\(width<\d+(px|rem)\)\{$/);
  });

  it('puts them above the actions of a dialog that reaches the top, on a phone only', () => {
    const rule = (selector: string, values: string) => css.indexOf(compact(`${selector} { ${values} }`));
    const high = rule(
      ":root:has([data-slot='dialog-panel'][data-reaches-top]:not([data-leave]))",
      '--toaster-top: auto; --toaster-bottom: calc(var(--dialog-on-top, 0px) + 0.75rem);',
    );
    expect(high).toBeGreaterThan(css.indexOf(compact(":root:has([data-slot='dialog-panel']:not([data-leave])) {")));
    expect(css.slice(0, high)).toMatch(/@media\(width<\d+(px|rem)\)\{[^@]*$/);
  });

  it('puts the messages of the application at the left of an open dialog, from sm up (#1595)', () => {
    // The buttons that send or close the form are at the right of the foot
    expect(css).toContain(
      compact(
        "@media (width >= 600px) { :root:has([data-slot='dialog-panel']:not([data-leave])) { --toaster-align: flex-start; --toaster-width: 16rem; } }",
      ),
    );
  });

  it('puts the messages of the application at the left of a chat, as narrow as the navigation, from md up', () => {
    // The field of the room, the column of a thread and its drawer are at the right of the navigation
    expect(css).toContain(
      compact('@media (width >= 960px) { :root:has([data-fills-screen]) { --toaster-align: flex-start; --toaster-width: 16rem; } }'),
    );
  });

  it.each(['compact-editor', 'little-room'])(
    'gives a field with little room the height of a copy of its text, where the browser has no field-sizing: %s',
    (variant) => {
      const copy = `.${variant}\\:grows-with-copy`;
      expect(css).toContain(
        compact(
          `@container (width < 36rem) { @supports not (field-sizing: content) { ${copy} { position: relative; } ${copy}::after { content: attr(data-text) ' '; display: block; min-height: var(--field-min); max-height: var(--field-max); padding: calc(var(--spacing) * 2.5) calc(var(--spacing) * 3); overflow: hidden; overflow-wrap: break-word; white-space: pre-wrap; visibility: hidden; } ${copy} > textarea { position: absolute; inset: 0; height: 100%; }`,
        ),
      );
    },
  );

  it('gives each part of the page the height that is left, with a basis in a length and no minimum of 0', () => {
    expect(css).toContain(
      compact(
        `${SMALL_SCREEN} { .fill-screen-part { display: flex; min-width: 0px; flex-grow: 1; flex-basis: 0px; flex-direction: column; } }`,
      ),
    );
  });

  it('knows a chat with little room: in a low window, and under the bar of a program that says an end (#1865)', () => {
    expect(css).toContain(compact('@media (height < 50rem) { .low-chat\\:inline-flex { display: inline-flex; } }'));
    expect(css).toContain(compact(':root:has([data-says-an-end]) .low-chat\\:inline-flex { display: inline-flex; }'));
    // After `md:hidden`, so the button that opens the header shows on a wide screen too
    expect(css.indexOf('.low-chat')).toBeGreaterThan(css.indexOf(compact('.md\\:hidden')));
    // Not when the keyboard of a phone is open: the bar has no end then
    expect(css).toContain(
      compact('@media (height >= 30rem) { :root:has([data-says-an-end]) .chat-end\\:min-h-64 { min-height: calc(var(--spacing) * 64); } }'),
    );
  });

  it('gives a comment, a post and a page little room in a narrow box, and in a window that is lower than the one of a small laptop', () => {
    expect(css).toContain(compact('@container (width < 36rem) { .little-room\\:hidden { display: none; } }'));
    expect(css).toContain(compact('@media (height < 30rem) { .little-room\\:hidden { display: none; } }'));
    expect(css).not.toContain(compact('@media (height < 50rem) { .little-room'));
  });

  it('makes an editor compact in a narrow place, and in a low window', () => {
    expect(css).toContain(compact('@container (width < 36rem) { .compact-editor\\:hidden { display: none; } }'));
    expect(css).toContain(compact('@media (height < 50rem) { .compact-editor\\:hidden { display: none; } }'));
    // The smallest height of a room (`ROOM_HEIGHT`)
    expect(css).toContain(compact('@container room (height <= 22rem) { .compact-editor\\:hidden { display: none; } }'));
  });
});
