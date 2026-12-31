import type { Program, ProgramCounts, ProgramStepType, SpaceType } from '@knowii/common';
import { isolate } from '@knowii/common';
import { sentence } from '@/Components/ui';

export const countOf = (count: number, one: string): string => `${count} ${count === 1 ? one : `${one}s`}`;

const TYPES: Record<ProgramStepType, string> = {
  lesson: 'Lesson',
  page: 'Page',
  link: 'Link',
  course: 'Course',
  event: 'Event',
  resource: 'Resource',
  space: 'Space',
};

const NUMBERS = ['No', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine'];
/**
 * A number at the start of a sentence
 */
const inWords = (count: number): string => NUMBERS[count] ?? String(count);

/**
 * "step 8", "steps 5, 6, and 8 to 10": three numbers or more that follow each other are a range. WARNING: aligned with
 * ProgramCheck::named()
 */
export function stepsInText(numbers: number[]): string {
  const ranges: [number, number][] = [];
  for (const number of numbers) {
    const last = ranges.at(-1);
    if (last?.[1] === number - 1) {
      last[1] = number;
    } else {
      ranges.push([number, number]);
    }
  }
  const words = ranges.flatMap(([from, to]) => (to - from > 1 ? [`${from} to ${to}`] : from === to ? [`${from}`] : [`${from}`, `${to}`]));
  return `${numbers.length === 1 ? 'step' : 'steps'} ${new Intl.ListFormat('en').format(words)}`;
}

/**
 * What a space is, in a row: "Chat", "Discussion"
 */
export const SPACE_NAMES: Record<SpaceType, string> = {
  discussion: 'Discussion',
  chat: 'Chat',
  pages: 'Pages',
  resources: 'Resources',
  events: 'Calendar',
  course: 'Course',
  link: 'Link',
};

// A number and its unit stay on one line
const NO_BREAK = '\u00A0';

/**
 * A time as it is: "12 min", "1 h", "1 h 5 min"
 */
export function timeText(minutes: number): string {
  const hours = Math.floor(minutes / 60);
  const rest = minutes % 60;
  return [...(hours > 0 ? [`${hours}${NO_BREAK}h`] : []), ...(rest > 0 || hours === 0 ? [`${rest}${NO_BREAK}min`] : [])].join(' ');
}

/**
 * A long time in round numbers, because nobody plans "5 h 47 min": to 5 minutes under one hour (from 10 minutes), to 30
 * minutes under 5 hours, then to the hour
 */
export function roundTimeText(minutes: number): string {
  const unit = minutes < 10 ? 1 : minutes < 60 ? 5 : minutes < 300 ? 30 : 60;
  return timeText(Math.round(minutes / unit) * unit);
}

const aboutTime = ({ minutes }: Pick<ProgramCounts, 'minutes'>): string[] => (minutes === null ? [] : [`about ${roundTimeText(minutes)}`]);

const HALF_A_YEAR_MS = 182 * 24 * 60 * 60 * 1000;

/**
 * A day as a person says it: "3 March". With its year for another year, but not for a day to come in the next six months:
 * "14 January" says enough in December (#1865)
 */
export function dayText(at: Date | string, zone?: string | null, today = new Date()): string {
  const day = new Date(at);
  const wait = day.getTime() - today.getTime();
  const inZone = zone ? { timeZone: zone } : {};
  // The year on the clock of the reader, which can be another one around New Year
  const yearOf = (one: Date) => new Intl.DateTimeFormat('en-GB', { year: 'numeric', ...inZone }).format(one);
  const needsNoYear = yearOf(day) === yearOf(today) || (wait > 0 && wait < HALF_A_YEAR_MS);
  return new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long', ...(needsNoYear ? {} : { year: 'numeric' }), ...inZone })
    .format(day)
    .replaceAll(' ', '\u00a0');
}

/**
 * An hour as the reader reads it on their clock: "18:00"
 */
export const hourText = (at: Date | string, zone?: string | null): string =>
  new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', ...(zone ? { timeZone: zone } : {}) }).format(
    new Date(at),
  );

/**
 * The words of the catalog of the programs and of the page of a program (#1862), in one place. A word changes here, and
 * nowhere else. The specs read these values.
 */
export const PROGRAM_WORDS = {
  noGroup: 'No group can start this program.',
  chooseGroup: 'Choose at least one group, or open the program to every member.',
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
  // Under "How to get access", when no step is open: the space that the button opens
  forTheSpace: (space: string) => sentence`For the space ${space}`,
  askTheTeam: 'Ask the team',

  // A person whom the door does not let in (#1867). The numbers are those of the required steps
  notOpenProgram: 'This program is not open for you yet.',
  canOpenSome: (open: number, total: number) =>
    open < total
      ? `You can already open ${open} of the ${countOf(total, 'step')}.`
      : total === 1
        ? 'You can already open its step.'
        : `You can already open all ${total} steps.`,
  canOpenOptional: (open: number) => `You can already open ${countOf(open, 'optional step')}.`,
  tryStep: (type: 'lesson' | 'page', isFirst: boolean, didSome: boolean) =>
    didSome ? `Go on with a free ${type}` : isFirst ? `Try the first ${type}` : `Try a free ${type}`,
  didFree: (types: ('lesson' | 'page')[]) =>
    `You did every free ${(['lesson', 'page'] as const).filter((type) => types.includes(type)).join(' and ')}. ${PROGRAM_WORDS.staysDone}`,

  // For a person who tries the program (#1881). The end of a free lesson says nothing of what the access opens, because a
  // program opens nothing, and it has one number: the steps of the program
  lastFree: 'That was the last free step',
  lastRequiredFree: 'That was the last required free step',
  closedNext: (number: number) => `Step ${number} is not open for you yet`,
  hasSteps: (total: number) => `This program has ${countOf(total, 'step')}.`,
  laterFree: (count: number) => `${inWords(count)} later ${count === 1 ? 'step is' : 'steps are'} free too:`,
  // "You did not do step 1 and step 2 yet.", each step a link
  didNot: 'You did not do',
  andOthers: 'and other steps',
  yet: 'yet.',
  stepInText: (number: number) => `step ${number}`,
  staysDone: 'What you did stays done.',
  backToProgram: 'Back to the program',
  openToo: (numbers: number[], type: ProgramStepType) =>
    numbers.length === 1
      ? `Step ${numbers[0]} is ${type === 'event' ? 'an' : 'a'} ${TYPES[type].toLowerCase()} that you can open too.`
      : `You can open steps ${numbers.slice(0, -1).join(', ')} and ${numbers.at(-1)} too.`,
  notAStep: 'This page is not a step of the program any more.',
  notOpenNow: 'This program is not open now.',
  openPrograms: 'Open the programs',
  aStep: (number: number | null) => (number === null ? 'Optional step' : PROGRAM_WORDS.thisStep(number)),
  canStartNow: (program: string) => sentence`You can start ${program} now.`,

  steps: 'Steps',
  // "Lesson, 10 min". A web address has its host in the place of "Link": "example.com, 10 min"
  aboutStep: (type: ProgramStepType, minutes: number | null, host: string | null = null) =>
    [host ?? TYPES[type], ...(minutes === null ? [] : [timeText(minutes)])].join(', '),
  // The title of a closed step without words of the managers: it says nothing of the page
  closedStep: (type: ProgramStepType) => `${TYPES[type]}, not open for you yet`,
  // An archived program that the person did not start: nothing opens there later, so no "yet" (#1868)
  closedStepOver: (type: ProgramStepType) => `${TYPES[type]}, not open for you`,
  closedNote: 'Not open for you yet',
  closedNoteOver: 'Not open for you',
  // For a screen reader, on a closed step whose row does not show the words
  closedAside: 'not open for you yet',
  closedAsideOver: 'not open for you',
  // The space shows itself locked to this person, so they know its name
  closedPlace: (space: string) => sentence`It is in ${space}`,
  wayIn: 'How to get access',

  // The progress of the person (#1864)
  start: 'Start this program',
  // "The first step takes 5 min." Before the start, "next" when the person did a step already
  firstStepTakes: (minutes: number, didSome: boolean) => `${didSome ? 'The next step' : 'The first step'} takes ${timeText(minutes)}.`,
  onlyYou: 'Only you see your progress.',
  // "Start this program", as the editor shows it: for a screen reader
  startInView: 'In this view, the button does nothing.',
  didAlready: (done: number, total: number) => `You did ${done} of ${total === 1 ? 'this 1 step' : `these ${total} steps`} already.`,
  continue: 'Continue',
  nextLabel: 'Next:',
  stepsDone: (done: number, total: number) => `${done} of ${countOf(total, 'step')} done`,
  nothingNow: 'You did everything that you can do now.',
  nothingOpen: 'You did everything that is open for you.',
  // Nothing is done, and nothing is open: the person did not do everything
  noStepOpen: 'No step is open for you now.',

  // At the end, before the words of the managers, in the place of "At the end:"
  outcomeReached: 'You now have:',
  // The same place, while the person did not say for each stage that they have its result
  whatDoYouHave: 'What do you have now?',
  completed: 'You completed this program.',
  // In the result of a quiz, after the words of the end
  toTheEnd: 'Go to the end of this page',
  completedOn: (at: Date | string) => `You completed this program on ${dayText(at)}.`,
  newSteps: (count: number) => `${countOf(count, 'step')} ${count === 1 ? 'is' : 'are'} new since then.`,
  // After the completion, for each cause: the person took back a mark, or a manager made an optional step required
  stillLeft: (count: number) => `${countOf(count, 'step')} ${count === 1 ? 'is' : 'are'} left.`,
  otherPrograms: 'See the other programs',
  // The team chose nothing that this person can start
  othersOpen: (count: number, only: string | undefined) =>
    only === undefined ? `${count} more programs are open for you.` : sentence`One more program is open for you: ${only}.`,

  // Somebody changed the program while the person marked a step
  stepGone: 'This step is not in the program any more.',
  lessonGone: 'You cannot open this lesson any more.',
  stepClosed: 'This step is not open for you any more.',
  programChanged: 'The program changed. Try again.',
  signedOut: (what: string) => `${what.replace(/\.$/, '')}: you are signed out.`,
  youAreSignedOut: 'You are signed out.',
  signIn: 'Sign in',
  programGone: 'This program is not here now.',
  notStarted: 'The program is not started.',
  stepsStillMarked: 'These steps are still marked as done.',
  // The person left it in another tab
  youLeft: 'You left this program.',

  // The card of the home, after a web address opened in another tab
  didIt: 'Did it?',
  markAsDone: 'Mark as done',

  // The page of a step, with the program beside it (#1866)
  outline: 'Steps of the program',
  stepOf: (number: number, total: number) => `Step ${number} of ${total}`,
  optionalStep: (after: number) => (after === 0 ? 'Optional step, before step 1' : `Optional step, after step ${after}`),
  // A step that nobody can do now has no number
  stepAfter: (after: number) => (after === 0 ? 'Before step 1' : `After step ${after}`),
  goOn: 'Go on',
  // Before the title of the step that the button opens. "Done" when the press marks this step too
  doneNext: 'Done, next:',
  doneBack: 'Done, go back to:',
  goBack: 'Go back to:',
  inSpace: (space: string) => sentence`in ${space}`,
  // The same as plain text, for a name and a tooltip
  inSpaceText: (space: string) => `in ${isolate(space)}`,
  inNewTab: 'in a new tab',
  previous: 'Previous',
  // "Step 4", in a line about its mark
  thisStep: (number: number | null) => (number === null ? 'This step' : `Step ${number}`),
  isDone: (step: string) => `${step} is done`,
  notMarked: (step: string) => `${step} is not marked as done.`,
  // An undo that did not work
  stillMarked: (step: string) => `${step} is still marked as done.`,
  tryAgain: 'Try again',
  notOpenYet: (numbers: number[]) =>
    numbers.length === 1
      ? `Step ${numbers[0]} is not open for you yet.`
      : `Steps ${numbers.slice(0, -1).join(', ')} and ${numbers.at(-1)} are not open for you yet.`,
  lastStep: 'This is the last step.',
  lastOpenStep: 'This is the last step that is open for you.',
  // Every other step that the person can open is done, and this one is not the last of the path
  onlyStepLeft: (hasClosed: boolean) =>
    hasClosed ? 'Only this step is left of the ones that are open for you.' : 'Only this step is left.',
  // Before "Next:", at the end of a lesson with a quiz
  quiz: { 'not done': 'You did not do the quiz.', 'not passed': 'You did not pass the quiz yet.' },
  stepsLeft: (count: number) => (count === 1 ? '1 step before it is not done yet.' : `${count} steps before it are not done yet.`),
  // The line on a page that has no program in its address: "Step 4 of Notes that work. Go on there."
  // Without a number for an optional step, and for one that nobody can do now
  stepIn: (number: number | null) => (number === null ? 'A step of' : `Step ${number} of`),
  goOnThere: 'Go on there.',
  // After a web address opened from the page of the step before it
  inOtherTab: (place: string) => `${place}, open in another tab`,
  goOnFromHere: 'Did it? Then go on from here.',
  openItAgain: 'Open it again',
  notYourStep: 'This page is not a step of your program any more.',

  // Several stages (#1865)
  stage: (number: number) => `Stage ${number}`,
  stageFacts: ({ steps, minutes }: { steps: number; minutes: number | null }) =>
    [countOf(steps, 'step'), ...aboutTime({ minutes })].join(', '),
  doneOf: (done: number, total: number) => `${done} of ${total} done`,
  // Before the result of a stage: to come, done but not said, and said
  willHave: 'You will have:',
  theResult: 'The result:',
  haveResult: 'I have the result',
  onlyYouSeeThis: 'Only you see this.',
  endOfStage: (number: number) => `The end of stage ${number}`,
  resultNotMarked: 'The result is not marked.',
  resultStillMarked: 'The result is still marked.',
  stageGone: 'This stage is not in the program any more.',

  // An event as a step
  draftEvent: 'Draft, members do not see it',
  over: 'Over, no replay',
  // The host said that a replay will exist, and it is not late (#1936)
  overNotYet: 'Over, no replay yet',
  cancelled: 'Cancelled',
  nowUntil: (hour: string) => `Now, until ${hour}`,
  replay: 'Replay',
  // Before the title of the next event: "On 14 January, 18:00:"
  onDay: (day: string, hour: string) => `On ${day}, ${hour}:`,
  markEvent: 'Mark it when you were there, or when you watched the replay.',
  markEventOver: 'It is over and has no replay. Were you there? Then mark it. If not, your program does not wait for it.',
  markEventOverNotYet: 'It is over and has no replay yet. Were you there? Then mark it. If not, your program does not wait for it.',
  // The program still waits for this one: its replay comes back by itself (#1941)
  markEventAgain: 'We are making its replay again. Mark it when you were there, or when you watched the replay.',
  markEventNow: 'Mark it when you were there.',
  markFrom: (day: string, hour: string) => `It starts on ${day} at ${hour}. You can mark it from then on.`,
  wereYouThere: 'Were you there? Press the circle.',
  eventCancelled: 'This event is cancelled. Your program does not wait for it.',

  // A whole course as a step
  lessonOf: (number: number, total: number) => `lesson ${number} of ${total}`,
  // On the button to the next lesson, and in the line about the mark of one
  lessonAt: (number: number, total: number) => `Lesson ${number} of ${total}`,
  thisLesson: (number: number) => `Lesson ${number}`,
  lessonsDone: (done: number, total: number) => `${done} of ${countOf(total, 'lesson')} done`,
  newLessons: (count: number) => `${countOf(count, 'new lesson')}`,
  lessonCount: (count: number) => countOf(count, 'lesson'),
  noLessonYet: 'no lesson yet',
  // A course that is closed for them now
  didLessons: 'You did lessons here.',
  lessonsLeft: (count: number) => (count === 1 ? '1 lesson before it is not done yet.' : `${count} lessons before it are not done yet.`),
  lastLesson: 'This is the last lesson of the course.',

  // The marks
  pressTheNumber: 'Did a step? Press its number.',
  pressThisNumber: 'Did it? Press its number.',
  knowAlready: 'I know this already',
  knowTitle: (count: number, ofStage = false) => `Mark ${countOf(count, 'step')}${ofStage ? ' of this stage' : ''} as done?`,
  knowText: 'You go on after them. They stay here to read, and you can undo it.',
  knowConfirm: (count: number) => `Mark ${countOf(count, 'step')} as done`,
  markedAsDone: (count: number) => `${countOf(count, 'step')} marked as done.`,
  undo: 'Undo',

  leave: 'Leave this program',
  leaveTitle: (program: string) => sentence`Leave ${program}?`,
  leaveText: (completedAt: Date | string | null) =>
    completedAt === null
      ? 'What you marked as done stays. When you start again, you go on from there.'
      : `What you marked as done stays. The day you completed it, ${dayText(completedAt)}, goes.`,
  leaveConfirm: 'Leave the program',
  forget: 'Also forget what I marked in this program',
  forgetHelp: 'The lessons that you did stay done.',
  left: (program: string) => `You left ${isolate(program)}`,

  // From a course (#1865)
  fromCourse: 'Make a program from this course',
  // In the empty catalog and in the new editor: the name of a course follows, as a link
  haveCourse: (count: number) =>
    count === 1 ? 'You have a course? Make a program from it:' : 'You have courses? Make a program from one of them, for example:',
  fromCourseHelp: 'A draft with a stage for each section and a step for each lesson. The course stays as it is.',
  notMade: 'The program is not made.',
  madeFromCourse: 'This draft has the lessons of the course',
  madeWithStages:
    'Each section became a stage, and each lesson a step. Write what people have at the end of each stage, then publish it. The course does not change.',
  madeWithoutStages: 'Each lesson became a step. Say what people have at the end, then publish it. The course does not change.',

  // What a person started, in every community (#1868)
  allYourPrograms: 'See all your programs',
  noneStartedTitle: 'You did not start a program yet',
  noneStarted: 'A program is a guided path through a community.',
  noneStartedNoWhere: 'A program is a guided path through a community. None of your communities has one yet.',
  seeCommunities: 'See your communities',
  communitiesWithPrograms: 'Your communities with programs',
  seeProgramsOf: (community: string) => sentence`See the programs of ${community}`,
  completedPrograms: (count?: number) => (count === undefined ? 'Completed' : `Completed (${count})`),
  startedOn: (day: string) => `You started it on ${day}.`,
  // "Continue" of a card that is not the first one, for a screen reader
  ofProgram: (program: string) => sentence`: ${program}`,
  leaveShort: 'Leave',
  loadMore: 'Load more',
  loaded: (count: number) => `${count} more loaded`,
  completedList: 'Completed programs',
  leaveGoneTitle: (day: string) => `Leave the program that you started on ${day}?`,
  leaveGoneText: 'It goes out of your list. What you marked as done stays.',
  // It was deleted while the question was open
  goneFromYours: 'This program is not in your list any more.',

  // After the end
  comesNext: 'What comes next',
  youCompleted: (program: string) => sentence`You completed ${program}.`,

  // An archived program
  archivedNote: 'This program is not kept up to date any more.',
  leaveArchivedText: 'What you marked as done stays. You cannot start this program again.',

  // The catalog
  startHere: 'Start here',
  morePrograms: 'More programs',
  started: 'Started',
  completedShort: (at: Date | string) => `Completed on ${dayText(at)}`,

  // For the people who write the programs
  states: { draft: 'Draft', published: 'Published', archived: 'Archived' } satisfies Record<NonNullable<Program['state']>, string>,
  draftNote: 'Only the team sees it.',
  newProgram: 'New program',
  edit: 'Edit',
  repair: 'Repair it',
  openProgram: 'Open the program',
  // The same words for each program, so they tell nobody that somebody started it
  backToDraft: 'Back to draft',
  backToDraftTitle: 'Take this program back to draft?',
  backToDraftText:
    'The members do not see it any more. People who started it cannot open it until you publish it again. Their progress stays.',
  // The plan of the community has no programs (#1910): the notice of the page says which plan has them, to the people who may read it
  backToDraftForNow:
    'The members do not see it any more, and people who started it cannot open it. Their progress stays. You cannot publish it again at the moment: the top of this page says what to do.',
  deleteText:
    'The program and the order of its steps are deleted. What the steps point at stays. People who started it lose it, and the lessons that they did stay done.',
  // The field of "Start here", after the description
  markStartHere: 'Mark it "Start here"',
  startHereFor: 'Start here: for whom (optional)',
  startHereHelp:
    'It comes first in the catalog, and new members see it. For example: You are new to notes. A community has 3 at most, drafts too. Empty it to take the program out.',
  nextHelp: 'People see these programs on the page and at the end. Choose 3 at most.',
  nextNone: 'This community has no other program yet. When it has one, you can put it here.',
  nextDraft: 'Members see this program here when it is published.',
  // After the label of the state: "Draft", "Archived"
  nextHidden: 'Members do not see it here.',
  nextArchived: 'This program is archived: members do not see it here. Choose another one.',
  nextForGroups: 'Only some access groups can start it. The others see "Not open for you yet".',
  nextFull: (count: number) => `A program has ${count} next programs at most.`,
  archive: 'Archive the program',
  archiveTitle: 'Archive this program?',
  archiveText: (isFirst: boolean, canPublishAgain = true) =>
    `It goes out of the catalog, and nobody new can start it. People who started it go on.${isFirst ? ' Its mark "Start here" goes.' : ''} ${
      canPublishAgain ? 'You can publish it again.' : 'You cannot publish it again at the moment: the top of this page says what to do.'
    }`,
  archivedTeamNote: 'Nobody new can start it.',
  publishAgain: 'Publish again',
  archivedPrograms: (count: number) => `Archived (${count})`,
  changeOrder: 'Change the order',
  orderDone: 'Done',
  orderHelp: 'Members see the programs in this order. Each move is saved at once.',
  moveProgram: (by: 'up' | 'down', program: string) => `Move ${by}: ${isolate(program)}`,
  removeNext: (program: string) => `Remove ${isolate(program)}`,
  isNow: (program: string, at: number, total: number) => `${isolate(program)} is now ${at} of ${total}`,
  notMovedOffline: 'The order did not change: no connection. Try again.',
  goneSteps: (count: number) => (count === 1 ? '1 step lost what it points at.' : `${count} steps lost what they point at.`),
} as const;
