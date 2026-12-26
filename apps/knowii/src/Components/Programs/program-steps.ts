import type { Community, Program, ProgramStep } from '@knowii/common';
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
 * A step as the list of the toolkit shows it. A closed step has the words of the managers or, without them, its type only
 */
export function stepListItem(community: CommunityAddress, step: ProgramStep): StepListItem {
  const href = stepHref(community, step);
  const item: StepListItem = {
    id: step.cuid,
    title: step.title ?? PROGRAM_WORDS.closedStep(step.type),
    // Without a title, the type is in the place of the title
    about: step.title === null ? undefined : PROGRAM_WORDS.aboutStep(step.type, step.minutes),
    note: step.only_if ?? undefined,
  };
  if (href !== undefined) {
    return { ...item, href, external: step.type === 'link' };
  }
  return {
    ...item,
    closedNote: step.title === null ? undefined : PROGRAM_WORDS.closedNote,
    // The space answers with its lock screen, which says how to get in (ADR 0082)
    wayIn: step.locked_space && {
      label: PROGRAM_WORDS.wayIn,
      href: route(SPACE_URL, { communitySlug: community.slug, spaceSlug: step.locked_space.slug }),
    },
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
