import type { SpaceType } from '@knowii/common';

/**
 * Who reads a direct message (ADR 0081)
 */
export const WHO_READS_MESSAGES =
  'Other members and the team do not see your messages here. When someone reports a message, the team sees it and some messages before it.';

/**
 * The words of the first minutes of a person and of a community (#1575, #1589)
 */
export const FIRST_STEPS_WORDS = {
  start: {
    title: 'Where to start',
    join: 'Join a community',
    joinText: 'Do you have a link or an invitation email? Open it to join. If not, ask a person of that community for one.',
    create: 'Start your own community',
    createText: 'A place where your members talk, learn and meet.',
    createButton: 'New community',
  },
  noSpace: {
    title: 'Start with a first space',
    text: 'A space is where things happen: people talk, follow a course or find your guides. Add one now, and more when you need them.',
    personalTitle: 'This place is yours',
    personalText: 'Only you see it. Add a space for your notes, your links or a course that you prepare.',
    button: 'Add your first space',
    // For a person who can make a space, where the plan has none (#1910): the notice of the plan says the rest
    closedTitle: 'No spaces yet',
    // True also when there are spaces that this person does not see: the words do not tell it
    memberTitle: 'No space is open to you',
    memberText: 'The team opens spaces for members. They then show in the list of spaces.',
    settings: 'Manage the spaces',
  },
  firstSpace: {
    title: 'Your first space',
    type: 'What is it for?',
    typeHelp: 'The type of a space cannot change later. The rest can.',
    name: 'Name',
    submit: 'Add the space',
  },
  invite: {
    title: 'Invite your members',
    text: 'You are the only person here. Send an invitation by email, or share an invite link.',
    button: 'Invite people',
  },
  // The empty lists of a personal community: the words for a group do not fit one person
  personalLists: {
    posts: 'Write the first post. Only you see it.',
    resources: 'Add the first useful link. Only you see it.',
    pages: 'Write the first page: a note, a plan, a list. Only you see it.',
    lessons: 'Add lessons, and sections to group them. Only you see them.',
  },
  noResources: { title: 'No resources yet', description: 'Useful links will show here.' },
  // The home: other resources can be in spaces that the reader does not see
  noRecentResources: { title: 'No resources to show', description: 'Useful links will show here.' },
  messages: {
    title: 'Your direct messages',
    text: `Write to one member or to a small group. ${WHO_READS_MESSAGES}`,
    button: 'New message',
    off: 'Direct messages are turned off in this community.',
    personal: 'A personal community has no direct messages.',
    alone: 'Nobody else is here yet. When people join, you can write to them here.',
    choose: 'Choose a conversation',
  },
  notifications: { title: 'No spaces to show', description: 'When you join a community, its spaces show here.' },
  spaces: {
    title: 'Spaces',
    others: (count: number) => `The list of spaces shows all ${count}.`,
  },
} as const;

/**
 * The types of a first space. A page outside Knowii is no first place
 */
export type FirstSpaceType = Exclude<SpaceType, 'link'>;

/**
 * The name that the dialog fills in: it follows the type until the person writes one
 */
export const FIRST_SPACE_NAMES: Record<FirstSpaceType, string> = {
  discussion: 'General',
  chat: 'Chat',
  pages: 'Guides',
  course: 'First course',
  resources: 'Resources',
  events: 'Events',
};

/**
 * In a personal community, for one person
 */
export const PERSONAL_FIRST_SPACE_NAMES: Record<FirstSpaceType, string> = { ...FIRST_SPACE_NAMES, discussion: 'Journal', pages: 'Notes' };
