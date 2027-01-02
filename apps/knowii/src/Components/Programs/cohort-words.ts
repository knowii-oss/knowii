import type { Cohort } from '@knowii/common';
import { COHORT_DAYS_AFTER_THE_END, isolate } from '@knowii/common';
import { sentence } from '@/Components/ui';
import { dayText } from './program-words';

// A day of a cohort has no hour: it is the same day for a reader in another time zone
const at = (day: string): Date => new Date(`${day}T12:00:00Z`);
// It breaks at each space: with large text, a whole date is wider than a phone
const short = (day: string): string => dayText(at(day), 'UTC').replaceAll('\u00a0', ' ');
const WEEKDAY = new Intl.DateTimeFormat('en-GB', { weekday: 'long', timeZone: 'UTC' });

export const cohortDay = (day: string): string => `${WEEKDAY.format(at(day))} ${short(day)}`;

const NUMBERS = ['no', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve'];

const people = (count: number): string => (count === 1 ? '1 person' : `${count} people`);

const names = (hosts: Cohort['hosts']): string => new Intl.ListFormat('en').format(hosts.map(({ name }) => isolate(name)));

/** The words of the cohorts (#2063, design 2): a word changes here, and nowhere else. No text says that somebody is late */
export const COHORT_WORDS = {
  // How long it is before the first day. After it, the week of today says it
  days: ({ starts_on: from, ends_on: to, phase, weeks }: Cohort) =>
    `${cohortDay(from)} to ${cohortDay(to)}${phase === 'coming' ? `, ${NUMBERS[weeks] ?? weeks} ${weeks === 1 ? 'week' : 'weeks'}` : ''}`,
  week: ({ number, of }: NonNullable<Cohort['week']>) => `Week ${number} of ${of}`,
  hosts: (hosts: Cohort['hosts']) =>
    hosts.length === 0 ? 'It has no host now.' : `${hosts.length === 1 ? 'The host is' : 'The hosts are'} ${names(hosts)}.`,
  keeps: (by: string | null) => (by === null ? 'A host keeps a place for you' : sentence`${by} keeps a place for you`),
  of: (program: string) => sentence`a cohort of ${program}`,
  seeWhat: 'See what it is',
  // Not "open": that is what a host does with a draft
  open: 'Go to the cohort',
  ofCohort: (cohort: string) => sentence`: ${cohort}`,
  line: ({ title, phase, week, starts_on: from, ends_on: to }: Cohort) =>
    week !== null
      ? sentence`${title}, week ${String(week.number)} of ${String(week.of)}`
      : phase === 'coming'
        ? sentence`${title} starts on ${cohortDay(from)}`
        : sentence`${title} ended on ${short(to)}`,
  // The page of the program, for a person who is in it
  yours: (cohort: string) => sentence`Your cohort, ${cohort}`,
  startsOn: (day: string) => `It starts on ${cohortDay(day)}`,
  youAreIn: 'You are in.',
  // "18 to 24 January", "28 January to 3 February"
  weekDays: ({ starts_on: from, ends_on: to }: NonNullable<Cohort['week']>) =>
    `${from.slice(0, 7) === to.slice(0, 7) ? Number(from.slice(8)) : short(from)} to ${short(to)}`,
  over: (isCompleted: boolean) => (isCompleted ? 'The cohort is over' : 'The cohort is over. Your program goes on.'),
  endedOn: (day: string) => `It ended on ${cohortDay(day)}.`,
  peopleAndNotice: 'People, and who sees what you do',
  people: 'People',
  peopleLoad: 'Loading the people',
  peopleNotLoaded: 'The people of this cohort did not load.',
  hostsTitle: (count: number) => (count === 1 ? 'Host' : 'Hosts'),
  inIt: (count: number) => (count === 0 ? 'Nobody is in it.' : `${people(count)} ${count === 1 ? 'is' : 'are'} in it.`),
  saidYes: (day: string) => `You said yes to this on ${day}.`,
  seen: ({ title, phase }: Cohort) =>
    phase === 'ended'
      ? `You see your progress. The hosts of ${isolate(title)} see it too, until ${COHORT_DAYS_AFTER_THE_END} days after the last day.`
      : `You and the hosts of ${isolate(title)} see your progress.`,
  // The page of the program, for a person who can enter one, and for who runs one
  together: 'A group does this program together.',
  startAlone: 'Start alone, at your own pace',
  alsoIn: 'You are in this cohort.',
  youHost: 'You are a host of this cohort.',
  states: {
    draft: 'It is a draft: only its hosts and the people who manage the programs see it.',
    open: 'It is open.',
    closed: 'It is closed: nobody new can enter it.',
  } satisfies Record<NonNullable<Cohort['state']>, string>,
  counts: (isIn: number, kept: number) =>
    `${COHORT_WORDS.inIt(isIn)}${kept === 0 ? '' : ` ${kept} ${isIn === 0 ? '' : 'more '}${kept === 1 ? 'place is' : 'places are'} kept.`}`,
  free: (places: number, left: number) => `${left} of ${places === 1 ? '1 place' : `${places} places`} ${left === 1 ? 'is' : 'are'} free.`,
  // The page with the notice
  aCohortOf: (program: string) => sentence`A cohort of ${program}`,
  when: 'When',
  zone: (zone: string) => `These are days in ${zone.replaceAll('_', ' ')}.`,
  program: 'The program',
  atMost: (places: number) => `${places} at most`,
  yes: 'Yes, I take my place',
  notNow: 'Not now',
  no: 'No, thank you',
  afterNotNow: ({ mine, places, ends_on: last, entry_until: until }: Cohort) =>
    mine.state === 'kept'
      ? `After "Not now", you can still answer until ${cohortDay(last)}, unless a host takes the place back.`
      : `After "Not now", you can still enter until ${cohortDay(until ?? last)}${places === null ? '' : ', when a place is free then'}.`,
  alone: (isStarted: boolean) => `You can also ${isStarted ? 'go on with' : 'do'} the program alone: then only you see your progress.`,
  openProgram: 'Open the program',
  changed: 'This changed since you opened the page',
  changedMark: 'Changed',
  readAgain: 'Read it again, then say yes.',
  nowAndBefore: (what: string, now: string, before: string) => `${what} ${now}. Before: ${before}.`,
  changedHosts: (now: Cohort['hosts'], before: Cohort['hosts']) =>
    `The hosts are now ${names(now) || 'nobody'}. Before: ${names(before) || 'nobody'}.`,
  changedText: 'The text about who sees what you do is a new one.',
  saidNo: (cohort: string) => `You said no to ${isolate(cohort)}. A host can keep a place for you again.`,
  gone: 'This cohort is not here now.',
  leave: 'Leave the cohort',
  stay: 'Stay',
  leaveTitle: (cohort: string) => sentence`Leave ${cohort}?`,
  leaveText: (isOver: boolean) =>
    `You can no longer open the spaces that only this cohort opens for you. From now on, its hosts do not see your steps, only that you left and on which day. The program and what you did in it stay yours, and what you wrote stays with your name. ${
      isOver
        ? 'The cohort is over, so you cannot come back.'
        : 'Your place is free for somebody else. You can come back while its entry is open and a place is free, or when a host keeps a place for you.'
    }`,
  left: (cohort: string) => `You left ${isolate(cohort)}`,
} as const;
