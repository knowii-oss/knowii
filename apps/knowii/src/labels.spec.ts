import { describe, expect, it } from 'vitest';
import { attributesOf, classTextsOf } from './test-utils/source-texts';

/**
 * One label (#1602): the `Badge`. A state in the life of a thing ("Draft") and a mark that only some items have ("New") are a
 * badge. A fact that each item has is plain text, and several facts are one `MetaLine`. A role is always a badge.
 */
const sources = import.meta.glob<string>(['./**/*.tsx', '!./**/*.{spec,stories}.tsx', '!./Components/ui/**', '!./test-utils/**'], {
  query: '?raw',
  import: 'default',
  eager: true,
});

// Small boxes with round corners that are no label: how many the file has, and what they are
const OTHER_BOXES: Readonly<Record<string, readonly [boxes: number, is: string]>> = {
  './Components/Comments/CommentItem.tsx': [1, 'a comment: the room of its mark when a link names it'],
  './Components/Rooms/Door.tsx': [1, 'a caption on a picture'],
  './Components/Rooms/PersonPicture.tsx': [1, 'a caption on a picture'],
  './Components/Rooms/SharedScreen.tsx': [1, 'a caption on a picture'],
  './Components/Video/FilmPlayer.tsx': [2, 'the captions on a film'],
  './Pages/Profile/Partials/EntitlementsCard.tsx': [1, 'code: the key of a right'],
};

const has = (classes: readonly string[], wanted: RegExp) => classes.some((one) => wanted.test(one));
// What a person can press or reach is a control, and what only a screen reader has no look
const isControl = (classes: readonly string[]) => has(classes, /^(hover:|focus-visible:|touch-target$|sr-only$)/);
/** Round corners, a small space at the sides, and the height of one line: the shape of a label */
const looksLikeLabel = (classes: readonly string[]) =>
  has(classes, /^rounded(-(sm|md|lg|xl|full))?$/) &&
  has(classes, /^px-(1|1\.5|2|2\.5|3)$/) &&
  has(classes, /^(py-(px|0\.5|1)|h-(4|5|6))$/) &&
  !isControl(classes);

const boxesOf = (source: string) => classTextsOf(source).filter(({ text }) => looksLikeLabel(text.split(' ')));

describe('one label', () => {
  it('knows the shape of a label, and not the one of a control, a card or a line of text', () => {
    const found = boxesOf(`
      const chip = 'rounded-full border border-border px-2 py-0.5';
      const a = <i className={cn('rounded-lg bg-overlay/10', isSmall && 'px-3 py-1')} />;
      const b = <i className="inline-block h-5 rounded px-1.5 text-xs" />;
      const c = <button className="rounded-full px-2 py-1 hover:bg-overlay/10" />;
      const d = <div className="rounded-xl border p-4" />;
      const e = <p className="px-2 py-1" />;
    `);
    expect(found.map(({ line }) => line)).toEqual([2, 3, 4]);
  });

  it('is not made by hand', () => {
    const boxes = Object.entries(sources).flatMap(([path, source]) => boxesOf(source).map(({ line, text }) => ({ path, line, text })));
    const counts: Record<string, number> = {};
    boxes.forEach(({ path }) => (counts[path] = (counts[path] ?? 0) + 1));
    const others = boxes.filter(({ path }) => counts[path] !== OTHER_BOXES[path]?.[0]);
    const help = `A label is a \`Badge\`, and a fact that each item has is plain text (\`MetaLine\`). Something else gets a row in this file, with
what it is, or the row of its file another number. A row without a box goes.
${others.map(({ path, line, text }) => `${path}:${line} ${text}`).join('\n')}`;
    expect(counts, help).toEqual(Object.fromEntries(Object.entries(OTHER_BOXES).map(([path, [count]]) => [path, count])));
  });

  it('takes the look of a state from the map of its thing, never from the place that shows it', () => {
    const written = Object.entries(sources).flatMap(([path, source]) =>
      attributesOf(source, (tag, name) => tag === 'Badge' && name === 'variant')
        .filter((variant) => variant !== 'accent')
        .map((variant) => `${path}: ${variant}`),
    );
    expect(
      written,
      'Write `<Badge {...PROGRAM_STATE_BADGES.draft} />`: the word, the variant and the icon of a state are in one map. A fact has no variant',
    ).toEqual([]);
  });
});
