import { describe, expect, it } from 'vitest';

/*
 * "Load more" of a list moves the focus to the first new row, because the button can go away. The answer can come late: a person who went
 * to another place meanwhile keeps the focus there. A list compares the element with the focus before the request and after it.
 */

const files = import.meta.glob<string>(['./Pages/**/*.tsx', './Components/**/*.tsx', '!./**/*.spec.tsx', '!./**/*.stories.tsx'], {
  eager: true,
  query: '?raw',
  import: 'default',
});

const MOVES_FOCUS = /focusAfterRender\(|focusCuid\.current =|nextFocus\.current =|focusRequest\.current =/;
const COMPARES = /document\.activeElement [!=]== pressed/;

/** The functions with the name `loadMore...`, up to the bracket that ends them */
const loadersOf = (code: string) => code.match(/^( +)const loadMore\w* = async [\s\S]*?^\1\};$/gm) ?? [];
const moving = Object.entries(files).flatMap(([file, code]) =>
  loadersOf(code)
    .filter((loader) => MOVES_FOCUS.test(loader))
    .map((loader) => ({ file, loader })),
);

describe('the focus after "Load more"', () => {
  it('is in these lists', () => {
    expect(moving.map(({ file }) => file)).toContain('./Pages/Members/Index.tsx');
    expect(moving.map(({ file }) => file)).toContain('./Components/Notifications/NotificationsPanel.tsx');
    expect(moving.length).toBeGreaterThan(10);
  });

  it('is in each list with that button', () => {
    const without = Object.entries(files)
      .filter(([file, code]) => loadersOf(code).length > 0 && !moving.some((one) => one.file === file))
      .map(([file]) => file);
    expect(without).toEqual([]);
  });

  // The comments watch the keys and the presses of the person too (person-moves.ts)
  it.each(moving)('$file: moves only when the person stayed', ({ loader }) => {
    expect(COMPARES.test(loader) || loader.includes('!personMoved')).toBe(true);
  });
});
