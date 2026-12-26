import type { Community, LockedSpace, Program, ProgramStep } from '@knowii/common';
import { PAGE_URL, safeHttpUrl, SPACE_URL } from '@knowii/common';
import type { StepListItem } from '@/Components/ui';
import { PROGRAM_WORDS } from './program-words';

type CommunityAddress = Pick<Community, 'slug'>;

/**
 * The address of a step: the page or the lesson in its space, or the web address of a link. Undefined for a closed step, and
 * for an address that is not http or https. For a person who started the program, the page of the step has the program beside
 * it (#1866)
 */
export function stepHref(
  community: CommunityAddress,
  { target }: ProgramStep,
  program?: Pick<Program, 'slug' | 'progress'>,
): string | undefined {
  if (target === undefined) {
    return undefined;
  }
  return target.type === 'link'
    ? (safeHttpUrl(target.url) ?? undefined)
    : route(PAGE_URL, {
        communitySlug: community.slug,
        spaceSlug: target.space.slug,
        pageSlug: target.slug,
        ...(program?.progress?.started_at ? { program: program.slug } : {}),
      });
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
 * The place behind an address of this application, in this community: a space, or a page of it. Null for every other address
 */
export function placeAt(address: string, communitySlug: string): { space: string; page?: string } | null {
  const { host, pathname } = new URL(address);
  if (host !== window.location.host) {
    return null;
  }
  try {
    const [community, space, page] = (/^\/community\/([^/]+)\/space\/([^/]+)(?:\/page\/([^/]+))?\/?$/i.exec(pathname) ?? [])
      .slice(1)
      .map((part?: string) => (part === undefined ? undefined : decodeURIComponent(part)));
    return community?.toLowerCase() !== communitySlug || space === undefined ? null : page === undefined ? { space } : { space, page };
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
 * A step as the list of the toolkit shows it. A closed step has the words of the managers or, without them, its type only
 */
export function stepListItem(community: CommunityAddress, step: ProgramStep, program?: Program): StepListItem {
  const href = stepHref(community, step, program);
  const item: StepListItem = {
    id: step.cuid,
    title: step.title ?? PROGRAM_WORDS.closedStep(step.type),
    // Without a title, the type is in the place of the title
    about: step.title === null ? undefined : PROGRAM_WORDS.aboutStep(step.type, step.minutes, stepHost(step)),
    note: step.only_if ?? undefined,
  };
  if (href !== undefined) {
    return { ...item, href, external: step.type === 'link' };
  }
  const space = step.locked_space;
  if (!space) {
    return { ...item, closedNote: step.title === null ? undefined : PROGRAM_WORDS.closedNote };
  }
  return {
    ...item,
    closedNote: step.title === null ? PROGRAM_WORDS.closedPlace(space.name) : PROGRAM_WORDS.closedNoteIn(space.name),
    wayIn: { label: PROGRAM_WORDS.wayIn, of: space.name, href: lockedSpaceHref(community, space) },
  };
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
 * The step whose page this is. Null when the program does not hold it any more
 */
export const stepOfPage = (program: Program, pageCuid: string): ProgramStep | null =>
  pathOf(program).find(({ target }) => target?.type === 'page' && target.cuid === pageCuid) ?? null;

/**
 * The number of a required step in the whole path. A closed step keeps its number
 */
export const stepNumber = (program: Program, step: ProgramStep): number =>
  pathOf(program)
    .filter((other) => other.required)
    .findIndex((other) => other.cuid === step.cuid) + 1;

/**
 * Where a step is in the path: "Step 4 of 8", or "Optional step, after step 4"
 */
export function stepPlace(program: Program, step: ProgramStep): string {
  const path = pathOf(program);
  const required = path.filter((other) => other.required);
  if (step.required) {
    return PROGRAM_WORDS.stepOf(stepNumber(program, step), required.length);
  }
  const at = path.findIndex((other) => other.cuid === step.cuid);
  return PROGRAM_WORDS.optionalStep(path.slice(0, at).filter((other) => other.required).length);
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
 * What is left to do for this person now: the required steps that are open and not done
 */
export const openLeft = (program: Program): ProgramStep[] => pathOf(program).filter((step) => step.required && isOpen(step) && !step.done);

/**
 * The way through the path from one step (#1866, design 6.3): to the next space and to the next stage too
 */
export function wayOn(program: Program, step: ProgramStep): WayOn {
  const path = pathOf(program);
  const at = path.findIndex((other) => other.cuid === step.cuid);
  const isOnTheWay = (other: ProgramStep) => isOpen(other) && (other.required || !step.required);
  const after = path.slice(at + 1);
  const nextAt = after.findIndex(isOnTheWay);
  return {
    next: after[nextAt] ?? null,
    passed: after.slice(0, nextAt < 0 ? undefined : nextAt).filter((other) => other.required && !isOpen(other)),
    previous: path.slice(0, at).findLast((other) => isOnTheWay(other) && other.type !== 'link') ?? null,
    left: openLeft(program).filter((other) => other.cuid !== step.cuid),
  };
}

/**
 * A web address that is not http or https opens nothing
 */
const isOpen = ({ target }: ProgramStep): boolean => target !== undefined && (target.type !== 'link' || safeHttpUrl(target.url) !== null);

/**
 * Where a person starts: the first required step that is open for them
 */
export function firstOpenStep(community: CommunityAddress, { stages = [] }: Program): { step: ProgramStep; href: string } | null {
  for (const step of stages.flatMap((stage) => stage.steps)) {
    const href = stepHref(community, step);
    if (step.required && href !== undefined) {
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
 * The first space that shows itself locked to this person among the closed required steps. Null when none does
 */
export const firstWayIn = ({ stages = [] }: Program): LockedSpace | null =>
  stages.flatMap((stage) => stage.steps).find((step) => step.required && step.locked_space)?.locked_space ?? null;
