import { readdirSync, readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { buildFooterLinkGroups } from '@knowii/common';
import { textsOf } from '@/test-utils/source-texts';
import { PAGE_NAMES } from './page-names';
import type { PageName } from './page-names';

// One page has one name (`documentation/conventions/rules.md`, "Words on the screen", #1580): its entry in a menu, its step in the
// path, its tab and its title say the same words. This file reads the sources

const SRC = `${import.meta.dirname}/`;
const FILES = readdirSync(SRC, { recursive: true, encoding: 'utf8' })
  .map((file) => file.replaceAll('\\', '/'))
  .filter((file) => /\.tsx?$/.test(file) && !/\.(spec|stories)\.tsx?$/.test(file) && !file.startsWith('test-utils/'));
const read = (file: string) => readFileSync(SRC + file, 'utf8');

/**
 * The page of each name. `path` is false for a page without a path: the start page, and the pages of the site
 */
const PAGES: Record<PageName, { file: string; path: boolean }> = {
  home: { file: 'Pages/Dashboard.tsx', path: false },
  account: { file: 'Pages/Profile/Show.tsx', path: true },
  notificationSettings: { file: 'Pages/Profile/Notifications.tsx', path: true },
  notifications: { file: 'Pages/Notifications/Index.tsx', path: true },
  apiTokens: { file: 'Pages/API/Index.tsx', path: true },
  events: { file: 'Pages/Events/Index.tsx', path: true },
  programs: { file: 'Pages/Programs/Mine.tsx', path: true },
  reports: { file: 'Pages/Reports/Index.tsx', path: true },
  contact: { file: 'Pages/Contact.tsx', path: false },
  help: { file: 'Pages/Help.tsx', path: false },
};

// The same word for another thing. A line that matches nothing any more fails, so that this list only gets shorter
const OTHER_THINGS: Record<string, { text: string; reason: string }> = {
  'Components/Emoji/EmojiPicker.tsx': { text: 'Home', reason: 'a key of the keyboard' },
  'Components/ui/MarkdownEditor.tsx': { text: 'Home', reason: 'a key of the keyboard' },
};

const names = Object.keys(PAGES) as PageName[];

describe('the name of a page (#1580)', () => {
  it.each(names)('"%s": its tab, its path and its title say it', (name) => {
    const { file, path } = PAGES[name];
    const source = read(file);
    const said = `\\{PAGE_NAMES\\.${name}\\}`;

    expect(source).toMatch(new RegExp(`browserPageTitle=${said}|<SiteLayout title=${said}`));
    expect(source).toMatch(new RegExp(`<PageHeading\\b[^>]*>\\s*${said}\\s*</PageHeading>`));
    // The open page is the last step of the path
    const steps = /breadcrumbItems(?:: BreadcrumbItem\[\])? ?=(?!\{breadcrumbItems\})[^]*?\]/.exec(source)?.[0] ?? '';
    expect([...steps.matchAll(/label: ([\w.]+)/g)].map((step) => step[1]).at(-1)).toBe(path ? `PAGE_NAMES.${name}` : undefined);
  });

  it('is the word of the footer too', () => {
    const footer = buildFooterLinkGroups({
      operator: '',
      contactEmail: 'team@example.org',
      publisher: null,
      footerNote: null,
      footerLinks: [],
      socialLinks: [],
    });

    expect(footer.find(({ title }) => title === 'Community')?.links.map(({ label }) => label)).toEqual([
      PAGE_NAMES.help,
      PAGE_NAMES.contact,
    ]);
  });

  it('is written in one place: every menu, link and page reads it there', () => {
    const texts = new Set<string>(Object.values(PAGE_NAMES));
    const used = new Set<string>();
    const again = FILES.filter((file) => file !== 'page-names.ts').flatMap((file) => {
      const source = read(file);
      // Only a file with one of the names is read as code, which takes time
      if (![...texts].some((text) => source.includes(text))) {
        return [];
      }
      return textsOf(source)
        .filter(({ text }) => texts.has(text))
        .flatMap(({ line, text }) => {
          if (OTHER_THINGS[file]?.text === text) {
            used.add(file);
            return [];
          }
          return [`${file}:${line} "${text}"`];
        });
    });

    expect(again).toEqual([]);
    expect([...used].sort()).toEqual(Object.keys(OTHER_THINGS).sort());
  });
});
