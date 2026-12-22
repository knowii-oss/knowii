/**
 * The words of the onboarding of new members (#1398, ADR 0083, design 6.1): the setting "New members", its mark in the
 * access groups, and the line of the rule editor.
 */
export const ONBOARDING_WORDS = {
  title: 'New members',
  intro: 'What every person who joins gets, from now on. It never changes the members who are already here.',
  loading: 'Loading the setting of new members',
  tryAgain: 'Try again',

  groups: 'Access groups for every new member',
  groupsHint: 'Whatever the way in: an invitation, an invite link or a join by themselves.',
  fedByRule: 'An entitlement rule feeds this group: new members do not get it from here.',
  noGroup: 'No access group yet.',
  noGroupLink: 'Access groups',

  landing: 'Landing space',
  communityHome: 'The community home',
  /** The name of a space first: typing its first letters finds it in the list */
  spaceOption: (space: string, spaceGroup: string) => `${space} (${spaceGroup})`,
  landingHint:
    'Where a new member lands after joining, unless they joined from a page that they can now read. A member who cannot read this space lands on the community home.',
  notReadable: 'Some new members cannot read this space. They land on the community home.',
  ruleComesLater:
    'A group that a rule gives comes after the join, within seconds when the member linked their account, else during the night.',

  save: 'Save',

  marker: 'Every new member',
  ruleClearsMark:
    'Every new member gets this group. With an entitlement rule, new members no longer get it from the setting "New members".',
} as const;
