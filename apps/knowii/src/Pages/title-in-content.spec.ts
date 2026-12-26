import { describe, expect, it } from 'vitest';

/**
 * The pages with a path (#1873). True: a title shows at the top of the content, so the path of a phone does not repeat it. A
 * new page chooses here too
 */
const PAGES: Record<string, boolean> = {
  'API/Index': false,
  'Communities/About': true,
  'Communities/InvitationImports/Index': true,
  'Communities/InvitationImports/Show': true,
  'Communities/NoAccess': false,
  'Communities/Public': true,
  'Communities/Settings': false,
  'Communities/Show': false,
  Dashboard: false,
  'Events/Form': true,
  'Events/Show': true,
  'Members/Index': true,
  'Members/Show': true,
  'Messages/Index': false,
  'Moderation/Index': true,
  'Moderation/Show': true,
  'Posts/Show': true,
  'Profile/Notifications': false,
  'Profile/Show': false,
  'Programs/Edit': true,
  'Programs/Index': true,
  'Programs/Show': true,
  'Reports/Index': true,
  'Resources/Show': true,
  'SpacePages/Show': true,
  'Spaces/LockScreenEditor': true,
  'Spaces/Locked': true,
  'Spaces/Show': true,
};

const sources = import.meta.glob<string>(['./**/*.tsx', '!./**/*.spec.tsx'], { query: '?raw', import: 'default', eager: true });

describe('the title of a page and its path on a phone (#1873)', () => {
  it('is said by each page that shows a title in its content, and by no other page', () => {
    const said = Object.entries(sources)
      .filter(([, source]) => source.includes('breadcrumbItems='))
      .map(([file, source]) => [file.replace(/^\.\/|\.tsx$/g, ''), /<AppLayout[^]*?\stitleInContent\b/.test(source)] as const);

    expect(Object.fromEntries(said)).toEqual(PAGES);
  });
});
