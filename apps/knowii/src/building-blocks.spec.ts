import { describe, expect, it } from 'vitest';
import { attributesOf } from './test-utils/source-texts';

/**
 * What a screen does not change on a building block (#1602). The color of the block is in its own file, so a rule on the classes of
 * one element does not see what a `className` from outside does to it
 */
const sources = import.meta.glob<string>(['./**/*.tsx', '!./**/*.{spec,stories}.tsx', '!./test-utils/**'], {
  query: '?raw',
  import: 'default',
  eager: true,
});

const LOOKS = [
  {
    block: 'Card',
    says: 'A card with a link has `interactive`: it takes the layer under the pointer by itself',
    isWrong: /:bg-/,
  },
  {
    block: 'Avatar',
    says: 'Each person without a picture has the same neutral disc. A size and a side of the letters are fine',
    isWrong: /(^|[\s'"`:])(bg-|text-(?!(xs|sm|base|lg|xl|\dxl|left|center|right|start|end|\[\d[^\]]*\])(?![\w-])))/,
  },
];

describe('the building blocks', () => {
  it.each([
    ['Avatar', 'size-8 text-center text-xs', false],
    ['Avatar', 'md:text-start text-[0.7rem]', false],
    ['Avatar', 'text-primary', true],
    ['Avatar', 'size-8 bg-surface', true],
    ['Card', 'hover:bg-overlay/5', true],
    ['Card', 'mt-4 bg-surface', false],
  ])('judges the classes of a %s: %s', (block, classes, isWrong) => {
    expect(LOOKS.find((look) => look.block === block)?.isWrong.test(classes)).toBe(isWrong);
  });

  it.each(LOOKS)('keep their own look: $block', ({ block, says, isWrong }) => {
    const given = Object.entries(sources)
      .filter(([, source]) => source.includes(`<${block}`))
      .flatMap(([path, source]) =>
        attributesOf(source, (tag, name) => tag === block && name === 'className').map((value) => ({ path, value })),
      );
    expect(given.length).toBeGreaterThan(0);
    expect(
      given.filter(({ value }) => isWrong.test(value)).map(({ path, value }) => `${path}: ${value}`),
      says,
    ).toEqual([]);
  });
});
