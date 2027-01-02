import type { Cohort, Community, Program } from '@knowii/common';
import { COHORT_HOST_URL, PROGRAM_COHORT_URL } from '@knowii/common';

/** The page of a cohort for who runs it. A person who is in it too gets the page of the program at the first address (#2064) */
export const cohortHref = (
  community: Pick<Community, 'slug'>,
  program: Pick<Program, 'slug'>,
  { slug, mine }: Pick<Cohort, 'slug' | 'mine'>,
) =>
  route(mine.state === 'in' ? COHORT_HOST_URL : PROGRAM_COHORT_URL, {
    communitySlug: community.slug,
    programSlug: program.slug,
    cohortSlug: slug,
  });
