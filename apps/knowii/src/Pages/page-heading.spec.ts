import { describe, expect, it } from 'vitest';

/*
 * One title per page, in one style and one place (#1598): the `h1` at the top of the content, from `PageHeading`. jsdom has no
 * layout and no stylesheet, so this file reads the sources
 */
const sources = import.meta.glob<string>(['../**/*.tsx', '!../**/*.spec.tsx', '!../**/*.stories.tsx'], {
  query: '?raw',
  import: 'default',
  eager: true,
});
const nameOf = (file: string) => file.replace(/^(\.\.?\/)+|\.tsx$/g, '');
// Vitest gives a path from this folder: "./Auth/Login.tsx" is a page, "../Components/..." is not
const pages = Object.entries(sources).filter(([file]) => file.startsWith('./') && !file.includes('/Partials/'));

/**
 * The parts of a page that hold its `h1`
 */
const TITLED = [
  'PageHeading',
  'AuthenticationCard',
  'NoAccessPanel',
  'SpaceHeader',
  'LockScreen',
  'ProgramHeader',
  'ProgramEditor',
  'ResourceDetails',
];

/**
 * The files with an `h1` of their own: the home page of the site, which has a larger one, and the screens of the programs,
 * the events, the lessons and the resources
 */
const OWN_TITLE = [
  'Welcome',
  'Events/Show',
  'Programs/Index',
  'SpacePages/Show',
  'Components/Programs/ProgramEditor',
  'Components/Programs/ProgramHeader',
  'Components/Resources/ResourceDetails',
  'Components/ui/PageHeading',
];

const LAYOUTS = ['AppLayout', 'PageWrapper', 'AuthenticationCard'];

const countOf = (names: string[], source: string) => source.match(new RegExp(`<(?:${names.join('|')})\\b`, 'g'))?.length ?? 0;

// The title of a legal text is a part of the text that the server renders. The page of an error has its own test
const COUNTED_BY_HAND = ['Legal/Show', 'Error'];

describe('the title of a page (#1598)', () => {
  it('finds the pages', () => {
    expect(pages.length).toBeGreaterThan(35);
  });

  // A page can have several answers ("not valid", "used"), each in its own layout: each one has one title
  it.each(pages.map(([file, source]) => [nameOf(file), source] as const).filter(([name]) => !COUNTED_BY_HAND.includes(name)))(
    '%s has one in each of its states',
    (_name, source) => {
      const layouts = countOf(LAYOUTS, source);

      expect(layouts).toBeGreaterThan(0);
      expect(countOf(['h1', ...TITLED], source)).toBe(layouts);
    },
  );

  it('is in the panel that the two layouts of the page of an error share', () => {
    const error = sources['./Error.tsx'] ?? '';

    expect(countOf(['h1', ...TITLED], error)).toBe(1);
    expect(countOf(LAYOUTS, error)).toBe(2);
    expect(error.match(/\{panel\}/g)).toHaveLength(2);
  });

  it('comes from PageHeading, so that it has one style', () => {
    const own = Object.entries(sources)
      // Or an `h1` when the caller asks for no other level (`titleAs`)
      .filter(([, source]) => /<h1\b|: Title = 'h1'/.test(source))
      .map(([file]) => nameOf(file));

    expect(own.sort()).toEqual([...OWN_TITLE].sort());
  });

  it('shows on the screen: no title is for screen readers only', () => {
    const hidden = Object.entries(sources).filter(([, source]) => /<(?:h1|PageHeading)\b[^>]*sr-only/.test(source));

    expect(hidden.map(([file]) => nameOf(file))).toEqual([]);
  });
});
