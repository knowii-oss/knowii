import type { Author, Cohort, CohortCheck, CohortEntry } from '@knowii/common';
import { isolate } from '@knowii/common';
import { sentence } from '@/Components/ui';
import { COHORT_WORDS, cohortDay } from './cohort-words';

const people = (count: number): string => (count === 1 ? '1 person' : `${count} people`);
const listOf = (items: string[], type: 'conjunction' | 'disjunction' = 'conjunction'): string =>
  new Intl.ListFormat('en', { type }).format(items);

/** "Step 3", "Steps 2 and 5", and an optional step by its title */
const stepsOf = (steps: { number: number | null; title?: string | null }[]): string => {
  const numbers = steps.flatMap(({ number }) => (number === null ? [] : [String(number)]));
  const optional = steps.flatMap(({ number, title }) => (number === null ? [`the optional step ${isolate(title ?? '')}`] : []));
  const text = listOf([...(numbers.length === 0 ? [] : [`${numbers.length === 1 ? 'step' : 'steps'} ${listOf(numbers)}`]), ...optional]);
  return `${text.charAt(0).toUpperCase()}${text.slice(1)}`;
};
const are = (steps: unknown[]): string => (steps.length === 1 ? 'is' : 'are');

/** The words of the pages of a host (#2064, design 4). The ones that each person reads are in `cohort-words.ts` */
export const COHORT_HOST_WORDS = {
  // On the page of the program
  cohorts: 'Cohorts',
  about: 'A cohort is a group that does this program together, from a first day to a last day. Its hosts see which steps each person did.',
  newCohort: 'New cohort',
  manage: 'Manage this cohort',
  over: (count: number) => `Cohorts that are over (${count})`,
  // The form
  settings: 'Settings of the cohort',
  intro: 'Nobody knows of it before you open it. You can change everything later.',
  name: 'Name',
  firstDay: 'First day',
  weeks: 'Weeks',
  lastDay: (day: string) => `The last day is ${cohortDay(day)}.`,
  zone: 'Time zone',
  zoneHint: 'The days begin and end in this zone.',
  places: 'Places',
  placesHint: 'Empty: no limit. The hosts take no place.',
  who: 'Who can enter',
  entries: {
    named: { label: 'The people whom I name', about: 'Nobody else knows that it exists.' },
    door: {
      label: 'Everybody who can start this program',
      about: 'They find it on the page of the program. The people whom you name have a place.',
    },
  } satisfies Record<CohortEntry, { label: string; about: string }>,
  until: 'Last day to enter',
  untilHint: 'For a person whom nobody named. Empty: the last day of the cohort.',
  nameThem: (count: number) => (count === 0 ? 'Name people' : `Name people (${count})`),
  nameThemHint: 'They hear of it when you open the cohort. Before they are in, they read who sees their progress, and say yes.',
  hosts: 'Hosts',
  hostsHint: 'The hosts see which steps the people of this cohort did. The people read their names.',
  changeHosts: 'Change the hosts',
  make: 'Make the cohort',
  save: 'Save',
  cancel: 'Cancel',
  saved: 'The settings are saved.',
  made: (title: string) => `${isolate(title)} is made.`,
  errors: {
    title: 'Give the cohort a name.',
    firstDay: 'Choose the first day.',
    weeks: (most: number) => `Write a number of weeks, from 1 to ${most}.`,
    places: 'Write a whole number, or leave it empty for no limit.',
    hosts: 'A cohort needs at least one host.',
  },
  // What another person changed while the form was open
  changedByOther: 'Another person changed this cohort',
  yoursStays: 'What you changed is still in the form. Save to keep it.',
  // "Places: 12. Before: 10."
  isNow: (what: string, now: string, before: string) => `${what}: ${now}. Before: ${before}.`,
  /** The settings of a cohort in words, each one with its name */
  facts: (of: Cohort) => ({
    Name: isolate(of.title),
    Days: COHORT_WORDS.days(of),
    'Time zone': of.time_zone.replaceAll('_', ' '),
    Places: String(of.places ?? 'no limit'),
    'Who can enter':
      of.entry === 'door'
        ? `everybody who can start the program, until ${cohortDay(of.entry_until ?? of.ends_on)}`
        : 'the people with a place',
  }),
  // The closed steps
  steps: 'Steps',
  stepsLoad: 'Checking the steps',
  stepsNotLoaded: 'This page could not check if the people can open each step.',
  closedTitle: ({ closed, unknown, can_let_people_in: knows, steps_count: all }: CohortCheck) => {
    const count = closed.flatMap(({ steps }) => steps).filter(({ number }) => number !== null).length + (knows ? unknown.length : 0);
    return count === 0
      ? 'Something is closed for some people'
      : `${count} of the ${all === 1 ? '1 step' : `${all} steps`} ${count === 1 ? 'is' : 'are'} closed for some people`;
  },
  closedIn: ({ space, steps }: CohortCheck['closed'][number]) =>
    `${stepsOf(steps)} ${are(steps)} in ${isolate(space.name)}, which is closed for some people.`,
  closedForYou: (steps: CohortCheck['unknown'], knows: boolean) =>
    knows
      ? `${stepsOf(steps)} ${are(steps)} closed for you too.`
      : `You cannot open ${stepsOf(steps).toLowerCase()}, so this page cannot say if the people can.`,
  draftEvents: (steps: CohortCheck['drafts']) =>
    `${stepsOf(steps)} ${are(steps)} about an event that is a draft. Who writes the events publishes it.`,
  openSpace: (space: string) => sentence`Open ${space} for this cohort`,
  askToOpen: (openers: Author[], count: number) => {
    const names = openers.map(({ name }) => isolate(name));
    return `Ask ${listOf(names, 'disjunction') || 'the owner'} to open ${count === 1 ? 'it' : 'them'}.`;
  },
  stopsNothing: 'You can go on all the same.',
  spaceOpened: (space: string) => `The people of this cohort can open ${isolate(space)}.`,
  allOpen: 'The people of this cohort can open every step.',
  opened: (names: string[]) => `Open for this cohort: ${listOf(names.map(isolate))}.`,
  // WARNING: aligned with KnowiiCohortRefusal::Spaces
  cannotLetIn:
    'This cohort opens a space that you cannot open, so you cannot let people in. Ask the owner or an admin of the community to do it.',
  // The draft
  beforeOpen: 'Before you open it',
  nobodyKnows: 'Nobody knows of it yet. Only its hosts and the people who manage the programs see this page.',
  change: 'Change it',
  open: 'Open the cohort',
  openIt: 'Open it',
  notYet: 'Not yet',
  openTitle: (title: string) => sentence`Open ${title}?`,
  // `kept` is the number of the server: who said no gets nothing
  openText: ({ kept_count: kept = 0, entry }: Cohort) =>
    `${
      kept === 0
        ? 'You named nobody, so nobody gets a message.'
        : `The ${kept === 1 ? 'person whom you named gets' : `${kept} people whom you named get`} a message and an email now.`
    }${entry === 'door' ? ' Everybody who can start the program finds it on the page of the program.' : ''}`,
  isOpen: 'The cohort is open.',
  daysOver: 'Its last day is over, so it cannot open. Change the days first.',
  // What did not work after the cohort was made
  madeNotAll: 'The cohort is made, but not everything worked',
  noPlaceYet: (names: string[]) => `No place is kept for ${listOf(names.map(isolate))}.`,
  tryPeople: 'Choose the people again',
  // The page of the host
  parts: 'Parts of this page',
  tabs: { people: 'People', more: 'More' },
  addPeople: 'Add people',
  addText: {
    draft: 'They hear of it when you open the cohort.',
    open: 'Each new person gets a message and an email now.',
    closed: 'The entry is closed: they get the message when you open it again.',
  } satisfies Record<NonNullable<Cohort['state']>, string>,
  // Beside a person whom nobody has to name
  taken: { in: 'In it already', kept: 'Has a place already', host: 'Host' },
  keepPlaces: (count: number) => (count < 2 ? 'Keep a place' : `Keep ${count} places`),
  placesKept: (count: number) => (count === 1 ? 'The place is kept.' : 'The places are kept.'),
  kept: 'Kept places',
  keptNone: 'No place is kept now.',
  keptLoad: 'Loading the kept places',
  keptNotLoaded: 'The kept places did not load.',
  since: (day: string) => `Since ${day}`,
  saidNo: 'Said "No, thank you"',
  takeBack: 'Take it back',
  takeBackOf: (name: string) => sentence`: the place of ${name}`,
  tookBack: (name: string) => `${isolate(name)} has no place any more.`,
  takeOut: 'Take out',
  takeOutOf: (name: string) => sentence`: ${name}`,
  takeOutTitle: (name: string, cohort: string) => sentence`Take ${name} out of ${cohort}?`,
  takeOutText: (name: string) =>
    `${isolate(name)} can no longer open the spaces that only this cohort opens. The hosts do not see their steps any more, only the day on which a host took them out. The program and what they did in it stay theirs. They read that they are not in this cohort any more, without your name and without a reason. They can enter again only when a host keeps a place for them.`,
  tookOut: (name: string) => `${isolate(name)} is not in the cohort any more.`,
  stays: 'Keep them in',
  gone: 'Who left',
  goneLoad: 'Loading who left',
  goneNotLoaded: 'The people who left did not load.',
  ends: {
    left: (day: string) => `Left on ${day}`,
    taken_out: (day: string) => `A host took them out on ${day}`,
  },
  youAreIn: 'You are in this cohort too.',
  youCanEnter: 'You can take a place in this cohort too.',
  // More
  entry: 'The entry',
  entryIs: ({ state, entry, entry_until: until, ends_on: last }: Cohort) =>
    state === 'closed'
      ? 'It is closed: nobody new can enter. The people who are in it stay.'
      : entry === 'door'
        ? `Everybody who can start the program can enter until ${cohortDay(until ?? last)}, and a person with a kept place until the last day.`
        : 'Only a person with a kept place can enter.',
  close: 'Close the entry',
  isClosed: 'The entry is closed.',
  reopen: 'Open the entry again',
  reopenText: 'People can enter again. Each person for whom you kept a place while it was closed gets a message and an email now.',
  settingsText: 'The name, the days, the places, and who can enter.',
  changeSettings: 'Change the settings',
  hostsText: (isDraft: boolean) =>
    isDraft
      ? 'The people of this cohort read the names of its hosts, and that the hosts see which steps they did.'
      : 'Each person in this cohort gets a message and an email with the name of each new host, also with yours: from then on this host sees which steps they did.',
  whoNamesHosts: 'The people who manage the programs choose the hosts.',
  hostsSaved: 'The hosts are saved.',
  delete: 'Delete the cohort',
  deleteAbout: 'For a cohort that you made by mistake. One that is over can stay: its people find it again.',
  deleteTitle: (title: string) => sentence`Delete ${title}?`,
  deleteText: (isIn: number, kept: number) =>
    [
      isIn === 0
        ? 'Nobody is in it.'
        : `The ${people(isIn)} in it can no longer open the spaces that only this cohort opens. What they did in the program stays theirs.`,
      ...(kept === 0 ? [] : [`${kept === 1 ? '1 kept place goes' : `${kept} kept places go`} too.`]),
      'Nobody gets a message.',
    ].join(' '),
  deleted: (title: string) => `${isolate(title)} is deleted.`,
} as const;
