import { describe, expect, it } from 'vitest';
import { PRODUCT_ICONS } from './Components/product-icons';

const sources = import.meta.glob<string>(['./**/*.{ts,tsx}', '!./**/*.{spec,stories}.{ts,tsx}', '!./test-utils/**'], {
  query: '?raw',
  import: 'default',
  eager: true,
});

/**
 * Where the icon of a community stands (#1602): on its card, in "Start your own community", and in the title of the dialog that
 * creates one. In a path it is a second roof beside the house of "Home". In a list of choices, the same icon in each row says nothing
 */
const PLACES = [
  './Components/Communities/CommunityBox.tsx',
  './Components/Communities/CreateCommunityDialog.tsx',
  './Components/Communities/StartCard.tsx',
];

const MAP = './Components/product-icons.tsx';

describe('the icons of the things of the product', () => {
  it('has one icon for each thing, and another one for each', () => {
    const icons = Object.values(PRODUCT_ICONS);
    expect(icons).toHaveLength(12);
    expect(new Set(icons).size).toBe(icons.length);
  });

  it('shows a community on its card and where a person creates one, one time each, and nowhere else', () => {
    // By its name in the map, and by the name of the icon beside the map
    const uses = Object.entries(sources).flatMap(([path, source]) =>
      path === MAP ? [] : (source.match(/PRODUCT_ICONS\.community\b|\bFaPeopleRoof\b/g) ?? []).map(() => path),
    );
    expect(uses.sort()).toEqual(PLACES);
  });
});
