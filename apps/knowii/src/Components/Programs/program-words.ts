import type { ProgramCounts, ProgramStepType } from '@knowii/common';

const countOf = (count: number, one: string): string => `${count} ${count === 1 ? one : `${one}s`}`;

const TYPES: Record<ProgramStepType, string> = { lesson: 'Lesson', page: 'Page', link: 'Link' };

/**
 * A time as it is: "12 min", "1 h", "1 h 5 min"
 */
export function timeText(minutes: number): string {
  const hours = Math.floor(minutes / 60);
  const rest = minutes % 60;
  return [...(hours > 0 ? [`${hours} h`] : []), ...(rest > 0 || hours === 0 ? [`${rest} min`] : [])].join(' ');
}

/**
 * A long time in round numbers, because nobody plans "5 h 47 min": to 5 minutes under one hour (from 10 minutes), to 30
 * minutes under 5 hours, then to the hour
 */
export function roundTimeText(minutes: number): string {
  const unit = minutes < 10 ? 1 : minutes < 60 ? 5 : minutes < 300 ? 30 : 60;
  return timeText(Math.round(minutes / unit) * unit);
}

const aboutTime = ({ minutes }: ProgramCounts): string[] => (minutes === null ? [] : [`about ${roundTimeText(minutes)}`]);

/**
 * The words of the catalog of the programs and of the page of a program (#1862), in one place. A word changes here, and
 * nowhere else. The specs read these values.
 */
export const PROGRAM_WORDS = {
  title: 'Programs',
  introduction: 'Guided paths through this community. Each one ends with something that you can use.',
  emptyTitle: 'No programs yet',
  emptyForMembers: 'Programs are guided paths through this community. You will find them here.',
  emptyForManagers: 'A program is a guided path: a few steps, in order, that point at what this community already has.',
  drafts: (count: number) => `Drafts (${count})`,

  // Before the words of the managers: "a small set of notes that you use each day"
  outcomeLabel: 'At the end:',
  // "7 steps, about 1 h 30 min", "3 stages, 12 steps, about 6 h"
  facts: (counts: ProgramCounts) =>
    counts.steps === 0
      ? 'No steps yet'
      : [...(counts.stages > 1 ? [countOf(counts.stages, 'stage')] : []), countOf(counts.steps, 'step'), ...aboutTime(counts)].join(', '),
  // On a card, the steps of a program with several stages are one number too many: "3 stages, about 6 h"
  shortFacts: (counts: ProgramCounts) =>
    counts.steps > 0 && counts.stages > 1
      ? [countOf(counts.stages, 'stage'), ...aboutTime(counts)].join(', ')
      : PROGRAM_WORDS.facts(counts),
  closedSteps: (count: number) => `${countOf(count, 'step')} ${count === 1 ? 'is' : 'are'} not open for you yet`,

  openFirstStep: 'Open the first step',
  openTheStep: 'Open the step',

  steps: 'Steps',
  // "Lesson, 10 min"
  aboutStep: (type: ProgramStepType, minutes: number | null) => [TYPES[type], ...(minutes === null ? [] : [timeText(minutes)])].join(', '),
  // The title of a closed step without words of the managers: it says nothing of the page
  closedStep: (type: ProgramStepType) => `${TYPES[type]}, not open for you yet`,
  closedNote: 'Not open for you yet',
  wayIn: 'How to get access',

  // For the people who write the programs
  draft: 'Draft',
  draftNote: 'Only the team sees it.',
  published: 'Published',
  goneSteps: (count: number) => (count === 1 ? '1 step lost its target.' : `${count} steps lost their target.`),

  offline: 'No connection. Nothing was lost: try again.',
} as const;
