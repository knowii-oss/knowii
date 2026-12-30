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
    says: 'Each person without a picture has the same neutral disc. A size of the letters is fine',
    isWrong: /(^|[\s'"`:])(bg-|text-(?!(xs|sm|base|lg|xl|\dxl|\[\d[^\]]*\])(?![\w-])))/,
  },
];

describe('the building blocks', () => {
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
