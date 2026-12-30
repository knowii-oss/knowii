import ts from 'typescript';
import { describe, expect, it } from 'vitest';
import { PRODUCT_ICONS } from './Components/product-icons';
import { linesOf } from './test-utils/source-texts';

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
  it('has another icon for each thing', () => {
    const icons = Object.values(PRODUCT_ICONS);
    expect(new Set(icons).size).toBe(icons.length);
  });

  it('shows a community on its card and where a person creates one, one time each, and nowhere else', () => {
    // By its name in the map, and by the import of the icon beside the map
    const isIcon = (node: ts.Node) =>
      (ts.isPropertyAccessExpression(node) && node.getText() === 'PRODUCT_ICONS.community') ||
      (ts.isIdentifier(node) && node.text === 'FaPeopleRoof');
    const uses = Object.entries(sources).flatMap(([path, source]) =>
      path !== MAP && /PRODUCT_ICONS|FaPeopleRoof/.test(source) ? linesOf(source, isIcon).map(() => path) : [],
    );
    expect(uses.sort()).toEqual(PLACES);
  });

  it('gives the step of a community in a path no icon, whatever its name', () => {
    const partOf = (node: ts.ObjectLiteralExpression, name: string) => node.properties.find((one) => one.name?.getText() === name);
    // The community can be absent on a page: `community?.name`, also with other words in its place
    const isStep = (node: ts.Node): node is ts.ObjectLiteralExpression =>
      ts.isObjectLiteralExpression(node) && /\bcommunity\??\.name( \?\? .*)?$/.test(partOf(node, 'label')?.getText() ?? '');
    const files = Object.entries(sources).filter(([, source]) => /\bcommunity\??\.name\b/.test(source));
    const placesOf = (isWanted: (node: ts.Node) => boolean) =>
      files.flatMap(([path, source]) => linesOf(source, isWanted).map((line) => `${path}:${line}`));

    expect(placesOf(isStep).length).toBeGreaterThan(20);
    expect(placesOf((node) => isStep(node) && partOf(node, 'icon') !== undefined)).toEqual([]);
  });
});
