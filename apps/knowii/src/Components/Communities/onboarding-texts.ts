import { isolate } from '@knowii/common';

/**
 * The words of the onboarding of new members (#1398, ADR 0083, design 6.1 to 6.4). First the setting "New members", its mark in the
 * access groups, and the line of the rule editor.
 */
export const ONBOARDING_WORDS = {
  title: 'New members',
  intro: 'What every person who joins gets, from now on. It never changes the members who are already here.',
  loading: 'Loading the setting of new members',
  notLoaded: 'The setting for new members did not load.',

  groups: 'Access groups for every new member',
  groupsHint: 'Whatever the way in: an invitation, an invite link or a join by themselves.',
  fedByRule: 'An entitlement rule feeds this group: new members do not get it from here.',
  noGroup: 'No access group yet.',
  noGroupLink: 'Access groups',

  landing: 'Landing space',
  communityHome: 'The community home',
  /** The name of a space first: typing its first letters finds it in the list */
  spaceOption: (space: string, spaceGroup: string) => `${isolate(space)} (${isolate(spaceGroup)})`,
  landingHint:
    'Where a new member lands after joining, unless they joined from a page that they can now read. A member who cannot read this space lands on the community home.',
  notReadable: 'Some new members cannot read this space. They land on the community home.',
  ruleComesLater:
    'A group that a rule gives comes after the join, within seconds when the member linked their account, else during the night.',

  save: 'Save',
  /** Another person saved the setting while the form was open: the screen took it in */
  changedMeanwhile:
    'Someone else changed this setting in the meantime. You now see their changes, and what you changed yourself is still here. Check the setting, then save again.',
  /** Both people changed the landing space: the choice of this person stays, and the message names the other one */
  otherLanding: (space: string) => `They chose "${isolate(space)}" as the landing space. Your choice replaces it when you save.`,

  marker: 'Every new member',
  ruleClearsMark:
    'Every new member gets this group. With an entitlement rule, new members no longer get it from the setting "New members".',
} as const;

/**
 * The words of the "Getting started" card (design 6.2 and 6.3) and of its section on the page "About" (6.4)
 */
export const GETTING_STARTED_WORDS = {
  title: 'Getting started',
  titleIn: (community: string) => `Getting started in ${isolate(community)}`,
  intro: 'A few steps to find your way around. Each one ticks itself when you do it.',
  progress: (done: number, total: number) => `${done} of ${total} done`,

  profile: 'Complete your profile',
  profileHelp: 'Add a picture or a headline so members know who you are.',
  landingSpace: (space: string) => `Read ${isolate(space)}`,
  landingSpaceHelp: 'The team put the essentials there.',
  /** One program is marked "Start here" (#1864), or several. Also without its name, when the member started another program */
  program: (title: string) => `Start with ${isolate(title)}`,
  programHelp: 'This program shows you the next step.',
  programs: 'Choose where to start',
  programsHelp: (count: number) =>
    count > 1 ? `${count} programs. Each one shows you the next step.` : 'This program shows you the next step.',
  firstPost: 'Write your first post or message',
  firstPostHelp: 'Say hello, ask a question or answer someone.',
  /** No space of the community takes a post of this member: the step has no link */
  firstComment: 'Write your first comment or message',
  firstCommentHelp: 'Under a resource or an event, or to another member.',

  openCommunity: (community: string) => `Open ${isolate(community)}`,

  hide: 'Hide',
  hideHelp: 'You can show it again from the About page.',
  /** The status line after "Hide": `about` is a link */
  hidden: {
    before: 'Getting started is hidden. You can show it again from the ',
    about: 'About',
    after: (community: string) => ` page of ${isolate(community)}.`,
  },

  allSet: 'You are all set',
  finished: (community: string) => `You finished getting started in ${isolate(community)}.`,
  close: 'Close',

  stepsDone: (done: number, total: number) => `${done} of ${total} steps done.`,
  show: 'Show on the community home',
  /** The status line after "Show on the community home": `home` is a link */
  shown: { before: 'Shown on the ', home: 'community home', after: '.' },
} as const;
