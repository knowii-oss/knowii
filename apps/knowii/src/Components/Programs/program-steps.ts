import type {
  Community,
  LockedSpace,
  Program,
  ProgramStage,
  ProgramStep,
  ProgramStepTarget,
  ProgramTargetAddress,
  ResourceType,
} from '@knowii/common';
import { EVENT_URL, PAGE_URL, RESOURCE_URL, resourceTypeSchemaOptions, safeHttpUrl, SPACE_URL } from '@knowii/common';
import type { StepListItem } from '@/Components/ui';
import { dayText, hourText, PROGRAM_WORDS, SPACE_NAMES, timeText } from './program-words';

type CommunityAddress = Pick<Community, 'slug'>;

/**
 * The address of a step: the page or the lesson in its space, or the web address of a link. Undefined for a closed step, and
 * for an address that is not http or https. For a person who started the program, the page of the step has the program beside
 * it (#1866). For a person who tries it, only a lesson and a page have it (#1881)
 */
export function stepHref(
  community: CommunityAddress,
  { target }: ProgramStep,
  program?: Pick<Program, 'slug' | 'progress' | 'way_in'>,
): string | undefined {
  if (!target) {
    return undefined;
  }
  const isBeside = Boolean(program?.progress?.started_at) || (target.type === 'page' && isTried(program));
  return hrefOfTarget(community, target, program && isBeside ? { program: program.slug } : {});
}

/**
 * Whether the reader tries the program (#1881, free-preview.md, 2): they did not start it, and its door does not let them in. The
 * server says it, with the way to get access
 */
export const isTried = (program: Pick<Program, 'way_in'> | null | undefined): boolean => Boolean(program?.way_in);

/**
 * A lesson or a page that the person can open: a free step for a person who tries the program, whatever opens it (#1881)
 */
export const isFreeText = (step: ProgramStep): boolean => (step.type === 'lesson' || step.type === 'page') && step.can_open;

/**
 * The address of what a step points at
 */
export function hrefOfTarget(
  community: CommunityAddress,
  target: ProgramStepTarget,
  beside: { program?: string } = {},
): string | undefined {
  const { slug: communitySlug } = community;
  switch (target.type) {
    case 'link':
      return safeHttpUrl(target.url) ?? undefined;
    case 'page':
      return route(PAGE_URL, { communitySlug, spaceSlug: target.space.slug, pageSlug: target.slug, ...beside });
    case 'event':
      return route(EVENT_URL, { communitySlug, spaceSlug: target.space.slug, eventSlug: target.slug, ...beside });
    case 'resource':
      return route(RESOURCE_URL, { communitySlug, spaceSlug: target.space.slug, resourceSlug: target.slug, ...beside });
    case 'course':
      // The lesson where the person goes on, without a stop on the page of the course (#1865)
      return target.lesson === null
        ? route(SPACE_URL, { communitySlug, spaceSlug: target.slug, ...beside })
        : route(PAGE_URL, { communitySlug, spaceSlug: target.slug, pageSlug: target.lesson.slug, ...beside });
    case 'space':
      return route(SPACE_URL, { communitySlug, spaceSlug: target.slug, ...beside });
  }
}

/**
 * The time and the zone in which a page reads the events
 */
export interface Clock {
  now?: Date | undefined;
  zone?: string | null | undefined;
}

/**
 * Where an event is in time (#1865)
 */
export function eventState(
  { event }: Pick<ProgramStep, 'event'>,
  now = new Date(),
): 'cancelled' | 'to come' | 'now' | 'replay' | 'over' | null {
  if (!event) {
    return null;
  }
  if (event.state === 'cancelled') {
    return 'cancelled';
  }
  return new Date(event.starts_at) > now ? 'to come' : new Date(event.ends_at) > now ? 'now' : event.has_replay ? 'replay' : 'over';
}

/**
 * The day of an event, or what became of it: "14 January, 18:00, 1 h", "Replay, 1 h", "Cancelled" (#1865)
 */
export function whenOf(step: Pick<ProgramStep, 'event' | 'minutes'>, { now, zone }: Clock = {}): string {
  const time = step.minutes === null ? [] : [timeText(step.minutes)];
  switch (eventState(step, now)) {
    case 'cancelled':
      return PROGRAM_WORDS.cancelled;
    case 'now':
      return PROGRAM_WORDS.nowUntil(hourText(step.event?.ends_at ?? '', zone));
    case 'over':
      return ['planned', 'again'].includes(step.event?.replay ?? '') ? PROGRAM_WORDS.overNotYet : PROGRAM_WORDS.over;
    case 'replay':
      return [PROGRAM_WORDS.replay, ...time].join(', ');
    case 'to come': {
      const start = step.event?.starts_at ?? '';
      return [dayText(start, zone), hourText(start, zone), ...time].join(', ');
    }
    case null:
      return time.join('');
  }
}

/**
 * "Video", "Book": what a resource is, in one word
 */
export const resourceName = (wanted: ResourceType | null | undefined): string =>
  resourceTypeSchemaOptions.find(({ type }) => type === wanted)?.name ?? 'Resource';

/**
 * What a step is, and what a person must know before they open it: "Lesson, 10 min", "Event, 14 January, 18:00",
 * "Course, 3 of 8 lessons done" (#1865)
 */
export function aboutOf(step: ProgramStep, clock: Clock = {}): string {
  const time = step.minutes === null ? [] : [timeText(step.minutes)];
  if (step.event) {
    const when = whenOf(step, clock);
    return `Event, ${when.charAt(0).toLowerCase()}${when.slice(1)}`;
  }
  if (step.did_lessons) {
    return `Course. ${PROGRAM_WORDS.didLessons}`;
  }
  if (step.course) {
    const { lessons, done } = step.course;
    return lessons === 0
      ? `Course, ${PROGRAM_WORDS.noLessonYet}`
      : done > 0
        ? `Course, ${PROGRAM_WORDS.lessonsDone(done, lessons)}`
        : ['Course', PROGRAM_WORDS.lessonCount(lessons), ...time].join(', ');
  }
  if (step.target?.type === 'space') {
    return [SPACE_NAMES[step.target.space_type], ...time].join(', ');
  }
  if (step.resource_type) {
    return [resourceName(step.resource_type), ...time].join(', ');
  }
  return PROGRAM_WORDS.aboutStep(step.type, step.minutes, stepHost(step));
}

/**
 * Where a web address leads, as a person reads it: "example.com". Null for another step
 */
export function stepHost({ target }: ProgramStep): string | null {
  return target?.type === 'link' ? hostOf(target.url) : null;
}

/**
 * The host of a web address. Null for an address that is not http or https
 */
export function hostOf(url: string): string | null {
  const address = safeHttpUrl(url);
  return address ? new URL(address).hostname.replace(/^www\./, '') : null;
}

/**
 * The place behind an address of this application, in this community: a space, or a page, an event or a resource of it. Null
 * for every other address
 */
export function placeAt(address: string, communitySlug: string): ProgramTargetAddress | null {
  const { host, pathname } = new URL(address);
  if (host !== window.location.host) {
    return null;
  }
  try {
    const [community, space, kind, slug] = (
      /^\/community\/([^/]+)\/space\/([^/]+)(?:\/(page|event|resource)\/([^/]+))?\/?$/i.exec(pathname) ?? []
    )
      .slice(1)
      .map((part?: string) => (part === undefined ? undefined : decodeURIComponent(part)));
    if (community?.toLowerCase() !== communitySlug || space === undefined) {
      return null;
    }
    return kind === undefined ? { space } : ({ space, [kind.toLowerCase()]: slug } as ProgramTargetAddress);
  } catch {
    // A "%" that is no code
    return null;
  }
}

/**
 * The page of a space that shows itself locked: it says how to get in (ADR 0082)
 */
export const lockedSpaceHref = (community: CommunityAddress, space: Pick<LockedSpace, 'slug'>): string =>
  route(SPACE_URL, { communitySlug: community.slug, spaceSlug: space.slug });

/**
 * An archived program that the person did not start (#1868): nobody new starts it, so the page asks for nothing and promises nothing
 */
export const isOverFor = (program: Pick<Program, 'archived' | 'progress'> | undefined): boolean =>
  program?.archived === true && !program.progress?.started_at;

/**
 * The words of a closed step
 */
export const closedWords = (program?: Program) =>
  isOverFor(program)
    ? { step: PROGRAM_WORDS.closedStepOver, note: PROGRAM_WORDS.closedNoteOver }
    : { step: PROGRAM_WORDS.closedStep, note: PROGRAM_WORDS.closedNote };

/**
 * A step as the list of the toolkit shows it. A closed step has the words of the managers or, without them, its type only
 */
export function stepListItem(community: CommunityAddress, step: ProgramStep, program?: Program, clock?: Clock): StepListItem {
  const href = stepHref(community, step, program);
  const words = closedWords(program);
  const item: StepListItem = {
    id: step.cuid,
    title: step.title ?? words.step(step.type),
    // Without a title, the type is in the place of the title
    about: step.title !== null ? aboutOf(step, clock) : step.did_lessons ? PROGRAM_WORDS.didLessons : undefined,
    // Only a person who can see the draft has the step
    note: step.event?.state === 'draft' ? PROGRAM_WORDS.draftEvent : (step.only_if ?? undefined),
    // A step that nobody can do now has no number
    ...(program ? { number: numberOf(program, step) } : {}),
  };
  if (href !== undefined) {
    return { ...item, href, external: step.type === 'link' };
  }
  // Without a title, the line says "not open" already
  const hasTitle = step.title !== null;
  // The way in of the space is for a program that the person can start one day
  const space = isOverFor(program) ? undefined : step.locked_space;
  if (!space) {
    return { ...item, closedNote: hasTitle ? words.note : undefined };
  }
  return {
    ...item,
    closedNote: PROGRAM_WORDS.closedPlace(space.name),
    closedAside: hasTitle ? PROGRAM_WORDS.closedAside : undefined,
    wayIn: { label: PROGRAM_WORDS.wayIn, of: space.name, href: lockedSpaceHref(community, space) },
  };
}

/**
 * The rows of one list of steps, in their order (#1867). When closed steps follow each other and have the same second line, it
 * shows once, under the first one. A screen reader gets "not open for you yet" on each row
 */
export function closedRuns(items: StepListItem[]): StepListItem[] {
  // The page of the space is the same for each step of it; without one, the line is a plain text
  const secondLineOf = (item: StepListItem | undefined): unknown =>
    item === undefined || item.href !== undefined ? undefined : (item.wayIn?.href ?? item.closedNote);
  return items.map((item, at) => {
    const line = secondLineOf(item);
    if (line === undefined || line !== secondLineOf(items[at - 1])) {
      return item;
    }
    const { closedNote, wayIn, ...row } = item;
    if (closedNote === PROGRAM_WORDS.closedNoteOver) {
      return { ...row, closedAside: PROGRAM_WORDS.closedAsideOver };
    }
    return closedNote === PROGRAM_WORDS.closedNote ? { ...row, closedAside: PROGRAM_WORDS.closedAside } : row;
  });
}

/**
 * The steps that a page shows. A step that lost its target is not one of them: the server gives it to the managers only, and
 * the page counts it above the steps
 */
export const shownSteps = (steps: ProgramStep[]): ProgramStep[] => steps.filter((step) => step.gone !== true);

/**
 * The number of steps that lost their target, for the people who write the program
 */
export const goneStepsOf = ({ stages = [] }: Program): number =>
  stages.flatMap((stage) => stage.steps).filter((step) => step.gone === true).length;

/**
 * The steps of the path, one stage after the other
 */
export const pathOf = ({ stages = [] }: Program): ProgramStep[] => stages.flatMap((stage) => shownSteps(stage.steps));

/**
 * The server says that everything required is done
 */
export const isComplete = (program: Program): boolean => Boolean(program.progress?.completed_at);

/**
 * What a page shows, as a step can point at it. A lesson is also a page of its course (#1865)
 */
export interface Place {
  type: 'page' | 'event' | 'resource' | 'space';
  cuid: string;
  course?: string | undefined;
}

const isAt = (target: ProgramStepTarget | null | undefined, place: Place): boolean =>
  !!target &&
  target.type !== 'link' &&
  (target.type === 'course' ? target.cuid === (place.course ?? place.cuid) : target.type === place.type && target.cuid === place.cuid);

/**
 * The step whose page this is. Null when the program does not hold it any more
 */
export const stepOfPage = (program: Program, place: Place): ProgramStep | null =>
  pathOf(program).find(({ target }) => isAt(target, place)) ?? null;

/**
 * Whether the totals count the step: a required one that somebody can do, or that the person did
 */
export const isCounted = (step: ProgramStep): boolean => step.required && step.counts !== false;

/**
 * The number of a step that counts. Null for an optional one, and for one that nobody can do now
 */
export const numberOf = (program: Program, step: ProgramStep): number | null => (isCounted(step) ? stepNumber(program, step) : null);

/**
 * Whether the program shows its stages (#1865): the only stage has no title, and the outcome of the program says its result
 */
export const hasStages = ({ stages = [] }: Program): boolean => stages.length > 1;

/**
 * The stage of a step, with its number
 */
export function stageOf({ stages = [] }: Program, step: ProgramStep): { stage: ProgramStage; number: number } | null {
  const at = stages.findIndex((stage) => stage.steps.some((other) => other.cuid === step.cuid));
  const stage = stages[at];
  return stage ? { stage, number: at + 1 } : null;
}

/**
 * Every step of the stage that counts is done, as the server says it
 */
export const isStageDone = ({ counts }: ProgramStage): boolean => counts.steps > 0 && counts.done >= counts.steps;

/**
 * The stage that ends with this step (#1865, design 6.3): the way goes on in another one, or nowhere. Null for an optional
 * step, and for a stage without a result: there is nothing to say
 *
 * @param goesOn Where the page leads from here. Null: the path ends here
 */
export function endOfStage(program: Program, step: ProgramStep, goesOn: ProgramStep | null): ReturnType<typeof stageOf> {
  const ends = hasStages(program) && step.required ? stageOf(program, step) : null;
  return ends?.stage.result && !(goesOn && ends.stage.steps.some((other) => other.cuid === goesOn.cuid)) ? ends : null;
}

/**
 * A stage that can take "I have the result". One with only steps that lost their target, or events that are a draft, is there for
 * the managers only: the server has no such stage for a person who follows the program
 */
export const takesResult = ({ result, steps }: ProgramStage): boolean =>
  result !== null && shownSteps(steps).some((step) => step.event?.state !== 'draft');

/**
 * The stages whose results are the end of the program, in one list. One result alone is no list: the outcome says it
 */
export function stagesWithResults({ stages = [] }: Program): ProgramStage[] {
  const found = stages.filter(takesResult);
  return found.length > 1 ? found : [];
}

/**
 * An event can be marked from its start on. Never a draft or a cancelled one, and never a course: its lessons do it
 */
export const canMark = (step: ProgramStep, now = new Date()): boolean =>
  step.type !== 'course' && step.event?.state !== 'draft' && !['to come', 'cancelled'].includes(eventState(step, now) ?? '');

/**
 * The number of a required step in the whole path. A closed step keeps its number
 */
export const stepNumber = (program: Program, step: ProgramStep): number =>
  pathOf(program)
    .filter(isCounted)
    .findIndex((other) => other.cuid === step.cuid) + 1;

/**
 * Where a step is in the path: "Step 4 of 8", or "Optional step, after step 4"
 */
export function stepPlace(program: Program, step: ProgramStep): string {
  const path = pathOf(program);
  const required = path.filter(isCounted);
  if (isCounted(step)) {
    return PROGRAM_WORDS.stepOf(stepNumber(program, step), required.length);
  }
  const at = path.findIndex((other) => other.cuid === step.cuid);
  const after = path.slice(0, at).filter(isCounted).length;
  return step.required ? PROGRAM_WORDS.stepAfter(after) : PROGRAM_WORDS.optionalStep(after);
}

export interface WayOn {
  /**
   * The next step that this person can open, whether it is done or not. An optional one only from an optional one
   */
  next: ProgramStep | null;
  /**
   * The required steps that the way goes past, because they are closed for this person. Without a next step: those that are left
   */
  passed: ProgramStep[];
  /**
   * The page of the program before this one. A web address has no page here
   */
  previous: ProgramStep | null;
  /**
   * The other required steps that are open and not done
   */
  left: ProgramStep[];
}

/**
 * What is left to do for this person now: the steps that count, are open and are not done. Not an event to come: nobody can do
 * it now (#1865)
 */
export const openLeft = (program: Program): ProgramStep[] =>
  pathOf(program).filter((step) => isCounted(step) && isOpen(step) && !step.done && (step.type === 'course' || canMark(step)));

/**
 * The required steps that are not done. When nothing is left to do, they are the closed ones and the events to come
 */
export const requiredLeft = (program: Program): ProgramStep[] => pathOf(program).filter((step) => isCounted(step) && !step.done);

/**
 * What the end of the path says, by the name of the words: on the page, and in the message for a person who is on another one
 */
export const endOf = (program: Program): 'completed' | 'nothingNow' | 'nothingOpen' =>
  requiredLeft(program).length === 0 ? 'completed' : nextEventOf(program) !== null ? 'nothingNow' : 'nothingOpen';

/**
 * The way through the path from one step (#1866, design 6.3): to the next space and to the next stage too
 */
export function wayOn(program: Program, step: ProgramStep): WayOn {
  const path = pathOf(program);
  const at = path.findIndex((other) => other.cuid === step.cuid);
  // An event that is cancelled, or over without a replay, is no way on: nobody can do it now
  const isOnTheWay = (other: ProgramStep) => isOpen(other) && other.counts !== false && (other.required || !step.required);
  const after = path.slice(at + 1);
  const nextAt = after.findIndex(isOnTheWay);
  return {
    next: after[nextAt] ?? null,
    passed: after.slice(0, nextAt < 0 ? undefined : nextAt).filter((other) => isCounted(other) && !isOpen(other)),
    previous: path.slice(0, at).findLast((other) => isOnTheWay(other) && other.type !== 'link') ?? null,
    left: openLeft(program).filter((other) => other.cuid !== step.cuid),
  };
}

export interface TryWay {
  /**
   * The next lesson or page, when no required step before it is closed. Null: the way stops here
   */
  next: ProgramStep | null;
  /**
   * The required step that stops the way. Null: nothing comes after
   */
  closed: ProgramStep | null;
  /**
   * When the way stops here: the free steps after this one, with the optional ones that are not on the way
   */
  later: ProgramStep[];
  /**
   * The open steps of another kind that the way goes past
   */
  passed: ProgramStep[];
  previous: ProgramStep | null;
  /**
   * The free steps before this one that are not done
   */
  left: ProgramStep[];
}

/**
 * The way of a person who tries the program, from one free step to the next (#1881, free-preview.md, 9.5). An optional step is on
 * it only from an optional one, as in `wayOn`. A step that nobody can do now is not on it
 */
export function tryWay(program: Program, step: ProgramStep): TryWay {
  const path = pathOf(program);
  const at = path.findIndex((other) => other.cuid === step.cuid);
  const isOnTheWay = (other: ProgramStep) => other.counts !== false && (other.required || !step.required);
  const before = path.slice(0, at).filter(isOnTheWay);
  const after = path.slice(at + 1).filter(isOnTheWay);
  const stop = after.findIndex((other) => other.required && !other.can_open);
  const near = stop < 0 ? after : after.slice(0, stop);
  const nextAt = near.findIndex(isFreeText);
  return {
    next: near[nextAt] ?? null,
    closed: nextAt < 0 ? (after[stop] ?? null) : null,
    later: nextAt < 0 ? path.slice(at + 1).filter((other) => other.counts !== false && isFreeText(other)) : [],
    passed: (nextAt < 0 ? near : near.slice(0, nextAt)).filter((other) => other.required && !isFreeText(other)),
    previous: before.findLast(isFreeText) ?? null,
    left: before.filter((other) => other.required && isFreeText(other) && !other.done),
  };
}

export interface WayOut extends WayOn {
  /**
   * Where the one large action leads: the next step, or back to the first one that is left. Null: the path ends here
   */
  goesOn: ProgramStep | null;
}

/**
 * The way that the end of a page offers (design 6.3): one rule for a page, a lesson and a whole space
 *
 * @param page The step whose page this is: the way never leads back to it
 */
export function wayOut(program: Program, step: ProgramStep, page = step): WayOut {
  const way = wayOn(program, step);
  // After a web address that the person went back to, the next step can be the page that is open
  const next = way.next?.cuid === page.cuid ? null : way.next;
  return { ...way, next, goesOn: next ?? way.left.find((other) => other.cuid !== page.cuid) ?? null };
}

/**
 * The path ends at this step, and the end says it: the step is done, or it is an optional one that the program does not wait
 * for. It is what the server stores, so the words wait for its answer
 */
export const isOver = (program: Program, step: ProgramStep): boolean =>
  wayOut(program, step).goesOn === null && (step.done || requiredLeft(program).length === 0);

/**
 * The path as it is after the last lesson of a course that is a step: the answer of the server is about the lesson
 */
export function withStepDone(program: Program, step: ProgramStep): Program {
  return {
    ...program,
    stages: (program.stages ?? []).map((stage) => ({
      ...stage,
      steps: stage.steps.map((other) => (other.cuid === step.cuid ? { ...other, done: true } : other)),
    })),
  };
}

/**
 * A web address that is not http or https opens nothing
 */
const isOpen = ({ target }: ProgramStep): boolean => !!target && (target.type !== 'link' || safeHttpUrl(target.url) !== null);

/**
 * Where a person starts: the first required step that is open for them and that can be done
 */
export function firstOpenStep(community: CommunityAddress, { stages = [] }: Program): { step: ProgramStep; href: string } | null {
  for (const step of stages.flatMap((stage) => stage.steps)) {
    const href = stepHref(community, step);
    if (isCounted(step) && href !== undefined) {
      return { step, href };
    }
  }
  return null;
}

/**
 * Whether the person can open a step of the program, an optional one too: without one, there is nothing to start
 */
export const hasOpenStep = ({ stages = [] }: Program): boolean => stages.flatMap((stage) => stage.steps).some((step) => step.can_open);

/**
 * The step that "Continue" opens for this person, as the server says it (#1864)
 */
export const nextStepOf = ({ stages = [], progress }: Program): ProgramStep | null =>
  stages.flatMap((stage) => stage.steps).find((step) => step.cuid === progress?.next_step) ?? null;

/**
 * The event to do that comes first in time: it runs now, or it is to come (#1865, design 6.2)
 */
export const nextEventOf = (program: Program, now = new Date()): ProgramStep | null =>
  pathOf(program)
    .filter((step) => isCounted(step) && !step.done && ['to come', 'now'].includes(eventState(step, now) ?? ''))
    .toSorted((one, other) => new Date(one.event?.starts_at ?? 0).getTime() - new Date(other.event?.starts_at ?? 0).getTime())[0] ?? null;

/**
 * The first space that shows itself locked to this person among the closed required steps. Null when none does
 */
export const firstWayIn = ({ stages = [] }: Program): LockedSpace | null =>
  stages.flatMap((stage) => stage.steps).find((step) => step.required && step.locked_space)?.locked_space ?? null;
