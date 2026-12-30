import { describe, expect, it } from 'vitest';

const sources = import.meta.glob<string>(['./**/*.{ts,tsx}', '!./**/*.{spec,stories}.{ts,tsx}', '!./test-utils/**'], {
  query: '?raw',
  import: 'default',
  eager: true,
});

/**
 * Where the icon of a community stands (#1602): on its card, and in the title of the dialog that creates one. In a path it is
 * a second roof beside the house of "Home". In a list of choices, the same icon in each row says nothing
 */
const PLACES = ['./Components/Communities/CommunityBox.tsx', './Components/Communities/CreateCommunityDialog.tsx'];

const ICON = /<CommunityIcon\b/g;

describe('the icon of a community', () => {
  it('stands on its card and in the title of the dialog that creates one, one time each, and nowhere else', () => {
    const uses = Object.entries(sources).flatMap(([path, source]) => (source.match(ICON) ?? []).map(() => path));
    expect(uses.sort()).toEqual(PLACES);
  });
});
