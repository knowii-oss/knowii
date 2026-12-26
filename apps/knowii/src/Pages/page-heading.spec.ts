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

// The title is a part of the text that the server renders
const TITLE_OF_THE_SERVER = ['Legal/Show'];

describe('the title of a page (#1598)', () => {
  it('finds the pages', () => {
    expect(pages.length).toBeGreaterThan(35);
  });

  it.each(pages.map(([file, source]) => [nameOf(file), source] as const).filter(([name]) => !TITLE_OF_THE_SERVER.includes(name)))(
    '%s has one',
    (name, source) => {
      const titled = TITLED.some((part) => new RegExp(`<${part}\\b`).test(source));

      expect(titled || (OWN_TITLE.includes(name) && source.includes('<h1'))).toBe(true);
    },
  );

  it('comes from PageHeading, so that it has one style', () => {
    const own = Object.entries(sources)
      .filter(([, source]) => /<h1\b/.test(source))
      .map(([file]) => nameOf(file));

    expect(own.sort()).toEqual([...OWN_TITLE].sort());
  });

  it('shows on the screen: no title is for screen readers only', () => {
    const hidden = Object.entries(sources).filter(([, source]) => /<(?:h1|PageHeading)\b[^>]*sr-only/.test(source));

    expect(hidden.map(([file]) => nameOf(file))).toEqual([]);
  });
});
