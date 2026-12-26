import type { Community, LockedSpace, Program, ProgramStep } from '@knowii/common';
import { PAGE_URL, safeHttpUrl, SPACE_URL } from '@knowii/common';
import type { StepListItem } from '@/Components/ui';
import { PROGRAM_WORDS } from './program-words';

type CommunityAddress = Pick<Community, 'slug'>;

/**
 * The address of a step: the page or the lesson in its space, or the web address of a link. Undefined for a closed step, and
 * for an address that is not http or https
 */
export function stepHref(community: CommunityAddress, { target }: ProgramStep): string | undefined {
  if (target === undefined) {
    return undefined;
  }
  return target.type === 'link'
    ? (safeHttpUrl(target.url) ?? undefined)
    : route(PAGE_URL, { communitySlug: community.slug, spaceSlug: target.space.slug, pageSlug: target.slug });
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
export function stepListItem(community: CommunityAddress, step: ProgramStep): StepListItem {
  const href = stepHref(community, step);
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
 * The step that "Continue" opens for this person, as the server says it (#1864)
 */
export const nextStepOf = ({ stages = [], progress }: Program): ProgramStep | null =>
  stages.flatMap((stage) => stage.steps).find((step) => step.cuid === progress?.next_step) ?? null;

/**
 * The first space that shows itself locked to this person among the closed required steps. Null when none does
 */
export const firstWayIn = ({ stages = [] }: Program): LockedSpace | null =>
  stages.flatMap((stage) => stage.steps).find((step) => step.required && step.locked_space)?.locked_space ?? null;
