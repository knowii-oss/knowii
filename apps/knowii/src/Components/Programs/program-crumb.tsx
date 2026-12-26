import type { Community, Program } from '@knowii/common';
import { PROGRAM_URL } from '@knowii/common';
import { FaRoute } from 'react-icons/fa6';
import type { BreadcrumbItem } from '@/Components/ui';

/**
 * The program in the breadcrumb of the page of a step: the way back is to the program
 */
export const programCrumb = (community: Pick<Community, 'slug'>, program: Program): BreadcrumbItem => ({
  label: program.title,
  href: route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug }),
  icon: program.emoji ? <span aria-hidden="true">{program.emoji}</span> : <FaRoute aria-hidden="true" />,
});
