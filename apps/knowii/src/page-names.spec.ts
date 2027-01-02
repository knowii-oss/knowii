import { readdirSync, readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { buildFooterLinkGroups } from '@knowii/common';
import { INVITATION_WORDS } from '@/Components/Communities/invitation-words';
import { NO_ACCESS_TITLE } from '@/Components/Communities/no-access-texts';
import { PLAN_WORDS } from '@/Components/Communities/plan-words';
import { STORAGE_WORDS } from '@/Components/Communities/storage-words';
import { INVITE_LINK_WORDS } from '@/Components/InviteLinks/invite-link-words';
import { LESSON_QUESTIONS_WORDS } from '@/Components/LessonComments/lesson-questions-words';
import { MODERATION_WORDS } from '@/Components/Moderation/moderation-words';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { MEMBER_DIRECTORY_WORDS } from '@/Pages/Members/Index';
import { SEARCH_WORDS } from '@/Components/Search/search-words';
import { attributesOf, linksOf, textsOf } from '@/test-utils/source-texts';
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
const OTHER_THINGS: Record<string, { texts: string[]; reason: string }> = {
  'Components/Emoji/EmojiPicker.tsx': { texts: ['Home'], reason: 'a key of the keyboard' },
  'Components/ui/MarkdownEditor.tsx': { texts: ['Home'], reason: 'a key of the keyboard' },
};

const names = Object.keys(PAGE_NAMES) as PageName[];

/**
 * The route of each name. Not the start page: a link to it says what the person goes to ("Go to your communities")
 */
const ROUTES: Record<string, PageName> = {
  USER_PROFILE_URL: 'account',
  USER_NOTIFICATIONS_URL: 'notificationSettings',
  NOTIFICATIONS_URL: 'notifications',
  API_TOKENS_URL: 'apiTokens',
  MY_EVENTS_URL: 'events',
  MY_PROGRAMS_URL: 'programs',
  USER_REPORTS_URL: 'reports',
  HELP_URL: 'help',
};

// A link that says what the person does there, not another name of the page
const LINKS_IN_WORDS: Record<string, string[]> = {
  'Components/Notifications/CatchUpCard.tsx': ['Show all'],
  'Components/Notifications/EmailStatusBox.tsx': ['{EMAIL_STATUS_WORDS.changeAddress}'],
  'Components/Notifications/NotificationsPanel.tsx': ['Open the Notifications page'],
  'Components/Notifications/ThreadFollowControl.tsx': ['{sentence`Notification settings for ${space.name}`}'],
  'Components/Presence/OnlineMembers.tsx': ['Change it in your account settings'],
  'Pages/Dashboard.tsx': ['{PROGRAM_WORDS.allYourPrograms}'],
  'Pages/Members/Index.tsx': ['{MEMBER_DIRECTORY_WORDS.changeHiddenFromList}'],
  'Pages/Profile/Show.tsx': ['See your API tokens'],
};

describe('the name of a page (#1580)', () => {
  it.each(names)('"%s": its tab, its path and its title say it', (name) => {
    const { file, path } = PAGES[name];
    const source = read(file);
    const said = `\\{PAGE_NAMES\\.${name}\\}`;

    expect(source).toMatch(new RegExp(`browserPageTitle=${said}|<SiteLayout title=${said}`));
    expect(source).toMatch(new RegExp(`<PageHeading\\b(?:=>|[^>])*>\\s*${said}\\s*</PageHeading>`));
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

  it('is what each link to the page says, or the link says what the person does there', () => {
    const inWords: Record<string, string[]> = {};
    FILES.filter((file) => file.endsWith('.tsx')).forEach((file) => {
      const source = read(file);
      if (Object.keys(ROUTES).some((route) => source.includes(`route(${route}`))) {
        const others = linksOf(source, Object.keys(ROUTES))
          .filter(({ route, said }) => said !== `{PAGE_NAMES.${ROUTES[route]}}`)
          .map(({ said }) => said);
        if (others.length > 0) {
          inWords[file] = others;
        }
      }
    });

    expect(inWords).toEqual(LINKS_IN_WORDS);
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
          if (OTHER_THINGS[file]?.texts.includes(text)) {
            used.add(`${file}: ${text}`);
            return [];
          }
          return [`${file}:${line} "${text}"`];
        });
    });

    expect(again).toEqual([]);
    expect([...used].sort()).toEqual(
      Object.entries(OTHER_THINGS)
        .flatMap(([file, { texts: words }]) => words.map((word) => `${file}: ${word}`))
        .sort(),
    );
    // It reads many files as code, which takes longer on a busy computer
  }, 60_000);
});

/**
 * The title of the tab of each page: what the code says, then what a person reads. A new page gets a row in its part, with words that
 * no other page has: a person with ten tabs finds the right one by its title
 */
const OF_THE_SITE: Record<string, Record<string, string>> = {
  Welcome: { HOME_TITLE: 'the name of the site alone' },
  Error: { 'texts.title': '[what failed]' },
  Contact: { 'PAGE_NAMES.contact': PAGE_NAMES.contact },
  Help: { 'PAGE_NAMES.help': PAGE_NAMES.help },
  'Legal/Show': { title: '[legal text]' },
  'Auth/ConfirmPassword': { 'Confirm password': 'Confirm password' },
  'Auth/FinishSignUp': { 'Finish your sign-up': 'Finish your sign-up' },
  'Auth/ForgotPassword': { 'Forgot password': 'Forgot password' },
  'Auth/Login': { 'Log in': 'Log in' },
  'Auth/MagicLink': { 'Confirm it is you': 'Confirm it is you', title: 'Sign in with a link' },
  'Auth/Register': { Register: 'Register' },
  'Auth/ResetPassword': { 'Reset password': 'Reset password' },
  'Auth/TwoFactorChallenge': { 'Two-factor authentication': 'Two-factor authentication' },
  'Auth/VerifyEmail': { 'Email verification': 'Email verification' },
  'Mail/Stop': { title: '[the emails that stop]' },
  // The pages of a person who does not get in: the title does not say more than the page
  'Communities/NoAccess': { NO_ACCESS_TITLE: NO_ACCESS_TITLE, title: '[a program of a community, before the join]' },
  'InviteLinks/Show': { 'INVITE_LINK_WORDS.unusableTitle': INVITE_LINK_WORDS.unusableTitle, title: '[the invitation of a community]' },
  // The pages of a person
  Dashboard: { 'PAGE_NAMES.home': PAGE_NAMES.home },
  'Profile/Show': { 'PAGE_NAMES.account': PAGE_NAMES.account },
  'Profile/Notifications': { 'PAGE_NAMES.notificationSettings': PAGE_NAMES.notificationSettings },
  'Notifications/Index': { 'PAGE_NAMES.notifications': PAGE_NAMES.notifications },
  'API/Index': { 'PAGE_NAMES.apiTokens': PAGE_NAMES.apiTokens },
  'Events/Index': { 'PAGE_NAMES.events': PAGE_NAMES.events },
  'Programs/Mine': { 'PAGE_NAMES.programs': PAGE_NAMES.programs },
  'Reports/Index': { 'PAGE_NAMES.reports': PAGE_NAMES.reports },
};
const OF_A_COMMUNITY: Record<string, Record<string, string>> = {
  'Communities/Show': { 'props.community.name': '[community]' },
  // The same address, for a person who is not a member
  'Communities/Public': { 'community.name': '[community]' },
  'Communities/About': { '${community.name} - About': '[community] - About' },
  'Communities/Settings': { '${props.community.name} - Settings': '[community] - Settings' },
  'Communities/Plan': { '${community.name} - ${PLAN_WORDS.title}': '[community] - Plan' },
  'Communities/Storage': { '${community.name} - ${STORAGE_WORDS.title}': '[community] - Storage' },
  'Communities/InvitationImports/Index': { '${community.name} - ${INVITATION_WORDS.importTitle}': '[community] - Invite from a file' },
  'Communities/InvitationImports/Show': {
    '${community.name} - ${INVITATION_WORDS.importTitle}, ${date(invitationImport.created_at)}': '[community] - Invite from a file, [date]',
  },
  'Members/Index': { '${MEMBER_DIRECTORY_WORDS.title} - ${community.name}': 'Members - [community]' },
  'Members/Show': { '${member.name} - Members - ${community.name}': '[member] - Members - [community]' },
  'Search/Index': { '${SEARCH_WORDS.title} - ${community.name}': 'Search - [community]' },
  'Messages/Index': { "${people ?? ''}Messages - ${community.name}": '[people] - Messages - [community]' },
  'Moderation/Index': { '${MODERATION_WORDS.queueTitle} - ${community.name}': 'Reports - [community]' },
  'Moderation/Show': {
    '${title}, ${formatShortStart(moderationCase.created_at, zone)} - ${community.name}':
      '[report or decision, author], [day, hour] - [community]',
  },
  'LessonComments/Index': { '${WORDS.title} - ${community.name}': 'Lesson comments - [community]' },
  'Programs/Index': { '${PROGRAM_WORDS.title} - ${community.name}': 'Programs - [community]' },
  'Programs/Show': { '${program.title} - ${PROGRAM_WORDS.title} - ${community.name}': '[program] - Programs - [community]' },
  'Programs/Cohort': {
    '${cohort.title} - ${program.title} - ${PROGRAM_WORDS.title} - ${community.name}': '[cohort] - [program] - Programs - [community]',
  },
  'Programs/CohortForm': {
    '${cohort === null ? title : `${title}: ${cohort.title}`} - ${program.title} - ${community.name}':
      'New cohort, or Settings of the cohort: [cohort] - [program] - [community]',
  },
  'Programs/Edit': { '${title} - ${community.name}': 'New program, or Edit: [program] - [community]' },
};
const OF_A_SPACE: Record<string, Record<string, string>> = {
  'Spaces/Show': { '${space.name} - ${community.name}': '[space] - [community]' },
  // The same address, while the space is locked for the reader
  'Spaces/Locked': { '${space.name} - ${community.name}': '[space] - [community]' },
  'Spaces/LockScreenEditor': { 'Lock screen - ${space.name} - ${community.name}': 'Lock screen - [space] - [community]' },
  'Posts/Show': { '${postTitle} - ${space.name} - ${community.name}': '[post] - [space] - [community]' },
  'Resources/Show': { '${name} - ${space.name} - ${community.name}': '[resource] - [space] - [community]' },
  'SpacePages/Show': { '${page.title} - ${space.name} - ${community.name}': '[page or lesson] - [space] - [community]' },
  // The same address, for a member who does not read the space
  'SpacePages/Preview': { '${page.title} - ${space.name} - ${community.name}': '[page or lesson] - [space] - [community]' },
  'Events/Show': {
    '${event.title}, ${formatShortStart(event.starts_at, user?.time_zone)} - ${space.name} - ${community.name}':
      '[event], [day, hour] - [space] - [community]',
  },
  'Events/Form': {
    '${event ? `${title}: ${event.title}, ${formatShortStart(event.starts_at, user?.time_zone)}` : title} - ${space.name} - ${community.name}':
      'New event, or Edit the event: [event], [day, hour] - [space] - [community]',
  },
};
// What a title takes from the words of another file, so that the table says what a person reads
const WORDS_OF_A_TITLE: Record<string, string> = {
  'INVITATION_WORDS.importTitle': INVITATION_WORDS.importTitle,
  'MEMBER_DIRECTORY_WORDS.title': MEMBER_DIRECTORY_WORDS.title,
  'MODERATION_WORDS.queueTitle': MODERATION_WORDS.queueTitle,
  'PLAN_WORDS.title': PLAN_WORDS.title,
  'PROGRAM_WORDS.title': PROGRAM_WORDS.title,
  'SEARCH_WORDS.title': SEARCH_WORDS.title,
  'STORAGE_WORDS.title': STORAGE_WORDS.title,
  'WORDS.title': LESSON_QUESTIONS_WORDS.title,
};
// Two answers of one address share its title
const ONE_ADDRESS = ['Communities/Public and Communities/Show', 'SpacePages/Preview and SpacePages/Show', 'Spaces/Locked and Spaces/Show'];

const TITLES = { ...OF_THE_SITE, ...OF_A_COMMUNITY, ...OF_A_SPACE };
const pageFiles = FILES.filter((file) => file.startsWith('Pages/') && file.endsWith('.tsx') && !file.includes('/Partials/'));
const nameOf = (file: string) => file.replace(/^Pages\/|\.tsx$/g, '');
const tabTitlesOf = (source: string) =>
  attributesOf(source, (tag, name) => name === 'browserPageTitle' || (name === 'title' && (tag === 'Head' || tag === 'SiteLayout')));

describe('the title of a tab (#1580)', () => {
  it('is in the table for each page', () => {
    const said = pageFiles.map((file) => [nameOf(file), [...new Set(tabTitlesOf(read(file)))].sort()]);

    expect(Object.fromEntries(said)).toEqual(
      Object.fromEntries(Object.entries(TITLES).map(([page, titles]) => [page, Object.keys(titles).sort()])),
    );
  });

  it('is there for each page, and never as a tag, which this file does not read', () => {
    expect(Object.keys(TITLES).filter((page) => Object.keys(TITLES[page] ?? {}).length === 0)).toEqual([]);
    expect(pageFiles.filter((file) => /<title\b/.test(read(file)))).toEqual([]);
  });

  it('is a name of page-names.ts on a page of a person or of the site: only the pages of the sign-in write their own words', () => {
    const own = Object.entries(OF_THE_SITE)
      .filter(([page]) => !page.startsWith('Auth/'))
      .flatMap(([page, titles]) =>
        Object.keys(titles)
          // A constant, or a title that the page computes
          .filter((title) => !/^(?:[A-Z_]+|[a-z]\w*)(?:\.\w+)?$/.test(title))
          .map((title) => `${page}: ${title}`),
      );

    expect(own).toEqual([]);
  });

  it('is in the table with the words that a person reads', () => {
    const wrong = Object.entries({ ...OF_A_COMMUNITY, ...OF_A_SPACE }).flatMap(([page, titles]) =>
      Object.entries(titles).flatMap(([code, said]) =>
        [...code.matchAll(/\$\{(\w*WORDS\.\w+)\}/g)]
          .map((found) => found[1] ?? '')
          .filter((words) => !said.split(/ - |, /).includes(WORDS_OF_A_TITLE[words] ?? '[no words]'))
          .map((words) => `${page}: ${words}`),
      ),
    );

    expect(wrong).toEqual([]);
  });

  it('is the one of no other page', () => {
    const pagesOf = new Map<string, string[]>();
    Object.entries(TITLES).forEach(([page, titles]) =>
      Object.values(titles).forEach((title) => pagesOf.set(title, [...(pagesOf.get(title) ?? []), page].sort())),
    );

    const shared = [...pagesOf.values()].filter((pages) => pages.length > 1).map((pages) => pages.join(' and '));
    expect(shared.sort()).toEqual(ONE_ADDRESS);
  });

  it('names the community on each page of a community, and the space too on each page of a space', () => {
    const without = (part: Record<string, Record<string, string>>, name: string) =>
      Object.entries(part).flatMap(([page, titles]) =>
        Object.keys(titles)
          .filter((title) => !title.includes(name))
          .map((title) => `${page}: ${title}`),
      );

    expect(without({ ...OF_A_COMMUNITY, ...OF_A_SPACE }, 'community.name')).toEqual([]);
    expect(without(OF_A_SPACE, 'space.name')).toEqual([]);
  });

  it('is in the right part of the table: the frame of a community and the open space in it say where a page belongs', () => {
    // The frame of a community, or its name as a step of the path
    const withFrame = pageFiles.filter((file) => /<CommunityShell|label: (?:props\.)?community\.name/.test(read(file))).map(nameOf);
    const withSpace = pageFiles
      .filter((file) => /activeSpaceCuid=\{[\w.]*space\.|label: (?:props\.)?space\.name/.test(read(file)))
      .map(nameOf);

    // A page before the join has the community in its path, and its title does not say more than the page
    expect(withFrame.filter((page) => page in OF_THE_SITE)).toEqual(['Communities/NoAccess']);
    expect(withSpace.filter((page) => !(page in OF_A_SPACE))).toEqual([]);
  });

  it('is the title of the card on a page of the sign-in', () => {
    const cards = pageFiles.filter((file) => read(file).includes('<AuthenticationCard '));

    expect(cards.length).toBeGreaterThan(8);
    cards.forEach((file) => {
      const source = read(file);
      const onCard = attributesOf(source, (tag, name) => tag === 'AuthenticationCard' && name === 'title');
      expect([file, tabTitlesOf(source)]).toEqual([file, onCard]);
    });
  });
});
